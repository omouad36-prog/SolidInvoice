<?php

declare(strict_types=1);

namespace SolidInvoice\CoreBundle\Tests\Functional;

use Brick\Math\BigInteger;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\After;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Entity\Contact;
use SolidInvoice\ClientBundle\Enum\ClientStatus;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Company\DefaultData;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\CoreBundle\Enum\CompanyAccessStatus;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Entity\Line;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\PaymentBundle\Email\PaymentReceiptEmail;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Entity\PaymentMethod;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use SolidInvoice\PaymentBundle\Service\AutomaticReceipt;
use SolidInvoice\PaymentBundle\Service\PaymentReceiptSender;
use SolidInvoice\SettingsBundle\Entity\Setting;
use SolidInvoice\Test\Mail\WithCapturedMail;
use SolidInvoice\UserBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

final class AutomaticReceiptHttpTest extends WebTestCase
{
    use EnsureApplicationInstalled;
    use WithCapturedMail;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private array $enforcementEnv = [];

    #[Before(priority: 200)]
    public function enableCommercialEnforcement(): void
    {
        self::ensureKernelShutdown();
        $key = 'SOLIDINVOICE_COMMERCIAL_ACCESS_ENFORCEMENT';
        $this->enforcementEnv = [$_SERVER[$key] ?? null, $_ENV[$key] ?? null];
        $_SERVER[$key] = $_ENV[$key] = '1';
    }

