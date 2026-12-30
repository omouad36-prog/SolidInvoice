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

namespace SolidInvoice\InvoiceBundle\Tests\Message\Handler;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Registry;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\PDO\SQLite\Driver;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\FilterCollection;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Doctrine\Filter\CompanyFilter;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\CoreBundle\Enum\CompanyAccessStatus;
use SolidInvoice\CoreBundle\Test\Factory\CompanyFactory;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Entity\RecurringInvoice;
use SolidInvoice\InvoiceBundle\Manager\InvoiceManager;
use SolidInvoice\InvoiceBundle\Message\CreateInvoiceFromRecurring;
use SolidInvoice\InvoiceBundle\Message\Handler\CreateInvoiceFromRecurringHandler;
use SolidInvoice\InvoiceBundle\Model\Graph;
use SolidInvoice\InvoiceBundle\Repository\RecurringInvoiceRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Workflow\StateMachine;

#[CoversClass(CreateInvoiceFromRecurringHandler::class)]
final class CreateInvoiceFromRecurringHandlerTest extends KernelTestCase
{
    use EnsureApplicationInstalled;

    public function testHandler(): void
    {
        $recurringInvoice = $this->createMock(RecurringInvoice::class);
        $company = CompanyFactory::createOne([
            'accessStatus' => CompanyAccessStatus::Active,
            'accessExpiresAt' => CarbonImmutable::parse('2025-01-15'),
        ]);
        $recurringInvoiceId = new Ulid();
        $invoice = new Invoice();
        $configuration = new Configuration();

        $invoiceManager = $this->createMock(InvoiceManager::class);
        $invoiceStateMachine = $this->createMock(StateMachine::class);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $registry = $this->createMock(Registry::class);
        $recurringInvoiceRepository = $this->createMock(RecurringInvoiceRepository::class);
        $clock = $this->createMock(ClockInterface::class);

        $entityManager->expects($this->once())
            ->method('getConnection')
            ->willReturn(new Connection([], new Driver()));

        $configuration->addFilter('company', CompanyFilter::class);

        $recurringInvoiceRepository->expects(self::once())
            ->method('find')
            ->with($recurringInvoiceId)
            ->willReturn($recurringInvoice);

        $recurringInvoice->expects(self::once())
            ->method('getCompany')
            ->willReturn($company);

        $clock->expects(self::once())
            ->method('now')
            ->willReturn(CarbonImmutable::parse('2024-01-15'));

        $recurringInvoice->expects(self::once())
            ->method('hasInvoiceForDay')
            ->with(self::isInstanceOf(DateTimeImmutable::class))
            ->willReturn(false);

        $invoiceManager->expects(self::once())
            ->method('createFromRecurring')
            ->with($recurringInvoice)
            ->willReturn($invoice);

        $invoiceManager->expects(self::once())
            ->method('create')
            ->with($invoice);

        $invoiceStateMachine->expects(self::once())
            ->method('apply')
            ->with($invoice, Graph::TRANSITION_ACCEPT);

        $registry->expects(self::atLeastOnce())
            ->method('getManager')
            ->willReturn($entityManager);

        $entityManager->expects(self::once())
            ->method('getConfiguration')
            ->willReturn($configuration);

        $filters = new FilterCollection($entityManager);

        $entityManager->expects(self::atLeastOnce())
            ->method('getFilters')
            ->willReturn($filters);

        $companySelector = new CompanySelector($registry);

        $handler = new CreateInvoiceFromRecurringHandler(
            $invoiceManager,
            $invoiceStateMachine,
            $companySelector,
            new NullLogger(),
            $clock,
            $recurringInvoiceRepository,
            '1',
        );
        $handler(new CreateInvoiceFromRecurring($recurringInvoiceId));
    }

