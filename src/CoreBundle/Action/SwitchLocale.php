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

namespace SolidInvoice\CoreBundle\Action;

use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\CoreBundle\Locale\SupportedLocales;
use SolidInvoice\UserBundle\Entity\User;
use SolidInvoice\UserBundle\Enum\UserSettingType;
use SolidInvoice\UserBundle\Repository\UserSettingRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\RouterInterface;

final readonly class SwitchLocale
{
    public function __construct(
        private Security $security,
        private UserSettingRepository $userSettingRepository,
        private EntityManagerInterface $entityManager,
        private RouterInterface $router,
    ) {
    }

    public function __invoke(Request $request, string $locale): RedirectResponse
    {
        if (! SupportedLocales::isSupported($locale)) {
            throw new NotFoundHttpException('Unsupported locale.');
        }

        $normalized = SupportedLocales::normalize($locale);

        if ($request->hasSession()) {
            $request->getSession()->set('_locale', $normalized);
        }

        $user = $this->security->getUser();
        if ($user instanceof User) {
            $this->userSettingRepository->saveSetting($user, UserSettingType::Locale, $normalized);
            $this->entityManager->flush();
        }

        $referer = $request->headers->get('referer');
        if (is_string($referer) && $this->isSafeRedirect($referer, $request)) {
            return new RedirectResponse($this->replaceQueryLocale($referer, $normalized));
        }

        return new RedirectResponse(
            $user instanceof User
                ? $this->router->generate('_dashboard')
                : $this->router->generate('_login_main')
        );
    }

    /**
     * An explicit switch must win over a stale lang parameter on a landing link.
     * Preserve the rest of the same-origin URL byte-for-byte (including tokens,
     * escaped query values and fragments).
     */
    private function replaceQueryLocale(string $url, string $locale): string
    {
        [$withoutFragment, $fragment] = array_pad(explode('#', $url, 2), 2, null);
        [$path, $query] = array_pad(explode('?', $withoutFragment, 2), 2, null);
        if ($query === null) {
            return $url;
        }

        $parts = [];
        $replaced = false;
        foreach (explode('&', $query) as $part) {
            $key = urldecode(explode('=', $part, 2)[0]);
            if ($key === 'lang' || str_starts_with($key, 'lang[')) {
                if (! $replaced) {
                    $parts[] = 'lang=' . $locale;
                    $replaced = true;
                }
                continue;
            }

            $parts[] = $part;
        }

        if (! $replaced) {
            return $url;
        }

        return $path . '?' . implode('&', $parts) . ($fragment === null ? '' : '#' . $fragment);
    }

    private function isSafeRedirect(string $url, Request $request): bool
    {
        $parsed = parse_url($url);
        if (! is_array($parsed)) {
            return false;
        }

        if (isset($parsed['scheme']) && ! in_array(strtolower($parsed['scheme']), ['http', 'https'], true)) {
            return false;
        }

        if (isset($parsed['host']) && strtolower($parsed['host']) !== strtolower($request->getHost())) {
            return false;
        }

        $path = $parsed['path'] ?? '/';

        return ! str_starts_with($path, '/locale/');
    }
}
