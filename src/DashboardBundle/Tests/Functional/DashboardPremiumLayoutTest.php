<?php

declare(strict_types=1);

namespace SolidInvoice\DashboardBundle\Tests\Functional;

use Brick\Math\BigInteger;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Group;
use SolidInvoice\ClientBundle\Test\Factory\ClientFactory;
use SolidInvoice\CoreBundle\Entity\Discount;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\InvoiceBundle\Test\Factory\InvoiceFactory;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use SolidInvoice\PaymentBundle\Test\Factory\PaymentFactory;
use SolidInvoice\PaymentBundle\Test\Factory\PaymentMethodFactory;
use SolidInvoice\QuoteBundle\Enum\QuoteStatus;
use SolidInvoice\QuoteBundle\Test\Factory\QuoteFactory;
use SolidInvoice\UserBundle\Enum\UserSettingType;
use SolidInvoice\UserBundle\Repository\UserSettingRepositoryInterface;
use SolidInvoice\UserBundle\Test\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[Group('functional')]
final class DashboardPremiumLayoutTest extends WebTestCase
{
    use EnsureApplicationInstalled;

    public function testDashboardPreservesRealWidgetsAndNavigation(): void
    {
        $user = UserFactory::createOne(['companies' => [$this->company]]);
        $settings = self::getContainer()->get(UserSettingRepositoryInterface::class);
        $settings->saveSetting($user, UserSettingType::OnboardComplete, 'true');
        $settings->saveSetting($user, UserSettingType::OnboardingChecklistDismissed, 'true');

        $customer = ClientFactory::createOne([
            'company' => $this->company,
            'currencyCode' => 'CAD',
            'name' => 'Synthetic Dashboard Customer',
        ]);
        $discount = static fn (): Discount => new Discount()
            ->setType('percentage')
            ->setValueMoney(BigInteger::zero())
            ->setValuePercentage(0);
        $date = CarbonImmutable::now();
        $paid = InvoiceFactory::createOne([
            'client' => $customer,
            'status' => InvoiceStatus::Paid,
            'total' => BigInteger::of(185000),
            'balance' => BigInteger::zero(),
            'baseTotal' => BigInteger::of(185000),
            'tax' => BigInteger::zero(),
            'discount' => $discount(),
            'invoiceId' => 'DEMO-PAID-001',
        ]);
        InvoiceFactory::createOne([
            'client' => $customer,
            'status' => InvoiceStatus::Overdue,
            'total' => BigInteger::of(205000),
            'balance' => BigInteger::of(205000),
            'baseTotal' => BigInteger::of(205000),
            'tax' => BigInteger::zero(),
            'discount' => $discount(),
            'invoiceId' => 'DEMO-OVERDUE-001',
            'due' => $date->subDays(7),
        ]);
        InvoiceFactory::createOne([
            'client' => $customer,
            'status' => InvoiceStatus::Draft,
            'total' => BigInteger::of(65000),
            'balance' => BigInteger::of(65000),
            'baseTotal' => BigInteger::of(65000),
            'tax' => BigInteger::zero(),
            'discount' => $discount(),
            'invoiceId' => 'DEMO-DRAFT-001',
        ]);
        QuoteFactory::createOne([
            'client' => $customer,
            'company' => $this->company,
            'status' => QuoteStatus::Pending,
            'total' => BigInteger::of(75000),
            'baseTotal' => BigInteger::of(75000),
            'tax' => BigInteger::zero(),
            'discount' => $discount(),
            'quoteId' => 'DEMO-QUOTE-001',
        ]);
        $method = PaymentMethodFactory::createOne(['company' => $this->company]);
        PaymentFactory::createOne([
            'client' => $customer,
            'invoice' => $paid,
            'method' => $method,
            'totalAmount' => 185000,
            'currencyCode' => 'CAD',
            'status' => PaymentStatus::Captured,
            'created' => $date,
            'completed' => $date,
        ]);

        self::ensureKernelShutdown();
        $browser = self::createClient();
        $browser->loginUser($user);
        $crawler = $browser->request('GET', '/dashboard');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.dashboard-page--premium');
        self::assertCount(4, $crawler->filter('.dashboard-command-bar .quick-actions-grid a'));
        self::assertCount(4, $crawler->filter('.dashboard-overview .dashboard-hero-stats .stat-card'));
        self::assertSelectorExists('.dashboard-work-primary .attention-item--danger');
        self::assertSelectorExists('.dashboard-work-primary .attention-section-header');
        self::assertSelectorExists('.dashboard-work-secondary .activity-timeline');
        self::assertSelectorExists('.dashboard-insight-revenue .dashboard-revenue-chart');
        self::assertSelectorExists('.dashboard-insight-distribution .dashboard-donut-chart');
        self::assertSelectorExists('.si-company-switcher');
        self::assertSelectorExists('.si-locale-switcher a[hreflang="fr-CA"]');
        self::assertSelectorExists('.si-locale-switcher a[hreflang="en-CA"]');
        self::assertSelectorExists('a[href="/storefront"]');
        self::assertSelectorExists('a[href="/storefront/requests"]');
        self::assertSelectorTextContains('.dashboard-work-primary', 'DEMO-OVERDUE-001');
        self::assertSelectorTextContains('.dashboard-work-secondary', 'Synthetic Dashboard Customer');
    }
}