    public function testHandlerSkipsWhenInvoiceAlreadyExistsForDay(): void
    {
        $recurringInvoice = $this->createMock(RecurringInvoice::class);
        $company = CompanyFactory::createOne([
            'accessStatus' => CompanyAccessStatus::Active,
            'accessExpiresAt' => CarbonImmutable::parse('2025-01-15'),
        ]);
        $recurringInvoiceId = new Ulid();
        $configuration = new Configuration();

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $registry = $this->createMock(Registry::class);
        $recurringInvoiceRepository = $this->createMock(RecurringInvoiceRepository::class);
        $clock = $this->createMock(ClockInterface::class);
        $invoiceManager = $this->createMock(InvoiceManager::class);
        $invoiceStateMachine = $this->createMock(StateMachine::class);

        $entityManager->expects($this->once())
            ->method('getConnection')
            ->willReturn(new Connection([], new Driver()));
        $configuration->addFilter('company', CompanyFilter::class);

        $recurringInvoiceRepository->expects(self::once())
            ->method('find')
            ->with($recurringInvoiceId)
            ->willReturn($recurringInvoice);

        $recurringInvoice->expects(self::once())
            ->method('getCompany')
            ->willReturn($company);

        $clock->expects(self::once())
            ->method('now')
            ->willReturn(CarbonImmutable::parse('2024-01-15'));

        $recurringInvoice->expects(self::once())
            ->method('hasInvoiceForDay')
            ->with(self::isInstanceOf(DateTimeImmutable::class))
            ->willReturn(true);

        // Should not call these methods if invoice already exists
        $invoiceManager->expects(self::never())
            ->method('createFromRecurring');

        $invoiceManager->expects(self::never())
            ->method('create');

        $invoiceStateMachine->expects(self::never())
            ->method('apply');

        $registry->expects(self::atLeastOnce())
            ->method('getManager')
            ->willReturn($entityManager);

        $entityManager->expects(self::once())
            ->method('getConfiguration')
            ->willReturn($configuration);

        $filters = new FilterCollection($entityManager);

        $entityManager->expects(self::atLeastOnce())
            ->method('getFilters')
            ->willReturn($filters);

        $companySelector = new CompanySelector($registry);

        $handler = new CreateInvoiceFromRecurringHandler(
            $invoiceManager,
            $invoiceStateMachine,
            $companySelector,
            new NullLogger(),
            $clock,
            $recurringInvoiceRepository,
            '1',
        );
        $handler(new CreateInvoiceFromRecurring($recurringInvoiceId));
    }

    public function testHandlerRejectsInactiveWorkspaceWithCommercialEnforcement(): void
    {
        $clock = $this->createStub(ClockInterface::class);
        $now = new DateTimeImmutable('2026-12-30T12:00:00Z');
        $clock->method('now')->willReturn($now);

        foreach ([CompanyAccessStatus::Pending, CompanyAccessStatus::Suspended, CompanyAccessStatus::Expired, CompanyAccessStatus::Active] as $status) {
            $company = new Company()->setAccessStatus($status);
            // ACTIVE stored with elapsed expiration must also be denied.
            $company->setAccessExpiresAt($now->modify('-1 day'));
            $recurringInvoiceId = new Ulid();
            $recurringInvoice = $this->createStub(RecurringInvoice::class);
            $recurringInvoice->method('getCompany')->willReturn($company);
            $repository = $this->createStub(RecurringInvoiceRepository::class);
            $repository->method('find')->willReturn($recurringInvoice);

            $invoiceManager = $this->createMock(InvoiceManager::class);
            $invoiceManager->expects(self::never())->method('createFromRecurring');
            $invoiceManager->expects(self::never())->method('create');
            $stateMachine = $this->createMock(StateMachine::class);
            $stateMachine->expects(self::never())->method('apply');
            $registry = $this->createMock(Registry::class);
            $registry->expects(self::never())->method('getManager');
            $handler = new CreateInvoiceFromRecurringHandler(
                $invoiceManager, $stateMachine, new CompanySelector($registry), new NullLogger(), $clock, $repository, '1',
            );
            $handler(new CreateInvoiceFromRecurring($recurringInvoiceId));
        }
    }

    public function testHandlerLogsErrorWhenRecurringInvoiceNotFound(): void
    {
        $recurringInvoiceId = new Ulid();
        $logger = $this->createMock(LoggerInterface::class);

        $recurringInvoiceRepository = $this->createMock(RecurringInvoiceRepository::class);
        $clock = $this->createStub(ClockInterface::class);
        $invoiceManager = $this->createMock(InvoiceManager::class);
        $invoiceStateMachine = $this->createMock(StateMachine::class);
        $registry = $this->createStub(Registry::class);

        $recurringInvoiceRepository->expects(self::once())
            ->method('find')
            ->with($recurringInvoiceId)
            ->willReturn(null);

        $logger->expects(self::once())
            ->method('error')
            ->with('Recurring invoice not found', ['recurring_invoice_id' => $recurringInvoiceId]);

        // Should not call these methods if recurring invoice not found
        $invoiceManager->expects(self::never())
            ->method('createFromRecurring');

        $invoiceManager->expects(self::never())
            ->method('create');

        $invoiceStateMachine->expects(self::never())
            ->method('apply');

        $companySelector = new CompanySelector($registry);

        $handler = new CreateInvoiceFromRecurringHandler(
            $invoiceManager,
            $invoiceStateMachine,
            $companySelector,
            $logger,
            $clock,
            $recurringInvoiceRepository,
            '1',
        );
        $handler(new CreateInvoiceFromRecurring($recurringInvoiceId));
    }
}
