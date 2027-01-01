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

namespace SolidInvoice\InvoiceBundle\Tests\Command;

use Brick\Math\BigInteger;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use SolidInvoice\ClientBundle\Test\Factory\ClientFactory;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Entity\Discount;
use SolidInvoice\CoreBundle\Enum\CompanyAccessStatus;
use SolidInvoice\CoreBundle\Test\Factory\CompanyFactory;
use SolidInvoice\CoreBundle\Test\Traits\ConsoleTesterTrait;
use SolidInvoice\CronBundle\Enum\ScheduleEndType;
use SolidInvoice\CronBundle\Enum\ScheduleRecurringType;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\InvoiceBundle\Command\SendRecurringInvoicesCommand;
use SolidInvoice\InvoiceBundle\Entity\RecurringOptions;
use SolidInvoice\InvoiceBundle\Enum\RecurringInvoiceStatus;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\InvoiceBundle\Message\CreateInvoiceFromRecurring;
use SolidInvoice\InvoiceBundle\Recurring\RecurringSchedule;
use SolidInvoice\InvoiceBundle\Repository\RecurringInvoiceRepository;
use SolidInvoice\InvoiceBundle\Test\Factory\RecurringInvoiceFactory;
use SolidInvoice\InvoiceBundle\Test\Factory\InvoiceFactory;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidWorx\Platform\PlatformBundle\Console\IO;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Command\LazyCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Tester\Constraint\CommandIsSuccessful;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use function rewind;
use function str_replace;
use function stream_get_contents;

#[CoversClass(SendRecurringInvoicesCommand::class)]
final class SendRecurringInvoicesCommandTest extends KernelTestCase
{
    use EnsureApplicationInstalled;
    use ClockSensitiveTrait;
    use ConsoleTesterTrait;

    public function testCommandExecutesSuccessfully(): void
    {
        $company1 = CompanyFactory::createOne();
        $company2 = CompanyFactory::createOne();

        // Create active recurring invoices
        RecurringInvoiceFactory::createOne([
            'status' => RecurringInvoiceStatus::Active,
            'company' => $company1,
        ]);

        RecurringInvoiceFactory::createOne([
            'status' => RecurringInvoiceStatus::Active,
            'company' => $company2,
        ]);

        // Create inactive recurring invoice (should not be processed)
        RecurringInvoiceFactory::createOne([
            'status' => RecurringInvoiceStatus::Complete,
            'company' => $company1,
        ]);

        $this->runTestCommand();
        self::assertThat($this->statusCode, new CommandIsSuccessful());
    }

    public function testCommandHandlesNoActiveRecurringInvoices(): void
    {
        // No active recurring invoices
        $company = CompanyFactory::createOne();

        RecurringInvoiceFactory::createOne([
            'status' => RecurringInvoiceStatus::Complete,
            'company' => $company,
        ]);

        $this->runTestCommand();
        self::assertThat($this->statusCode, new CommandIsSuccessful());
    }

    public function testCommandProcessesInvoicesFromMultipleCompanies(): void
    {
        $company1 = CompanyFactory::createOne();
        $company2 = CompanyFactory::createOne();
        $company3 = CompanyFactory::createOne();

        // Create one active recurring invoice per company
        RecurringInvoiceFactory::createOne([
            'status' => RecurringInvoiceStatus::Active,
            'company' => $company1,
        ]);

        RecurringInvoiceFactory::createOne([
            'status' => RecurringInvoiceStatus::Active,
            'company' => $company2,
        ]);

        RecurringInvoiceFactory::createOne([
            'status' => RecurringInvoiceStatus::Active,
            'company' => $company3,
        ]);

        $this->runTestCommand();
        self::assertThat($this->statusCode, new CommandIsSuccessful());
    }

