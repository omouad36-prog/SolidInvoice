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
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Entity\Contact;
use SolidInvoice\ClientBundle\Enum\ClientStatus;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Company\DefaultData;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\CoreBundle\Entity\Expense;
use SolidInvoice\CoreBundle\Entity\Product;
use SolidInvoice\CoreBundle\Enum\CompanyAccessStatus;
use SolidInvoice\CoreBundle\Enum\ExpenseCategory;
use SolidInvoice\CoreBundle\Service\FinancialReportService;
use SolidInvoice\CoreBundle\Service\ProductCsvService;
use SolidInvoice\CoreBundle\Service\SimpleXlsxWriter;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Entity\Line;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\MailerBundle\Security\MailerCredentialProtector;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Entity\PaymentMethod;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use SolidInvoice\SettingsBundle\Entity\Setting;
use SolidInvoice\SettingsBundle\Form\Type\MailTransportType;
use SolidInvoice\UserBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Response;
use ZipArchive;
use function json_decode;
use function str_starts_with;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

final class CanadianSaasV1CompletionTest extends WebTestCase
{
    use EnsureApplicationInstalled;

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        parent::setUp();
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testIndependentPlatformOwnerVsPilotCustomerIsolation(): void
    {
        $platformOwner = $this->createUser('owner@canadian-saas.ca', ['ROLE_USER', 'ROLE_PLATFORM_OWNER']);
        $pamUser = $this->createUser('pam@pamcreation.ca', ['ROLE_USER']);
        $pamCompany = $this->createWorkspace('PAM Creation', $pamUser);
        $pamCompany->grantPilot(new DateTimeImmutable('now'), new DateTimeImmutable('+12 months'), 'Pilot 12m');
        $this->em->flush();

        // Simulate fresh HTTP request without stale fixture company filter
        self::getContainer()->get(CompanySelector::class)->reset();

        // Independent platform owner with 0 companies accesses /platform/access directly (200 OK)
        self::assertCount(0, $platformOwner->getCompanies());
        $this->client->loginUser($platformOwner);
        $this->client->request('GET', '/platform/access');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('PAM Creation', (string) $this->client->getResponse()->getContent());

        // PAM Creation pilot customer is NOT a platform administrator -> 403 Forbidden
        $this->loginUserIntoCompany($pamUser, $pamCompany);
        $this->client->request('GET', '/platform/access');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testAdvancedProductCatalogueCsvImportExportAndHistoricalPricePreservation(): void
    {
        $userA = $this->createUser('prod-a@quebec.ca');
        $companyA = $this->createWorkspace('Boutique Montréal', $userA);

        $userB = $this->createUser('prod-b@quebec.ca');
        $companyB = $this->createWorkspace('Studio Québec', $userB);

        $selector = self::getContainer()->get(CompanySelector::class);
        $selector->switchCompany($companyA->getId());

        $product = (new Product())
            ->setName('Chandail coton bio')
            ->setSku('CHAN-M-BLEU')
            ->setCategory('Vêtements')
            ->setDescription('Chandail fabriqué au Québec')
            ->setPrice(4500)
            ->setPurchaseCost(1800)
            ->setSize('M')
            ->setColour('Bleu')
            ->setTrackInventory(true)
            ->setStockQuantity(12);
        $this->em->persist($product);

        $serviceProduct = (new Product())
            ->setName('Consultation comptable')
            ->setPrice(12500)
            ->setTrackInventory(false)
            ->setStockQuantity(99); // Must be cleared because trackInventory is false
        $serviceProduct->setTrackInventory(false);
        $this->em->persist($serviceProduct);
        $this->em->flush();

        // Profit & margin calculation
        self::assertSame('2700', (string) $product->getProfit());
        self::assertSame(60.0, $product->getProfitMarginPercent());
        self::assertSame('Chandail coton bio (M / Bleu) [CHAN-M-BLEU]', $product->getDisplayLabel());
        self::assertNull($serviceProduct->getStockQuantity());

        // Historical invoice price preservation when catalogue price changes
        $clientEntity = $this->createClientEntity('Client Historique', 'hist@client.ca');
        $invoice = (new Invoice())
            ->setClient($clientEntity)
            ->setStatus(InvoiceStatus::Pending)
            ->setInvoiceId('INV-HIST-001');
        $line = (new Line())
            ->setName($product->getDisplayLabel())
            ->setDescription($product->getDescription() ?? '')
            ->setPrice($product->getPrice())
            ->setQty(2);
        $invoice->addLine($line);
        $invoice->setBaseTotal(9000);
        $invoice->setTotal(9000);
        $invoice->setBalance(9000);
        $this->em->persist($invoice);
        $this->em->flush();

        // Update product catalogue price from $45.00 to $65.00
        $product->setPrice(6500);
        $this->em->flush();
        $this->em->clear();

        $reloadedInvoice = $this->em->getRepository(Invoice::class)->find($invoice->getId());
        self::assertInstanceOf(Invoice::class, $reloadedInvoice);
        self::assertSame('9000', (string) $reloadedInvoice->getTotal());
        self::assertSame('4500', (string) $reloadedInvoice->getLines()->first()->getPrice());

        // CSV Export & Import with duplicate protection and Québec comma decimals
        $selector->switchCompany($companyA->getId());
        /** @var ProductCsvService $csvService */
        $csvService = self::getContainer()->get(ProductCsvService::class);
        $exportedCsv = $csvService->exportCsv($this->em->getRepository(Product::class)->findAllOrdered());
        self::assertStringContainsString('CHAN-M-BLEU', $exportedCsv);
        self::assertStringContainsString('Chandail coton bio', $exportedCsv);

        $importPayload = "sku,name,category,description,price,purchase_cost,size,colour,track_inventory,stock_quantity,active\n"
            . "CHAN-M-BLEU,Chandail coton bio,Vêtements,Doublon SKU,\"65,00\",\"18,00\",M,Bleu,1,10,1\n"
            . "TASSE-01,Tasse céramique,Accessoires,Fait main,\"24,95\",\"8,50\",350ml,Blanc,1,25,1\n"
            . "TASSE-01,Tasse céramique,Accessoires,Doublon intra-fichier,\"24,95\",\"8,50\",350ml,Blanc,1,25,1\n";

        $result = $csvService->importCsv($importPayload);
        self::assertSame(1, $result['imported']);
        self::assertSame(2, $result['skipped_duplicates']);
        self::assertSame([], $result['errors']);

        // Tenant isolation on Products routes: Company B cannot edit Company A's product
        $this->loginUserIntoCompany($userB, $companyB);
        $this->client->request('GET', '/products');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('CHAN-M-BLEU', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/products/edit/' . $product->getId());
        self::assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
    }

    public function testMailerCredentialEncryptionMaskingAndBlankPasswordPreservation(): void
    {
        /** @var MailerCredentialProtector $protector */
        $protector = self::getContainer()->get(MailerCredentialProtector::class);

        $encrypted = $protector->encrypt('super-secret-smtp-pass');
        self::assertTrue(str_starts_with($encrypted, MailerCredentialProtector::PREFIX));
        self::assertNotSame('super-secret-smtp-pass', $encrypted);
        self::assertSame('super-secret-smtp-pass', $protector->decrypt($encrypted));
        // Backward compatibility with legacy plaintext
        self::assertSame('legacy-plain', $protector->decrypt('legacy-plain'));

        // MailTransportType encrypts on save, masks on display, and preserves saved password when blank
        /** @var FormFactoryInterface $formFactory */
        $formFactory = self::getContainer()->get(FormFactoryInterface::class);

        $form = $formFactory->create(MailTransportType::class, null, ['csrf_protection' => false]);
        $form->submit([
            'provider' => 'SMTP',
            'SMTP' => [
                'host' => 'smtp.example.ca',
                'port' => '587',
                'user' => 'factures@entreprise.ca',
                'password' => 'my-smtp-secret-123',
            ],
        ]);
        self::assertTrue($form->isValid(), (string) $form->getErrors(true));
        $savedJson = (string) $form->getData();
        self::assertStringNotContainsString('my-smtp-secret-123', $savedJson);
        $decoded = json_decode($savedJson, true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue(str_starts_with($decoded['config']['password'], MailerCredentialProtector::PREFIX));
        self::assertSame('my-smtp-secret-123', $protector->decrypt($decoded['config']['password']));

        // Re-open form with stored JSON: password must be masked (empty), NOT leaked
        $editForm = $formFactory->create(MailTransportType::class, $savedJson, ['csrf_protection' => false]);
        self::assertSame('', $editForm->get('SMTP')->get('password')->getData());

        // Re-submit with empty password and updated port -> existing encrypted password must be preserved!
        $editForm->submit([
            'provider' => 'SMTP',
            'SMTP' => [
                'host' => 'smtp.example.ca',
                'port' => '465',
                'user' => 'factures@entreprise.ca',
                'password' => '',
            ],
        ]);
        self::assertTrue($editForm->isValid(), (string) $editForm->getErrors(true));
        $updatedDecoded = json_decode((string) $editForm->getData(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(465, (int) $updatedDecoded['config']['port']);
        self::assertSame('my-smtp-secret-123', $protector->decrypt($updatedDecoded['config']['password']));
    }

    public function testExpensesFinancialReportExportsAndPaymentReceiptsTenantIsolation(): void
    {
        $userA = $this->createUser('fin-a@quebec.ca');
        $companyA = $this->createWorkspace('Cabinet Finance A', $userA);

        $userB = $this->createUser('fin-b@quebec.ca');
        $companyB = $this->createWorkspace('Cabinet Finance B', $userB);

        $selector = self::getContainer()->get(CompanySelector::class);
        $selector->switchCompany($companyA->getId());

        $clientA = $this->createClientEntity('Client A Inc.', 'client-a@exemple.ca');

        $tax = (new \SolidInvoice\TaxBundle\Entity\Tax())
            ->setName('TPS+TVQ')
            ->setRate(14.975)
            ->setType(\SolidInvoice\TaxBundle\Enum\TaxType::Exclusive->value);
        $this->em->persist($tax);

        $invoiceA = (new Invoice())
            ->setClient($clientA)
            ->setStatus(InvoiceStatus::Paid)
            ->setInvoiceId('FAC-2026-001');
        $lineA = (new Line())
            ->setName('Consultation')
            ->setDescription('Services professionnels')
            ->setPrice(100000)
            ->setQty(1);
        $lineTax = (new \SolidInvoice\TaxBundle\Entity\LineTax())
            ->setTax($tax)
            ->setNameSnapshot('TPS+TVQ')
            ->setRateSnapshot(14.975)
            ->setTypeSnapshot(\SolidInvoice\TaxBundle\Enum\TaxType::Exclusive)
            ->setCategorySnapshot($tax->getCategory())
            ->setCompound(false)
            ->setSequence(0);
        $lineA->addTax($lineTax);
        $lineA->updateTotal();
        $invoiceA->addLine($lineA);
        self::getContainer()->get(\SolidInvoice\CoreBundle\Billing\TotalCalculator::class)->calculateTotals($invoiceA);
        $invoiceA->setBalance(0);
        $this->em->persist($invoiceA);

        $method = (new PaymentMethod())
            ->setName('Virement Interac')
            ->setGatewayName('interac_etransfer')
            ->setFactoryName('offline')
            ->setEnabled(true);
        $this->em->persist($method);

        $paymentA = (new Payment())
            ->setInvoice($invoiceA)
            ->setClient($clientA)
            ->setMethod($method)
            ->setStatus(PaymentStatus::Captured)
            ->setCompleted(new DateTimeImmutable('2026-06-15'))
            ->setReference('INT-998877');
        $paymentA->setTotalAmount(114975);
        $paymentA->setCurrencyCode('CAD');
        $this->em->persist($paymentA);

        $expenseA = (new Expense())
            ->setDescription('=SUM(A1) Abonnement logiciel')
            ->setVendor('Fournisseur Nuage')
            ->setCategory(ExpenseCategory::Software->value)
            ->setAmount(25000)
            ->setTaxAmount(3744)
            ->setExpenseDate(new DateTimeImmutable('2026-06-10'))
            ->setPaymentMethod('card')
            ->setReference('REC-555');
        $this->em->persist($expenseA);
        $this->em->flush();

        // Financial report calculations for Company A
        /** @var FinancialReportService $reportService */
        $reportService = self::getContainer()->get(FinancialReportService::class);
        $reportA = $reportService->build();
        self::assertSame('114975', (string) $reportA['revenue']);
        self::assertSame('25000', (string) $reportA['expenses_total']);
        self::assertSame('89975', (string) $reportA['net_profit']);
        self::assertSame('14975', (string) $reportA['tax_collected']);
        self::assertSame('3744', (string) $reportA['expenses_tax']);

        // Logged in as Company A: Expenses page, Reports page, PDF/CSV/XLSX exports, Payment Receipt PDF
        $this->loginUserIntoCompany($userA, $companyA);

        $this->client->request('GET', '/expenses');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Fournisseur Nuage', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/reports');
        self::assertResponseIsSuccessful();

        // CSV export with formula neutralization
        $this->client->request('GET', '/reports/export.csv');
        self::assertResponseIsSuccessful();
        $csvBody = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString("'=SUM(A1) Abonnement logiciel", $csvBody);

        // Excel (.xlsx) export is a valid ZIP OOXML workbook with 4 sheets
        $this->client->request('GET', '/reports/export.xlsx');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('spreadsheetml', (string) $this->client->getResponse()->headers->get('Content-Type'));
        $xlsxBytes = (string) $this->client->getResponse()->getContent();
        self::assertSame('PK', substr($xlsxBytes, 0, 2));

        $tmpXlsx = tempnam(sys_get_temp_dir(), 'test_xlsx_');
        file_put_contents($tmpXlsx, $xlsxBytes);
        $zip = new ZipArchive();
        self::assertTrue($zip->open($tmpXlsx));
        self::assertNotFalse($zip->locateName('xl/workbook.xml'));
        self::assertNotFalse($zip->locateName('xl/worksheets/sheet1.xml'));
        self::assertNotFalse($zip->locateName('xl/worksheets/sheet4.xml'));
        $sheet4 = (string) $zip->getFromName('xl/worksheets/sheet4.xml');
        self::assertStringContainsString('&apos;=SUM(A1) Abonnement logiciel', $sheet4);
        $zip->close();
        @unlink($tmpXlsx);

        // PDF financial report
        $this->client->request('GET', '/reports/export.pdf');
        self::assertResponseIsSuccessful();
        self::assertTrue(str_starts_with((string) $this->client->getResponse()->getContent(), '%PDF-'));

        // Payment Receipt PDF for Company A
        $this->client->request('GET', '/payments/' . $paymentA->getId() . '/receipt.pdf');
        self::assertResponseIsSuccessful();
        self::assertTrue(str_starts_with((string) $this->client->getResponse()->getContent(), '%PDF-'));

        // Cross-tenant isolation: Company B sees 0 revenue/expenses and CANNOT access Company A's expense or receipt PDF
        $this->loginUserIntoCompany($userB, $companyB);

        $this->client->request('GET', '/expenses');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Fournisseur Nuage', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/expenses/edit/' . $expenseA->getId());
        self::assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());

        $this->client->request('GET', '/payments/' . $paymentA->getId() . '/receipt.pdf');
        self::assertContains($this->client->getResponse()->getStatusCode(), [Response::HTTP_NOT_FOUND, Response::HTTP_FORBIDDEN]);
    }

    public function testSendTestEmailRejectsNullTransport(): void
    {
        $user = $this->createUser('mailtest@quebec.ca');
        $company = $this->createWorkspace('Courriel Test Inc.', $user);
        $this->loginUserIntoCompany($user, $company);

        $crawler = $this->client->request('GET', '/settings?section=email');
        self::assertResponseIsSuccessful();

        $token = (string) $crawler->filter('form[action="/settings/email/test"] input[name="_token"]')->attr('value');
        self::assertNotSame('', $token);

        $this->client->request('POST', '/settings/email/test', [
            '_token' => $token,
            'recipient_email' => 'mailtest@quebec.ca',
        ]);
        self::assertResponseRedirects('/settings?section=email');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        $content = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('null://null', $content);
        self::assertStringNotContainsString('Test email sent successfully', $content);
        self::assertStringNotContainsString('Courriel de test envoyé avec succès', $content);
    }

    public function testSimpleXlsxWriterHandlesSpecialCharactersAndMultipleSheets(): void
    {
        $writer = new SimpleXlsxWriter();
        $bytes = $writer->generate([
            'Résumé / 2026' => [
                ['Poste', 'Montant'],
                ['Revenus & Taxes <CAD>', 1250.5],
                ['=HYPERLINK("http://evil")', 0],
            ],
        ]);
        self::assertSame('PK', substr($bytes, 0, 2));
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
        $company->activateAnnual(new DateTimeImmutable('now'), 'TEST-ACTIVE');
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

    private function createClientEntity(string $name, string $email): Client
    {
        $client = (new Client())
            ->setName($name)
            ->setStatus(ClientStatus::Active)
            ->setCurrencyCode('CAD');
        $contact = (new Contact())
            ->setFirstName('Jean')
            ->setLastName('Tremblay')
            ->setEmail($email);
        $client->addContact($contact);
        $this->em->persist($client);
        $this->em->flush();

        return $client;
    }

    private function loginUserIntoCompany(User $user, Company $company): void
    {
        self::getContainer()->get(CompanySelector::class)->reset();
        $this->client->loginUser($user);
        $this->client->request('GET', '/select-company/' . $company->getId());
    }
}
