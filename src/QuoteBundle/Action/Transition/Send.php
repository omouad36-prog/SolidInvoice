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

namespace SolidInvoice\QuoteBundle\Action\Transition;

use Generator;
use JsonException;
use SolidInvoice\CoreBundle\Response\FlashResponse;
use SolidInvoice\CoreBundle\Locale\ManualEmailLocale;
use SolidInvoice\MailerBundle\Service\CentralizedEmailPolicy;
use SolidInvoice\QuoteBundle\Entity\Quote;
use SolidInvoice\QuoteBundle\Exception\InvalidTransitionException;
use SolidInvoice\QuoteBundle\Mailer\QuoteMailer;
use SolidWorx\Platform\PlatformBundle\Security\EmailVerification\EmailVerificationGateInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final readonly class Send
{
    public function __construct(
        private QuoteMailer $mailer,
        private RouterInterface $router,
        private EmailVerificationGateInterface $emailVerificationGate,
        private ?CentralizedEmailPolicy $centralizedEmailPolicy = null,
        private ?ManualEmailLocale $manualEmailLocale = null,
        private ?CsrfTokenManagerInterface $csrfTokenManager = null,
    ) {
    }

    public function __invoke(Request $request, Quote $quote): RedirectResponse
    {
        $route = $this->router->generate('_quotes_view', ['id' => $quote->getId()]);

        if ($this->csrfTokenManager !== null && ! $this->csrfTokenManager->isTokenValid(new CsrfToken('send_quote', (string) $request->request->get('_token')))) {
            return new class($route) extends RedirectResponse implements FlashResponse {
                public function getFlash(): Generator
                {
                    yield FlashResponse::FLASH_ERROR => 'email.manual.invalid_csrf';
                }
            };
        }

        $emailLocale = ManualEmailLocale::fromRequest($request);
        if (! ManualEmailLocale::valid($emailLocale)) {
            return new class($route) extends RedirectResponse implements FlashResponse {
                public function getFlash(): Generator
                {
                    yield FlashResponse::FLASH_ERROR => 'invoice.payment_request.error.invalid_locale';
                }
            };
        }

        if ($this->emailVerificationGate->isGated()) {
            return new class($route) extends RedirectResponse implements FlashResponse {
                public function getFlash(): Generator
                {
                    yield FlashResponse::FLASH_ERROR => 'email_verification.flash.send_quote';
                }
            };
        }

        $blockingReason = $this->centralizedEmailPolicy?->getBlockingReasonKey();
        if ($blockingReason !== null) {
            return new class($route, $blockingReason) extends RedirectResponse implements FlashResponse {
                public function __construct(
                    string $route,
                    private readonly string $reasonKey,
                ) {
                    parent::__construct($route);
                }

                public function getFlash(): Generator
                {
                    yield self::FLASH_WARNING => $this->reasonKey;
                }
            };
        }

        try {
            $operation = fn (): Quote => $this->mailer->send($quote);
            if ($this->manualEmailLocale !== null) {
                $this->manualEmailLocale->run($emailLocale, $operation);
            } else {
                $operation();
            }
        } catch (JsonException | InvalidTransitionException | TransportExceptionInterface $e) {
            $safeMessage = $e instanceof TransportExceptionInterface && $this->centralizedEmailPolicy !== null
                ? $this->centralizedEmailPolicy->sanitizeError($e->getMessage())
                : $e->getMessage();

            return new class($route, $safeMessage) extends RedirectResponse implements FlashResponse {
                public function __construct(
                    string $route,
                    private readonly string $message
                ) {
                    parent::__construct($route);
                }

                public function getFlash(): Generator
                {
                    yield self::FLASH_ERROR => $this->message;
                }
            };
        }

        return new class($route) extends RedirectResponse implements FlashResponse {
            public function getFlash(): Generator
            {
                yield self::FLASH_SUCCESS => 'quote.transition.action.sent';
            }
        };
    }
}
