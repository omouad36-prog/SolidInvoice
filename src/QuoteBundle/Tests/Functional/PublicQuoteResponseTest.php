<?php

declare(strict_types=1);

namespace SolidInvoice\QuoteBundle\Tests\Functional;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Entity\Contact;
use SolidInvoice\ClientBundle\Enum\ClientStatus;
use SolidInvoice\CoreBundle\Billing\TotalCalculator;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\InvoiceBundle\Email\InvoiceEmail;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\QuoteBundle\Email\QuoteEmail;
use SolidInvoice\QuoteBundle\Entity\Line;
use SolidInvoice\QuoteBundle\Entity\Quote;
use SolidInvoice\QuoteBundle\Enum\QuoteStatus;
use SolidInvoice\QuoteBundle\Security\QuoteResponseToken;
use SolidInvoice\Test\Mail\WithCapturedMail;
use SolidInvoice\UserBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;

final class PublicQuoteResponseTest extends WebTestCase
{
    use EnsureApplicationInstalled;
    use WithCapturedMail;

    private array $originEnvironment = [];

    #[Before(priority: 200)]
    public function configureOrigin(): void
    {
        self::ensureKernelShutdown();
        foreach (['SOLIDINVOICE_APPLICATION_URL' => 'https://quote.example.test', 'SOLIDINVOICE_COMMERCIAL_ACCESS_ENFORCEMENT' => '1'] as $key => $value) {
            $this->originEnvironment[$key] = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null];
            $_ENV[$key] = $_SERVER[$key] = $value;
        }
    }

    #[After]
    public function restoreOrigin(): void
    {
        foreach ($this->originEnvironment as $key => [$env, $server]) {
            if ($env === null) { unset($_ENV[$key]); } else { $_ENV[$key] = $env; }
            if ($server === null) { unset($_SERVER[$key]); } else { $_SERVER[$key] = $server; }
        }
    }

    public function testActualQuoteMailSignedLinksAndAnonymousAcceptanceAreScopedAndReplaySafe(): void
    {
        self::ensureKernelShutdown();
        $browser = self::createClient();
        [$owner, $company] = $this->createWorkspace('public-quote-owner@example.invalid', 'Synthetic Quote Company');
        $quoteId = $this->createPendingQuote('RESPONSE-TEST', true);
        $this->loginInto($browser, $owner, $company);

        // Actual quote mail entrypoint, with captured mail only.
        $crawler = $browser->request('GET', '/quotes/view/' . $quoteId);
        self::assertResponseIsSuccessful();
        $csrf = $crawler->filter('form[action="/quotes/action/send/' . $quoteId . '"] input[name="_token"]')->first()->attr('value');
        $browser->enableProfiler();
        $browser->request('POST', '/quotes/action/send/' . $quoteId, ['_token' => $csrf, 'email_locale' => 'fr']);
        self::assertResponseRedirects();
        $emails = array_values(array_filter(self::getMailerMessages(), static fn ($message) => $message instanceof QuoteEmail));
        self::assertCount(2, $emails);
        $tokens = [];
        foreach ($emails as $email) {
            self::assertCount(1, $email->getTo());
            self::assertSame(1, preg_match('#https://quote\.example\.test/quote-response\?lang=fr\#([A-Za-z0-9_-]+)#', (string) $email->getHtmlBody(), $matches));
            $tokens[] = $matches[1];
        }
        self::assertNotSame($tokens[0], $tokens[1]);
        $token = $tokens[0];
        self::assertNotSame(
            self::getContainer()->get(QuoteResponseToken::class)->verify($tokens[0])['contact'],
            self::getContainer()->get(QuoteResponseToken::class)->verify($tokens[1])['contact'],
        );
        self::assertSame('fr', self::getContainer()->get(QuoteResponseToken::class)->verify($token)['locale']);
        self::assertNull(self::getContainer()->get(QuoteResponseToken::class)->verify($token . 'x'));

        // A different anonymous browser has no merchant session.
        self::ensureKernelShutdown();
        $guest = self::createClient();
        $open = $guest->request('GET', '/quote-response?lang=fr#' . $token);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString("default-src 'none'", (string) $guest->getResponse()->headers->get('Content-Security-Policy'));
        self::assertStringContainsString('no-store', (string) $guest->getResponse()->headers->get('Cache-Control'));
        self::assertSame('no-referrer', $guest->getResponse()->headers->get('Referrer-Policy'));
        self::assertStringNotContainsString('RESPONSE-TEST', (string) $guest->getResponse()->getContent());
        $this->assertQuote($quoteId, QuoteStatus::Pending, 0);
        $csrf = $open->filter('input[name="_token"]')->attr('value');
        $review = $guest->request('POST', '/quote-response?lang=fr', ['_token' => $csrf, 'intent' => 'review', 'token' => $token]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('RESPONSE-TEST', (string) $guest->getResponse()->getContent());
        self::assertStringNotContainsString('recipient@example.invalid', (string) $guest->getResponse()->getContent());
        $this->assertQuote($quoteId, QuoteStatus::Pending, 0);
        $csrf = $review->filter('form[method="post"] input[name="_token"]')->first()->attr('value');
        $guest->enableProfiler();
        $guest->request('POST', '/quote-response?lang=fr', ['_token' => $csrf, 'intent' => 'accept', 'token' => $token]);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-quote-response-stage="accepted"]');
        $invoice = $this->assertQuote($quoteId, QuoteStatus::Accepted, 1);
        self::assertSame(InvoiceStatus::Draft, $invoice->getStatus());
        self::assertCount(0, array_filter(self::getMailerMessages(), static fn ($message) => $message instanceof InvoiceEmail));

        $guest->request('POST', '/quote-response?lang=fr', ['_token' => $csrf, 'intent' => 'accept', 'token' => $tokens[1]]);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-quote-response-stage="unavailable"]');
        $this->assertQuote($quoteId, QuoteStatus::Accepted, 1);
    }

    public function testOptInSendsOneAutomaticInvoiceAndEditedDeclinedOrInactiveQuoteCannotReplay(): void
    {
        self::ensureKernelShutdown();
        $browser = self::createClient();
        [$owner, $company] = $this->createWorkspace('auto-quote-owner@example.invalid', 'Synthetic Auto Company');
        $quoteId = $this->createPendingQuote('AUTOMATIC-TEST');
        $declineId = $this->createPendingQuote('DECLINE-TEST');
        $staleId = $this->createPendingQuote('STALE-CONTACT-TEST');
        $failureId = $this->createPendingQuote('FAILED-DELIVERY-TEST');
        $this->loginInto($browser, $owner, $company);
        $page = $browser->request('GET', '/settings/automation');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('input[name="automatic_invoice"][checked]');
        self::assertSelectorNotExists('input[name="automatic_receipt"][checked]');
        $csrf = $page->filter('input[name="_token"]')->attr('value');
        $browser->request('POST', '/settings/automation', ['_token' => $csrf, 'automatic_invoice' => '1', 'email_locale' => 'en']);
        self::assertResponseRedirects('/settings/automation');
        $page = $browser->request('GET', '/quotes/view/' . $declineId);
        $mailCsrf = $page->filter('form[action="/quotes/action/send/' . $declineId . '"] input[name="_token"]')->first()->attr('value');
        $browser->enableProfiler();
        $browser->request('POST', '/quotes/action/send/' . $declineId, ['_token' => $mailCsrf, 'email_locale' => 'en']);
        self::assertResponseRedirects();
        $mail = array_values(array_filter(self::getMailerMessages(), static fn ($message) => $message instanceof QuoteEmail));
        self::assertCount(1, $mail);
        self::assertSame(1, preg_match('#https://quote\.example\.test/quote-response\?lang=en\#([A-Za-z0-9_-]+)#', (string) $mail[0]->getHtmlBody(), $responseLink));
        $declineToken = $responseLink[1];
        $this->assertQuote($quoteId, QuoteStatus::Pending, 0);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $quote = $em->find(Quote::class, $quoteId);
        $tokenService = self::getContainer()->get(QuoteResponseToken::class);
        $token = $tokenService->issue($quote, $quote->getUsers()->first(), 'fr');
        $quote->rotateClientResponseRevision();
        $em->flush();
        $fresh = $tokenService->issue($quote, $quote->getUsers()->first(), 'fr');
        $stale = $em->find(Quote::class, $staleId);
        $staleToken = $tokenService->issue($stale, $stale->getUsers()->first(), 'fr');
        $stale->getUsers()->first()->setEmail('replacement@example.invalid');
        $em->flush();

        // A cryptographically authentic but expired token is rejected as well.
        $expiredPayload = $tokenService->verify($fresh);
        $expiredPayload['exp'] = time() - 1;
        $nonce = random_bytes(12);
        $tag = '';
        $secret = (string) self::getContainer()->getParameter('kernel.secret');
        $cipher = openssl_encrypt(json_encode($expiredPayload, JSON_THROW_ON_ERROR), 'aes-256-gcm', hash('sha256', 'zfacture-quote-response-v1:' . $secret, true), OPENSSL_RAW_DATA, $nonce, $tag);
        $expired = rtrim(strtr(base64_encode($nonce . $tag . $cipher), '+/', '-_'), '=');
        self::assertNull($tokenService->verify($expired));

        $failureQuote = $em->find(Quote::class, $failureId);
        $failureToken = $tokenService->issue($failureQuote, $failureQuote->getUsers()->first(), 'en');
        [$inactiveOwner, $inactiveCompany] = $this->createWorkspace('inactive-quote-owner@example.invalid', 'Synthetic Inactive Company');
        $inactiveId = $this->createPendingQuote('INACTIVE-QUOTE-TEST');
        $inactive = $em->find(Quote::class, $inactiveId);
        $inactiveToken = $tokenService->issue($inactive, $inactive->getUsers()->first(), 'en');
        $inactiveCompany->suspend('Synthetic test');
        $em->flush();

        self::ensureKernelShutdown();
        $guest = self::createClient();
        $open = $guest->request('GET', '/quote-response');
        $csrf = $open->filter('input[name="_token"]')->attr('value');
        foreach ([$token, $expired, $staleToken . 'x', $staleToken, $inactiveToken] as $invalid) {
            $guest->request('POST', '/quote-response', ['_token' => $csrf, 'intent' => 'accept', 'token' => $invalid]);
            self::assertSelectorExists('[data-quote-response-stage="unavailable"]');
        }
        $this->assertQuote($quoteId, QuoteStatus::Pending, 0);
        $this->assertQuote($staleId, QuoteStatus::Pending, 0);
        $this->assertQuote($inactiveId, QuoteStatus::Pending, 0);
        $guest->enableProfiler();
        $guest->request('POST', '/quote-response', ['_token' => $csrf, 'intent' => 'accept', 'token' => $fresh]);
        self::assertSelectorExists('[data-quote-response-stage="accepted"]');
        $invoice = $this->assertQuote($quoteId, QuoteStatus::Accepted, 1);
        self::assertSame(InvoiceStatus::Pending, $invoice->getStatus());
        self::assertSame('sent', $invoice->getQuote()->getAutomaticInvoiceDelivery());
        $emails = array_values(array_filter(self::getMailerMessages(), static fn ($message) => $message instanceof InvoiceEmail));
        self::assertCount(1, $emails);
        self::assertSame('en', $emails[0]->getLocale());
        $replayEmails = 0;
        $guest->disableReboot();
        self::getContainer()->get('event_dispatcher')->addListener(\Symfony\Component\Mailer\Event\MessageEvent::class, static function (\Symfony\Component\Mailer\Event\MessageEvent $event) use (&$replayEmails): void {
            if ($event->getMessage() instanceof InvoiceEmail) { ++$replayEmails; }
        });
        $guest->request('POST', '/quote-response', ['_token' => $csrf, 'intent' => 'accept', 'token' => $fresh]);
        self::assertSelectorExists('[data-quote-response-stage="unavailable"]');
        self::assertSame(0, $replayEmails);
        $this->assertQuote($quoteId, QuoteStatus::Accepted, 1);
        $guest->request('POST', '/quote-response', ['_token' => $csrf, 'intent' => 'decline', 'token' => $declineToken]);
        self::assertSelectorExists('[data-quote-response-stage="declined"]');
        $this->assertQuote($declineId, QuoteStatus::Declined, 0);

        // A transport failure cannot roll back the acceptance or create a
        // second invoice/email claim. Merchant can explicitly send manually.
        self::getContainer()->get('event_dispatcher')->addListener(\Symfony\Component\Mailer\Event\MessageEvent::class, static function (\Symfony\Component\Mailer\Event\MessageEvent $event): void {
            if ($event->getMessage() instanceof InvoiceEmail) {
                throw new \Symfony\Component\Mailer\Exception\TransportException('Synthetic provider failure');
            }
        });
        $guest->request('POST', '/quote-response', ['_token' => $csrf, 'intent' => 'accept', 'token' => $failureToken]);
        self::assertSelectorExists('[data-quote-response-stage="accepted"]');
        $failedInvoice = $this->assertQuote($failureId, QuoteStatus::Accepted, 1);
        self::assertSame(InvoiceStatus::Pending, $failedInvoice->getStatus());
        self::assertSame('failed', $failedInvoice->getQuote()->getAutomaticInvoiceDelivery());
        $guest->request('POST', '/quote-response', ['_token' => $csrf, 'intent' => 'accept', 'token' => $failureToken]);
        self::assertSelectorExists('[data-quote-response-stage="unavailable"]');
        $this->assertQuote($failureId, QuoteStatus::Accepted, 1);
    }

    /** @return array{User, Company} */
    private function createWorkspace(string $email, string $name): array
    {
        self::getContainer()->get(CompanySelector::class)->reset();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = (new User())
            ->setEmail($email)
            ->setPassword('$2y$10$dummyhashfortestingonly123456789012345678901234567890')
            ->setEnabled(true)
            ->setVerified(true)
            ->setRoles(['ROLE_USER']);
        $company = new Company();
        $company->setName($name);
        $company->currency = 'CAD';
        $company->activateAnnual(new DateTimeImmutable('now'), 'SYNTHETIC-QUOTE-TEST');
        $company->addUser($user);
        $em->persist($user);
        $em->persist($company);
        $em->flush();
        self::getContainer()->get(CompanySelector::class)->switchCompany($company->getId());

        return [$user, $company];
    }

    private function createPendingQuote(string $number, bool $secondContact = false): Ulid
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $client = (new Client())
            ->setName('Synthetic ' . $number)
            ->setStatus(ClientStatus::Active)
            ->setCurrencyCode('CAD');
        $contact = (new Contact())
            ->setFirstName('Test')
            ->setLastName('Contact')
            ->setEmail('recipient@example.invalid');
        $client->addContact($contact);
        $em->persist($client);
        $quote = (new Quote())
            ->setClient($client)
            ->setStatus(QuoteStatus::Pending);
        $quote->setQuoteId($number);
        $quote->addUser($contact);
        if ($secondContact) {
            $second = (new Contact())->setFirstName('Second')->setLastName('Contact')->setEmail('second-recipient@example.invalid');
            $client->addContact($second);
            $quote->addUser($second);
        }
        $line = (new Line())->setName('Synthetic item')->setPrice(10000)->setQty(1);
        $line->updateTotal();
        $quote->addLine($line);
        self::getContainer()->get(TotalCalculator::class)->calculateTotals($quote);
        $em->persist($quote);
        $em->flush();

        return $quote->getId();
    }

    private function loginInto(KernelBrowser $browser, User $owner, Company $company): void
    {
        self::getContainer()->get(CompanySelector::class)->reset();
        $browser->loginUser($owner);
        $browser->request('GET', '/select-company/' . $company->getId());
    }


    private function assertQuote(Ulid $id, QuoteStatus $status, int $count): ?Invoice
    {
        self::getContainer()->get(CompanySelector::class)->reset();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $quote = $em->find(Quote::class, $id);
        self::assertInstanceOf(Quote::class, $quote);
        self::assertSame($status, $quote->getStatus());
        $invoices = $em->getRepository(Invoice::class)->findBy(['quote' => $quote, 'company' => $quote->getCompany()]);
        self::assertCount($count, $invoices);
        return $invoices[0] ?? null;
    }
}
