<?php

declare(strict_types=1);

namespace SolidInvoice\DashboardBundle\Command;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\CoreBundle\Entity\Discount;
use SolidInvoice\CoreBundle\Entity\Expense;
use SolidInvoice\CronBundle\Enum\ScheduleEndType;
use SolidInvoice\CronBundle\Enum\ScheduleRecurringType;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Entity\Line as InvoiceLine;
use SolidInvoice\InvoiceBundle\Entity\RecurringInvoiceLine;
use SolidInvoice\InvoiceBundle\Entity\RecurringInvoice;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\InvoiceBundle\Enum\RecurringInvoiceStatus;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Entity\PaymentMethod;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use SolidInvoice\QuoteBundle\Entity\Quote;
use SolidInvoice\QuoteBundle\Entity\Line as QuoteLine;
use SolidInvoice\QuoteBundle\Enum\QuoteStatus;
use SolidInvoice\UserBundle\Enum\UserSettingType;
use SolidInvoice\UserBundle\Repository\UserSettingRepositoryInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'zfacture:qa-dashboard-fixtures', description: 'Capture synthetic dashboard data in disposable CI only.')]
final class QaDashboardFixtureCommand extends Command
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly CompanySelector $selector, private readonly UserSettingRepositoryInterface $userSettings)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // This helper exists on the isolated QA branch only, not the release.
        // It must never run against staging or a live database.
        if (getenv('GITHUB_ACTIONS') !== 'true' || getenv('PG_HOST') !== 'pilot-db' || getenv('SOLIDINVOICE_ENABLE_BACKGROUND_WORKER') !== '0' || getenv('SOLIDINVOICE_MAILER_DSN') !== 'null://null') {
            throw new RuntimeException('Disposable GitHub Actions database with disabled mail and worker required.');
        }
        $this->selector->reset();
        $company = $this->em->getRepository(Company::class)->findOneBy(['name' => 'Synthetic Icon Smoke']);
        if (! $company instanceof Company) {
            throw new RuntimeException('Exact synthetic company unavailable.');
        }
        $owner = null;
        foreach ($company->getUsers() as $user) {
            if ($user->getUserIdentifier() === 'pilot-admin@example.invalid') {
                $owner = $user;
                break;
            }
        }
        if ($owner === null) {
            throw new RuntimeException('Synthetic installer user not found.');
        }
        $this->selector->switchCompany($company->getId());
        if ($this->em->getRepository(Client::class)->count(['company' => $company]) !== 0) {
            throw new RuntimeException('Fixtures require an empty disposable company.');
        }
        $now = new DateTimeImmutable();
        $names = ['Demo Atelier du Nord', 'Demo Librairie du Quai', 'Demo Coop Rivière', 'Demo Studio Méridien', 'Demo Entreprise de service et création personnalisée'];
        $clients = [];
        foreach ($names as $name) {
            $client = (new Client())->setName($name)->setCurrencyCode('CAD');
            $client->setCompany($company);
            $this->em->persist($client);
            $clients[] = $client;
        }
        $method = $this->em->getRepository(PaymentMethod::class)->findOneBy(['company' => $company]);
        if (! $method instanceof PaymentMethod) {
            throw new RuntimeException('Disposable payment method unavailable.');
        }
        $invoice = function (string $number, Client $client, InvoiceStatus $status, int $amount, int $balance, DateTimeImmutable $date) use ($company): Invoice {
            $item = new Invoice();
            $item->setCompany($company);
            $item->setClient($client)->setInvoiceId($number)->setStatus($status)->setBalance($balance)->setInvoiceDate($date)->setDue($date->modify('+14 days'));
            $item->setCurrencyCode('CAD')->setBaseTotal($amount)->setTotal($amount)->setTax(0)->setPayableAmount($amount);
            $item->setDiscount((new Discount())->setType('percentage')->setValueMoney(\Brick\Math\BigInteger::zero())->setValuePercentage(0));
            $item->addLine((new InvoiceLine())->setName('Demo service')->setDescription('Synthetic fixture item')->setQty(1)->setPrice($amount)->setTotal($amount));
            $item->setCreated($date)->setUpdated($date);
            if ($status === InvoiceStatus::Paid) {
                $item->setPaidDate($date);
            }
            $this->em->persist($item);

            return $item;
        };
        $invoice('DEMO-INV-001', $clients[0], InvoiceStatus::Overdue, 218453, 218453, $now->modify('-35 days'));
        $invoice('DEMO-INV-002', $clients[2], InvoiceStatus::Overdue, 187409, 187409, $now->modify('-29 days'));
        $invoice('DEMO-INV-003', $clients[4], InvoiceStatus::Pending, 1316465, 1316465, $now->modify('-2 days'));
        $invoice('DEMO-INV-004', $clients[1], InvoiceStatus::Draft, 68985, 68985, $now->modify('-1 day'));
        foreach ([120000, 326500, 250000, 428900, 517900, 388500, 468200, 612300, 197500, 430400, 512850, 987636] as $index => $amount) {
            $date = $now->modify('first day of this month')->modify(sprintf('-%d months', 11 - $index));
            $client = $clients[$index % count($clients)];
            $item = $invoice(sprintf('DEMO-PAID-%02d', $index + 1), $client, InvoiceStatus::Paid, $amount, 0, $date);
            $payment = new Payment();
            $payment->setCompany($company);
            $payment->setInvoice($item)->setClient($client)->setMethod($method)->setStatus(PaymentStatus::Captured)->setCompleted($date);
            $payment->setNumber(sprintf('DEMO-RECEIPT-%02d', $index + 1));
            $payment->setDescription('Synthetic captured payment for design preview only');
            $payment->setClientEmail('fixture@example.invalid');
            $payment->setCurrencyCode('CAD');
            $payment->setTotalAmount($amount);
            $payment->setDetails([]);
            $payment->setCreated($date)->setUpdated($date);
            $this->em->persist($payment);
        }
        foreach ([[QuoteStatus::Pending, 482895, 0], [QuoteStatus::Pending, 132221, 3], [QuoteStatus::Accepted, 310433, 2], [QuoteStatus::Declined, 91380, 4]] as $index => [$status, $amount, $clientIndex]) {
            $quote = new Quote();
            $quote->setCompany($company);
            $quote->setClient($clients[$clientIndex])->setStatus($status)->setTotal($amount)->setBaseTotal($amount)->setTax(0)->setPayableAmount($amount)->setDue($now->modify('+7 days'));
            $quote->setCurrencyCode('CAD');
            $quote->setQuoteId(sprintf('DEMO-QUOTE-%02d', $index + 1));
            $quote->setDiscount((new Discount())->setType('percentage')->setValueMoney(\Brick\Math\BigInteger::zero())->setValuePercentage(0));
            $quote->addLine((new QuoteLine())->setName('Demo service')->setDescription('Synthetic fixture item')->setQty(1)->setPrice($amount)->setTotal($amount));
            $quote->setCreated($now->modify('-4 days'))->setUpdated($now->modify('-1 day'));
            $this->em->persist($quote);
        }
        $recurring = new RecurringInvoice();
        $recurring->setCompany($company);
        $recurring->setClient($clients[3])->setStatus(RecurringInvoiceStatus::Active)->setDateStart($now->modify('+3 days'));
        $recurring->setCurrencyCode('CAD')->setTotal(51739)->setBaseTotal(51739)->setTax(0)->setPayableAmount(51739);
        $recurring->setDiscount((new Discount())->setType('percentage')->setValueMoney(\Brick\Math\BigInteger::zero())->setValuePercentage(0));
        $recurring->addLine((new RecurringInvoiceLine())->setName('Demo recurring service')->setDescription('Synthetic fixture item')->setQty(1)->setPrice(51739)->setTotal(51739));
        $recurring->getRecurringOptions()->setType(ScheduleRecurringType::DAILY)->setEndType(ScheduleEndType::NEVER);
        $recurring->setCreated($now)->setUpdated($now);
        $this->em->persist($recurring);
        $expense = (new Expense())->setDescription('Synthetic supplier cost')->setAmount(591248)->setExpenseDate($now);
        $expense->setCompany($company);
        $this->em->persist($expense);
        $this->em->flush();
        // The empty capture retained and tested onboarding. Show the mature
        // synthetic dashboard after explicitly dismissing that synthetic checklist.
        $this->userSettings->saveSetting($owner, UserSettingType::OnboardingChecklistDismissed, 'true');
        $output->writeln('Disposable dashboard fixture populated; no email or payment operation was invoked.');

        return Command::SUCCESS;
    }
}