    public function testCommandDispatchesOnlyCommerciallyActiveWorkspacesWhenEnforced(): void
    {
        $active = CompanyFactory::createOne([
            'accessStatus' => CompanyAccessStatus::Active,
            'accessExpiresAt' => new DateTimeImmutable('+1 year'),
        ]);
        $suspended = CompanyFactory::createOne([
            'accessStatus' => CompanyAccessStatus::Suspended,
            'accessExpiresAt' => new DateTimeImmutable('+1 year'),
        ]);
        $elapsed = CompanyFactory::createOne([
            'accessStatus' => CompanyAccessStatus::Active,
            'accessExpiresAt' => new DateTimeImmutable('-1 day'),
        ]);
        $invoice = null;
        foreach ([$active, $suspended, $elapsed] as $company) {
            $recurring = RecurringInvoiceFactory::createOne([
                'status' => RecurringInvoiceStatus::Active,
                'company' => $company,
                'dateStart' => new DateTimeImmutable('today'),
                'recurringOptions' => new RecurringOptions()
                    ->setType(ScheduleRecurringType::DAILY)
                    ->setEndType(ScheduleEndType::NEVER),
            ]);
            if ($company === $active) {
                $invoice = $recurring;
            }
        }
        self::assertNotNull($invoice);
        $id = $invoice->getId();
        self::assertNotNull($id);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')
            ->with(self::callback(static fn (CreateInvoiceFromRecurring $message): bool => $message->getRecurringInvoiceId()->equals($id)))
            ->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));
        $command = new SendRecurringInvoicesCommand(
            self::getContainer()->get('doctrine'),
            self::getContainer()->get(RecurringInvoiceRepository::class),
            self::getContainer()->get(RecurringSchedule::class),
            $bus,
            new NullLogger(),
            '1',
        );
        $this->initOutput([]);
        $this->input = new ArrayInput([]);
        $this->input->setStream(self::createStream([]));
        $command->setIo(new IO($this->input, $this->output));
        self::assertSame(0, $command->run($this->input, $this->output));
    }

    #[DataProvider('annualScheduleCases')]
    public function testAnnualScheduleCreatesOneInvoiceInJanuary(string $start, ?int $occurrences, bool $alreadyBilled): void
    {
        $company = $this->company;
        $companyId = $company->getId();
        $client = ClientFactory::createOne(['company' => $company, 'currencyCode' => 'CAD']);
        $recurring = RecurringInvoiceFactory::createOne([
            'company' => $company,
            'client' => $client,
            'dateStart' => CarbonImmutable::parse($start),
            'status' => RecurringInvoiceStatus::Active,
            'total' => BigInteger::of(10000),
            'baseTotal' => BigInteger::of(10000),
            'tax' => BigInteger::zero(),
            'discount' => new Discount()->setType('percentage')->setValueMoney(BigInteger::zero())->setValuePercentage(0),
            'recurringOptions' => new RecurringOptions()
                ->setType(ScheduleRecurringType::YEARLY)
                ->setDays([1])
                ->setEndType($occurrences === null ? ScheduleEndType::NEVER : ScheduleEndType::AFTER)
                ->setEndOccurrence($occurrences),
        ]);
        if ($alreadyBilled) {
            // An invoice generated by the old scheduler early in this month must not be duplicated.
            InvoiceFactory::createOne([
                'company' => $company,
                'client' => $client,
                'recurringInvoice' => $recurring,
                'invoiceDate' => CarbonImmutable::parse('2027-01-01'),
                'status' => InvoiceStatus::Pending,
            ]);
        }

        try {
            // Run every day of the month, and once more on the scheduled day.
            for ($now = CarbonImmutable::parse('2027-01-01 09:00:00'); $now->month === 1; $now = $now->addDay()) {
                self::mockTime($now);
                CarbonImmutable::setTestNow($now);
                $this->runTestCommand();
                self::assertThat($this->statusCode, new CommandIsSuccessful());
                if ($now->day === 15) {
                    $this->runTestCommand();
                    self::assertThat($this->statusCode, new CommandIsSuccessful());
                }
            }
        } finally {
            CarbonImmutable::setTestNow();
        }

        self::getContainer()->get(CompanySelector::class)->switchCompany($companyId);
        $dates = array_map(
            static fn (Invoice $invoice): string => $invoice->getInvoiceDate()->format('Y-m-d'),
            InvoiceFactory::all(),
        );
        self::assertSame([$alreadyBilled ? '2027-01-01' : '2027-01-15'], $dates);
    }

    public static function annualScheduleCases(): iterable
    {
        yield 'annual never ends' => ['2026-01-15', null, false];
        yield 'first occurrence in selected following year' => ['2026-03-15', 1, false];
        yield 'old scheduler already billed January' => ['2026-01-15', null, true];
    }

    private function runTestCommand(): string
    {
        $application = new Application(self::bootKernel());

        /** @var LazyCommand $lazyCommand */
        $lazyCommand = $application->find('solidinvoice:recurring:send-invoices');

        /** @var SendRecurringInvoicesCommand $command */
        $command = $lazyCommand->getCommand();
        $this->initOutput([]);
        $this->input = new ArrayInput([]);
        $this->input->setStream(self::createStream([]));

        $command->setIo(new IO($this->input, $this->output));

        $this->statusCode = $command->run($this->input, $this->output);

        rewind($this->output->getStream());

        $display = stream_get_contents($this->output->getStream());
        return str_replace(\PHP_EOL, "\n", $display);
    }
}
