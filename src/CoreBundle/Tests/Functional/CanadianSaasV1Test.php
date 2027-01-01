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

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\ClientBundle\Entity\Address;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Entity\Contact;
use SolidInvoice\CoreBundle\Billing\TotalCalculator;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Company\DefaultData;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\CoreBundle\Entity\Product;
use SolidInvoice\CoreBundle\Enum\CompanyAccessStatus;
use SolidInvoice\CoreBundle\Form\Type\CompanyType;
use SolidInvoice\CoreBundle\Listener\CommercialAccessListener;
use SolidInvoice\CoreBundle\Locale\SupportedLocales;
use SolidInvoice\CoreBundle\Pdf\Generator;
use SolidInvoice\CoreBundle\Security\PlatformOwnerChecker;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Entity\Line;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Entity\PaymentMethod;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use SolidInvoice\SettingsBundle\Entity\Setting;
use SolidInvoice\SettingsBundle\SystemConfig;
use SolidInvoice\TaxBundle\Entity\LineTax;
use SolidInvoice\TaxBundle\Entity\Tax;
use SolidInvoice\TaxBundle\Entity\TaxIdentifier;
use SolidInvoice\TaxBundle\Enum\TaxCategory;
use SolidInvoice\TaxBundle\Enum\TaxType;
use SolidInvoice\UserBundle\Entity\User;
use SolidInvoice\UserBundle\Enum\UserSettingType;
use SolidInvoice\UserBundle\Repository\UserSettingRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Uid\Uuid;
use Twig\Environment;

