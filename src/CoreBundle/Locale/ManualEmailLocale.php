<?php

declare(strict_types=1);

namespace SolidInvoice\CoreBundle\Locale;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * Apply an explicitly chosen email/PDF locale only for the synchronous send.
 * Never persist it as the operator's UI language.
 */
final readonly class ManualEmailLocale
{
    private const string ATTRIBUTE = '_zfacture_manual_email_locale';

    public function __construct(private LocaleSwitcher $switcher, private RequestStack $requests)
    {
    }

    public static function fromRequest(Request $request): mixed
    {
        return $request->request->all()['email_locale'] ?? null;
    }

    public static function valid(mixed $locale): bool
    {
        return $locale === null || in_array($locale, SupportedLocales::SUPPORTED, true);
    }

    public function selected(): ?string
    {
        $locale = $this->requests->getCurrentRequest()?->attributes->get(self::ATTRIBUTE);
        return is_string($locale) && self::valid($locale) ? $locale : null;
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function run(?string $locale, callable $operation): mixed
    {
        if ($locale === null) {
            return $operation();
        }

        if (! self::valid($locale)) {
            throw new \InvalidArgumentException('Unsupported email locale.');
        }

        $request = $this->requests->getCurrentRequest();
        $previousRequest = $request?->getLocale();
        $previousAttribute = $request?->attributes->get(self::ATTRIBUTE);
        $previous = $this->switcher->getLocale();

        try {
            $request?->setLocale($locale);
            $request?->attributes->set(self::ATTRIBUTE, $locale);
            $this->switcher->setLocale($locale);
            return $operation();
        } finally {
            if ($previousRequest !== null) {
                $request?->setLocale($previousRequest);
            }
            if ($previousAttribute !== null) {
                $request?->attributes->set(self::ATTRIBUTE, $previousAttribute);
            } else {
                $request?->attributes->remove(self::ATTRIBUTE);
            }
            $this->switcher->setLocale($previous);
        }
    }
}
