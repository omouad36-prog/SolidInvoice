<?php

declare(strict_types=1);

namespace SolidInvoice\UserBundle\Action\ForgotPassword;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use SymfonyCasts\Bundle\ResetPassword\Controller\ResetPasswordControllerTrait;
use SymfonyCasts\Bundle\ResetPassword\Exception\ResetPasswordExceptionInterface;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;

final class Recover extends AbstractController
{
    use ResetPasswordControllerTrait;

    public function __construct(
        private readonly ResetPasswordHelperInterface $resetPasswordHelper,
        #[Autowire(service: 'limiter.zfacture_password_recover_ip')] private readonly RateLimiterFactory $ipLimiter,
        #[Autowire(service: 'limiter.zfacture_password_recover_token')] private readonly RateLimiterFactory $tokenLimiter,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        if (! $request->isMethod('POST')) {
            return $this->page($request, false);
        }

        if (! $this->isCsrfTokenValid('password_recover', $request->request->getString('_token'))) {
            return $this->page($request, true, Response::HTTP_FORBIDDEN);
        }

        $token = trim($request->request->getString('token'));
        if (! $this->ipLimiter->create(hash('sha256', $request->getClientIp() ?? 'unknown'))->consume()->isAccepted()
            || strlen($token) > 2048 || ! preg_match('/^[A-Za-z0-9_-]+$/D', $token)
            || ! $this->tokenLimiter->create(hash('sha256', $token))->consume()->isAccepted()) {
            return $this->page($request, true);
        }

        try {
            $this->resetPasswordHelper->validateTokenAndFetchUser($token);
        } catch (ResetPasswordExceptionInterface) {
            return $this->page($request, true);
        }

        // Validation does not consume the token. Existing password reset form
        // validates it again and removes it only when the password is changed.
        $this->storeTokenInSession($token);
        $request->getSession()->set('_locale', $request->getLocale() === 'en' ? 'en' : 'fr');

        return $this->protect($this->redirectToRoute('_user_password_reset'));
    }

    private function page(Request $request, bool $unavailable, int $status = Response::HTTP_OK): Response
    {
        $nonce = base64_encode(random_bytes(18));
        $response = $this->render('@SolidInvoiceUser/ForgotPassword/recover.html.twig', [
            'nonce' => $nonce,
            'locale' => $request->getLocale() === 'en' ? 'en' : 'fr',
            'unavailable' => $unavailable,
        ]);
        $response->setStatusCode($status);
        $response->headers->set('Content-Security-Policy', "default-src 'none'; style-src 'nonce-{$nonce}'; script-src 'nonce-{$nonce}'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

        return $this->protect($response);
    }

    private function protect(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