    #[After]
    public function restoreCommercialEnforcement(): void
    {
        $key = 'SOLIDINVOICE_COMMERCIAL_ACCESS_ENFORCEMENT';
        [$server, $env] = $this->enforcementEnv;
        if ($server === null) { unset($_SERVER[$key]); } else { $_SERVER[$key] = $server; }
        if ($env === null) { unset($_ENV[$key]); } else { $_ENV[$key] = $env; }
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testManualPartialThenFullPaymentSendsExactlyOneReceipt(): void
    {
        [$owner, $company, $invoice, $method] = $this->fixture('auto-full', true, 'en');
        $id = $invoice->getId();
        $uuid = $invoice->getUuid();
        $methodId = $method->getId()->toString();
        $this->loginUserIntoCompany($owner, $company);

        // An invalid payment POST cannot create a payment or send mail.
        $crawler = $this->client->request('GET', '/payments/create/' . $uuid);
        $invalid = $crawler->filter('button.btn-pay')->form();
        $invalid['payment[payment_method]']->select($methodId);
        $invalid['payment[amount]'] = '100';
        $invalid['payment[_token]'] = 'invalid';
        $this->client->enableProfiler();
        $this->client->submit($invalid);
        self::assertResponseIsSuccessful();
        self::assertEmailCount(0);
        self::assertCount(0, $this->saved($id)->getPayments());

        // Actual payment form requires the authenticated merchant and valid CSRF.
        $this->record($uuid, $methodId, '25', 'VERIFIED-25');
        self::assertEmailCount(0);
        $saved = $this->saved($id);
        self::assertSame('7500', (string) $saved->getBalance());
        self::assertNull($saved->getAutomaticReceiptStatus());

        $form = $this->record($uuid, $methodId, '75', 'VERIFIED-75');
        self::assertEmailCount(1);
        $mail = self::getMailerMessage();
        self::assertInstanceOf(PaymentReceiptEmail::class, $mail);
        self::assertSame('customer-auto-full@example.test', $mail->getTo()[0]->getAddress());
        self::assertSame('billing@example.test', $mail->getFrom()[0]->getAddress());
        self::assertSame('en', $mail->getLocale());
        self::assertStringContainsString('Payment Receipt', (string) $mail->getSubject());
        self::assertStringContainsString('We confirm receipt', (string) $mail->getHtmlBody());
        self::assertStringContainsString('AUTO-FULL', (string) $mail->getSubject());
        self::assertStringContainsString('AUTO-FULL', (string) $mail->getHtmlBody());
        $saved = $this->saved($id);
        self::assertSame(InvoiceStatus::Paid, $saved->getStatus());
        self::assertSame('0', (string) $saved->getBalance());
        self::assertSame('sent', $saved->getAutomaticReceiptStatus());
        self::assertNull((clone $saved)->getAutomaticReceiptStatus());
        $settlingPayment = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Payment::class)->findOneBy(['invoice' => $saved, 'reference' => 'VERIFIED-75']);
        self::assertInstanceOf(Payment::class, $settlingPayment);
        $never = $this->createMock(MailerInterface::class);
        $never->expects(self::never())->method('send');
        $replay = new AutomaticReceipt(
            self::getContainer()->get(EntityManagerInterface::class),
            self::getContainer()->get(CompanySelector::class),
            self::getContainer()->get(\SolidInvoice\PaymentBundle\Repository\PaymentRepository::class),
            self::getContainer()->get(\SolidInvoice\MailerBundle\Service\CentralizedEmailPolicy::class),
            self::getContainer()->get(\SolidInvoice\CoreBundle\Locale\ManualEmailLocale::class),
            self::getContainer()->get(PaymentReceiptSender::class),
            $never,
        );
        $replay->afterManualPayment($settlingPayment);

        // Reposting the exact settled form cannot generate another payment or receipt.
        // A direct transport spy is necessary here: Symfony's redirect profiler
        // can retain the previous request's recorded mail event.
        $replayEmails = 0;
        $this->client->disableReboot();
        self::getContainer()->get('event_dispatcher')->addListener(\Symfony\Component\Mailer\Event\MessageEvent::class, static function (\Symfony\Component\Mailer\Event\MessageEvent $event) use (&$replayEmails): void {
            if ($event->getMessage() instanceof PaymentReceiptEmail) {
                ++$replayEmails;
            }
        });
        $this->client->submit($form);
        self::assertResponseRedirects();
        self::assertSame(0, $replayEmails);
        $saved = $this->saved($id);
        self::assertCount(2, $saved->getPayments());
        self::assertSame('sent', $saved->getAutomaticReceiptStatus());

        $this->client->request('GET', '/invoices/view/' . $id);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-automatic-receipt-status="sent"]');
        self::assertSelectorExists('form[action$="/send-receipt"]');
    }

    public function testOffAndSuspendedDoNotAutoSend(): void
    {
        [$owner, $company, $invoice, $method] = $this->fixture('auto-off', false, 'fr');
        $id = $invoice->getId();
        $uuid = $invoice->getUuid();
        $this->loginUserIntoCompany($owner, $company);
        $this->record($uuid, $method->getId()->toString(), '100', 'VERIFIED-OFF');
        self::assertEmailCount(0);
        self::assertSame(InvoiceStatus::Paid, $this->saved($id)->getStatus());
        self::assertNull($this->saved($id)->getAutomaticReceiptStatus());

        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        [$owner, $company, $invoice, $method] = $this->fixture('auto-suspended', true, 'fr');
        $id = $invoice->getId();
        $uuid = $invoice->getUuid();
        $company->suspend();
        $this->em->flush();
        $this->loginUserIntoCompany($owner, $company);
        $this->client->enableProfiler();
        $this->client->request('GET', '/payments/create/' . $uuid);
        self::assertResponseStatusCodeSame(403);
        self::assertEmailCount(0);
        self::assertSame(InvoiceStatus::Pending, $this->saved($id)->getStatus());
    }

    public function testMissingInvoiceRecipientsFailsClosedAndLeavesManualReceiptAvailable(): void
    {
        [$owner, $company, $invoice, $method] = $this->fixture('auto-no-contact', true, 'fr');
        $id = $invoice->getId();
        $uuid = $invoice->getUuid();
        foreach ($invoice->getUsers()->toArray() as $contact) {
            $invoice->removeUser($contact);
        }
        $this->em->flush();
        $this->loginUserIntoCompany($owner, $company);
        $this->record($uuid, $method->getId()->toString(), '100', 'VERIFIED-NO-CONTACT');
        self::assertEmailCount(0);
        $saved = $this->saved($id);
        self::assertSame(InvoiceStatus::Paid, $saved->getStatus());
        self::assertSame('failed', $saved->getAutomaticReceiptStatus());
        $this->client->request('GET', '/invoices/view/' . $id);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-automatic-receipt-status="failed"]');
        self::assertSelectorExists('form[action$="/send-receipt"]');
    }

    public function testFrenchReceiptAndTransportFailureDoNotRollbackPayment(): void
    {
        [$owner, $company, $invoice, $method] = $this->fixture('auto-fail', true, 'fr');
        $id = $invoice->getId();
        $uuid = $invoice->getUuid();
        $methodId = $method->getId()->toString();
        $this->loginUserIntoCompany($owner, $company);
        $this->client->disableReboot();
        $crawler = $this->client->request('GET', '/payments/create/' . $uuid);
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('button.btn-pay')->form();
        $form['payment[payment_method]']->select($methodId);
        $form['payment[amount]'] = '100';
        $form['payment[reference]'] = 'VERIFIED-FAIL';
        $attempts = 0;
        $actualLocale = null;
        $actualSubject = null;
        $actualBody = null;
        // Fail this receipt in the real captured-mail transport, after normal email rendering.
        self::getContainer()->get('event_dispatcher')->addListener(\Symfony\Component\Mailer\Event\MessageEvent::class, static function (\Symfony\Component\Mailer\Event\MessageEvent $event) use (&$attempts, &$actualLocale, &$actualSubject, &$actualBody): void {
            $message = $event->getMessage();
            if ($message instanceof PaymentReceiptEmail) {
                ++$attempts;
                $actualLocale = $message->getLocale();
                $actualSubject = $message->getSubject();
                $actualBody = $message->getHtmlBody();
                throw new TransportException('Synthetic ambiguous transport error');
            }
        }, -1000);
        $this->client->submit($form);
        self::assertResponseRedirects('/view/invoice/' . $uuid);
        $saved = $this->saved($id);
        self::assertSame(InvoiceStatus::Paid, $saved->getStatus());
        self::assertSame('0', (string) $saved->getBalance());
        self::assertSame('unknown', $saved->getAutomaticReceiptStatus());
        self::assertSame(1, $attempts);
        self::assertSame('fr', $actualLocale);
        self::assertStringContainsString('Reçu de paiement', (string) $actualSubject);
        self::assertStringContainsString('Nous confirmons', (string) $actualBody);
        $this->client->submit($form);
        self::assertResponseRedirects();
        self::assertCount(1, $this->saved($id)->getPayments());
    }

    private function record(Uuid $uuid, string $method, string $amount, string $reference): \Symfony\Component\DomCrawler\Form
    {
        $crawler = $this->client->request('GET', '/payments/create/' . $uuid);
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('button.btn-pay')->form();
        $form['payment[payment_method]']->select($method);
        $form['payment[amount]'] = $amount;
        $form['payment[reference]'] = $reference;
        $this->client->enableProfiler();
        $this->client->submit($form);
        self::assertResponseRedirects('/view/invoice/' . $uuid);
        return $form;
    }

    private function saved(\Symfony\Component\Uid\Ulid $id): Invoice
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $invoice = $em->find(Invoice::class, $id);
        self::assertInstanceOf(Invoice::class, $invoice);

        return $invoice;
    }

    private function fixture(string $key, bool $enabled, string $locale): array
    {
        $owner = $this->createUser($key . '@example.test');
        $company = $this->createWorkspace('Receipt ' . $key, $owner);
        $company->grantPilot(new DateTimeImmutable('now'));
        $this->em->flush();
        foreach ([AutomaticReceipt::ENABLED => $enabled ? '1' : '0', AutomaticReceipt::LOCALE => $locale] as $name => $value) {
            $setting = $this->em->getRepository(Setting::class)->findOneBy(['company' => $company, 'key' => $name]);
            if (! $setting instanceof Setting) {
                $setting = (new Setting())->setKey($name)->setType(TextType::class);
                $setting->setCompany($company);
                $this->em->persist($setting);
            }
            $setting->setValue($value);
        }
        $this->em->flush();
        $this->addInteracMethod($company, 'merchant-' . $key . '@example.test');
        $method = $this->em->getRepository(PaymentMethod::class)->findOneBy(['company' => $company, 'gatewayName' => 'interac_etransfer']);
        self::assertInstanceOf(PaymentMethod::class, $method);
        $invoice = $this->createSyntheticInvoice($company, strtoupper($key), 10000, 10000, 'customer-' . $key . '@example.test');

        return [$owner, $company, $invoice, $method];
    }

    private function createUser(string $email, array $roles = ['ROLE_USER']): User
    {
        $user = (new User())
            ->setEmail($email)
            ->setPassword('hashed-test-password')
            ->setEnabled(true)
            ->setVerified(true)
            ->setRoles($roles);

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function createWorkspace(string $name, User $owner): Company
    {
        $company = new Company();
        $company->setName($name);
        $company->currency = 'CAD';
        $company->setAccessStatus(CompanyAccessStatus::Active);
        $company->setAccessIsPilot(true);
        $company->addUser($owner);

        $this->em->persist($company);
        $this->em->flush();

        /** @var CompanySelector $selector */
        $selector = self::getContainer()->get(CompanySelector::class);
        $selector->switchCompany($company->getId());

        $existingCurrency = $this->em->getRepository(Setting::class)->findOneBy(['key' => 'system/company/currency']);
        if (! $existingCurrency instanceof Setting) {
            /** @var DefaultData $defaultData */
            $defaultData = self::getContainer()->get(DefaultData::class);
            $defaultData($company, [
                'currency' => 'CAD',
                'company_name' => $name,
                'locale' => 'fr',
                'email' => $owner->getEmail(),
            ]);
        }

        return $company;
    }

    private function loginUserIntoCompany(User $user, Company $company): void
    {
        $this->client->loginUser($user);
        $this->client->request('GET', '/select-company/' . $company->getId());
    }

    private function addInteracMethod(Company $company, string $recipientEmail): void
    {
        // Use the exact gateway identifier created by the application's Interac settings.
        $method = $this->em->getRepository(PaymentMethod::class)->findOneBy([
            'company' => $company,
            'gatewayName' => 'interac_etransfer',
        ]) ?? new PaymentMethod();
        $method->setName('Virement Interac')
            ->setGatewayName('interac_etransfer')
            ->setFactoryName('offline')
            ->setEnabled(true)
            ->setInternal(true)
            ->setConfig([
                'recipient_email' => $recipientEmail,
                'instructions' => 'Utilisez le numéro de facture en référence.',
            ]);
        $method->setCompany($company);
        $this->em->persist($method);
        $this->em->flush();
    }

    private function createSyntheticInvoice(
        Company $company,
        string $invoiceNumber,
        int $totalCents,
        int $balanceCents,
        string $contactEmail,
        InvoiceStatus $status = InvoiceStatus::Pending,
    ): Invoice {
        $client = (new Client())
            ->setName('Client ' . $invoiceNumber)
            ->setCurrencyCode('CAD')
            ->setStatus(ClientStatus::Active);
        $client->setCompany($company);
        $this->em->persist($client);

        $contact = (new Contact())
            ->setFirstName('Alex')
            ->setLastName('Test')
            ->setEmail($contactEmail)
            ->setClient($client);
        $contact->setCompany($company);
        $this->em->persist($contact);

        $line = (new Line())
            ->setDescription('Service ' . $invoiceNumber)
            ->setPrice(BigInteger::of($totalCents))
            ->setQty(1);
        $line->setCompany($company);

        $invoice = (new Invoice())
            ->setClient($client)
            ->setInvoiceId($invoiceNumber)
            ->setStatus($status)
            ->setUuid(Uuid::v4())
            ->setInvoiceDate(new DateTimeImmutable('2026-12-01'))
            ->setDue(new DateTimeImmutable('2026-12-31'))
            ->setBaseTotal(BigInteger::of($totalCents))
            ->setTotal(BigInteger::of($totalCents))
            ->setBalance(BigInteger::of($balanceCents))
            ->setTax(BigInteger::zero())
            ->addUser($contact)
            ->addLine($line);
        $invoice->setCompany($company);

        $this->em->persist($invoice);
        $this->em->flush();

        return $invoice;
    }


}
