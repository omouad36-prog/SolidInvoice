<?php

declare(strict_types=1);

namespace SolidInvoice\CoreBundle\Tests\Functional;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Company\DefaultData;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\CoreBundle\Entity\Product;
use SolidInvoice\CoreBundle\Entity\Storefront;
use SolidInvoice\CoreBundle\Entity\StorefrontRequest;
use SolidInvoice\CoreBundle\Enum\CompanyAccessStatus;
use SolidInvoice\CoreBundle\Service\ProductImageStorage;
use SolidInvoice\CoreBundle\Service\StorefrontProducts;
use SolidInvoice\CoreBundle\Service\StorefrontLogoProcessor;
use SolidInvoice\CoreBundle\Tests\Service\StorefrontLogoProcessorTest;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\QuoteBundle\Entity\Quote;
use SolidInvoice\QuoteBundle\Enum\QuoteStatus;
use SolidInvoice\SettingsBundle\Entity\Setting;
use SolidInvoice\TaxBundle\Entity\Tax;
use SolidInvoice\TaxBundle\Enum\TaxType;
use SolidInvoice\UserBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class StorefrontHttpTest extends WebTestCase
{
    use EnsureApplicationInstalled;

    public function testPublishedRequestsTenantIsolationAndIdempotentQuoteDraft(): void
    {
        self::ensureKernelShutdown();
        $browser = self::createClient();
        self::getContainer()->get('cache.zfacture_storefront')->clear();
        [$merchant, $company] = $this->workspace('shop-a@example.invalid', 'Synthetic Workshop A');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $tax = (new Tax())->setName('GST')->setRate(5)->setType(TaxType::Exclusive->value);
        $em->persist($tax);
        $item = (new Product())->setName('Published hoodie')->setPrice(1234)->setPurchaseCost(987)->setSize('M')->setColour('Blue')->setDefaultTax($tax);
        $hidden = (new Product())->setName('Private catalogue item')->setPrice(9999);
        $inactive = (new Product())->setName('Inactive catalogue item')->setPrice(5000)->setActive(false);
        $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
        $tmp = tempnam(sys_get_temp_dir(), 'shop-image');
        file_put_contents($tmp, $image);
        $item->setImagePath(self::getContainer()->get(ProductImageStorage::class)->store(new UploadedFile($tmp, 'synthetic.png', 'image/png', null, true), $company->getId()));
        foreach ([$item, $hidden, $inactive] as $product) {
            $em->persist($product);
        }
        $em->flush();
        $itemId = $item->getId()->toBase32();
        $hiddenId = $hidden->getId()->toBase32();
        $inactiveId = $inactive->getId()->toBase32();

        [$other, $otherCompany] = $this->workspace('shop-b@example.invalid', 'Synthetic Workshop B');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $otherItem = (new Product())->setName('Other tenant secret product')->setPrice(7777);
        $em->persist($otherItem);
        $em->flush();
        $otherId = $otherItem->getId()->toBase32();
        self::getContainer()->get(CompanySelector::class)->reset();

        // Public is off by default. Merchant must explicitly opt in.
        $browser->request('GET', '/shop/synthetic-workshop-a');
        self::assertResponseStatusCodeSame(404);
        $browser->request('GET', '/storefront');
        self::assertResponseRedirects();

        $browser->loginUser($merchant);
        $browser->request('GET', '/select-company/' . $company->getId());
        $crawler = $browser->request('GET', '/storefront');
        self::assertResponseIsSuccessful();
        $csrf = $crawler->filter('input[name="_token"]')->attr('value');
        $fields = ['_token' => $csrf, 'slug' => 'synthetic-workshop-a', 'mode' => 'both', 'palette' => 'navy', 'enabled' => '1', 'description' => 'Synthetic public description', 'contact_email' => 'public@example.invalid', 'contact_phone' => '555-0100', 'hours' => 'Mon-Fri 9-5'];
        $browser->request('POST', '/storefront', $fields + ['product_ids' => [$otherId]]);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-storefront-settings-error="invalid"]');
        $browser->request('POST', '/storefront', $fields + ['product_ids' => [$inactiveId]]);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-storefront-settings-error="invalid"]');
        $browser->request('POST', '/storefront', array_replace($fields, ['palette' => 'red;display:none']) + ['product_ids' => [$itemId]]);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-storefront-settings-error="invalid"]');
        $logo = tempnam(sys_get_temp_dir(), 'shop-logo');
        StorefrontLogoProcessorTest::writeNoise($logo, 'image/png', true);
        self::assertGreaterThan(StorefrontLogoProcessor::MAX_OUTPUT_BYTES, filesize($logo));
        $uploadResponse = $browser->request('POST', '/storefront', $fields + ['product_ids' => [$itemId]], ['logo' => new UploadedFile($logo, 'synthetic-logo.png', 'image/png', null, true)]);
        @unlink($logo);
        $uploadError = $uploadResponse->filter('[data-storefront-settings-error]');
        self::assertResponseRedirects('/storefront?saved=1', 303, $uploadError->count() ? 'Logo rejection: ' . $uploadError->attr('data-storefront-settings-error') : '');
        $savedShop = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Storefront::class)->findOneBy(['company' => $company->getId()]);
        self::assertInstanceOf(Storefront::class, $savedShop);
        self::assertSame([$itemId], $savedShop->productIds);
        $normalized = base64_decode($savedShop->logoData, true);
        self::assertIsString($normalized);
        self::assertLessThanOrEqual(StorefrontLogoProcessor::MAX_OUTPUT_BYTES, strlen($normalized));
        $info = getimagesizefromstring($normalized);
        self::assertLessThanOrEqual(StorefrontLogoProcessor::MAX_OUTPUT_DIMENSION, max($info[0], $info[1]));
        self::assertEqualsWithDelta(1600 / 900, $info[0] / $info[1], 0.02);
        $savedLogoData = $savedShop->logoData;
        $savedLogoMime = $savedShop->logoMime;
        self::assertCount(1, self::getContainer()->get(StorefrontProducts::class)->published($savedShop));
        // Invalid replacement (even with a removal checkbox) leaves the saved logo intact.
        $invalid = tempnam(sys_get_temp_dir(), 'shop-invalid-logo');
        file_put_contents($invalid, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $browser->request('POST', '/storefront', $fields + ['product_ids' => [$itemId], 'remove_logo' => '1'], ['logo' => new UploadedFile($invalid, 'invalid.svg', 'image/svg+xml', null, true)]);
        @unlink($invalid);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-storefront-settings-error="logo_unsupported"]');
        $savedShop = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Storefront::class)->findOneBy(['company' => $company->getId()]);
        self::assertSame($savedLogoData, $savedShop->logoData);
        self::assertSame($savedLogoMime, $savedShop->logoMime);

        // A visitor (including a logged-in member) sees only selected active items,
        // and viewing someone else's public slug does not switch merchant sessions.
        self::ensureKernelShutdown();
        $guest = self::createClient([], ['REMOTE_ADDR' => '203.0.113.90']);
        $crawler = $guest->request('GET', '/shop/synthetic-workshop-a?lang=fr');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('html[lang="fr"]');
        self::assertSelectorExists('body[data-palette="navy"]');
        self::assertSelectorExists('img.logo[src^="data:image/"]');
        self::assertSame('data:' . $savedLogoMime . ';base64,' . $savedLogoData, $crawler->filter('img.logo')->attr('src'));
        if (getenv('ZFACTURE_STOREFRONT_FIXTURE') === '1') {
            file_put_contents('build/logs/storefront-fr.html', (string) $guest->getResponse()->getContent());
        }
        self::assertSelectorTextContains('h1', 'Synthetic Workshop A');
        self::assertSelectorTextContains('body', 'Demander ce produit');
        self::assertSelectorNotExists('[data-published-product="' . $hiddenId . '"]');
        self::assertSelectorNotExists('[data-published-product="' . $inactiveId . '"]');
        self::assertSelectorNotExists('[data-published-product="' . $otherId . '"]');
        self::assertStringNotContainsString('Private catalogue item', (string) $guest->getResponse()->getContent());
        self::assertStringNotContainsString('Other tenant secret product', (string) $guest->getResponse()->getContent());
        self::assertStringNotContainsString('9.87', (string) $guest->getResponse()->getContent());
        $crawler = $guest->request('GET', '/shop/synthetic-workshop-a?lang=en');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('html[lang="en"]');
        if (getenv('ZFACTURE_STOREFRONT_FIXTURE') === '1') {
            file_put_contents('build/logs/storefront-en.html', (string) $guest->getResponse()->getContent());
        }
        self::assertSelectorTextContains('body', '$12.34 CAD');
        self::assertSelectorTextContains('body', 'not a reserved appointment');
        $form = $crawler->filter('[data-published-product="' . $itemId . '"] form');
        $token = $form->filter('input[name="_token"]')->attr('value');
        $key = $form->filter('input[name="request_key"]')->attr('value');
        $request = ['_token' => $token, 'request_key' => $key, 'kind' => 'product', 'product_id' => $itemId, 'quantity' => '2', 'name' => 'Synthetic Visitor', 'email' => 'visitor@example.invalid', 'phone' => '555-0101', 'details' => 'Print text', 'price' => '1', 'tax' => '0'];
        $guest->request('POST', '/shop/synthetic-workshop-a?lang=en', array_replace($request, ['_token' => 'bad']));
        self::assertResponseStatusCodeSame(403);
        $guest->request('POST', '/shop/synthetic-workshop-a?lang=en', array_replace($request, ['product_id' => $hiddenId]));
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-storefront-error="invalid"]');
        $guest->request('POST', '/shop/synthetic-workshop-a?lang=en', array_replace($request, ['product_id' => $otherId]));
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-storefront-error="invalid"]');
        $guest->request('POST', '/shop/synthetic-workshop-a?lang=en', $request);
        self::assertResponseRedirects('/shop/synthetic-workshop-a?lang=en&sent=1', 303);
        $guest->request('POST', '/shop/synthetic-workshop-a?lang=en', $request);
        self::assertResponseRedirects('/shop/synthetic-workshop-a?lang=en&sent=1', 303);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $submissions = $em->getRepository(StorefrontRequest::class)->findBy(['company' => $company->getId()]);
        self::assertCount(1, $submissions);
        $submission = $submissions[0];
        $id = $submission->id->toBase32();
        self::assertSame('1234', $submission->productSnapshot['price']);
        self::assertSame(2, $submission->quantity);
        self::assertSame('GST', $submission->productSnapshot['taxes'][0]['name']);
        self::assertSame('new', $submission->status);

        // Rate limit counts attempts per email and survives kernel reboots.
        foreach (range(1, 4) as $attempt) {
            $guest->request('POST', '/shop/synthetic-workshop-a?lang=en', array_replace($request, ['request_key' => bin2hex(random_bytes(16)), 'product_id' => $hiddenId]));
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('[data-storefront-error="' . ($attempt === 4 ? 'rate' : 'invalid') . '"]');
        }

        $crawler = $guest->request('GET', '/shop/synthetic-workshop-a?lang=en');
        $booking = $crawler->filter('#services form');
        $service = ['_token' => $booking->filter('input[name="_token"]')->attr('value'), 'request_key' => $booking->filter('input[name="request_key"]')->attr('value'), 'kind' => 'service', 'name' => 'Service Visitor', 'email' => 'service@example.invalid', 'details' => 'Embroidery consultation', 'preferred_time' => (new DateTimeImmutable('+4 days'))->format('Y-m-d') . 'T10:30'];
        $guest->request('POST', '/shop/synthetic-workshop-a?lang=en', $service);
        self::assertResponseRedirects('/shop/synthetic-workshop-a?lang=en&sent=1', 303);
        $serviceRequest = self::getContainer()->get(EntityManagerInterface::class)->getRepository(StorefrontRequest::class)->findOneBy(['email' => 'service@example.invalid']);
        self::assertSame('new', $serviceRequest->status);
        self::assertSame($service['preferred_time'], $serviceRequest->preferredTime);
        $guest->request('GET', '/shop/synthetic-workshop-a/image/' . $itemId);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/png');
        $guest->request('GET', '/shop/synthetic-workshop-a/image/' . $hiddenId);
        self::assertResponseStatusCodeSame(404);

        // Tenant B cannot inspect A's private inbox even after visiting A's public shop.
        self::ensureKernelShutdown();
        $merchantBrowser = self::createClient();
        $merchantBrowser->loginUser($other);
        $merchantBrowser->request('GET', '/select-company/' . $otherCompany->getId());
        $merchantBrowser->request('GET', '/shop/synthetic-workshop-a?lang=en');
        self::assertResponseIsSuccessful();
        $merchantBrowser->request('GET', '/storefront/requests');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-storefront-request="' . $id . '"]');
        $merchantBrowser->request('POST', '/storefront/requests/' . $id, ['_token' => 'bogus', 'action' => 'draft']);
        self::assertResponseStatusCodeSame(403);

        // Owner explicitly creates a single linked, unsent quote draft.
        $merchantBrowser->loginUser($merchant);
        $merchantBrowser->request('GET', '/select-company/' . $company->getId());
        $crawler = $merchantBrowser->request('GET', '/storefront/requests');
        self::assertResponseIsSuccessful();
        $token = $crawler->filter('[data-storefront-request="' . $id . '"] input[name="_token"]')->first()->attr('value');
        $merchantBrowser->request('POST', '/storefront/requests/' . $id, ['_token' => $token, 'action' => 'draft']);
        self::assertResponseRedirects();
        $location = $merchantBrowser->getResponse()->headers->get('Location');
        self::assertStringContainsString('/quotes/edit/', (string) $location);
        $merchantBrowser->request('POST', '/storefront/requests/' . $id, ['_token' => $token, 'action' => 'draft']);
        self::assertResponseRedirects($location, 303);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $submission = $em->getRepository(StorefrontRequest::class)->findOneBy(['email' => 'visitor@example.invalid']);
        self::assertSame('accepted', $submission->status);
        self::assertNotNull($submission->convertedAt);
        $quote = $submission->quote;
        self::assertInstanceOf(Quote::class, $quote);
        self::assertSame(QuoteStatus::Draft, $quote->getStatus());
        self::assertSame('1234', (string) $quote->getLines()->first()->getPrice());
        self::assertGreaterThan(0, (int) (string) $quote->getTax());
        self::assertSame(1, $em->getRepository(Quote::class)->count(['company' => $company->getId()]));

        // Explicit deletion clears only the public logo, without disabling the shop.
        $settings = $merchantBrowser->request('GET', '/storefront');
        self::assertResponseIsSuccessful();
        $removeToken = $settings->filter('input[name="_token"]')->attr('value');
        $merchantBrowser->request('POST', '/storefront', array_replace($fields, ['_token' => $removeToken]) + ['product_ids' => [$itemId], 'remove_logo' => '1']);
        self::assertResponseRedirects('/storefront?saved=1', 303);
        $merchantBrowser->request('GET', '/shop/synthetic-workshop-a');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('img.logo');

        // Even a valid CSRF token does not authorize another tenant's request.
        $merchantBrowser->loginUser($other);
        $merchantBrowser->request('GET', '/select-company/' . $otherCompany->getId());
        $merchantBrowser->request('POST', '/storefront/requests/' . $id, ['_token' => $token, 'action' => 'draft']);
        self::assertSame(404, $merchantBrowser->getResponse()->getStatusCode());

        // Public storefront disappears when the company is pending or suspended.
        self::getContainer()->get(CompanySelector::class)->reset();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $storedCompany = $em->find(Company::class, $company->getId());
        $storedCompany->setAccessStatus(CompanyAccessStatus::Suspended);
        $em->flush();
        $merchantBrowser->request('GET', '/shop/synthetic-workshop-a');
        self::assertResponseStatusCodeSame(404);
        self::getContainer()->get(CompanySelector::class)->reset();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $storedCompany = $em->find(Company::class, $company->getId());
        $storedCompany->setAccessStatus(CompanyAccessStatus::Pending);
        $em->flush();
        $merchantBrowser->request('GET', '/shop/synthetic-workshop-a');
        self::assertResponseStatusCodeSame(404);
    }

    public function testIndependentLockedDraftConversionPreservesExactTaxSnapshotAndOpensEditor(): void
    {
        self::ensureKernelShutdown();
        $browser = self::createClient();
        [$merchant, $company] = $this->workspace('independent-draft-merchant@example.invalid', 'Independent Draft Merchant');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $tax = (new Tax())->setName('GST')->setRate(5)->setType(TaxType::Exclusive->value);
        $em->persist($tax);
        $product = (new Product())->setName('Snapshot item')->setPrice(1234)->setDefaultTax($tax);
        $em->persist($product);
        $em->flush();
        $shop = new Storefront($company);
        $shop->slug = 'independent-draft-shop';
        $shop->enabled = true;
        $shop->productIds = [$product->getId()->toBase32()];
        $em->persist($shop);
        $submission = new StorefrontRequest($shop, bin2hex(random_bytes(16)), 'product', 'Independent Visitor', 'independent-visitor@example.invalid');
        $submission->quantity = 2;
        $submission->productSnapshot = self::getContainer()->get(StorefrontProducts::class)->snapshot($product, $shop);
        $em->persist($submission);
        $em->flush();
        $submissionId = $submission->id->toBase32();

        // Change the catalogue after the request; the draft must still use the
        // explicit previously recorded price and tax basis.
        $product->setPrice(9999);
        $tax->setRate(12);
        $em->flush();

        self::getContainer()->get(CompanySelector::class)->reset();
        $browser->loginUser($merchant);
        $browser->request('GET', '/select-company/' . $company->getId());
        $crawler = $browser->request('GET', '/storefront/requests');
        self::assertResponseIsSuccessful();
        $csrf = $crawler->filter('[data-storefront-request="' . $submissionId . '"] input[name="_token"]')->first()->attr('value');
        $route = '/storefront/requests/' . $submissionId;
        $browser->request('POST', $route, ['_token' => $csrf, 'action' => 'draft']);
        self::assertResponseRedirects();
        $location = $browser->getResponse()->headers->get('Location');
        self::assertStringContainsString('/quotes/edit/', (string) $location);
        $browser->request('GET', $location);
        self::assertResponseIsSuccessful();
        $browser->request('POST', $route, ['_token' => $csrf, 'action' => 'draft']);
        self::assertResponseRedirects($location, 303);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $request = $em->getRepository(StorefrontRequest::class)->findOneBy(['email' => 'independent-visitor@example.invalid']);
        $quote = $request->quote;
        self::assertInstanceOf(Quote::class, $quote);
        self::assertSame(QuoteStatus::Draft, $quote->getStatus());
        self::assertSame('CAD', $quote->getCurrency()->getCode());
        self::assertSame('1234', (string) $quote->getLines()->first()->getPrice());
        self::assertSame(0, $quote->getBaseTotal()->compareTo(2468));
        self::assertSame(0, $quote->getTax()->compareTo(123));
        self::assertSame(0, $quote->getTotal()->compareTo(2591));
        self::assertSame(1, $em->getRepository(Quote::class)->count(['company' => $company->getId()]));

        // The real export archive must include both converted and unconverted
        // guest submissions, and the tenant's storefront settings.
        $ownShop = $request->storefront;
        $unconverted = new StorefrontRequest($ownShop, 'private-request-nonce-123', 'service', 'Not converted', 'unconverted@example.invalid');
        $unconverted->details = 'Synthetic service request';
        $em->persist($unconverted);
        $em->flush();
        [, $foreignCompany] = $this->workspace('export-other@example.invalid', 'Export Other Merchant');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $foreignShop = new Storefront($foreignCompany);
        $foreignShop->slug = 'foreign-export-secret';
        $em->persist($foreignShop);
        $foreignRequest = new StorefrontRequest($foreignShop, bin2hex(random_bytes(16)), 'service', 'Foreign private guest', 'foreign-export@example.invalid');
        $em->persist($foreignRequest);
        $em->flush();

        $selector = self::getContainer()->get(CompanySelector::class);
        $selector->switchCompany($company->getId());
        $exportCompany = $em->find(Company::class, $company->getId());
        $job = (new \SolidInvoice\CoreBundle\Entity\ExportJob($merchant->getId(), \SolidInvoice\CoreBundle\Export\Enum\ExportFormat::Json))->setCompany($exportCompany);
        $exporter = self::getContainer()->get(\SolidInvoice\CoreBundle\Export\CompanyExporter::class);
        $archive = self::getContainer()->getParameter('kernel.project_dir') . '/' . $exporter->export($job);
        $zip = new \ZipArchive();
        try {
            self::assertTrue($zip->open($archive));
            $storefronts = $zip->getFromName('storefronts.json');
            $requests = $zip->getFromName('storefront_requests.json');
            self::assertIsString($storefronts, 'Storefront settings omitted; converted request present=' . (int) str_contains((string) $requests, 'independent-visitor@example.invalid') . ', unconverted request present=' . (int) str_contains((string) $requests, 'unconverted@example.invalid'));
            self::assertIsString($requests, 'Storefront requests must exist in full export.');
            self::assertStringContainsString('independent-draft-shop', $storefronts);
            self::assertStringContainsString('independent-visitor@example.invalid', $requests);
            self::assertStringContainsString('unconverted@example.invalid', $requests);
            self::assertStringNotContainsString('private-request-nonce-123', $requests);
            self::assertCount(1, json_decode($storefronts, true, flags: JSON_THROW_ON_ERROR));
            self::assertCount(2, json_decode($requests, true, flags: JSON_THROW_ON_ERROR));
            for ($index = 0; $index < $zip->numFiles; ++$index) {
                $body = $zip->getFromIndex($index);
                self::assertIsString($body);
                self::assertStringNotContainsString('foreign-export-secret', $body);
                self::assertStringNotContainsString('foreign-export@example.invalid', $body);
                self::assertStringNotContainsString('SYNTHETIC-STOREFRONT', $body);
                self::assertStringNotContainsString(hash('sha256', 'synthetic-storefront'), $body);
            }
            self::assertFalse($zip->locateName('companies.json'));
        } finally {
            $zip->close();
            @unlink($archive);
        }

        // Explicit deletion clears only the public logo, without disabling the shop.
        $settings = $merchantBrowser->request('GET', '/storefront');
        self::assertResponseIsSuccessful();
        $removeToken = $settings->filter('input[name="_token"]')->attr('value');
        $merchantBrowser->request('POST', '/storefront', array_replace($fields, ['_token' => $removeToken]) + ['product_ids' => [$itemId], 'remove_logo' => '1']);
        self::assertResponseRedirects('/storefront?saved=1', 303);
        $merchantBrowser->request('GET', '/shop/synthetic-workshop-a');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('img.logo');

        // Even a valid CSRF token does not authorize another tenant's request.
        $merchantBrowser->loginUser($other);
        $merchantBrowser->request('GET', '/select-company/' . $otherCompany->getId());
        $merchantBrowser->request('POST', '/storefront/requests/' . $id, ['_token' => $token, 'action' => 'draft']);
        self::assertSame(404, $merchantBrowser->getResponse()->getStatusCode());

        // Public storefront disappears when the company is pending or suspended.
        self::getContainer()->get(CompanySelector::class)->reset();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $storedCompany = $em->find(Company::class, $company->getId());
        $storedCompany->setAccessStatus(CompanyAccessStatus::Suspended);
        $em->flush();
        $merchantBrowser->request('GET', '/shop/synthetic-workshop-a');
        self::assertResponseStatusCodeSame(404);
        self::getContainer()->get(CompanySelector::class)->reset();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $storedCompany = $em->find(Company::class, $company->getId());
        $storedCompany->setAccessStatus(CompanyAccessStatus::Pending);
        $em->flush();
        $merchantBrowser->request('GET', '/shop/synthetic-workshop-a');
        self::assertResponseStatusCodeSame(404);
    }

    public function testLargeCatalogueSearchCategoryPaginationAndPublicRequest(): void
    {
        self::ensureKernelShutdown();
        $browser = self::createClient([], ['REMOTE_ADDR' => '203.0.113.91']);
        self::getContainer()->get('cache.zfacture_storefront')->clear();
        [, $company] = $this->workspace('catalogue-owner@example.invalid', 'Synthetic Catalogue');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $items = [];
        foreach (range(1, 30) as $number) {
            $item = (new Product())->setName(sprintf('Catalogue demo %02d', $number))
                ->setCategory($number <= 25 ? 'Clothing' : 'Home')
                ->setDescription($number === 4 ? 'Individual search needle' : 'Synthetic catalogue item')
                ->setSize($number === 25 ? 'XL special' : 'M')
                ->setPrice(1999);
            $em->persist($item);
            $items[] = $item;
        }
        $hidden = (new Product())->setName('Unpublished hidden item')->setCategory('Private category')->setPrice(100);
        $inactive = (new Product())->setName('Inactive item')->setCategory('Inactive category')->setPrice(100)->setActive(false);
        $em->persist($hidden);
        $em->persist($inactive);
        $em->flush();
        $ids = array_map(static fn (Product $item): string => $item->getId()->toBase32(), $items);
        $hiddenId = $hidden->getId()->toBase32();
        $inactiveId = $inactive->getId()->toBase32();
        $shop = new Storefront($company);
        $shop->slug = 'synthetic-large-catalogue';
        $shop->enabled = true;
        // Stale selected IDs must never appear if the item is now inactive.
        $shop->productIds = [...$ids, $inactiveId];
        $em->persist($shop);
        $em->flush();

        [, $foreignCompany] = $this->workspace('catalogue-other@example.invalid', 'Other Catalogue');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $foreign = (new Product())->setName('Foreign item')->setCategory('Foreign category')->setPrice(100);
        $em->persist($foreign);
        $em->flush();
        $foreignId = $foreign->getId()->toBase32();
        self::getContainer()->get(CompanySelector::class)->reset();
        // Exercise defence in depth even if legacy or damaged data contains a foreign ULID.
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $shop = $em->getRepository(Storefront::class)->findOneBy(['slug' => 'synthetic-large-catalogue']);
        self::assertInstanceOf(Storefront::class, $shop);
        $shop->productIds[] = $foreignId;
        $em->flush();

        $route = '/shop/synthetic-large-catalogue';
        foreach (['fr', 'en'] as $locale) {
            $crawler = $browser->request('GET', $route . '?lang=' . $locale);
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('html[lang="' . $locale . '"]');
            self::assertSelectorExists('[data-catalogue-results="30"]');
            self::assertCount(24, $crawler->filter('[data-published-product]'));
            self::assertSelectorExists('option[value="Clothing"]');
            self::assertSelectorExists('option[value="Home"]');
            foreach (['Private category', 'Inactive category', 'Foreign category'] as $secretCategory) {
                self::assertStringNotContainsString($secretCategory, (string) $browser->getResponse()->getContent());
            }
            foreach ([$hiddenId, $inactiveId, $foreignId, $ids[24]] as $excluded) {
                self::assertSelectorNotExists('[data-published-product="' . $excluded . '"]');
            }
            self::assertSelectorExists('a[rel="next"]');
            self::assertSelectorNotExists('a[rel="prev"]');
            if (getenv('ZFACTURE_STOREFRONT_FIXTURE') === '1') {
                file_put_contents('build/logs/storefront-catalogue-' . $locale . '.html', (string) $browser->getResponse()->getContent());
            }
        }

        $filteredRoute = $route . '?lang=en&q=CATALOGUE+DEMO&category=Clothing&page=2';
        $crawler = $browser->request('GET', $filteredRoute);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-catalogue-results="25"]');
        self::assertCount(1, $crawler->filter('[data-published-product]'));
        self::assertSelectorExists('[data-published-product="' . $ids[24] . '"]');
        self::assertSelectorExists('option[value="Clothing"][selected]');
        self::assertSelectorExists('a[rel="prev"]');
        self::assertSelectorNotExists('a[rel="next"]');
        parse_str((string) parse_url($crawler->filter('.language a[lang="fr"]')->attr('href'), PHP_URL_QUERY), $query);
        self::assertSame('fr', $query['lang']);
        self::assertSame('CATALOGUE DEMO', $query['q']);
        self::assertSame('Clothing', $query['category']);
        self::assertSame('2', $query['page']);

        $form = $crawler->filter('[data-published-product="' . $ids[24] . '"] form');
        $request = [
            '_token' => $form->filter('input[name="_token"]')->attr('value'),
            'request_key' => $form->filter('input[name="request_key"]')->attr('value'),
            'kind' => 'product', 'product_id' => $ids[24], 'quantity' => '2',
            'name' => 'Catalogue Visitor', 'email' => 'catalogue-visitor@example.invalid',
        ];
        $browser->request('POST', $filteredRoute, array_replace($request, ['quantity' => '0']));
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-storefront-error="invalid"]');
        self::assertSelectorExists('[data-published-product="' . $ids[24] . '"] details[open]');
        $browser->request('POST', $filteredRoute, $request);
        self::assertResponseRedirects();
        $redirect = $browser->getResponse()->headers->get('Location');
        parse_str((string) parse_url($redirect, PHP_URL_QUERY), $query);
        self::assertSame('1', $query['sent']);
        self::assertSame('2', $query['page']);
        self::assertSame('Clothing', $query['category']);
        $browser->request('POST', $filteredRoute, $request);
        self::assertResponseRedirects($redirect, 303);
        $browser->request('GET', $redirect);
        self::assertSelectorExists('[data-storefront-received]');
        self::assertSelectorExists('[data-published-product="' . $ids[24] . '"]');

        // Literal case-insensitive search covers descriptions and variants.
        $crawler = $browser->request('GET', $route . '?q=NEEDLE&lang=en');
        self::assertSelectorExists('[data-catalogue-results="1"]');
        self::assertSelectorExists('[data-published-product="' . $ids[3] . '"]');
        $crawler = $browser->request('GET', $route . '?q=xl+special');
        self::assertSelectorExists('[data-catalogue-results="1"]');
        self::assertSelectorExists('[data-published-product="' . $ids[24] . '"]');
        foreach (['Private+category', 'Foreign+category', '%25', 'missing+item'] as $search) {
            $crawler = $browser->request('GET', $route . '?q=' . $search);
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('[data-catalogue-results="0"]');
            self::assertCount(0, $crawler->filter('[data-published-product]'));
        }
        $crawler = $browser->request('GET', $route . '?category=Foreign+category&page=999999');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('option[value="Foreign category"]');
        self::assertCount(6, $crawler->filter('[data-published-product]'));
        $browser->request('GET', $route . '?q%5B%5D=x&page%5B%5D=x&category%5B%5D=x');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-catalogue-results="30"]');
        foreach ([$hiddenId, $inactiveId, $foreignId] as $privateId) {
            $browser->request('GET', $route . '/image/' . $privateId);
            self::assertResponseStatusCodeSame(404);
        }

        // The successful request remains tenant-owned and idempotent.
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $requests = $em->getRepository(StorefrontRequest::class)->findBy(['company' => $company->getId(), 'email' => 'catalogue-visitor@example.invalid']);
        self::assertCount(1, $requests);
        self::assertSame('1999', $requests[0]->productSnapshot['price']);
        self::assertSame($ids[24], $requests[0]->productSnapshot['id']);
        self::assertSame(2, $requests[0]->quantity);
    }

    /** @return array{User,Company} */
    private function workspace(string $email, string $name): array
    {
        $selector = self::getContainer()->get(CompanySelector::class);
        $selector->reset();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = (new User())->setEmail($email)->setPassword('synthetic-hash')->setEnabled(true)->setVerified(true)->setRoles(['ROLE_USER']);
        $company = (new Company())->setName($name);
        $company->currency = 'CAD';
        $company->activateAnnual(new DateTimeImmutable('now'), 'SYNTHETIC-STOREFRONT');
        $company->addUser($user);
        $em->persist($user);
        $em->persist($company);
        $em->flush();
        $selector->switchCompany($company->getId());
        if (! $em->getRepository(Setting::class)->findOneBy(['key' => 'system/company/currency'])) {
            (self::getContainer()->get(DefaultData::class))($company, ['currency' => 'CAD']);
        }

        return [$user, $company];
    }
}
