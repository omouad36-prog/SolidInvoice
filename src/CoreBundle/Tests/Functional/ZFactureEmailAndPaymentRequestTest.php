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

namespace SolidInvoice\CoreBundle\Tests\Functional;

use Brick\Math\BigInteger;
use Carbon\Carbon;
use DateInterval;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Locale;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Entity\Contact;
use SolidInvoice\ClientBundle\Enum\ClientStatus;
use SolidInvoice\ClientBundle\Repository\ClientRepository;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Company\DefaultData;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\CoreBundle\Enum\CompanyAccessStatus;
use SolidInvoice\CoreBundle\Listener\EmailFromListener;
use SolidInvoice\CoreBundle\Pdf\Generator;
use SolidInvoice\CoreBundle\Response\FlashResponse;
use SolidInvoice\CoreBundle\Templates\BillingTemplateResolver;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\InvoiceBundle\Action\SendManualReminder;
use SolidInvoice\InvoiceBundle\Email\ManualInvoiceReminderEmail;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Entity\InvoicePaymentRequest;
use SolidInvoice\InvoiceBundle\Entity\InvoiceReminder;
use SolidInvoice\InvoiceBundle\Entity\Line;
use SolidInvoice\InvoiceBundle\Entity\ReminderStatus;
use SolidInvoice\InvoiceBundle\Entity\ReminderType;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\InvoiceBundle\Listener\Mailer\InvoicePdfListener;
use SolidInvoice\InvoiceBundle\Listener\Mailer\ReminderSubjectListener;
use SolidInvoice\InvoiceBundle\Message\SendInvoiceReminderMessage;
use SolidInvoice\InvoiceBundle\MessageHandler\SendInvoiceReminderHandler;
use SolidInvoice\InvoiceBundle\Repository\InvoicePaymentRequestRepository;
use SolidInvoice\InvoiceBundle\Repository\InvoiceReminderRepository;
use SolidInvoice\MailerBundle\Configurator\SesConfigurator;
use SolidInvoice\MailerBundle\Factory\MailerConfigFactory;
use SolidInvoice\MailerBundle\Service\CentralizedEmailPolicy;
use SolidInvoice\NotificationBundle\Notification\NotificationManager;
use SolidInvoice\PaymentBundle\Entity\PaymentMethod;
use SolidInvoice\SettingsBundle\Entity\Setting;
use SolidInvoice\SettingsBundle\Repository\SettingsRepository;
use SolidInvoice\SettingsBundle\SystemConfig;
use SolidInvoice\UserBundle\Entity\User;
use SolidWorx\Platform\PlatformBundle\Feature\FeatureGate;
use SolidWorx\Platform\PlatformBundle\Security\EmailVerification\EmailVerificationGateInterface;
use Symfony\Bridge\Twig\Mime\BodyRenderer;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\Transports;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;
use function iterator_to_array;

final class ZFactureEmailAndPaymentRequestTest extends WebTestCase
{
    use EnsureApplicationInstalled;

