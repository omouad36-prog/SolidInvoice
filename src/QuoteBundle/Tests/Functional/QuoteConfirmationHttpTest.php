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

namespace SolidInvoice\QuoteBundle\Tests\Functional;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Entity\Contact;
use SolidInvoice\ClientBundle\Enum\ClientStatus;
use SolidInvoice\CoreBundle\Billing\TotalCalculator;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Entity\PaymentMethod;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use SolidInvoice\QuoteBundle\Entity\Line;
use SolidInvoice\QuoteBundle\Entity\Quote;
use SolidInvoice\QuoteBundle\Enum\QuoteStatus;
use SolidInvoice\UserBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;

final class QuoteConfirmationHttpTest extends WebTestCase
{
    use EnsureApplicationInstalled;

    public function testBrowserConfirmationAcceptanceRefusalAndTenantIsolation(): void
    {
        self::ensureKernelShutdown();
        $browser = self::createClient();
        [$owner, $company] = $this->createWorkspace('quote-test-a@example.invalid', 'Quote Test A');
        $acceptedId = $this->createPendingQuote('TEST-ACCEPT');
        $declinedId = $this->createPendingQuote('TEST-DECLINE');

        $this->loginInto($browser, $owner, $company);
        $acceptPath = '/quotes/action/accept/' . $acceptedId;
        $declinePath = '/quotes/action/decline/' . $declinedId;

        // Open the same detail page and click the action the customer sees.
        $detail = $browser->request('GET', '/quotes/view/' . $acceptedId);
        self::assertResponseIsSuccessful();
        $link = $detail->filter('a[href="' . $acceptPath . '"]')->link();
        $confirm = $browser->click($link);
        self::assertResponseIsSuccessful();
        $token = $confirm->filter('form[action="' . $acceptPath . '"] input[name="_token"]')->attr('value');
        self::assertNotEmpty($token);
        $this->assertQuoteState($acceptedId, QuoteStatus::Pending, 0);

        // Neither a wrong token nor a token scoped to another quote/action can mutate.
        $browser->request('POST', $declinePath, ['_token' => $token]);
        self::assertResponseStatusCodeSame(403);
        $this->assertQuoteState($declinedId, QuoteStatus::Pending, 0);
        $browser->request('POST', $acceptPath, ['_token' => 'incorrect']);
        self::assertResponseStatusCodeSame(403);
        $this->assertQuoteState($acceptedId, QuoteStatus::Pending, 0);

        $browser->request('POST', $acceptPath, ['_token' => $token]);
        self::assertResponseRedirects();
        $invoice = $this->assertQuoteState($acceptedId, QuoteStatus::Accepted, 1);
        self::assertInstanceOf(Invoice::class, $invoice);
        self::assertSame(InvoiceStatus::Draft, $invoice->getStatus());
        self::assertSame($company->getId()->toString(), $invoice->getCompany()->getId()->toString());
        self::assertStringContainsString('/invoices/view/' . $invoice->getId(), (string) $browser->getResponse()->headers->get('Location'));

        // Sequential HTTP replay must not create another invoice.
        $browser->request('POST', $acceptPath, ['_token' => $token]);
        self::assertGreaterThanOrEqual(400, $browser->getResponse()->getStatusCode());
        $this->assertQuoteState($acceptedId, QuoteStatus::Accepted, 1);

        // The accepted quote's exact draft invoice is published by the merchant
        // and only recorded funds can move it to Paid.
        $invoice = $this->assertQuoteState($acceptedId, QuoteStatus::Accepted, 1);
        $invoiceId = $invoice->getId();
        $uuid = $invoice->getUuid();
        $invoiceDetail = $browser->request('GET', '/invoices/view/' . $invoiceId);
        self::assertResponseIsSuccessful();
        $browser->click($invoiceDetail->filter('a[href="/invoices/action/accept/' . $invoiceId . '"]')->link());
        self::assertResponseRedirects();
        $this->assertInvoiceSettlement($invoiceId, InvoiceStatus::Pending, '10000', 0);

        // Neither GET nor POST of a guessed legacy pay action is proof of funds.
        foreach (['GET', 'POST'] as $verb) {
            $browser->request($verb, '/invoices/action/pay/' . $invoiceId);
            self::assertResponseStatusCodeSame(404);
            $this->assertInvoiceSettlement($invoiceId, InvoiceStatus::Pending, '10000', 0);
        }

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $interac = $em->getRepository(PaymentMethod::class)->findOneBy(['company' => $company, 'gatewayName' => 'interac_etransfer']);
        self::assertInstanceOf(PaymentMethod::class, $interac);
        $methodId = $interac->getId()->toString();

        foreach ([['25', 'QA-INTERAC-25', InvoiceStatus::Pending, '7500', 1], ['75', 'QA-INTERAC-75', InvoiceStatus::Paid, '0', 2]] as [$amount, $reference, $status, $balance, $count]) {
            $form = $browser->request('GET', '/payments/create/' . $uuid)->filter('button.btn-pay')->form();
            self::assertResponseIsSuccessful();
            $form['payment[payment_method]']->select($methodId);
            $form['payment[amount]'] = $amount;
            $form['payment[reference]'] = $reference;
            $browser->submit($form);
            self::assertResponseRedirects('/view/invoice/' . $uuid);
            $this->assertInvoiceSettlement($invoiceId, $status, $balance, $count);
        }

        $detail = $browser->request('GET', '/quotes/view/' . $declinedId);
        self::assertResponseIsSuccessful();
        $confirm = $browser->click($detail->filter('a[href="' . $declinePath . '"]')->link());
        self::assertResponseIsSuccessful();
        $declineToken = $confirm->filter('form[action="' . $declinePath . '"] input[name="_token"]')->attr('value');
        self::assertNotEmpty($declineToken);
        $this->assertQuoteState($declinedId, QuoteStatus::Pending, 0);
        $browser->request('POST', $declinePath, ['_token' => $declineToken]);
        self::assertResponseRedirects();
        $this->assertQuoteState($declinedId, QuoteStatus::Declined, 0);

        // A second unrelated tenant cannot load or submit the first tenant's quote.
        [$other, $otherCompany] = $this->createWorkspace('quote-test-b@example.invalid', 'Quote Test B');
        $this->loginInto($browser, $other, $otherCompany);
        $browser->request('GET', $acceptPath);
        self::assertResponseStatusCodeSame(404);
        $browser->request('POST', $acceptPath, ['_token' => $token]);
        self::assertResponseStatusCodeSame(404);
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

    private function createPendingQuote(string $number): Ulid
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

    private function assertInvoiceSettlement(Ulid $id, InvoiceStatus $status, string $balance, int $count): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $invoice = $em->getRepository(Invoice::class)->find($id);
        self::assertInstanceOf(Invoice::class, $invoice);
        self::assertSame($status, $invoice->getStatus());
        self::assertTrue($invoice->getBalance()->isEqualTo($balance));
        $payments = $em->getRepository(Payment::class)->findBy(['invoice' => $invoice]);
        self::assertCount($count, $payments);
        foreach ($payments as $payment) {
            self::assertSame(PaymentStatus::Captured, $payment->getStatus());
        }
    }

    private function assertQuoteState(Ulid $id, QuoteStatus $expectedStatus, int $invoiceCount): ?Invoice
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $quote = $em->getRepository(Quote::class)->find($id);
        self::assertInstanceOf(Quote::class, $quote);
        self::assertSame($expectedStatus, $quote->getStatus());
        $invoices = $em->getRepository(Invoice::class)->findBy(['quote' => $quote]);
        self::assertCount($invoiceCount, $invoices);

        return $invoices[0] ?? null;
    }
}
