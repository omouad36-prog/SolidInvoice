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

namespace SolidInvoice\QuoteBundle\Action;

use Generator;
use SolidInvoice\CoreBundle\Response\FlashResponse;
use SolidInvoice\QuoteBundle\Entity\Quote;
use SolidInvoice\QuoteBundle\Enum\QuoteStatus;
use SolidInvoice\QuoteBundle\Exception\InvalidTransitionException;
use SolidInvoice\QuoteBundle\Model\Graph;
use SolidInvoice\QuoteBundle\Service\QuoteDecisionService;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Workflow\WorkflowInterface;
use Twig\Environment;

/**
 * @see \SolidInvoice\QuoteBundle\Tests\Action\TransitionTest
 */
final readonly class Transition
{
    public function __construct(
        private WorkflowInterface $quoteStateMachine,
        private RouterInterface $router,
        private CsrfTokenManagerInterface $csrfTokenManager,
        private Environment $twig,
        private ?QuoteDecisionService $decisions = null,
    ) {
    }

    /**
     * @throws InvalidTransitionException
     */
    public function __invoke(Request $request, string $action, Quote $quote): Response
    {
        if (! $this->quoteStateMachine->can($quote, $action)) {
            throw new InvalidTransitionException($action);
        }

        $tokenId = 'quote_transition_' . $quote->getId() . '_' . $action;

        // A link click (including browser prefetch) must never change a quote
        // status or create an invoice. Confirm the action with a scoped POST.
        if ($request->isMethod('GET') || $request->isMethod('HEAD')) {
            return new Response($this->twig->render('@SolidInvoiceQuote/Default/confirm_transition.html.twig', [
                'quote' => $quote,
                'action' => $action,
                'token' => $this->csrfTokenManager->getToken($tokenId)->getValue(),
            ]), Response::HTTP_OK, ['Cache-Control' => 'no-store']);
        }

        if (! $request->isMethod('POST') || ! $this->csrfTokenManager->isTokenValid(new CsrfToken($tokenId, (string) $request->request->get('_token', '')))) {
            throw new AccessDeniedHttpException('Invalid quote transition token.');
        }

        if ($this->decisions !== null && in_array($action, [Graph::TRANSITION_ACCEPT, Graph::TRANSITION_DECLINE], true)) {
            if (! $this->decisions->decide($quote, $action)) {
                throw new InvalidTransitionException($action);
            }
        } else {
            $this->quoteStateMachine->apply($quote, $action);
        }

        $route = $this->router->generate('_quotes_view', ['id' => $quote->getId()]);

        if ($quote->getStatus() === QuoteStatus::Accepted) {
            $route = $this->router->generate('_invoices_view', ['id' => $quote->getInvoice()->getId()]);
        } elseif ($quote->getStatus() === QuoteStatus::Archived) {
            $route = $this->router->generate('_quotes_index');
        }

        return new class($action, $route) extends RedirectResponse implements FlashResponse {
            public function __construct(
                private readonly string $action,
                string $route
            ) {
                parent::__construct($route);
            }

            public function getFlash(): Generator
            {
                // Cancelling and declining both end the expectation of payment, so
                // neither gets the product's good-news bar. archive keeps it.
                $severity = in_array($this->action, [Graph::TRANSITION_CANCEL, Graph::TRANSITION_DECLINE], true)
                    ? self::FLASH_INFO
                    : self::FLASH_SUCCESS;

                yield $severity => 'quote.transition.action.' . $this->action;
            }
        };
    }
}
