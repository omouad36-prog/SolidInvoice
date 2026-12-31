<?php

declare(strict_types=1);

/*
 * This file is part of SolidInvoice project.
 *
 * (c) Pierre du Plessis <open-source@solidworx.co>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace SolidInvoice\CoreBundle\Listener;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\CoreBundle\Enum\CompanyAccessStatus;
use SolidInvoice\CoreBundle\Repository\CompanyRepository;
use SolidInvoice\CoreBundle\Security\PlatformOwnerChecker;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Uid\Ulid;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;
use function in_array;

/**
 * Server-side commercial access enforcement for annual manual-renewal workspaces.
 *
 * - Active (including free pilot) companies within their expiration date have full access.
 * - Expired companies are blocked from workspace routes & APIs, EXCEPT safe data export
 *   routes (/profile/exports*) so customers can always retrieve their own records.
 * - Pending and Suspended companies are blocked from workspace routes & APIs.
 * - Platform owners retain access to /platform/access to manage company licenses.
 */
final readonly class CommercialAccessListener implements EventSubscriberInterface
{
    private const array ALWAYS_ALLOWED_ROUTES = [
        '_logout',
        '_logout_main',
        '_login_main',
        '_login_check',
        '2fa_login',
        '2fa_login_check',
        '_solidworx_platform_security_two_factor_resend',
        '_register',
        '_public_signup',
        '_public_signup_verify',
        '_public_quote_response',
        '_shop_public',
        '_shop_image',
        '_user_forgot_password',
        '_user_forgot_password_check_email',
        '_user_password_reset',
        '_user_password_recover',
        '_accept_invitation',
        '_switch_locale',
        '_select_company',
        '_switch_company',
        '_view_invoice_external',
        '_view_quote_external',
        '_platform_access_index',
        '_platform_access_update',
        '_wdt',
        '_wdt_stylesheet',
        '_profiler',
        '_profiler_search',
        '_profiler_search_bar',
        '_profiler_search_results',
        '_profiler_router',
    ];

    private const array EXPIRED_SAFE_EXPORT_ROUTES = [
        '_export_list',
        '_export_request',
        '_export_download',
        '_reports_export_pdf',
        '_reports_export_csv',
        '_reports_export_xlsx',
        '_products_export_csv',
    ];

    public function __construct(
        private CompanySelector $companySelector,
        private CompanyRepository $companyRepository,
        private Security $security,
        private PlatformOwnerChecker $platformOwnerChecker,
        private Environment $twig,
        private TranslatorInterface $translator,
        private ?ClockInterface $clock = null,
        #[Autowire('%env(SOLIDINVOICE_COMMERCIAL_ACCESS_ENFORCEMENT)%')]
        private string $enforcementEnabled = '1',
        #[Autowire('%env(SOLIDINVOICE_PAYMENT_LINK_URL)%')]
        private string $paymentLinkUrl = '',
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // Run after Firewall (8), CompanyEventSubscriber (7), and LocaleRequestListener (5).
            KernelEvents::REQUEST => ['onKernelRequest', 4],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (! $event->isMainRequest() || ! $this->isEnforcementEnabled()) {
            return;
        }

        $request = $event->getRequest();
        $route = (string) $request->attributes->get('_route', '');

        if ($this->isAlwaysAllowed($request, $route)) {
            return;
        }

        $user = $this->security->getUser();
        if (! $user instanceof UserInterface) {
            return;
        }

        // Platform owners can always access platform management routes
        if (str_starts_with($route, '_platform_') && $this->platformOwnerChecker->isPlatformOwner($user)) {
            return;
        }

        $companyId = $this->companySelector->getCompany();
        if (! $companyId instanceof Ulid) {
            return;
        }

        $company = $this->companyRepository->find($companyId);
        if (! $company instanceof Company) {
            return;
        }

        $now = $this->clock?->now() ?? new DateTimeImmutable('now');
        $effectiveStatus = $company->getEffectiveAccessStatus($now);

        if ($effectiveStatus === CompanyAccessStatus::Active) {
            return;
        }

        // Expired workspaces retain safe data export access so customers never lose their records
        if (
            $effectiveStatus === CompanyAccessStatus::Expired
            && in_array($route, self::EXPIRED_SAFE_EXPORT_ROUTES, true)
        ) {
            return;
        }

        if ($this->isApiRequest($request)) {
            $event->setResponse(new JsonResponse([
                'title' => $this->translator->trans('commercial_access.restricted.title'),
                'status' => Response::HTTP_FORBIDDEN,
                'access_status' => $effectiveStatus->value,
                'detail' => $this->translator->trans('commercial_access.restricted.' . $effectiveStatus->value . '.body'),
                'expires_at' => $company->getAccessExpiresAt()?->format(DATE_ATOM),
            ], Response::HTTP_FORBIDDEN));
            $event->stopPropagation();

            return;
        }

        $html = $this->twig->render('@SolidInvoiceCore/Access/restricted.html.twig', [
            'company' => $company,
            'access_status' => $effectiveStatus,
            'can_export' => $effectiveStatus === CompanyAccessStatus::Expired,
            'is_platform_owner' => $this->platformOwnerChecker->isPlatformOwner($user),
            'payment_link_url' => trim($this->paymentLinkUrl) !== '' ? trim($this->paymentLinkUrl) : null,
        ]);

        $event->setResponse(new Response($html, Response::HTTP_FORBIDDEN));
        $event->stopPropagation();
    }

    private function isEnforcementEnabled(): bool
    {
        return ! in_array(strtolower(trim($this->enforcementEnabled)), ['', '0', 'false', 'off', 'no'], true);
    }

    private function isAlwaysAllowed(Request $request, string $route): bool
    {
        if (in_array($route, self::ALWAYS_ALLOWED_ROUTES, true)) {
            return true;
        }

        $path = $request->getPathInfo();

        return str_starts_with($path, '/install')
            || str_starts_with($path, '/health')
            || str_starts_with($path, '/locale/')
            || str_starts_with($path, '/view/invoice/')
            || str_starts_with($path, '/view/quote/');
    }

    private function isApiRequest(Request $request): bool
    {
        return str_starts_with($request->getPathInfo(), '/api') || $request->attributes->get('_stateless') === true;
    }
}
