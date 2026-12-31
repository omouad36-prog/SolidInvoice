<?php

declare(strict_types=1);

namespace SolidInvoice\CoreBundle\Tests\Functional;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\CoreBundle\Entity\Product;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\TaxBundle\Entity\Tax;
use SolidInvoice\UserBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ProductTaxFormHttpTest extends WebTestCase
{
    use EnsureApplicationInstalled;

    public function testQuebecPresetAllowsCreateAndEditProductInBothLanguages(): void
    {
        self::ensureKernelShutdown();
        $browser = self::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = (new User())->setEmail('product-tax-qa@example.invalid')
            ->setPassword('$2y$10$dummyhashfortestingonly123456789012345678901234567890')
            ->setEnabled(true)->setVerified(true)->setRoles(['ROLE_USER']);
        $company = (new Company())->setName('Synthetic taxed product');
        $company->currency = 'CAD';
        $company->activateAnnual(new DateTimeImmutable('now'), 'TEST-PRODUCT-TAX');
        $company->addUser($user);
        $em->persist($user);
        $em->persist($company);
        $em->flush();

        self::getContainer()->get(CompanySelector::class)->reset();
        $browser->loginUser($user);
        $browser->request('GET', '/select-company/' . $company->getId());
        $browser->request('GET', '/locale/fr');
        $browser->request('GET', '/products/add');
        self::assertResponseIsSuccessful();
        $preset = $browser->request('GET', '/tax/rates');
        self::assertResponseIsSuccessful();
        $csrf = $preset->filter('form[action="/tax/rates/presets/canada"] input[name="_token"]')->attr('value');
        $browser->request('POST', '/tax/rates/presets/canada', ['_token' => $csrf, 'preset' => 'QC']);
        self::assertResponseRedirects('/tax/rates');

        $page = $browser->request('GET', '/products/add');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('select[name="product[defaultTax]"]', 'En sus');
        self::assertSelectorTextContains('select[name="product[secondaryTax]"]', '9.975%');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $taxes = $em->getRepository(Tax::class)->findBy(['company' => $company]);
        self::assertCount(2, $taxes);
        $gst = null;
        $qst = null;
        foreach ($taxes as $tax) {
            if ($tax->getRate() === 5.0) { $gst = $tax->getId(); }
            if (abs($tax->getRate() - 9.975) < 0.0001) { $qst = $tax->getId(); }
        }
        self::assertNotNull($gst);
        self::assertNotNull($qst);
        $form = $page->filter('form[name="product"]')->form([
            'product[name]' => 'Synthetic print item',
            'product[sku]' => 'QA-PRODUCT-TAX',
            'product[price]' => '100',
            'product[defaultTax]' => $gst->toBase32(),
            'product[secondaryTax]' => $qst->toBase32(),
            'product[active]' => true,
        ]);
        $browser->submit($form);
        self::assertResponseRedirects('/products');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $product = $em->getRepository(Product::class)->findOneBy(['company' => $company, 'sku' => 'QA-PRODUCT-TAX']);
        self::assertInstanceOf(Product::class, $product);
        self::assertTrue($product->getDefaultTax()->getId()->equals($gst));
        self::assertTrue($product->getSecondaryTax()->getId()->equals($qst));
        $productId = $product->getId();

        $page = $browser->request('GET', '/products/edit/' . $productId);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('select[name="product[defaultTax]"]', 'En sus');
        $browser->request('GET', '/locale/en');
        $browser->request('GET', '/products/add');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('select[name="product[defaultTax]"]', 'Exclusive');
        $page = $browser->request('GET', '/products/edit/' . $productId);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('select[name="product[defaultTax]"]', 'Exclusive');
        self::assertSelectorTextContains('select[name="product[secondaryTax]"]', '9.975%');
        $form = $page->filter('form[name="product"]')->form();
        self::assertSame($gst->toBase32(), $form['product[defaultTax]']->getValue());
        self::assertSame($qst->toBase32(), $form['product[secondaryTax]']->getValue());
        $form['product[name]'] = 'Synthetic print item edited';
        $browser->submit($form);
        self::assertResponseRedirects('/products');
        $saved = self::getContainer()->get(EntityManagerInterface::class)->find(Product::class, $productId);
        self::assertSame('Synthetic print item edited', $saved->getName());
        self::assertTrue($saved->getDefaultTax()->getId()->equals($gst));
        self::assertTrue($saved->getSecondaryTax()->getId()->equals($qst));
    }
}