final class CanadianSaasV1Test extends WebTestCase
{
    use EnsureApplicationInstalled;

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        parent::setUp();
        self::ensureKernelShutdown();
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testBilingualDefaultFrenchAndLanguageSwitching(): void
    {
        // Unset EnsureApplicationInstalled's test-only en_US override to test the real default (fr)
        unset($_ENV['SOLIDINVOICE_LOCALE'], $_SERVER['SOLIDINVOICE_LOCALE']);
        self::ensureKernelShutdown();
        $this->client = self::createClient();

        // Default locale is French
        $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertSame('fr', $this->client->getRequest()->getLocale());

        // Switch to English
        $this->client->request('GET', '/locale/en');
        self::assertResponseRedirects();

        $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertSame('en', $this->client->getRequest()->getLocale());

        // Switch back to French
        $this->client->request('GET', '/locale/fr');
        self::assertResponseRedirects();

        $this->client->request('GET', '/login');
        self::assertSame('fr', $this->client->getRequest()->getLocale());

        // Unsupported locale is rejected (bilingual FR/EN only)
        $this->client->request('GET', '/locale/de');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testLanguageSpecificEntryPersistsAndSwitchOverwritesStaleQuery(): void
    {
        $this->client->request('GET', '/login?lang=en&source=landing%2Fqa');
        self::assertResponseIsSuccessful();
        self::assertSame('en', $this->client->getRequest()->getLocale());

        $this->client->request('GET', '/forgot-password');
        self::assertResponseIsSuccessful();
        self::assertSame('en', $this->client->getRequest()->getLocale());

        // The language switch returns to the landing-origin page and preserves
        // every independent query parameter without letting the old locale win.
        $this->client->request('GET', '/locale/fr', [], [], [
            'HTTP_REFERER' => 'http://localhost/login?lang=en&source=landing%2Fqa',
        ]);
        self::assertResponseRedirects('http://localhost/login?lang=fr&source=landing%2Fqa');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSame('fr', $this->client->getRequest()->getLocale());
        $this->client->request('GET', '/forgot-password');
        self::assertResponseIsSuccessful();
        self::assertSame('fr', $this->client->getRequest()->getLocale());
    }

    public function testPublicRegistrationDisabledForPrivateBeta(): void
    {
        $this->client->request('GET', '/register');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testNewCompanyWorkspaceUsesCadAndAmericaTorontoAndDoesNotAutoCreateTaxes(): void
    {
        $formFactory = self::getContainer()->get('form.factory');
        $form = $formFactory->create(CompanyType::class);
        $currencyChoices = $form->get('currency')->getConfig()->getOption('choices');

        self::assertSame(['CAD'], array_values($currencyChoices));
        self::assertSame('CAD', $form->get('currency')->getData());

        $company = $this->createWorkspace('Atelier Québec inc.');
        $selector = self::getContainer()->get(CompanySelector::class);
        $selector->switchCompany($company->getId());

        $config = self::getContainer()->get(SystemConfig::class);
        self::assertSame('CAD', $config->get('system/company/currency'));
        self::assertSame(SupportedLocales::DEFAULT_TIMEZONE, $config->get('system/company/timezone'));
        self::assertSame('0', $config->get('system/tax/exempt'));

        // Unregistered businesses must NOT have taxes auto-created
        $taxes = $this->em->getRepository(Tax::class)->findAll();
        self::assertCount(0, $taxes);

        // Interac e-Transfer, Bank Transfer, Cash, Credit seeded offline & internal
        $methods = $this->em->getRepository(PaymentMethod::class)->findAll();
        $gatewayNames = array_map(static fn (PaymentMethod $m): ?string => $m->getGatewayName(), $methods);
        self::assertContains('interac_etransfer', $gatewayNames);
        self::assertContains('bank_transfer', $gatewayNames);
        self::assertContains('cash', $gatewayNames);

        foreach ($methods as $method) {
            if ($method->getGatewayName() === 'interac_etransfer') {
                self::assertTrue($method->isOffline());
                self::assertTrue($method->isInternal());
            }
        }
    }

    public function testEndToEndQuebecInvoicingPdfLogoInteracPartialPaymentsAndEmails(): void
    {
        $user = $this->createUser('owner@atelierqc.ca');
        $company = $this->createWorkspace('Atelier Québec inc.', $user);
        $this->loginUserIntoCompany($user, $company);

        $selector = self::getContainer()->get(CompanySelector::class);
        $selector->switchCompany($company->getId());

        // 1. Configure Company Logo (1x1 transparent PNG) & Business Tax Registration Numbers (TPS + TVQ)
        $tinyPngBase64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
        $logoSetting = $this->em->getRepository(Setting::class)->findOneBy(['key' => 'system/company/logo']);
        self::assertInstanceOf(Setting::class, $logoSetting);
        $logoSetting->setValue('png|' . $tinyPngBase64);

        $tpsNum = (new TaxIdentifier())->setLabel('TPS / GST')->setValue('123456789RT0001')->setPrimary(true);
        $tvqNum = (new TaxIdentifier())->setLabel('TVQ / QST')->setValue('1234567890TQ0001');
        $this->em->persist($tpsNum);
        $this->em->persist($tvqNum);

        // 2. Configure Interac e-Transfer bilingual instructions
        $interac = $this->em->getRepository(PaymentMethod::class)->findOneBy(['gatewayName' => 'interac_etransfer']);
        self::assertInstanceOf(PaymentMethod::class, $interac);
        $interac->setConfig([
            'recipient_email' => 'paiements@atelierqc.ca',
            'payment_terms' => 'Net 30',
            'instructions_fr' => 'Envoyez votre Virement Interac en indiquant le numéro de facture.',
            'instructions_en' => 'Send your Interac e-Transfer and include the invoice number in the memo.',
            'show_on_invoice' => '1',
        ]);

        // 3. Create Québec Taxes (TPS 5% + TVQ 9.975% independent non-compound)
        $tps = (new Tax())->setName('TPS')->setRate(5.0)->setType(Tax::TYPE_EXCLUSIVE)->setCategory(TaxCategory::Standard)->setCompound(false);
        $tvq = (new Tax())->setName('TVQ')->setRate(9.975)->setType(Tax::TYPE_EXCLUSIVE)->setCategory(TaxCategory::Standard)->setCompound(false);
        $this->em->persist($tps);
        $this->em->persist($tvq);

        // 4. Create Reusable Product with both TPS & TVQ
        $product = (new Product())
            ->setName('Consultation stratégique')
            ->setDescription('Accompagnement mensuel PME')
            ->setPrice(10000) // $100.00 CAD
            ->setDefaultTax($tps)
            ->setSecondaryTax($tvq)
            ->setActive(true);
        $this->em->persist($product);

        // 5. Create Client with phone, internal notes, billing & shipping addresses
        $billingAddress = (new Address())
            ->setType(Address::TYPE_BILLING)
            ->setStreet1('1000 Rue Saint-Jacques')
            ->setCity('Montréal')
            ->setState('QC')
            ->setZip('H3C 1G5')
            ->setCountry('CA');
        $shippingAddress = (new Address())
            ->setType(Address::TYPE_SHIPPING)
            ->setStreet1('500 Grande Allée Est')
            ->setCity('Québec')
            ->setState('QC')
            ->setZip('G1R 2J7')
            ->setCountry('CA');

        $contact = (new Contact())->setFirstName('Marie')->setLastName('Tremblay')->setEmail('marie@clientqc.ca');
        $clientEntity = (new Client())
            ->setName('Boulangerie Boréale inc.')
            ->setPhone('(514) 555-0199')
            ->setNotes('INTERNAL_SECRET_NOTE_DO_NOT_SHOW_ON_PDF')
            ->setCurrencyCode('CAD')
            ->addContact($contact)
            ->addAddress($billingAddress)
            ->addAddress($shippingAddress);
        $this->em->persist($clientEntity);

        // 6. Create CAD Invoice using the reusable product + Québec taxes
        $invoice = (new Invoice())
            ->setClient($clientEntity)
            ->setCurrencyCode('CAD')
            ->setInvoiceId('INV-QC-001')
            ->setUuid(Uuid::v4())
            ->setInvoiceDate(new DateTimeImmutable('2026-12-30T00:00:00Z'))
            ->setDue(new DateTimeImmutable('2027-01-29T00:00:00Z'))
            ->setStatus(InvoiceStatus::Pending)
            ->addUser($contact);

        $line = (new Line())
            ->setName($product->getName())
            ->setDescription($product->getDescription() ?? '')
            ->setPrice($product->getPrice())
            ->setQty(1);
        foreach ($product->getConfiguredTaxes() as $idx => $tax) {
            $lineTax = (new LineTax())
                ->setTax($tax)
                ->setNameSnapshot((string) $tax->getName())
                ->setRateSnapshot((float) $tax->getRate())
                ->setTypeSnapshot(TaxType::from((string) $tax->getType()))
                ->setCategorySnapshot($tax->getCategory())
                ->setCompound($tax->isCompound())
                ->setSequence($idx);
            $line->addTax($lineTax);
        }
        $line->updateTotal();
        $invoice->addLine($line);

        $totalCalculator = self::getContainer()->get(TotalCalculator::class);
        $totalCalculator->calculateTotals($invoice);

        // Verify Québec totals: $100.00 + $5.00 TPS + $9.98 TVQ = $114.98
        self::assertSame('10000', (string) $invoice->getBaseTotal());
        self::assertSame('1498', (string) $invoice->getTax());
        self::assertSame('11498', (string) $invoice->getTotal());
        self::assertSame('11498', (string) $invoice->getBalance());

        // 7. Record Partial Manual Interac Payment ($50.00 CAD) & verify remaining balance ($64.98 CAD)
        $partialPayment = new Payment();
        $partialPayment->setInvoice($invoice);
        $partialPayment->setClient($clientEntity);
        $partialPayment->setMethod($interac);
        $partialPayment->setStatus(PaymentStatus::Captured);
        $partialPayment->setTotalAmount(5000);
        $partialPayment->setCurrencyCode('CAD');
        $partialPayment->setReference('INTERAC-REF-001');
        $invoice->addPayment($partialPayment);
        $this->em->persist($invoice);
        $this->em->persist($partialPayment);
        $this->em->flush();

        $totalCalculator->calculateTotals($invoice);
        $this->em->flush();
        self::assertSame('6498', (string) $invoice->getBalance());

        // These are persisted SQL DATE values, not instants converted to the business timezone.
        $this->em->refresh($invoice);
        self::assertSame('2026-12-30', $invoice->getInvoiceDate()->format('Y-m-d'));
        self::assertSame('2027-01-29', $invoice->getDue()?->format('Y-m-d'));

        // 8. Render French and English Invoice PDF HTML & generate real mPDF binaries
        $twig = self::getContainer()->get(Environment::class);
        $pdfGenerator = self::getContainer()->get(Generator::class);
        $localeSwitcher = self::getContainer()->get('translation.locale_switcher');
        $requestStack = self::getContainer()->get('request_stack');

        // French PDF + Email
        $frRequest = Request::create('/test-fr');
        $frRequest->setLocale('fr');
        $requestStack->push($frRequest);
        $localeSwitcher->setLocale('fr');

        $htmlFr = $twig->render('@SolidInvoiceInvoice/Templates/classic/pdf.html.twig', ['invoice' => $invoice]);
        self::assertStringContainsString('Facture', $htmlFr);
        self::assertStringContainsString('30 décembre 2026', $htmlFr);
        self::assertStringContainsString('29 janvier 2027', $htmlFr);
        self::assertStringContainsString('123456789RT0001', $htmlFr);
        self::assertStringContainsString('1234567890TQ0001', $htmlFr);
        self::assertStringContainsString('paiements@atelierqc.ca', $htmlFr);
        self::assertStringContainsString('Envoyez votre Virement Interac', $htmlFr);
        self::assertStringContainsString('data:image/png;base64,' . $tinyPngBase64, $htmlFr);
        self::assertStringContainsString('Solde dû', $htmlFr);
        self::assertStringNotContainsString('INTERNAL_SECRET_NOTE_DO_NOT_SHOW_ON_PDF', $htmlFr);

        $pdfFr = $pdfGenerator->generate($htmlFr);
        self::assertStringStartsWith('%PDF-', $pdfFr);

        // The basic/free-pilot PDF uses the standalone (legacy) template,
        // not the optional designed templates. It must show the same verified
        // offline instructions without exposing the English translation.
        $legacyFr = $twig->render('@SolidInvoiceInvoice/Pdf/invoice.html.twig', ['invoice' => $invoice]);
        self::assertStringContainsString('paiements@atelierqc.ca', $legacyFr);
        self::assertStringContainsString('Envoyez votre Virement Interac', $legacyFr);
        self::assertStringNotContainsString('Send your Interac e-Transfer', $legacyFr);
        self::assertStringStartsWith('%PDF-', $pdfGenerator->generate($legacyFr));

        $emailHtmlFr = $twig->render('@SolidInvoiceInvoice/Templates/classic/email.html.twig', ['invoice' => $invoice]);
        self::assertStringContainsString('paiements@atelierqc.ca', $emailHtmlFr);
        self::assertStringContainsString('Envoyez votre Virement Interac', $emailHtmlFr);
        self::assertMatchesRegularExpression('/30\s+déc(?:embre|\.)?\s+2026/u', $emailHtmlFr);
        self::assertMatchesRegularExpression('/29\s+janv(?:ier|\.)?\s+2027/u', $emailHtmlFr);
        $requestStack->pop();

        // English PDF + Email
        $enRequest = Request::create('/test-en');
        $enRequest->setLocale('en');
        $requestStack->push($enRequest);
        $localeSwitcher->setLocale('en');

        $htmlEn = $twig->render('@SolidInvoiceInvoice/Templates/classic/pdf.html.twig', ['invoice' => $invoice]);
        self::assertStringContainsString('Invoice', $htmlEn);
        self::assertStringContainsString('December 30, 2026', $htmlEn);
        self::assertStringContainsString('January 29, 2027', $htmlEn);
        self::assertStringContainsString('paiements@atelierqc.ca', $htmlEn);
        self::assertStringContainsString('Send your Interac e-Transfer', $htmlEn);
        self::assertStringContainsString('Outstanding Balance', $htmlEn);
        self::assertStringContainsString('$64.98', $htmlEn);
        self::assertStringNotContainsString('INTERNAL_SECRET_NOTE_DO_NOT_SHOW_ON_PDF', $htmlEn);

        $pdfEn = $pdfGenerator->generate($htmlEn);
        self::assertStringStartsWith('%PDF-', $pdfEn);

        $legacyEn = $twig->render('@SolidInvoiceInvoice/Pdf/invoice.html.twig', ['invoice' => $invoice]);
        self::assertStringContainsString('paiements@atelierqc.ca', $legacyEn);
        self::assertStringContainsString('Send your Interac e-Transfer', $legacyEn);
        self::assertStringNotContainsString('Envoyez votre Virement Interac', $legacyEn);
        self::assertStringStartsWith('%PDF-', $pdfGenerator->generate($legacyEn));

        // Draft and paid documents must not advertise payment instructions.
        $originalStatus = $invoice->getStatus();
        try {
            foreach ([InvoiceStatus::Draft, InvoiceStatus::Paid] as $nonPayableStatus) {
                $invoice->setStatus($nonPayableStatus);
                $legacyNonPayable = $twig->render('@SolidInvoiceInvoice/Pdf/invoice.html.twig', ['invoice' => $invoice]);
                self::assertStringNotContainsString('paiements@atelierqc.ca', $legacyNonPayable);
            }
        } finally {
            $invoice->setStatus($originalStatus);
        }

        $emailHtmlEn = $twig->render('@SolidInvoiceInvoice/Templates/classic/email.html.twig', ['invoice' => $invoice]);
        self::assertStringContainsString('Send your Interac e-Transfer', $emailHtmlEn);
        self::assertMatchesRegularExpression('/Dec(?:ember|\.)?\s+30,?\s+2026/u', $emailHtmlEn);
        self::assertMatchesRegularExpression('/Jan(?:uary|\.)?\s+29,?\s+2027/u', $emailHtmlEn);
        $requestStack->pop();

        // 9. Verify Historical Non-CAD Invoice Currency Is Preserved Untouched
        $historical = (new Invoice())
            ->setClient($clientEntity)
            ->setCurrencyCode('USD')
            ->setInvoiceId('INV-HIST-USD')
            ->setUuid(Uuid::v4())
            ->setStatus(InvoiceStatus::Paid);
        $this->em->persist($historical);
        $this->em->flush();
        $this->em->refresh($historical);
        self::assertSame('USD', $historical->getCurrencyCode());
    }

    public function testCrossCompanyTenantIsolationAcrossClientsProductsInvoicesAndLogos(): void
    {
        $userA = $this->createUser('alice@companya.ca');
        $companyA = $this->createWorkspace('Company Alpha Inc.', $userA);

        $userB = $this->createUser('bob@companyb.ca');
        $companyB = $this->createWorkspace('Company Beta Inc.', $userB);

        $selector = self::getContainer()->get(CompanySelector::class);

        // Seed records in Company A
        $selector->switchCompany($companyA->getId());
        $clientA = (new Client())->setName('Alpha Secret Client')->setCurrencyCode('CAD');
        $productA = (new Product())->setName('Alpha Secret Service')->setPrice(15000);
        $logoA = $this->em->getRepository(Setting::class)->findOneBy(['key' => 'system/company/logo']);
        $logoA?->setValue('png|ALPHA_LOGO_DATA');
        $this->em->persist($clientA);
        $this->em->persist($productA);
        $this->em->flush();

        // Seed records in Company B
        $selector->switchCompany($companyB->getId());
        $clientB = (new Client())->setName('Beta Private Client')->setCurrencyCode('CAD');
        $productB = (new Product())->setName('Beta Private Service')->setPrice(25000);
        $this->em->persist($clientB);
        $this->em->persist($productB);
        $this->em->flush();

        // Querying as Company B MUST NOT see Company A's client, product, or logo
        $this->em->clear();
        $selector->switchCompany($companyB->getId());

        self::assertNull($this->em->getRepository(Client::class)->find($clientA->getId()));
        self::assertNull($this->em->getRepository(Product::class)->find($productA->getId()));
        $logoSeenByB = $this->em->getRepository(Setting::class)->findOneBy(['key' => 'system/company/logo']);
        self::assertNotSame('png|ALPHA_LOGO_DATA', $logoSeenByB?->getValue());

        // HTTP route isolation: logged into Company B, requesting Company A's product edit returns 404
        $this->loginUserIntoCompany($userB, $companyB);
        $this->client->request('GET', '/products/edit/' . $productA->getId());
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        // Switching to Company A as User B is rejected (400 Bad Request)
        $this->client->request('GET', '/select-company/' . $companyA->getId());
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    public function testCommercialAccessLifecycleEnforcementAndSafeExportsForExpiredWorkspaces(): void
    {
        $now = new DateTimeImmutable('2026-12-28T12:00:00Z');
        $companyAdmin = $this->createUser('admin@customer.ca');
        $platformOwner = $this->createUser('founder@platform.ca', ['ROLE_USER', 'ROLE_PLATFORM_OWNER']);
        $company = $this->createWorkspace('Client SaaS Inc.', $companyAdmin);

        // Platform owner role separation
        $checker = new PlatformOwnerChecker('owner-env@platform.ca');
        self::assertFalse($checker->isPlatformOwner($companyAdmin));
        self::assertTrue($checker->isPlatformOwner($platformOwner));

        // Company admin cannot access /platform/access (403 Forbidden)
        $this->loginUserIntoCompany($companyAdmin, $company);
        $this->client->request('GET', '/platform/access');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Platform owner CAN access /platform/access (200 OK)
        $this->loginUserIntoCompany($platformOwner, $company);
        $this->client->request('GET', '/platform/access');
        self::assertResponseIsSuccessful();

        // Re-fetch live EntityManager and Company after KernelBrowser requests
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $company = $em->getRepository(Company::class)->find($company->getId());
        self::assertInstanceOf(Company::class, $company);

        // Lifecycle transitions: Pending -> Active (12m) -> Renew (+12m) -> Pilot -> Suspended -> Expired
        self::assertSame(CompanyAccessStatus::Pending, $company->getEffectiveAccessStatus($now));

        $company->activateAnnual($now, 'STRIPE-LINK-001');
        self::assertSame(CompanyAccessStatus::Active, $company->getEffectiveAccessStatus($now));
        self::assertSame('2027-12-28', $company->getAccessExpiresAt()?->format('Y-m-d'));
        self::assertFalse($company->isAccessIsPilot());

        // Manual renewal adds 12 months cleanly (no automatic renewal)
        $company->renewAnnual($now, 'STRIPE-LINK-002');
        self::assertSame('2028-12-28', $company->getAccessExpiresAt()?->format('Y-m-d'));

        // Free pilot
        $company->grantPilot($now, $now->modify('+3 months'), 'Private beta pilot');
        self::assertTrue($company->isAccessIsPilot());
        self::assertSame(CompanyAccessStatus::Active, $company->getEffectiveAccessStatus($now));

        // Past expiration date resolves to Expired automatically server-side
        self::assertSame(CompanyAccessStatus::Expired, $company->getEffectiveAccessStatus($now->modify('+4 months')));

        // Server-side listener enforcement test (explicitly enabled)
        $selector = self::getContainer()->get(CompanySelector::class);
        $selector->switchCompany($company->getId());

        $tokenStorage = self::getContainer()->get('security.token_storage');
        $tokenStorage->setToken(new UsernamePasswordToken($companyAdmin, 'main', $companyAdmin->getRoles()));

        $listener = new CommercialAccessListener(
            $selector,
            $em->getRepository(Company::class),
            self::getContainer()->get('security.helper'),
            $checker,
            self::getContainer()->get(Environment::class),
            self::getContainer()->get('translator'),
            null,
            '1',
            '',
        );

        $requestStack = self::getContainer()->get('request_stack');

        // 1. Expired company blocked on dashboard (403) and API (403 JSON)
        $company->markExpired($now->modify('-1 day'));
        $em->flush();

        $dashboardReq = Request::create('/dashboard');
        $dashboardReq->setSession(new \Symfony\Component\HttpFoundation\Session\Session(new \Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage()));
        $dashboardReq->setLocale('fr');
        $dashboardReq->attributes->set('_route', '_dashboard');
        $requestStack->push($dashboardReq);
        self::getContainer()->get('translation.locale_switcher')->setLocale('fr');
        $dashboardEvent = new RequestEvent(self::$kernel, $dashboardReq, HttpKernelInterface::MAIN_REQUEST);
        $listener->onKernelRequest($dashboardEvent);
        self::assertSame(Response::HTTP_FORBIDDEN, $dashboardEvent->getResponse()?->getStatusCode());
        self::assertStringContainsString('Accès annuel expiré', (string) $dashboardEvent->getResponse()?->getContent());
        self::assertStringContainsString('/profile/exports', (string) $dashboardEvent->getResponse()?->getContent());

        $apiReq = Request::create('/api/invoices');
        $apiReq->attributes->set('_route', '_api_/invoices_get_collection');
        $apiEvent = new RequestEvent(self::$kernel, $apiReq, HttpKernelInterface::MAIN_REQUEST);
        $listener->onKernelRequest($apiEvent);
        self::assertSame(Response::HTTP_FORBIDDEN, $apiEvent->getResponse()?->getStatusCode());
        self::assertStringContainsString('"access_status":"expired"', (string) $apiEvent->getResponse()?->getContent());

        // 2. Expired company ALLOWED safe export access (/profile/exports)
        $exportReq = Request::create('/profile/exports');
        $exportReq->attributes->set('_route', '_export_list');
        $exportEvent = new RequestEvent(self::$kernel, $exportReq, HttpKernelInterface::MAIN_REQUEST);
        $listener->onKernelRequest($exportEvent);
        self::assertNull($exportEvent->getResponse());

        // 3. Active company allowed full dashboard access
        $company->activateAnnual(new DateTimeImmutable('now'), 'VERIFIED-PAY-1');
        $em->flush();

        $activeEvent = new RequestEvent(self::$kernel, $dashboardReq, HttpKernelInterface::MAIN_REQUEST);
        $listener->onKernelRequest($activeEvent);
        self::assertNull($activeEvent->getResponse());

        // 4. Suspended company blocked on dashboard AND exports
        $company->suspend('Policy hold');
        $em->flush();

        $suspendedExportEvent = new RequestEvent(self::$kernel, $exportReq, HttpKernelInterface::MAIN_REQUEST);
        $listener->onKernelRequest($suspendedExportEvent);
        self::assertSame(Response::HTTP_FORBIDDEN, $suspendedExportEvent->getResponse()?->getStatusCode());
        $requestStack->pop();
    }

    public function testPlatformOwnerHttpSubscriptionActionsRejectStaleAndUnconfirmedChanges(): void
    {
        $owner = $this->createUser('access-owner@example.test', ['ROLE_USER', 'ROLE_PLATFORM_OWNER']);
        $customer = $this->createUser('access-customer@example.test');
        $company = $this->createWorkspace('Synthetic Access Co', $customer);
        $id = $company->getId();
        $url = '/platform/access/' . $id;

        // A tenant operator cannot post access changes, even with forged form fields.
        $this->loginUserIntoCompany($customer, $company);
        $this->client->request('POST', $url, ['action' => 'activate', 'confirmed' => '1', 'payment_reference' => 'FORGED']);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        self::getContainer()->get(CompanySelector::class)->reset();
        $this->client->loginUser($owner);

        $readCompany = function () use ($id): Company {
            $em = self::getContainer()->get(EntityManagerInterface::class);
            $current = $em->find(Company::class, $id);
            self::assertInstanceOf(Company::class, $current);
            $em->refresh($current);
            return $current;
        };
        $formFields = function () use ($url): array {
            $crawler = $this->client->request('GET', '/platform/access');
            self::assertResponseIsSuccessful();
            $row = $crawler->filter('form[action="' . $url . '"]')->first();
            self::assertCount(1, $row);
            return [
                '_token' => $row->filter('input[name="_token"]')->attr('value'),
                'revision' => $row->filter('input[name="revision"]')->attr('value'),
                'confirmed' => '1',
            ];
        };
        $submit = function (array $fields, string $action) use ($url): void {
            $fields['action'] = $action;
            $this->client->request('POST', $url, $fields);
            self::assertResponseRedirects('/platform/access');
        };

        $fields = $formFields();
        $submit(array_replace($fields, ['_token' => 'invalid', 'payment_reference' => 'PAY-1']), 'activate');
        self::assertSame(CompanyAccessStatus::Pending, $readCompany()->getAccessStatus());
        $submit(array_replace($fields, ['payment_reference' => 'PAY-1', 'confirmed' => '0']), 'activate');
        self::assertSame(CompanyAccessStatus::Pending, $readCompany()->getAccessStatus());
        $submit($fields, 'invalid-action');
        self::assertSame(CompanyAccessStatus::Pending, $readCompany()->getAccessStatus());
        $submit($fields, 'activate');
        self::assertSame(CompanyAccessStatus::Pending, $readCompany()->getAccessStatus());
        $submit($fields + ['payment_reference' => str_repeat('x', 129)], 'activate');
        self::assertSame(CompanyAccessStatus::Pending, $readCompany()->getAccessStatus());

        $submit($fields + ['payment_reference' => 'PAY-1', 'notes' => 'Synthetic confirmed payment'], 'activate');
        $activated = $readCompany();
        self::assertSame(CompanyAccessStatus::Active, $activated->getAccessStatus());
        self::assertSame('PAY-1', $activated->getAccessPaymentReference());
        self::assertSame('Synthetic confirmed payment', $activated->getAccessNotes());
        self::assertNotNull($activated->getAccessActivatedAt());
        self::assertSame($activated->getAccessActivatedAt()->modify('+12 months')->getTimestamp(), $activated->getAccessExpiresAt()?->getTimestamp());
        $firstExpiry = $activated->getAccessExpiresAt();
        self::assertNotNull($firstExpiry);

        // A current form still cannot renew from the same payment reference or overwrite an unused paid term.
        $fields = $formFields();
        $submit($fields + ['payment_reference' => 'PAY-1'], 'renew');
        self::assertSame($firstExpiry->getTimestamp(), $readCompany()->getAccessExpiresAt()?->getTimestamp());
        $submit($fields + ['payment_reference' => 'PAY-2'], 'activate');
        self::assertSame($firstExpiry->getTimestamp(), $readCompany()->getAccessExpiresAt()?->getTimestamp());
        $submit($fields, 'pilot');
        self::assertFalse($readCompany()->isAccessIsPilot());
        self::assertSame($firstExpiry->getTimestamp(), $readCompany()->getAccessExpiresAt()?->getTimestamp());

        $submit($fields + ['payment_reference' => 'PAY-2'], 'renew');
        $renewedExpiry = $firstExpiry->modify('+12 months')->getTimestamp();
        self::assertSame($renewedExpiry, $readCompany()->getAccessExpiresAt()?->getTimestamp());

        // Replay the same POST after success: it must not extend the entitlement again.
        $submit($fields + ['payment_reference' => 'PAY-2'], 'renew');
        self::assertSame($renewedExpiry, $readCompany()->getAccessExpiresAt()?->getTimestamp());

        // Historical references cannot be applied again even with a fresh revision.
        $submit($formFields() + ['payment_reference' => 'PAY-1'], 'renew');
        self::assertSame($renewedExpiry, $readCompany()->getAccessExpiresAt()?->getTimestamp());
        $submit($formFields() + ['payment_reference' => ' pay-1 '], 'renew');
        self::assertSame($renewedExpiry, $readCompany()->getAccessExpiresAt()?->getTimestamp());

        $submit($formFields(), 'suspend');
        self::assertSame(CompanyAccessStatus::Suspended, $readCompany()->getAccessStatus());
        $submit($formFields(), 'resume');
        self::assertSame(CompanyAccessStatus::Active, $readCompany()->getAccessStatus());
        self::assertSame($renewedExpiry, $readCompany()->getAccessExpiresAt()?->getTimestamp());

        $submit($formFields(), 'expire');
        self::assertSame(CompanyAccessStatus::Expired, $readCompany()->getAccessStatus());
        $expiredAt = $readCompany()->getAccessExpiresAt()?->getTimestamp();
        $submit($formFields(), 'resume');
        self::assertSame(CompanyAccessStatus::Expired, $readCompany()->getAccessStatus());
        self::assertSame($expiredAt, $readCompany()->getAccessExpiresAt()?->getTimestamp());
        $submit($formFields() + ['payment_reference' => 'PAY-2'], 'activate');
        self::assertSame(CompanyAccessStatus::Expired, $readCompany()->getAccessStatus());
        $submit($formFields() + ['payment_reference' => 'PAY-3'], 'renew');
        self::assertSame(CompanyAccessStatus::Active, $readCompany()->getAccessStatus());
        self::assertSame('PAY-3', $readCompany()->getAccessPaymentReference());
    }

    public function testUserPreferredLocalePersistsInUserSettings(): void
    {
        $user = $this->createUser('bilingual@quebec.ca');
        $company = $this->createWorkspace('Bilingual Co.', $user);
        $this->loginUserIntoCompany($user, $company);

        $this->client->request('GET', '/locale/en');
        self::assertResponseRedirects();

        $settingRepo = self::getContainer()->get(UserSettingRepository::class);
        $setting = $settingRepo->findOneBy(['user' => $user, 'key' => UserSettingType::Locale]);
        self::assertNotNull($setting);
        self::assertSame('en', $setting->getValue());
    }

    private function createUser(string $email, array $roles = ['ROLE_USER']): User
    {
        $user = (new User())
            ->setEmail($email)
            ->setPassword('$2y$10$dummyhashfortestingonly123456789012345678901234567890')
            ->setEnabled(true)
            ->setVerified(true)
            ->setRoles($roles);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function createWorkspace(string $name, ?User $owner = null): Company
    {
        $company = new Company();
        $company->setName($name);
        $company->currency = 'CAD';
        if ($owner instanceof User) {
            $company->addUser($owner);
        }
        $this->em->persist($company);
        $this->em->flush();

        $selector = self::getContainer()->get(CompanySelector::class);
        $selector->switchCompany($company->getId());

        $existingCurrency = $this->em->getRepository(Setting::class)->findOneBy(['key' => 'system/company/currency']);
        if (! $existingCurrency instanceof Setting) {
            $defaultData = self::getContainer()->get(DefaultData::class);
            $defaultData($company, ['currency' => 'CAD']);
        }

        return $company;
    }

    private function loginUserIntoCompany(User $user, Company $company): void
    {
        $this->client->loginUser($user);
        $this->client->request('GET', '/select-company/' . $company->getId());
    }
}
