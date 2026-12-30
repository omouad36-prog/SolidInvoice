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

namespace SolidInvoice\QuoteBundle\Tests\Action;

use PHPUnit\Framework\TestCase;
use SolidInvoice\CoreBundle\Response\FlashResponse;
use SolidInvoice\QuoteBundle\Action\Transition;
use SolidInvoice\QuoteBundle\Entity\Quote;
use SolidInvoice\QuoteBundle\Enum\QuoteStatus;
use SolidInvoice\QuoteBundle\Model\Graph;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Workflow\Marking;
use Symfony\Component\Workflow\WorkflowInterface;
use Twig\Environment;

final class TransitionTest extends TestCase
{
    public function testCancelFlashesInfoNotSuccess(): void
    {
        $this->assertFlash(Graph::TRANSITION_CANCEL, QuoteStatus::Cancelled, 'info');
    }

    public function testDeclineFlashesInfoNotSuccess(): void
    {
        $this->assertFlash(Graph::TRANSITION_DECLINE, QuoteStatus::Declined, 'info');
    }

    public function testArchiveFlashesSuccess(): void
    {
        $this->assertFlash(Graph::TRANSITION_ARCHIVE, QuoteStatus::Archived, 'success');
    }

    public function testGetOnlyRendersConfirmationAndNeverMutates(): void
    {
        $quote = new Quote();
        $action = Graph::TRANSITION_ACCEPT;
        $tokenId = 'quote_transition_' . $quote->getId() . '_' . $action;
        $workflow = $this->createMock(WorkflowInterface::class);
        $workflow->expects($this->once())->method('can')->with($quote, $action)->willReturn(true);
        $workflow->expects($this->never())->method('apply');
        $csrf = $this->createMock(CsrfTokenManagerInterface::class);
        $csrf->expects($this->once())->method('getToken')->with($tokenId)->willReturn(new CsrfToken($tokenId, 'valid'));
        $twig = $this->createMock(Environment::class);
        $twig->expects($this->once())->method('render')
            ->with('@SolidInvoiceQuote/Default/confirm_transition.html.twig', ['quote' => $quote, 'action' => $action, 'token' => 'valid'])
            ->willReturn('Confirm action');
        $response = new Transition($workflow, $this->createStub(RouterInterface::class), $csrf, $twig)(
            Request::create('/quotes/action/accept', 'GET'), $action, $quote,
        );
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Confirm action', $response->getContent());
    }

    public function testInvalidPostTokenNeverMutates(): void
    {
        $quote = new Quote();
        $action = Graph::TRANSITION_ACCEPT;
        $workflow = $this->createMock(WorkflowInterface::class);
        $workflow->expects($this->once())->method('can')->with($quote, $action)->willReturn(true);
        $workflow->expects($this->never())->method('apply');
        $csrf = $this->createStub(CsrfTokenManagerInterface::class);
        $csrf->method('isTokenValid')->willReturn(false);
        $this->expectException(AccessDeniedHttpException::class);
        new Transition($workflow, $this->createStub(RouterInterface::class), $csrf, $this->createStub(Environment::class))(
            Request::create('/quotes/action/accept', 'POST', ['_token' => 'invalid']), $action, $quote,
        );
    }

    private function assertFlash(string $action, QuoteStatus $resultingStatus, string $expectedSeverity): void
    {
        $quote = new Quote();

        $workflow = $this->createMock(WorkflowInterface::class);
        $workflow->expects($this->once())->method('can')->with($quote, $action)->willReturn(true);
        $workflow->expects($this->once())->method('apply')->with($quote, $action)
            ->willReturn(new Marking([$resultingStatus->value => 1]));

        $router = $this->createStub(RouterInterface::class);
        $router->method('generate')->willReturn('/quotes/view/123');

        $csrf = $this->createMock(CsrfTokenManagerInterface::class);
        $csrf->expects($this->once())->method('isTokenValid')
            ->with(new CsrfToken('quote_transition_' . $quote->getId() . '_' . $action, 'valid'))
            ->willReturn(true);
        $response = new Transition($workflow, $router, $csrf, $this->createStub(Environment::class))(
            Request::create('/quotes/action/' . $action, 'POST', ['_token' => 'valid']),
            $action,
            $quote,
        );

        self::assertInstanceOf(FlashResponse::class, $response);
        $flashes = iterator_to_array($response->getFlash());
        self::assertSame([$expectedSeverity => 'quote.transition.action.' . $action], $flashes);
    }
}
