<?php

declare(strict_types=1);

namespace SolidInvoice\QuoteBundle\Service;

use DateTimeImmutable;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use SolidInvoice\CoreBundle\Locale\ManualEmailLocale;
use SolidInvoice\InvoiceBundle\Email\InvoiceEmail;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\InvoiceBundle\Model\Graph as InvoiceGraph;
use SolidInvoice\MailerBundle\Service\CentralizedEmailPolicy;
use SolidInvoice\QuoteBundle\Entity\Quote;
use SolidInvoice\QuoteBundle\Model\Graph;
use SolidInvoice\QuoteBundle\Security\QuoteResponseToken;
use SolidInvoice\SettingsBundle\SystemConfig;
use SolidWorx\Platform\PlatformBundle\Security\EmailVerification\EmailVerificationGateInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Workflow\WorkflowInterface;

final readonly class QuoteDecisionService
{
    public function __construct(
        private EntityManagerInterface $em,
        private WorkflowInterface $quoteStateMachine,
        private WorkflowInterface $invoiceStateMachine,
        private QuoteResponseToken $tokens,
        private SystemConfig $settings,
        private CentralizedEmailPolicy $mailPolicy,
        private EmailVerificationGateInterface $emailVerification,
        private ManualEmailLocale $locale,
        private MailerInterface $mailer,
        private LoggerInterface $logger,
        #[Autowire('%env(SOLIDINVOICE_COMMERCIAL_ACCESS_ENFORCEMENT)%')]
        private string $commercialAccessEnforcement = '1',
    ) {
    }

    public function decide(Quote $quote, string $action, ?array $payload = null): bool
    {
        if (! in_array($action, [Graph::TRANSITION_ACCEPT, Graph::TRANSITION_DECLINE], true)) {
            return false;
        }

        // Merchant and customer decisions share a single database lock. The
        // second request reloads the winning transition and cannot create a
        // second invoice or send a second automatic invoice email.
        $result = $this->em->wrapInTransaction(function () use ($quote, $action, $payload): bool {
            $company = $quote->getCompany();
            // Lock the base rows separately, then reload state. This avoids
            // PostgreSQL locking the nullable inverse invoice join on refresh.
            $this->em->lock($company, LockMode::PESSIMISTIC_WRITE);
            $this->em->refresh($company);
            $this->em->lock($quote, LockMode::PESSIMISTIC_WRITE);
            $this->em->refresh($quote);
            if (! $company->allowsCommercialOperations($payload === null ? $this->commercialAccessEnforcement : '1')
                || ! $this->quoteStateMachine->can($quote, $action)) {
                return false;
            }
            $contact = null;
            if ($payload !== null) {
                if (! $company->allowsCommercialOperations('1') || $payload['exp'] <= time()
                    || ($contact = $this->tokens->matches($quote, $payload)) === null) {
                    return false;
                }
            }
            // Existing accepted-workflow subscriber creates the linked draft.
            $this->quoteStateMachine->apply($quote, $action);
            if ($contact !== null) {
                $quote->recordClientResponse($contact, new DateTimeImmutable());
            }
            if ($action === Graph::TRANSITION_ACCEPT
                && $quote->getInvoice() !== null
                && $this->settings->get('system/automation/automatic_invoice') === '1'
                && $quote->getAutomaticInvoiceDelivery() === null) {
                $quote->setAutomaticInvoiceDelivery('claimed');
            }

            return true;
        });

        if ($result && $action === Graph::TRANSITION_ACCEPT && $quote->getAutomaticInvoiceDelivery() === 'claimed') {
            $this->deliverClaimedInvoice($quote);
        }
        return $result;
    }

    private function deliverClaimedInvoice(Quote $quote): void
    {
        // Claim persisted with acceptance; never retry an uncertain provider
        // attempt automatically. The merchant can explicitly resend from the invoice.
        try {
            $invoice = $quote->getInvoice();
            $company = $quote->getCompany();
            $hasVerifiedOwner = false;
            foreach ($company->getUsers() as $user) {
                if (! $this->emailVerification->isGated($user)) {
                    $hasVerifiedOwner = true;
                    break;
                }
            }
            if ($invoice === null || $invoice->getStatus() !== InvoiceStatus::Draft
                || ! $hasVerifiedOwner || ! $company->allowsCommercialOperations('1')
                || $invoice->getUsers()->isEmpty() || $this->mailPolicy->getBlockingReasonKey() !== null) {
                $quote->setAutomaticInvoiceDelivery('failed');
                $this->em->flush();
                return;
            }
            $this->invoiceStateMachine->apply($invoice, InvoiceGraph::TRANSITION_ACCEPT);
            $this->em->flush();
            $locale = $this->settings->get('system/automation/email_locale') === 'en' ? 'en' : 'fr';
            $this->locale->run($locale, function () use ($invoice, $locale): void {
                $this->mailer->send((new InvoiceEmail($invoice))->locale($locale));
            });
            $quote->setAutomaticInvoiceDelivery('sent');
            $this->em->flush();
        } catch (\Throwable) {
            // Do not repeat a possibly accepted provider delivery. Keep the
            // invoice visible and report the unconfirmed delivery to its owner.
            $this->logger->warning('Automatic invoice delivery was not confirmed.');
            if ($this->em->isOpen()) {
                $quote->setAutomaticInvoiceDelivery('failed');
                $this->em->flush();
            }
        }
    }
}