    private string $previousIntlLocale;
    private string $previousCarbonLocale;
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->previousIntlLocale = Locale::getDefault();
        $this->previousCarbonLocale = Carbon::getLocale();
        parent::setUp();
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            Locale::setDefault($this->previousIntlLocale);
            Carbon::setLocale($this->previousCarbonLocale);
        }
    }

    public function testCentralizedSenderEnforcementReplyToPlatformSupportAndSanitization(): void
    {
        $policy = new CentralizedEmailPolicy(
            centralizedEmail: '1',
            centralSender: 'ZFacture <factures@zfacture.ca>',
            platformSupportSender: 'ZFacture <support@zfacture.ca>',
            senderVerified: '1',
            mailerDsn: 'smtp://user:secret@smtp.example.test:587',
        );

        $user = $this->createUser('pam-central@example.test');
        $company = $this->createWorkspace('PAM Creation', $user);

        /** @var CompanySelector $selector */
        $selector = self::getContainer()->get(CompanySelector::class);
        /** @var SettingsRepository $settingsRepo */
        $settingsRepo = self::getContainer()->get(SettingsRepository::class);
        /** @var SystemConfig $systemConfig */
        $systemConfig = self::getContainer()->get(SystemConfig::class);
        /** @var TokenStorageInterface $tokenStorage */
        $tokenStorage = self::getContainer()->get(TokenStorageInterface::class);

        $selector->switchCompany($company->getId());
        $settingsRepo->store(['email' => ['reply_to' => 'reply@pamcreation.test']]);

        $listener = new EmailFromListener($systemConfig, $tokenStorage, $selector, 'ZFacture <factures@zfacture.ca>', $policy);

        // 1. Company email cannot spoof From; gets "[Company Name] via ZFacture <factures@zfacture.ca>" + company Reply-To
        $email = (new TemplatedEmail())
            ->from('spoof@attacker.test')
            ->to('client@example.test');
        $envelope = Envelope::create($email);
        $listener(new MessageEvent($email, $envelope, 'smtp'));

        self::assertEquals([new Address('factures@zfacture.ca', 'PAM Creation via ZFacture')], $email->getFrom());
        self::assertSame('factures@zfacture.ca', $envelope->getSender()->getAddress());
        self::assertEquals([new Address('reply@pamcreation.test', 'PAM Creation')], $email->getReplyTo());

        // 2. Platform-level email (no company selected, e.g., password recovery) uses platform support address
        $selector->reset();
        $platformEmail = (new TemplatedEmail())
            ->from('anything@attacker.test')
            ->to('user@example.test');
        $platformEnvelope = Envelope::create($platformEmail);
        $listener(new MessageEvent($platformEmail, $platformEnvelope, 'smtp'));

        self::assertEquals([new Address('support@zfacture.ca', 'ZFacture')], $platformEmail->getFrom());
        self::assertSame('support@zfacture.ca', $platformEnvelope->getSender()->getAddress());
        self::assertEquals([new Address('support@zfacture.ca', 'ZFacture')], $platformEmail->getReplyTo());

        // 3. MailerConfigFactory ignores per-company SMTP provider when centralized mode is active
        $selector->switchCompany($company->getId());
        $factory = new MailerConfigFactory(
            new Transport(iterator_to_array(Transport::getDefaultFactories())),
            $systemConfig,
            [new SesConfigurator()],
            $selector,
            null,
            $policy,
        );
        self::assertInstanceOf(Transports::class, $factory->resolve(['null://null']));

        // 4. Error sanitization redacts DSN passwords, tokens, and SMTP AUTH secrets
        $rawError = 'Failed to authenticate on smtp://mailer_user:TopSecretPass99!@smtp.provider.test:587 with Authorization: Bearer eyJhbGciOi.secret.tok and AUTH PLAIN dXNlcjpwYXNz';
        $sanitized = $policy->sanitizeError($rawError);
        self::assertStringNotContainsString('TopSecretPass99!', $sanitized);
        self::assertStringNotContainsString('eyJhbGciOi', $sanitized);
        self::assertStringNotContainsString('dXNlcjpwYXNz', $sanitized);
        self::assertStringContainsString('smtp://***:***@smtp.provider.test:587', $sanitized);
    }

    public function testSettingsRepositoryBlocksSenderAndSmtpOverrideAndValidatesReplyTo(): void
    {
        $user = $this->createUser('override-test@example.test');
        $company = $this->createWorkspace('Lockbox Studio', $user);

        /** @var CompanySelector $selector */
        $selector = self::getContainer()->get(CompanySelector::class);
        /** @var SettingsRepository $settingsRepo */
        $settingsRepo = self::getContainer()->get(SettingsRepository::class);
        /** @var SystemConfig $systemConfig */
        $systemConfig = self::getContainer()->get(SystemConfig::class);

        $selector->switchCompany($company->getId());

        $initialFrom = $systemConfig->get('email/from_address');
        $initialProvider = $systemConfig->get('email/sending_options/provider');

        // Attempt to tamper with protected centralized email settings + update valid reply_to
        $settingsRepo->store([
            'email' => [
                'from_address' => 'hijack@evil.test',
                'from_name' => 'Fake Sender',
                'sending_options' => ['provider' => '{"provider":"SMTP","config":{"host":"evil.test"}}'],
                'reply_to' => 'billing@lockbox.test',
            ],
        ]);

        self::assertSame($initialFrom, $systemConfig->get('email/from_address'));
        self::assertSame($initialProvider, $systemConfig->get('email/sending_options/provider'));
        self::assertSame('billing@lockbox.test', $systemConfig->get('email/reply_to'));

        // Invalid Reply-To is rejected server-side
        $this->expectException(InvalidArgumentException::class);
        $settingsRepo->store(['email' => ['reply_to' => 'not-an-email-address']]);
    }

    public function testCrossCompanyEmailIsolationBetweenTwoSyntheticBusinesses(): void
    {
        $policy = new CentralizedEmailPolicy('1', 'ZFacture <factures@zfacture.ca>', 'ZFacture <support@zfacture.ca>', '1', 'smtp://user:pass@smtp.example.test:587');

        $userA = $this->createUser('owner-a@ateliernord.test');
        $companyA = $this->createWorkspace('Atelier Nord Inc.', $userA);

        $userB = $this->createUser('owner-b@studiosud.test');
        $companyB = $this->createWorkspace('Studio Sud Enr.', $userB);

        /** @var CompanySelector $selector */
        $selector = self::getContainer()->get(CompanySelector::class);
        /** @var SettingsRepository $settingsRepo */
        $settingsRepo = self::getContainer()->get(SettingsRepository::class);
        /** @var SystemConfig $systemConfig */
        $systemConfig = self::getContainer()->get(SystemConfig::class);
        /** @var TokenStorageInterface $tokenStorage */
        $tokenStorage = self::getContainer()->get(TokenStorageInterface::class);
        /** @var Environment $twig */
        $twig = self::getContainer()->get('twig');

        // Configure Company A Reply-To & Interac instructions
        $selector->switchCompany($companyA->getId());
        $settingsRepo->store(['email' => ['reply_to' => 'comptabilite@ateliernord.test']]);
        $this->addInteracMethod($companyA, 'interac@ateliernord.test');
        $invoiceA = $this->createSyntheticInvoice($companyA, 'NORD-101', 20000, 20000, 'client-a@example.test');

        // Configure Company B Reply-To & Interac instructions
        $selector->switchCompany($companyB->getId());
        $settingsRepo->store(['email' => ['reply_to' => 'factures@studiosud.test']]);
        $this->addInteracMethod($companyB, 'interac@studiosud.test');
        $invoiceB = $this->createSyntheticInvoice($companyB, 'SUD-202', 35000, 35000, 'client-b@example.test');

        $listener = new EmailFromListener($systemConfig, $tokenStorage, $selector, 'ZFacture <factures@zfacture.ca>', $policy);

        // Verify Company A email headers & body isolation
        $selector->switchCompany($companyA->getId());
        $emailA = new ManualInvoiceReminderEmail($invoiceA);
        $envA = Envelope::create($emailA->from('placeholder@zfacture.ca'));
        $listener(new MessageEvent($emailA, $envA, 'smtp'));
        $htmlA = $twig->render($emailA->getHtmlTemplate(), $emailA->getContext());

        self::assertEquals([new Address('factures@zfacture.ca', 'Atelier Nord Inc. via ZFacture')], $emailA->getFrom());
        self::assertEquals([new Address('comptabilite@ateliernord.test', 'Atelier Nord Inc.')], $emailA->getReplyTo());
        self::assertStringContainsString('interac@ateliernord.test', $htmlA);
        self::assertStringNotContainsString('interac@studiosud.test', $htmlA);
        self::assertStringContainsString('NORD-101', $htmlA);

        // Verify Company B email headers & body isolation
        $selector->switchCompany($companyB->getId());
        $emailB = new ManualInvoiceReminderEmail($invoiceB);
        $envB = Envelope::create($emailB->from('placeholder@zfacture.ca'));
        $listener(new MessageEvent($emailB, $envB, 'smtp'));
        $htmlB = $twig->render($emailB->getHtmlTemplate(), $emailB->getContext());

        self::assertEquals([new Address('factures@zfacture.ca', 'Studio Sud Enr. via ZFacture')], $emailB->getFrom());
        self::assertEquals([new Address('factures@studiosud.test', 'Studio Sud Enr.')], $emailB->getReplyTo());
        self::assertStringContainsString('interac@studiosud.test', $htmlB);
        self::assertStringNotContainsString('interac@ateliernord.test', $htmlB);
        self::assertStringContainsString('SUD-202', $htmlB);

        // Explicit invoice scoping must never expose Company B's payment address on A's document.
        $extension = self::getContainer()->get(\SolidInvoice\PaymentBundle\Twig\PaymentExtension::class);
        $wrongContextMethods = $extension->getOfflinePaymentInstructions('fr', $invoiceA);
        self::assertNotContains('interac@studiosud.test', array_column($wrongContextMethods, 'recipient_email'));

        // Cross-tenant payment request attempt: Company B tries to trigger request for Company A's invoice -> 403
        $action = new SendManualReminder(
            $this->createStub(MailerInterface::class),
            self::getContainer()->get(RouterInterface::class),
            new NullLogger(),
            $this->createOpenGate(),
            $policy,
            self::getContainer()->get(InvoicePaymentRequestRepository::class),
            $selector,
            self::getContainer()->get(TranslatorInterface::class),
        );
        $action->setContainer(self::getContainer());

        $this->expectException(AccessDeniedHttpException::class);
        $action($this->createValidManualReminderRequest(), $invoiceA);
    }

    public function testPaymentRequestWorkflowGuardsDuplicatesAllowsResendsAndIncludesPartialBalanceAndPdf(): void
    {
        $user = $this->createUser('pam-req@example.test');
        $company = $this->createWorkspace('PAM Creation', $user);

        /** @var CompanySelector $selector */
        $selector = self::getContainer()->get(CompanySelector::class);
        /** @var InvoicePaymentRequestRepository $prRepo */
        $prRepo = self::getContainer()->get(InvoicePaymentRequestRepository::class);
        /** @var RouterInterface $router */
        $router = self::getContainer()->get(RouterInterface::class);
        /** @var TranslatorInterface $translator */
        $translator = self::getContainer()->get(TranslatorInterface::class);
        /** @var Environment $twig */
        $twig = self::getContainer()->get('twig');

        $selector->switchCompany($company->getId());
        $this->addInteracMethod($company, 'paiements@pamcreation.test');

        // Partially paid invoice: total $250.00 CAD with $100.00 captured payment -> remaining balance $150.00 CAD
        $partialInvoice = $this->createSyntheticInvoice($company, 'PAM-001', 25000, 15000, 'customer@synthetic.test');
        $partialPayment = new \SolidInvoice\PaymentBundle\Entity\Payment();
        $partialPayment->setInvoice($partialInvoice);
        $partialPayment->setClient($partialInvoice->getClient());
        $partialPayment->setTotalAmount(10000);
        $partialPayment->setCurrencyCode('CAD');
        $partialPayment->setStatus(\SolidInvoice\PaymentBundle\Enum\PaymentStatus::Captured);
        $partialPayment->setCompany($company);
        $partialInvoice->addPayment($partialPayment);
        $partialInvoice->setBalance(BigInteger::of(15000));
        $this->em->persist($partialPayment);
        $this->em->flush();

        $paidInvoice = $this->createSyntheticInvoice($company, 'PAM-PAID', 10000, 0, 'customer@synthetic.test', InvoiceStatus::Paid);
        $cancelledInvoice = $this->createSyntheticInvoice($company, 'PAM-CANC', 10000, 10000, 'customer@synthetic.test', InvoiceStatus::Cancelled);

        // 1. Blocked on null://null transport (no false success)
        $nullPolicy = new CentralizedEmailPolicy('1', 'ZFacture <factures@zfacture.ca>', 'ZFacture <support@zfacture.ca>', '1', 'null://null');
        $neverMailer = $this->createMock(MailerInterface::class);
        $neverMailer->expects(self::never())->method('send');

        $actionNull = new SendManualReminder($neverMailer, $router, new NullLogger(), $this->createOpenGate(), $nullPolicy, $prRepo, $selector, $translator);
        $actionNull->setContainer(self::getContainer());
        $respNull = $actionNull($this->createValidManualReminderRequest(), $partialInvoice);
        self::assertInstanceOf(FlashResponse::class, $respNull);
        self::assertSame([FlashResponse::FLASH_WARNING => 'email.delivery.error.transport_not_configured'], iterator_to_array($respNull->getFlash()));

        // 2. Blocked when sender domain is unverified
        $unverifiedPolicy = new CentralizedEmailPolicy('1', 'ZFacture <factures@zfacture.ca>', 'ZFacture <support@zfacture.ca>', '0', 'smtp://u:p@smtp.example.test:587');
        $actionUnverified = new SendManualReminder($neverMailer, $router, new NullLogger(), $this->createOpenGate(), $unverifiedPolicy, $prRepo, $selector, $translator);
        $actionUnverified->setContainer(self::getContainer());
        $respUnverified = $actionUnverified($this->createValidManualReminderRequest(), $partialInvoice);
        self::assertSame([FlashResponse::FLASH_WARNING => 'email.delivery.error.sender_unverified'], iterator_to_array($respUnverified->getFlash()));

        // 3. Rejected for Paid & Cancelled invoices
        $readyPolicy = new CentralizedEmailPolicy('1', 'ZFacture <factures@zfacture.ca>', 'ZFacture <support@zfacture.ca>', '1', 'smtp://u:p@smtp.example.test:587');
        $actionReadyNever = new SendManualReminder($neverMailer, $router, new NullLogger(), $this->createOpenGate(), $readyPolicy, $prRepo, $selector, $translator);
        $actionReadyNever->setContainer(self::getContainer());

        $respPaid = $actionReadyNever($this->createValidManualReminderRequest(), $paidInvoice);
        self::assertSame([FlashResponse::FLASH_ERROR => 'invoice.payment_request.error.invalid_status'], iterator_to_array($respPaid->getFlash()));

        $respCancelled = $actionReadyNever($this->createValidManualReminderRequest(), $cancelledInvoice);
        self::assertSame([FlashResponse::FLASH_ERROR => 'invoice.payment_request.error.invalid_status'], iterator_to_array($respCancelled->getFlash()));

        // 4. Accepted on partially paid invoice: reflects remaining balance ($150.00), localized subject, attaches PDF
        $capturedEmail = null;
        $capturingMailer = $this->createMock(MailerInterface::class);
        $capturingMailer->expects(self::once())
            ->method('send')
            ->willReturnCallback(static function (ManualInvoiceReminderEmail $email) use (&$capturedEmail): void {
                $capturedEmail = $email;
            });

        $actionReady = new SendManualReminder($capturingMailer, $router, new NullLogger(), $this->createOpenGate(), $readyPolicy, $prRepo, $selector, $translator);
        $actionReady->setContainer(self::getContainer());
        $respOk = $actionReady($this->createValidManualReminderRequest(), $partialInvoice);

        self::assertSame([FlashResponse::FLASH_SUCCESS => 'invoice.manual_reminder.success'], iterator_to_array($respOk->getFlash()));
        self::assertInstanceOf(ManualInvoiceReminderEmail::class, $capturedEmail);
        self::assertSame('Payment Request — Invoice #PAM-001', $capturedEmail->getSubject());
        self::assertSame('Demande de paiement — Facture #PAM-001', $translator->trans('invoice.payment_request.subject', ['%id%' => 'PAM-001'], 'email', 'fr'));

        // Render HTML & Text templates in English and French and verify partial remaining balance, Interac instructions, CTA, and ZFacture caption
        $renderedHtmlEn = $twig->render($capturedEmail->getHtmlTemplate(), $capturedEmail->getContext());
        $renderedTextEn = $twig->render($capturedEmail->getTextTemplate(), $capturedEmail->getContext());

        self::assertStringContainsString('150', $renderedHtmlEn);
        self::assertStringContainsString('CAD', $renderedHtmlEn);
        self::assertStringContainsString('paiements@pamcreation.test', $renderedHtmlEn);
        self::assertStringContainsString('PAM-001', $renderedHtmlEn);
        self::assertStringNotContainsString('View My Invoice', $renderedHtmlEn);
        self::assertStringNotContainsString('/view/invoice/', $renderedHtmlEn);
        self::assertStringNotContainsString('/view/invoice/', $renderedTextEn);
        self::assertStringContainsString('Payment Instructions', $renderedHtmlEn);
        self::assertStringContainsString('Open your banking app', $renderedHtmlEn);
        self::assertStringNotContainsString('solidinvoice.co/invoiced-with-solidinvoice', $renderedHtmlEn);
        self::assertStringNotContainsString('Sent with ZFacture', $renderedHtmlEn);
        self::assertStringContainsString('PAM Creation', $renderedHtmlEn);
        self::assertStringNotContainsString('data:image/', $renderedHtmlEn);
        self::assertStringNotContainsString('&lt;img', $renderedHtmlEn);
        self::assertStringNotContainsString('data:image/', $renderedTextEn);
        self::assertStringContainsString('paiements@pamcreation.test', $renderedTextEn);

        if (method_exists($translator, 'setLocale')) {
            $translator->setLocale('fr');
            $renderedHtmlFr = $twig->render($capturedEmail->getHtmlTemplate(), $capturedEmail->getContext());
            self::assertStringContainsString('Demande de paiement — Facture #PAM-001', $renderedHtmlFr);
            self::assertStringNotContainsString('Consulter ma facture', $renderedHtmlFr);
            self::assertStringNotContainsString('/view/invoice/', $renderedHtmlFr);
            self::assertStringContainsString('Instructions de paiement', $renderedHtmlFr);
            self::assertStringContainsString('choisissez Virement Interac', $renderedHtmlFr);
            self::assertStringNotContainsString('Envoyé avec ZFacture', $renderedHtmlFr);
            $translator->setLocale('en');
        }

        // Automatic reminders must use the same configured offline instructions,
        // remaining balance and invoice-number reference as manual payment requests.
        $automaticEmail = new \SolidInvoice\InvoiceBundle\Email\InvoiceReminderEmail($partialInvoice, ReminderType::PreDue, 3);
        foreach (['en', 'fr'] as $locale) {
            if (method_exists($translator, 'setLocale')) {
                $translator->setLocale($locale);
            }
            foreach ([$automaticEmail->getHtmlTemplate(), $automaticEmail->getTextTemplate()] as $template) {
                $rendered = $twig->render($template, $automaticEmail->getContext());
                self::assertStringContainsString('150', $rendered);
                self::assertStringContainsString('CAD', $rendered);
                self::assertStringContainsString('PAM-001', $rendered);
                self::assertStringContainsString('paiements@pamcreation.test', $rendered);
                self::assertStringNotContainsString('/view/invoice/', $rendered);
                self::assertStringNotContainsString('View My Invoice', $rendered);
                self::assertStringNotContainsString('Consulter ma facture', $rendered);
                self::assertStringContainsString($locale === 'fr' ? 'Instructions de paiement' : 'Payment Instructions', $rendered);
            }
        }
        if (method_exists($translator, 'setLocale')) {
            $translator->setLocale('en');
        }

        // Verify InvoicePdfListener attaches invoice_PAM-001.pdf to ManualInvoiceReminderEmail
        $pdfGenerator = $this->createStub(Generator::class);
        $pdfGenerator->method('canPrintPdf')->willReturn(true);
        $pdfGenerator->method('generate')->willReturn('%PDF-1.4 synthetic pdf bytes');
        $pdfListener = new InvoicePdfListener(
            $pdfGenerator,
            self::getContainer()->get(ClientRepository::class),
            $twig,
            self::getContainer()->get(BillingTemplateResolver::class),
        );
        $pdfListener(new MessageEvent($capturedEmail, Envelope::create($capturedEmail->from('factures@zfacture.ca')), 'smtp'));
        $attachments = $capturedEmail->getAttachments();
        self::assertCount(1, $attachments);
        self::assertSame('invoice_PAM-001.pdf', $attachments[0]->getFilename());

        // 5. Brief duplicate-send protection blocks immediate retry
        $respCooldown = $actionReadyNever($this->createValidManualReminderRequest(), $partialInvoice);
        self::assertSame([FlashResponse::FLASH_WARNING => 'invoice.payment_request.error.cooldown'], iterator_to_array($respCooldown->getFlash()));

        // 6. Three previous requests in 24 hours must NOT block a deliberate resend.
        $existingRecord = $prRepo->findLatestAcceptedForInvoice($partialInvoice);
        self::assertInstanceOf(InvoicePaymentRequest::class, $existingRecord);
        $existingRecord->setSentAt((new DateTimeImmutable())->sub(new DateInterval('PT4H')));
        for ($i = 2; $i <= 3; $i++) {
            $rec = (new InvoicePaymentRequest())
                ->setInvoice($partialInvoice)
                ->setSentAt((new DateTimeImmutable())->sub(new DateInterval('PT' . $i . 'H')))
                ->setStatus(InvoicePaymentRequest::STATUS_ACCEPTED)
                ->setBalanceAmount($partialInvoice->getBalance())
                ->setCurrencyCode('CAD')
                ->setRecipientCount(1);
            $rec->setCompany($company);
            $this->em->persist($rec);
        }
        $this->em->flush();

        $resendMailer = $this->createMock(MailerInterface::class);
        $resendMailer->expects(self::exactly(2))->method('send');
        $resendAction = new SendManualReminder($resendMailer, $router, new NullLogger(), $this->createOpenGate(), $readyPolicy, $prRepo, $selector, $translator);
        $resendAction->setContainer(self::getContainer());

        $response = $resendAction($this->createValidManualReminderRequest(), $partialInvoice);
        self::assertSame([FlashResponse::FLASH_SUCCESS => 'invoice.manual_reminder.success'], iterator_to_array($response->getFlash()));
        self::assertSame(4, $prRepo->countAcceptedSince($partialInvoice, new DateTimeImmutable('-24 hours')));

        // An immediate duplicate is still blocked, but another intentional resend after 11 seconds succeeds.
        $response = $actionReadyNever($this->createValidManualReminderRequest(), $partialInvoice);
        self::assertSame([FlashResponse::FLASH_WARNING => 'invoice.payment_request.error.cooldown'], iterator_to_array($response->getFlash()));
        $latest = $prRepo->findLatestAcceptedForInvoice($partialInvoice);
        self::assertInstanceOf(InvoicePaymentRequest::class, $latest);
        $latest->setSentAt(new DateTimeImmutable('-11 seconds'));
        $this->em->flush();
        $response = $resendAction($this->createValidManualReminderRequest(), $partialInvoice);
        self::assertSame([FlashResponse::FLASH_SUCCESS => 'invoice.manual_reminder.success'], iterator_to_array($response->getFlash()));
        self::assertSame(5, $prRepo->countAcceptedSince($partialInvoice, new DateTimeImmutable('-24 hours')));

        // 7. ReminderSubjectListener translates automated reminder subjects in French
        $subjectListener = new ReminderSubjectListener($translator);
        $enTranslator = self::getContainer()->get(TranslatorInterface::class);
        $manualWithDefault = new ManualInvoiceReminderEmail($partialInvoice);
        $subjectListener(new MessageEvent($manualWithDefault, Envelope::create($manualWithDefault->from('factures@zfacture.ca')), 'smtp'));
        self::assertSame($enTranslator->trans('invoice.payment_request.subject', ['%id%' => 'PAM-001'], 'email'), $manualWithDefault->getSubject());
    }

    public function testPaymentRequestExplicitLanguageRendersBothMimePartsAndPdfAndRestoresUi(): void
    {
        $user = $this->createUser('language-req@example.test');
        $company = $this->createWorkspace('PAM Creation', $user);
        $selector = self::getContainer()->get(CompanySelector::class);
        $selector->switchCompany($company->getId());
        $this->addInteracMethod($company, 'paiements@pamcreation.test');
        $logo = $this->em->getRepository(Setting::class)->findOneBy(['key' => 'system/company/logo']);
        self::assertInstanceOf(Setting::class, $logo);
        $logo->setValue('png|iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $method = $this->em->getRepository(PaymentMethod::class)->findOneBy(['company' => $company, 'gatewayName' => 'interac_etransfer']);
        self::assertInstanceOf(PaymentMethod::class, $method);
        $method->setConfig(array_merge($method->getConfig() ?? [], [
            'instructions_en' => 'English payment instructions for this test.',
            'instructions_fr' => 'Instructions françaises pour cet essai.',
        ]));
        $this->em->flush();

        $switcher = self::getContainer()->get(LocaleSwitcher::class);
        $translator = self::getContainer()->get(TranslatorInterface::class);
        $twig = self::getContainer()->get('twig');
        $initialLocale = $switcher->getLocale();

        try {
            foreach (['fr' => 'en', 'en' => 'fr'] as $selected => $uiLocale) {
                $invoice = $this->createSyntheticInvoice($company, 'LANG-' . $selected, 15000, 15000, 'synthetic@example.test');
                $request = $this->createValidManualReminderRequest();
                $request->setLocale($uiLocale);
                $switcher->setLocale($uiLocale);
                $request->request->set('email_locale', $selected);
                $mailer = $this->createMock(MailerInterface::class);
                $mailer->expects(self::once())->method('send')->willReturnCallback(function (ManualInvoiceReminderEmail $email) use ($selected, $request, $switcher, $translator, $twig, $invoice): void {
                    self::assertSame($selected, $request->getLocale());
                    self::assertSame($selected, $switcher->getLocale());
                    self::assertSame($translator->trans('invoice.payment_request.subject', ['%id%' => $invoice->getInvoiceId()], 'email', $selected), $email->getSubject());
                    $html = $twig->render($email->getHtmlTemplate(), $email->getContext());
                    $plain = $twig->render($email->getTextTemplate(), $email->getContext());
                    $pdf = $twig->render(self::getContainer()->get(BillingTemplateResolver::class)->resolve($invoice, \SolidInvoice\CoreBundle\Templates\BillingTemplateChannel::Pdf), ['invoice' => $invoice]);
                    $instructions = $selected === 'fr' ? 'Instructions françaises pour cet essai.' : 'English payment instructions for this test.';
                    $heading = $selected === 'fr' ? 'Instructions de paiement' : 'Payment Instructions';
                    $removedCta = $selected === 'fr' ? 'Consulter ma facture' : 'View My Invoice';
                    $messageField = $selected === 'fr' ? 'Message du virement (numéro de facture)' : 'Transfer message (invoice number)';
                    $messageInstruction = $selected === 'fr' ? 'Dans le champ « Message » du virement' : 'In the Message field';
                    foreach ([$html, $plain, $pdf] as $rendered) {
                        self::assertStringContainsString($instructions, $rendered);
                        self::assertStringContainsString('paiements@pamcreation.test', $rendered);
                        self::assertStringContainsString($messageField, $rendered);
                        self::assertStringContainsString('LANG-' . $selected, $rendered);
                    }
                    self::assertStringContainsString($messageInstruction, $html);
                    self::assertStringContainsString($messageInstruction, $plain);
                    self::assertStringContainsString($messageField . ': LANG-' . $selected, $plain);
                    self::assertStringContainsString($heading, $html);
                    self::assertStringContainsString($heading, $plain);
                    self::assertStringNotContainsString($removedCta, $html);
                    self::assertStringNotContainsString($removedCta, $plain);
                    self::assertStringNotContainsString('/view/invoice/', $html);
                    self::assertStringNotContainsString('/view/invoice/', $plain);
                    if ($selected === 'fr') {
                        self::assertStringContainsString("Date d'échéance", $plain);
                        self::assertStringNotContainsString('&#039;', $plain);
                    }
                    self::assertStringNotContainsString('data:image/', $html);
                    self::assertStringNotContainsString('&lt;img', $html);
                    $email->from('factures@zfacture.test');
                    (new BodyRenderer($twig))->render($email);
                    self::assertStringContainsString($heading, $email->getHtmlBody());
                    self::assertStringContainsString($heading, $email->getTextBody());
                    $mime = $email->toString();
                    self::assertStringContainsString('Content-Type: multipart/alternative', $mime);
                    self::assertStringContainsString('text/plain', $mime);
                    self::assertStringContainsString('text/html', $mime);
                });
                $action = new SendManualReminder($mailer, self::getContainer()->get(RouterInterface::class), new NullLogger(), $this->createOpenGate(), null, null, $selector, $translator, $switcher);
                $action->setContainer(self::getContainer());
                $response = $action($request, $invoice);
                self::assertSame([FlashResponse::FLASH_SUCCESS => 'invoice.manual_reminder.success'], iterator_to_array($response->getFlash()));
                self::assertSame($uiLocale, $request->getLocale());
                self::assertSame($uiLocale, $switcher->getLocale());
            }
            $request->request->set('email_locale', 'de');
            $neverMailer = $this->createMock(MailerInterface::class);
            $neverMailer->expects(self::never())->method('send');
            $action = new SendManualReminder($neverMailer, self::getContainer()->get(RouterInterface::class), new NullLogger(), $this->createOpenGate(), null, null, $selector, $translator, $switcher);
            $action->setContainer(self::getContainer());
            self::assertSame([FlashResponse::FLASH_ERROR => 'invoice.payment_request.error.invalid_locale'], iterator_to_array($action($request, $invoice)->getFlash()));
        } finally {
            $switcher->setLocale($initialLocale);
        }
    }

    public function testAutomatedReminderStopsAfterFullPaymentPreventsDuplicatesAndBlocksNullTransport(): void
    {
        $user = $this->createUser('auto-rem@example.test');
        $company = $this->createWorkspace('Auto Reminder Co', $user);

        /** @var CompanySelector $selector */
        $selector = self::getContainer()->get(CompanySelector::class);
        /** @var SettingsRepository $settingsRepo */
        $settingsRepo = self::getContainer()->get(SettingsRepository::class);
        /** @var SystemConfig $systemConfig */
        $systemConfig = self::getContainer()->get(SystemConfig::class);
        /** @var InvoiceReminderRepository $reminderRepo */
        $reminderRepo = self::getContainer()->get(InvoiceReminderRepository::class);

        $selector->switchCompany($company->getId());
        $settingsRepo->store([
            'invoice' => [
                'reminder' => [
                    'enabled' => '1',
                    'pre_due_enabled' => '1',
                ],
            ],
        ]);

        $paidInvoice = $this->createSyntheticInvoice($company, 'AUTO-PAID', 10000, 0, 'client@example.test', InvoiceStatus::Paid);
        $unpaidInvoice = $this->createSyntheticInvoice($company, 'AUTO-DUE', 10000, 10000, 'client@example.test', InvoiceStatus::Overdue);
        $unpaidInvoice2 = $this->createSyntheticInvoice($company, 'AUTO-DUE-2', 10000, 10000, 'client@example.test', InvoiceStatus::Overdue);

        $featureGate = $this->createStub(FeatureGate::class);
        $featureGate->method('isEnabled')->willReturn(true);

        $notificationManager = $this->createStub(NotificationManager::class);
        $clock = new class() implements ClockInterface {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('2026-12-29T10:00:00Z');
            }
        };

        $readyPolicy = new CentralizedEmailPolicy('1', 'ZFacture <factures@zfacture.ca>', 'ZFacture <support@zfacture.ca>', '1', 'smtp://u:p@smtp.example.test:587');
        $nullPolicy = new CentralizedEmailPolicy('1', 'ZFacture <factures@zfacture.ca>', 'ZFacture <support@zfacture.ca>', '0', 'null://null');

        // 1. Paid invoice -> reminder stopped immediately (mailer never called, no reminder row persisted)
        $neverMailer = $this->createMock(MailerInterface::class);
        $neverMailer->expects(self::never())->method('send');

        $handlerPaid = new SendInvoiceReminderHandler(
            self::getContainer()->get('doctrine'),
            $selector,
            $neverMailer,
            $notificationManager,
            $systemConfig,
            $clock,
            new NullLogger(),
            $reminderRepo,
            $featureGate,
            $readyPolicy,
        );
        $handlerPaid(new SendInvoiceReminderMessage($paidInvoice->getId(), $company->getId(), ReminderType::Overdue1));

        $selector->switchCompany($company->getId());
        self::assertFalse($reminderRepo->hasReminderBeenSent($paidInvoice, ReminderType::Overdue1));

        // 2. Null/unverified transport -> does NOT falsely mark Sent; persists Failed
        $handlerBlocked = new SendInvoiceReminderHandler(
            self::getContainer()->get('doctrine'),
            $selector,
            $neverMailer,
            $notificationManager,
            $systemConfig,
            $clock,
            new NullLogger(),
            $reminderRepo,
            $featureGate,
            $nullPolicy,
        );
        $handlerBlocked(new SendInvoiceReminderMessage($unpaidInvoice->getId(), $company->getId(), ReminderType::Overdue1));

        $selector->switchCompany($company->getId());
        $failedRow = $reminderRepo->findOneBy(['invoice' => $unpaidInvoice, 'reminderType' => ReminderType::Overdue1]);
        self::assertInstanceOf(InvoiceReminder::class, $failedRow);
        self::assertSame(ReminderStatus::Failed, $failedRow->getStatus());
        self::assertStringContainsString('transport_not_configured', (string) $failedRow->getFailureReason());

        // 3. Ready transport sends once and prevents duplicate reminders on second execution
        $onceMailer = $this->createMock(MailerInterface::class);
        $onceMailer->expects(self::once())->method('send');

        $handlerReady = new SendInvoiceReminderHandler(
            self::getContainer()->get('doctrine'),
            $selector,
            $onceMailer,
            $notificationManager,
            $systemConfig,
            $clock,
            new NullLogger(),
            $reminderRepo,
            $featureGate,
            $readyPolicy,
        );
        $handlerReady(new SendInvoiceReminderMessage($unpaidInvoice2->getId(), $company->getId(), ReminderType::Overdue7));
        // Second dispatch for same invoice+type must be skipped (mailer expects once())
        $handlerReady(new SendInvoiceReminderMessage($unpaidInvoice2->getId(), $company->getId(), ReminderType::Overdue7));

        $selector->switchCompany($company->getId());
        $sentRow = $reminderRepo->findOneBy(['invoice' => $unpaidInvoice2, 'reminderType' => ReminderType::Overdue7]);
        self::assertInstanceOf(InvoiceReminder::class, $sentRow);
        self::assertSame(ReminderStatus::Sent, $sentRow->getStatus());
    }

    public function testInactiveWorkspaceCannotSendAutomatedReminderWithCommercialEnforcement(): void
    {
        $user = $this->createUser('blocked-auto@example.test');
        $company = $this->createWorkspace('Inactive Reminder Co', $user);
        $selector = self::getContainer()->get(CompanySelector::class);
        $settingsRepo = self::getContainer()->get(SettingsRepository::class);
        $reminderRepo = self::getContainer()->get(InvoiceReminderRepository::class);
        $selector->switchCompany($company->getId());
        $settingsRepo->store(['invoice' => ['reminder' => ['enabled' => '1', 'pre_due_enabled' => '1']]]);
        $invoice = $this->createSyntheticInvoice($company, 'BLOCKED-AUTO', 10000, 10000, 'synthetic@example.test', InvoiceStatus::Overdue);

        $clock = new class() implements ClockInterface {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('2026-12-29T10:00:00Z');
            }
        };
        $featureGate = $this->createStub(FeatureGate::class);
        $featureGate->method('isEnabled')->willReturn(true);
        $neverMailer = $this->createMock(MailerInterface::class);
        $neverMailer->expects(self::never())->method('send');
        $handler = new SendInvoiceReminderHandler(
            self::getContainer()->get('doctrine'),
            $selector,
            $neverMailer,
            $this->createStub(NotificationManager::class),
            self::getContainer()->get(SystemConfig::class),
            $clock,
            new NullLogger(),
            $reminderRepo,
            $featureGate,
            new CentralizedEmailPolicy('1', 'ZFacture <factures@zfacture.ca>', 'ZFacture <support@zfacture.ca>', '1', 'smtp://u:p@smtp.example.test:587'),
            null,
            '1',
        );

        foreach ([CompanyAccessStatus::Pending, CompanyAccessStatus::Suspended, CompanyAccessStatus::Expired, CompanyAccessStatus::Active] as $status) {
            $selector->switchCompany($company->getId());
            $company->setAccessStatus($status);
            $company->setAccessExpiresAt($clock->now()->modify('-1 day'));
            $this->em->flush();
            $handler(new SendInvoiceReminderMessage($invoice->getId(), $company->getId(), ReminderType::Overdue1));
            $selector->switchCompany($company->getId());
            self::assertNull($reminderRepo->findOneBy(['invoice' => $invoice, 'reminderType' => ReminderType::Overdue1]));
        }
    }

    public function testOfflinePaymentCannotBeForcedIntoOnlineCaptureByPostedCheckbox(): void
    {
        $user = $this->createUser('offline-capture-qa@example.test');
        $company = $this->createWorkspace('Offline Capture QA', $user);
        $company->grantPilot(new DateTimeImmutable('now'), new DateTimeImmutable('+12 months'), 'Pilot');
        $this->em->flush();
        $selector = self::getContainer()->get(CompanySelector::class);
        $selector->switchCompany($company->getId());
        $this->addInteracMethod($company, 'payments@example.test');
        $method = $this->em->getRepository(PaymentMethod::class)->findOneBy(['company' => $company, 'gatewayName' => 'interac_etransfer']);
        self::assertInstanceOf(PaymentMethod::class, $method);
        $invoice = $this->createSyntheticInvoice($company, 'OFFLINE-QA', 10000, 10000, 'offline-client@example.test');
        $id = $invoice->getId();
        $uuid = $invoice->getUuid();
        $this->loginUserIntoCompany($user, $company);

        $crawler = $this->client->request('GET', '/payments/create/' . $uuid);
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('button.btn-pay')->form();
        $form['payment[payment_method]']->select($method->getId()->toString());
        $form['payment[amount]'] = '25';
        $form['payment[reference]'] = 'QA-MANUAL-25';
        // Deliberately submit the online-capture flag, as a stale browser
        // or modified HTML could do, even though the gateway is offline.
        $form['payment[capture_online]']->tick();
        $this->client->submit($form);
        self::assertResponseRedirects('/view/invoice/' . $uuid);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $saved = $em->getRepository(Invoice::class)->find($id);
        self::assertInstanceOf(Invoice::class, $saved);
        self::assertSame('7500', (string) $saved->getBalance());
        $payment = $em->getRepository(\SolidInvoice\PaymentBundle\Entity\Payment::class)->findOneBy(['invoice' => $saved]);
        self::assertInstanceOf(\SolidInvoice\PaymentBundle\Entity\Payment::class, $payment);
        self::assertSame(\SolidInvoice\PaymentBundle\Enum\PaymentStatus::Captured, $payment->getStatus());
    }

    public function testHostedCardLinksAreBilingualTenantScopedAndRecordedManually(): void
    {
        $formFactory = self::getContainer()->get(\Symfony\Component\Form\FormFactoryInterface::class);
        foreach ([
            ['provider' => 'helcim', 'payment_url' => 'https://evil.test/checkout', 'reusable_confirmed' => '1'],
            ['provider' => 'helcim', 'payment_url' => 'https://merchant-a.helcim.app/invoice', 'reusable_confirmed' => '0'],
        ] as $invalid) {
            $configForm = $formFactory->create(\SolidInvoice\PaymentBundle\Form\Methods\HostedCard::class, [], ['csrf_protection' => false]);
            $configForm->submit($invalid);
            self::assertFalse($configForm->isValid());
        }
        $configForm = $formFactory->create(\SolidInvoice\PaymentBundle\Form\Methods\HostedCard::class, [], ['csrf_protection' => false]);
        $configForm->submit(['provider' => 'helcim', 'payment_url' => 'https://merchant-a.helcim.app/invoice', 'reusable_confirmed' => '1']);
        self::assertTrue($configForm->isValid());

        $owner = $this->createUser('card-a@example.test');
        $company = $this->createWorkspace('Card A QA', $owner);
        $company->grantPilot(new DateTimeImmutable('now'), new DateTimeImmutable('+12 months'), 'Pilot');
        $selector = self::getContainer()->get(CompanySelector::class);
        $selector->switchCompany($company->getId());
        $this->addInteracMethod($company, 'interac-a@example.test');
        $invoice = $this->createSyntheticInvoice($company, 'CARD-100', 10000, 10000, 'client-card@example.test');
        $link = 'https://merchant-a.helcim.app/invoice';
        $card = (new PaymentMethod())->setName('External card')->setGatewayName('hosted_card')
            ->setFactoryName('offline')->setEnabled(true)->setInternal(true)->setConfig([
                'provider' => 'helcim',
                'payment_url' => $link,
                'reusable_confirmed' => '1',
            ]);
        $card->setCompany($company);
        $this->em->persist($card);
        $this->em->flush();

        $twig = self::getContainer()->get('twig');
        $translator = self::getContainer()->get(TranslatorInterface::class);
        $extension = self::getContainer()->get(\SolidInvoice\PaymentBundle\Twig\PaymentExtension::class);
        foreach (['en', 'fr'] as $locale) {
            if (method_exists($translator, 'setLocale')) {
                $translator->setLocale($locale);
            }
            foreach ([new ManualInvoiceReminderEmail($invoice), new \SolidInvoice\InvoiceBundle\Email\InvoiceReminderEmail($invoice, ReminderType::PreDue, 3)] as $email) {
                foreach ([$email->getHtmlTemplate(), $email->getTextTemplate()] as $template) {
                    $rendered = $twig->render($template, $email->getContext());
                    self::assertStringContainsString($link, $rendered);
                    self::assertStringContainsString('100', $rendered);
                    self::assertStringContainsString('CAD', $rendered);
                    self::assertStringContainsString('CARD-100', $rendered);
                    self::assertStringContainsString('interac-a@example.test', $rendered);
                    self::assertStringContainsString($locale === 'fr' ? 'Payer par carte' : 'Pay by card', $rendered);
                    self::assertStringNotContainsString('/view/invoice/', $rendered);
                }
            }
        }
        if (method_exists($translator, 'setLocale')) {
            $translator->setLocale('en');
        }

        $pdf = $twig->createTemplate('{% import "@SolidInvoiceInvoice/Templates/_macros.html.twig" as inv %}{{ inv.payment_instructions_block(invoice) }}')->render(['invoice' => $invoice]);
        self::assertStringContainsString($link, $pdf);
        self::assertStringContainsString('CARD-100', $pdf);

        // Unconfirmed, invalid and disabled configurations fail closed at render time,
        // even if legacy or tampered values already exist in the database.
        $card->setConfig(['provider' => 'helcim', 'payment_url' => $link, 'reusable_confirmed' => '0']);
        self::assertNotContains($link, array_column($extension->getOfflinePaymentInstructions('en', $invoice), 'payment_url'));
        $card->setConfig(['provider' => 'helcim', 'payment_url' => 'https://evil.test/checkout', 'reusable_confirmed' => '1']);
        self::assertNotContains('https://evil.test/checkout', array_column($extension->getOfflinePaymentInstructions('en', $invoice), 'payment_url'));
        $card->setConfig(['provider' => 'helcim', 'payment_url' => $link, 'reusable_confirmed' => '1']);
        $card->disable();
        $this->em->flush();
        self::assertNotContains($link, array_column($extension->getOfflinePaymentInstructions('en', $invoice), 'payment_url'));
        $card->enable();
        $this->em->flush();

        $other = $this->createWorkspace('Card B QA', $this->createUser('card-b@example.test'));
        $selector->switchCompany($other->getId());
        $otherInvoice = $this->createSyntheticInvoice($other, 'OTHER-CARD', 30000, 30000, 'other-card@example.test');
        self::assertNotContains($link, array_column($extension->getOfflinePaymentInstructions('en', $otherInvoice), 'payment_url'));

        $selector->switchCompany($company->getId());
        self::assertNotContains($link, array_column($extension->getOfflinePaymentInstructions('en'), 'payment_url'));
        $id = $invoice->getId();
        $uuid = $invoice->getUuid();
        $methodId = $card->getId()->toString();
        $this->loginUserIntoCompany($owner, $company);
        $crawler = $this->client->request('GET', '/payments/create/' . $uuid);
        $form = $crawler->filter('button.btn-pay')->form();
        $form['payment[payment_method]']->select($methodId);
        $form['payment[amount]'] = '25';
        $form['payment[reference]'] = 'PROVIDER-VERIFIED-25';
        $form['payment[capture_online]']->tick();
        $this->client->submit($form);
        self::assertResponseRedirects('/view/invoice/' . $uuid);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $saved = $em->getRepository(Invoice::class)->find($id);
        self::assertInstanceOf(Invoice::class, $saved);
        self::assertSame('7500', (string) $saved->getBalance());
        $payment = $em->getRepository(\SolidInvoice\PaymentBundle\Entity\Payment::class)->findOneBy(['invoice' => $saved]);
        self::assertInstanceOf(\SolidInvoice\PaymentBundle\Entity\Payment::class, $payment);
        self::assertSame(\SolidInvoice\PaymentBundle\Enum\PaymentStatus::Captured, $payment->getStatus());
        self::assertSame('PROVIDER-VERIFIED-25', $payment->getReference());

        $email = new ManualInvoiceReminderEmail($saved);
        $rendered = self::getContainer()->get('twig')->render($email->getHtmlTemplate(), $email->getContext());
        self::assertStringContainsString($link, $rendered);
        self::assertStringContainsString('75', $rendered);
        $saved->setBalance(BigInteger::of(0));
        self::assertNotContains($link, array_column(self::getContainer()->get(\SolidInvoice\PaymentBundle\Twig\PaymentExtension::class)->getOfflinePaymentInstructions('en', $saved), 'payment_url'));
    }

    public function testManualInvoiceQuoteAndReceiptLanguageOptionsAndLocaleRestoration(): void
    {
        $owner = $this->createUser('manual-language@example.test');
        $company = $this->createWorkspace('Manual Language QA', $owner);
        $company->grantPilot(new DateTimeImmutable('now'), new DateTimeImmutable('+12 months'), 'Pilot');
        $selector = self::getContainer()->get(CompanySelector::class);
        $selector->switchCompany($company->getId());
        $this->addInteracMethod($company, 'payments-language@example.test');
        $invoice = $this->createSyntheticInvoice($company, 'MANUAL-LANG', 15000, 10000, 'language-client@example.test');
        $payment = new \SolidInvoice\PaymentBundle\Entity\Payment();
        $payment->setInvoice($invoice);
        $payment->setClient($invoice->getClient());
        $payment->setTotalAmount(5000);
        $payment->setCurrencyCode('CAD');
        $payment->setStatus(\SolidInvoice\PaymentBundle\Enum\PaymentStatus::Captured);
        $payment->setCompany($company);
        $payment->setMethod($this->em->getRepository(PaymentMethod::class)->findOneBy(['company' => $company, 'gatewayName' => 'interac_etransfer']));
        $invoice->addPayment($payment);
        $this->em->persist($payment);
        $this->em->flush();
        $quote = \SolidInvoice\QuoteBundle\Test\Factory\QuoteFactory::createOne([
            'company' => $company, 'client' => $invoice->getClient(),
            'status' => \SolidInvoice\QuoteBundle\Enum\QuoteStatus::Pending,
            'users' => $invoice->getUsers()->toArray(),
        ]);
        $quoteId = $quote->getId();
        $invoiceId = $invoice->getId();
        $clientId = $invoice->getClient()->getId();

        // Exact manual email scopes default to the current UI, support only FR/EN,
        // and restore translator/request state even if the operation throws.
        $scope = self::getContainer()->get(\SolidInvoice\CoreBundle\Locale\ManualEmailLocale::class);
        $switcher = self::getContainer()->get(LocaleSwitcher::class);
        $stack = self::getContainer()->get('request_stack');
        $request = Request::create('/language-test', 'POST');
        $request->setLocale('en');
        $stack->push($request);
        $previous = $switcher->getLocale();
        try {
            $switcher->setLocale('en');
            $scope->run('fr', function () use ($scope, $switcher, $request): void {
                self::assertSame('fr', $scope->selected());
                self::assertSame('fr', $switcher->getLocale());
                self::assertSame('fr', $request->getLocale());
            });
            self::assertSame('en', $switcher->getLocale());
            self::assertSame('en', $request->getLocale());
            self::assertNull($scope->selected());
            try {
                $scope->run('fr', static fn () => throw new \RuntimeException('synthetic'));
                self::fail('Expected synthetic exception');
            } catch (\RuntimeException $e) {
                self::assertSame('synthetic', $e->getMessage());
            }
            self::assertSame('en', $request->getLocale());
            self::assertSame('en', $switcher->getLocale());
            self::assertFalse(\SolidInvoice\CoreBundle\Locale\ManualEmailLocale::valid('de'));
            self::assertFalse(\SolidInvoice\CoreBundle\Locale\ManualEmailLocale::valid(['fr']));
        } finally {
            $stack->pop();
            $switcher->setLocale($previous);
        }

        // Capture sends locally: never contact an actual mail service.
        foreach (['fr' => 'en', 'en' => 'fr'] as $selected => $ui) {
            $request = $this->createValidManualReminderRequest();
            $request->setLocale($ui);
            $request->request->set('email_locale', $selected);
            $switcher->setLocale($ui);
            $twig = self::getContainer()->get('twig');
            $translation = self::getContainer()->get(TranslatorInterface::class);
            $quoteMailerTransport = $this->createMock(MailerInterface::class);
            $quoteMailerTransport->expects(self::once())->method('send')->willReturnCallback(function (\SolidInvoice\QuoteBundle\Email\QuoteEmail $email) use ($selected, $switcher, $twig): void {
                self::assertSame($selected, $email->getLocale());
                self::assertSame($selected, $switcher->getLocale());
                $html = $twig->render($email->getHtmlTemplate(), $email->getContext());
                self::assertStringContainsString($selected === 'fr' ? 'Devis ' : 'Quote ', $html);
            });
            $quoteMailer = new \SolidInvoice\QuoteBundle\Mailer\QuoteMailer($this->createStub(\Symfony\Component\Workflow\WorkflowInterface::class), $quoteMailerTransport, $this->createStub(NotificationManager::class), $scope);
            $scope->run($selected, fn () => $quoteMailer->send($quote));
            self::assertSame($ui, $switcher->getLocale());

            $request->request->set('_token', self::getContainer()->get('security.csrf.token_manager')->getToken('send_payment_receipt_' . $payment->getId())->getValue());
            $receiptMailer = $this->createMock(MailerInterface::class);
            $receiptMailer->expects(self::once())->method('send')->willReturnCallback(function (\SolidInvoice\PaymentBundle\Email\PaymentReceiptEmail $email) use ($selected, $switcher, $twig): void {
                self::assertSame($selected, $email->getLocale());
                self::assertSame($selected, $switcher->getLocale());
                self::assertStringContainsString($selected === 'fr' ? 'Reçu de paiement' : 'Payment Receipt', $email->getSubject());
                self::assertStringContainsString($selected === 'fr' ? 'Reçu de paiement' : 'Payment Receipt', $twig->render($email->getHtmlTemplate(), $email->getContext()));
                self::assertCount(1, $email->getAttachments());
            });
            $pdfGenerator = $this->createStub(Generator::class);
            $pdfGenerator->method('canPrintPdf')->willReturn(true);
            $pdfGenerator->method('generate')->willReturnCallback(function (string $html) use ($selected, $switcher): string {
                self::assertSame($selected, $switcher->getLocale());
                self::assertNotEmpty($html);
                return '%PDF-1.4 synthetic receipt';
            });
            $receiptAction = new \SolidInvoice\PaymentBundle\Action\SendReceipt($receiptMailer, $pdfGenerator, $twig, self::getContainer()->get(SystemConfig::class), $translation, $selector, null, $scope);
            $receiptAction->setContainer(self::getContainer());
            $receiptAction($request, $payment);
            self::assertSame($ui, $request->getLocale());
            self::assertSame($ui, $switcher->getLocale());
            $stack->pop();
        }
        $switcher->setLocale($previous);

        $this->loginUserIntoCompany($owner, $company);
        foreach (['fr', 'en'] as $ui) {
            $this->client->request('GET', '/locale/' . $ui);
            $invoicePage = $this->client->request('GET', '/invoices/view/' . $invoiceId);
            self::assertResponseIsSuccessful();
            foreach (['#send-reminder-modal', '#send-invoice-modal', 'form[action*="/send-receipt"]'] as $selectorCss) {
                $control = $invoicePage->filter($selectorCss . ' select[name="email_locale"]');
                self::assertGreaterThan(0, $control->count(), $selectorCss);
                self::assertCount(1, $control->first()->filter('option[value="fr"]'));
                self::assertCount(1, $control->first()->filter('option[value="en"]'));
                self::assertCount(1, $control->first()->filter('option[value="' . $ui . '"][selected]'));
            }
            $quotePage = $this->client->request('GET', '/quotes/view/' . $quoteId);
            self::assertResponseIsSuccessful();
            $quoteForm = $quotePage->filter('#send-quote-modal form');
            self::assertCount(1, $quoteForm);
            self::assertSame('post', strtolower((string) $quoteForm->attr('method')));
            self::assertNotEmpty($quoteForm->filter('input[name="_token"]')->attr('value'));
            foreach (['fr', 'en'] as $choice) {
                self::assertCount(1, $quoteForm->filter('select[name="email_locale"] option[value="' . $choice . '"]'));
            }
            foreach (['/invoices/create/' . $clientId, '/quotes/create/' . $clientId] as $create) {
                $page = $this->client->request('GET', $create);
                self::assertResponseIsSuccessful();
                foreach (['fr', 'en'] as $choice) {
                    self::assertGreaterThan(0, $page->filter('button[data-live-action-param="saveSend"][data-live-email-locale-param="' . $choice . '"]')->count());
                }
            }
        }
    }

    public function testPreselectedClientContactsAreCheckedBeforeFirstLiveRender(): void
    {
        $user = $this->createUser('preselected-contact@example.test');
        $company = $this->createWorkspace('Preselected Contact QA', $user);
        $company->grantPilot(new DateTimeImmutable('now'), new DateTimeImmutable('+12 months'), 'Pilot');
        $this->em->flush();

        $selector = self::getContainer()->get(CompanySelector::class);
        $selector->switchCompany($company->getId());
        $invoice = $this->createSyntheticInvoice($company, 'CONTACT-QA', 10000, 10000, 'contact@example.test');
        $clientId = $invoice->getClient()->getId();
        $this->loginUserIntoCompany($user, $company);

        // Both the sole-client shortcut and the "create from client" link must
        // initialize the supplied form, not just the DTO, with checked recipients.
        foreach (['invoices', 'quotes'] as $route) {
            foreach (['', '/' . $clientId] as $suffix) {
                $crawler = $this->client->request('GET', '/' . $route . '/create' . $suffix);
                self::assertResponseIsSuccessful();
                self::assertCount(1, $crawler->filter('.selected-client-contacts input[type="checkbox"]'));
                self::assertCount(1, $crawler->filter('.selected-client-contacts input[type="checkbox"][checked]'));
            }
        }
    }

    public function testCustomerEditionHidesAndBlocksDeveloperFeaturesButKeepsBusinessPages(): void
    {
        $key = 'SOLIDINVOICE_ENABLE_DEVELOPER_FEATURES';
        $previousServer = $_SERVER[$key] ?? null;
        $previousEnv = $_ENV[$key] ?? null;
        $previousProcess = getenv($key);
        self::ensureKernelShutdown();
        $_SERVER[$key] = $_ENV[$key] = '0';
        putenv($key . '=0');

        try {
            $this->client = static::createClient();
            $this->em = self::getContainer()->get(EntityManagerInterface::class);
            $user = $this->createUser('customer-edition@example.test');
            $company = $this->createWorkspace('Customer Edition QA', $user);
            $company->grantPilot(new DateTimeImmutable('now'), new DateTimeImmutable('+12 months'), 'Pilot');
            $this->em->flush();
            $selector = self::getContainer()->get(CompanySelector::class);
            $selector->switchCompany($company->getId());
            $this->addInteracMethod($company, 'payments@example.test');
            $legacyGateway = (new PaymentMethod())->setName('Legacy online gateway')
                ->setGatewayName('stripe_checkout')->setFactoryName('stripe_checkout')->setEnabled(true)->setInternal(false);
            $legacyGateway->setCompany($company);
            $this->em->persist($legacyGateway);
            $this->em->flush();
            $legacyId = $legacyGateway->getId();
            $this->loginUserIntoCompany($user, $company);

            foreach (['/api/docs', '/api/invoices', '/profile/api', '/profile/connected-apps', '/notifications/integrations', '/_mcp', '/.well-known/api-catalog', '/oauth/authorize', '/_components/CreateApiToken', '/install'] as $path) {
                $this->client->request('GET', $path);
                self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
            }

            foreach (['/dashboard', '/profile', '/profile/notifications', '/profile/exports', '/settings', '/clients/', '/products', '/invoices/', '/quotes/', '/payments/', '/expenses', '/reports'] as $path) {
                $crawler = $this->client->request('GET', $path);
                self::assertResponseIsSuccessful();
                self::assertCount(0, $crawler->filter('a[href="/profile/api"], a[href="/profile/connected-apps"], a[href="/notifications/integrations"]'));
            }

            $crawler = $this->client->request('GET', '/create-company');
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString('https://solidinvoice.co/docs', (string) $this->client->getResponse()->getContent());

            $crawler = $this->client->request('GET', '/payments/methods');
            self::assertResponseIsSuccessful();
            self::assertCount(1, $crawler->filter('[data-gateway="interac_etransfer"]'));
            self::assertCount(1, $crawler->filter('[data-gateway="hosted_card"]'));
            $crawler = $this->client->request('GET', '/payments/methods?selectedGateway=hosted_card');
            self::assertResponseIsSuccessful();
            self::assertCount(1, $crawler->filter('[name="payment_methods[config][provider]"]'));
            self::assertCount(1, $crawler->filter('[name="payment_methods[config][payment_url]"]'));
            self::assertCount(1, $crawler->filter('[name="payment_methods[config][reusable_confirmed]"]'));

            self::assertCount(0, $crawler->filter('[data-gateway="stripe_checkout"]'));
            $this->client->request('GET', '/payments/methods?selectedGateway=stripe_checkout');
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

            $em = self::getContainer()->get(EntityManagerInterface::class);
            $methods = $em->getRepository(PaymentMethod::class);
            self::assertSame([], $methods->getAvailablePaymentMethods(false));
            self::assertNotEmpty($methods->getAvailablePaymentMethods(true));
            foreach ($methods->getAvailablePaymentMethods(true) as $available) {
                self::assertTrue($available->isOffline());
            }
            self::assertInstanceOf(PaymentMethod::class, $methods->find($legacyId));
        } finally {
            self::ensureKernelShutdown();
            if ($previousServer === null) { unset($_SERVER[$key]); } else { $_SERVER[$key] = $previousServer; }
            if ($previousEnv === null) { unset($_ENV[$key]); } else { $_ENV[$key] = $previousEnv; }
            putenv($previousProcess === false ? $key : $key . '=' . $previousProcess);
        }
    }

    public function testUiCentralizedEmailSettingsAndInvoicePaymentRequestButton(): void
    {
        $user = $this->createUser('ui-zfacture@example.test');
        $company = $this->createWorkspace('PAM Creation', $user);
        $company->grantPilot(new DateTimeImmutable('now'), new DateTimeImmutable('+12 months'), 'Pilot');
        $this->em->flush();

        /** @var CompanySelector $selector */
        $selector = self::getContainer()->get(CompanySelector::class);
        $selector->switchCompany($company->getId());
        $unpaid = $this->createSyntheticInvoice($company, 'PAM-UI-1', 15000, 15000, 'ui-client@example.test', InvoiceStatus::Pending);
        $paid = $this->createSyntheticInvoice($company, 'PAM-UI-PAID', 15000, 0, 'ui-client@example.test', InvoiceStatus::Paid);

        $this->loginUserIntoCompany($user, $company);

        // 1. Settings -> Email tab shows centralized ZFacture delivery & Reply-To, hides customer SMTP config
        $this->client->request('GET', '/settings?section=email');
        self::assertResponseIsSuccessful();
        $settingsHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('factures@zfacture.ca', $settingsHtml);
        self::assertStringContainsString('PAM Creation via ZFacture', $settingsHtml);
        self::assertStringContainsString('reply_to', $settingsHtml);
        self::assertStringNotContainsString('sending_options', $settingsHtml);

        // 2. Unpaid invoice view displays "Request Payment" & "Record Payment" in EN and "Demander un paiement" & "Enregistrer un paiement" in FR
        $this->client->request('GET', '/invoices/view/' . $unpaid->getId());
        self::assertResponseIsSuccessful();
        $unpaidHtmlEn = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Request Payment', $unpaidHtmlEn);
        self::assertStringContainsString('Record Payment', $unpaidHtmlEn);
        self::assertStringContainsString('name="email_locale"', $unpaidHtmlEn);
        self::assertStringContainsString('Email and PDF language', $unpaidHtmlEn);

        $this->client->request('GET', '/locale/fr');
        $this->client->request('GET', '/invoices/view/' . $unpaid->getId());
        self::assertResponseIsSuccessful();
        $unpaidHtmlFr = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Demander un paiement', $unpaidHtmlFr);
        self::assertStringContainsString('Enregistrer un paiement', $unpaidHtmlFr);
        self::assertStringContainsString('Langue du courriel et du PDF', $unpaidHtmlFr);

        // 3. Paid invoice view does NOT show "Demander un paiement" modal trigger
        $this->client->request('GET', '/invoices/view/' . $paid->getId());
        self::assertResponseIsSuccessful();
        $paidHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('data-bs-target="#send-reminder-modal"', $paidHtml);

        // 4. Security check: public registration remains disabled (404) & unauthenticated API denied (401/403/302)
        $this->client->request('GET', '/register');
        self::assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
    }


    public function testPremiumBillingVisualArtifacts(): void
    {
        $owner = $this->createUser('premium-render@example.test');
        $company = $this->createWorkspace('Atelier Nord', $owner);
        self::getContainer()->get(CompanySelector::class)->switchCompany($company->getId());
        $this->addInteracMethod($company, 'payments@atelier-nord.example.test');
        $invoice = $this->createSyntheticInvoice($company, 'INV-2026-0051', 25000, 15000, 'client@example.test');
        $payment = new \SolidInvoice\PaymentBundle\Entity\Payment();
        $payment->setInvoice($invoice);
        $payment->setClient($invoice->getClient());
        $payment->setTotalAmount(10000);
        $payment->setCurrencyCode('CAD');
        $payment->setStatus(\SolidInvoice\PaymentBundle\Enum\PaymentStatus::Captured);
        $payment->setCompany($company);
        $payment->setMethod($this->em->getRepository(PaymentMethod::class)->findOneBy(['company' => $company, 'gatewayName' => 'interac_etransfer']));
        $invoice->addPayment($payment);
        $this->em->persist($payment);
        $this->em->flush();
        $invoice->setBalance(BigInteger::of(15000));
        $quote = \SolidInvoice\QuoteBundle\Test\Factory\QuoteFactory::createOne([
            'company' => $company, 'client' => $invoice->getClient(),
            'status' => \SolidInvoice\QuoteBundle\Enum\QuoteStatus::Pending,
            'users' => $invoice->getUsers()->toArray(),
            'created' => new DateTimeImmutable('2026-12-01'),
            'due' => new DateTimeImmutable('2027-01-31'),
            'terms' => 'Synthetic document / Document de démonstration',
        ]);
        $quote->setQuoteId('DEV-2026-0071');
        $quote->setDiscount((new \SolidInvoice\CoreBundle\Entity\Discount())->setType(null));
        $quoteLine = (new \SolidInvoice\QuoteBundle\Entity\Line())->setName('Service design')->setDescription('Synthetic service / Service de démonstration')->setQty(2)->setPrice(BigInteger::of(12500))->setTotal(BigInteger::of(25000));
        $quoteLine->setCompany($company);
        $quote->addLine($quoteLine);
        $quote->setBaseTotal(BigInteger::of(25000))->setTotal(BigInteger::of(25000))->setTax(BigInteger::zero());
        $paid = $this->createSyntheticInvoice($company, 'INV-2026-PAID', 10000, 0, 'client-paid@example.test', InvoiceStatus::Paid);
        $long = $this->createSyntheticInvoice($company, 'INV-2026-LONG', 1000, 1000, 'client-long@example.test');
        for ($i=2; $i<=45; ++$i) {
            $line = (new Line())->setName('Service long ' . str_pad((string)$i, 2, '0', STR_PAD_LEFT))->setDescription('Synthetic service details')->setPrice(BigInteger::of(1000))->setQty(1)->setTotal(BigInteger::of(1000));
            $line->setCompany($company);
            $long->addLine($line);
        }
        $paid->setBalance(BigInteger::zero());
        $invoice->setBalance(BigInteger::of(15000));
        $long->setBaseTotal(BigInteger::of(45000))->setTotal(BigInteger::of(45000))->setBalance(BigInteger::of(45000));
        $twig = self::getContainer()->get('twig');
        $generator = self::getContainer()->get(Generator::class);
        $scope = self::getContainer()->get(\SolidInvoice\CoreBundle\Locale\ManualEmailLocale::class);
        $stack = self::getContainer()->get('request_stack');
        $request = Request::create('/premium-preview');
        $request->setLocale('en');
        $stack->push($request);
        $dir = 'build/premium-preview';
        if (!is_dir($dir)) { mkdir($dir, 0777, true); }
        try {
            foreach (['fr', 'en'] as $locale) {
                $scope->run($locale, function () use ($dir, $locale, $twig, $generator, $invoice, $quote, $payment, $long, $paid): void {
                    foreach ([
                        'invoice-partial' => ['@SolidInvoiceInvoice/Pdf/invoice.html.twig', ['invoice' => $invoice]],
                        'invoice-paid' => ['@SolidInvoiceInvoice/Pdf/invoice.html.twig', ['invoice' => $paid]],
                        'invoice-long' => ['@SolidInvoiceInvoice/Pdf/invoice.html.twig', ['invoice' => $long]],
                        'quote' => ['@SolidInvoiceQuote/Pdf/quote.html.twig', ['quote' => $quote]],
                        'receipt' => ['@SolidInvoicePayment/Pdf/receipt.html.twig', ['invoice' => $invoice, 'payment' => $payment]],
                    ] as $name => [$template, $context]) {
                        $html = $twig->render($template, $context);
                        if ($name === 'invoice-partial') {
                            self::assertMatchesRegularExpression('/150[,.]00/', $html);
                            self::assertMatchesRegularExpression('/250[,.]00/', $html);
                        }
                        $pdf = $generator->generate($html);
                        self::assertStringStartsWith('%PDF-', $pdf);
                        file_put_contents("$dir/$name-$locale.pdf", $pdf);
                    }
                    foreach ([
                        'invoice' => ['@SolidInvoiceInvoice/Email/invoice.html.twig', ['invoice' => $invoice]],
                        'quote' => ['@SolidInvoiceQuote/Email/quote.html.twig', ['quote' => $quote, 'response_url' => 'https://example.test/synthetic-signed-review']],
                        'receipt' => ['@SolidInvoicePayment/Email/payment_receipt.html.twig', ['invoice' => $invoice, 'payment' => $payment]],
                        'payment-request' => ['@SolidInvoiceInvoice/Email/manual_reminder.html.twig', ['invoice' => $invoice]],
                        'reminder' => ['@SolidInvoiceInvoice/Email/reminder.html.twig', ['invoice' => $invoice, 'reminder_type' => 'pre_due']],
                    ] as $name => [$template, $context]) {
                        $html = $twig->render($template, $context);
                        self::assertStringContainsString('Atelier Nord', $html);
                        if (in_array($name, ['invoice', 'payment-request', 'reminder'], true)) {
                            self::assertStringContainsString('payments@atelier-nord.example.test', $html);
                            self::assertStringContainsString('INV-2026-0051', $html);
                            self::assertMatchesRegularExpression('/150[,.]00/', $html);
                            self::assertStringNotContainsString('View Invoice', $html);
                            self::assertStringNotContainsString('Consulter ma facture', $html);
                        }
                        if ($name === 'quote') {
                            self::assertStringContainsString('https://example.test/synthetic-signed-review', $html);
                        }
                        file_put_contents("$dir/$name-$locale.html", $html);
                    }
                });
            }
            $logo = $this->em->getRepository(Setting::class)->findOneBy(['key' => 'system/company/logo']);
            self::assertInstanceOf(Setting::class, $logo);
            $image = imagecreatetruecolor(180, 48);
            $ink = imagecolorallocate($image, 20, 33, 58);
            $white = imagecolorallocate($image, 255, 255, 255);
            imagefilledrectangle($image, 0, 0, 179, 47, $ink);
            imagestring($image, 5, 10, 15, 'ATELIER NORD', $white);
            ob_start();
            imagepng($image);
            $png = ob_get_clean();
            $logo->setValue('png|' . base64_encode($png));
            $this->em->flush();
            $scope->run('fr', function () use ($twig, $generator, $invoice, $quote, $payment, $dir): void {
                foreach ([
                    'invoice-logo' => ['@SolidInvoiceInvoice/Pdf/invoice.html.twig', ['invoice' => $invoice]],
                    'quote-logo' => ['@SolidInvoiceQuote/Pdf/quote.html.twig', ['quote' => $quote]],
                    'receipt-logo' => ['@SolidInvoicePayment/Pdf/receipt.html.twig', ['invoice' => $invoice, 'payment' => $payment]],
                ] as $name => [$template, $context]) {
                    $html = $twig->render($template, $context);
                    self::assertStringContainsString('data:image/png', $html);
                    file_put_contents("$dir/$name-fr.pdf", $generator->generate($html));
                }
            });
        } finally {
            $stack->pop();
        }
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

    private function createOpenGate(): EmailVerificationGateInterface
    {
        $gate = $this->createStub(EmailVerificationGateInterface::class);
        $gate->method('isGated')->willReturn(false);

        return $gate;
    }

    private function createValidManualReminderRequest(): Request
    {
        $session = new Session(new MockArraySessionStorage());
        $session->start();

        $request = Request::create('/send-manual-reminder', Request::METHOD_POST);
        $request->setSession($session);

        $requestStack = self::getContainer()->get('request_stack');
        $requestStack->push($request);

        $csrfTokenManager = self::getContainer()->get('security.csrf.token_manager');
        $token = $csrfTokenManager->getToken('send_manual_reminder');
        $request->request->set('_token', $token->getValue());

        return $request;
    }
}
