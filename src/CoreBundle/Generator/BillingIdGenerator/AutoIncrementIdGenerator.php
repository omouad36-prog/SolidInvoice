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

namespace SolidInvoice\CoreBundle\Generator\BillingIdGenerator;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use InvalidArgumentException;
use LogicException;
use OverflowException;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\QuoteBundle\Entity\Quote;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Uid\Ulid;
use function assert;

/**
 * Preview does not reserve a number. Actual persistence must call allocate().
 *
 * The companies row serves as a portable database lock for increments. Unlike
 * MAX(TO_NUMBER(...)), the initial legacy seed accepts only an exact configured
 * prefix + positive integer + suffix from issued legacy documents; unclassified
 * drafts and marked manual IDs are not sequence input.
 *
 * @see \SolidInvoice\CoreBundle\Tests\Generator\BillingIdGenerator\AutoIncrementIdGeneratorTest
 */
#[AsTaggedItem('auto_increment')]
final readonly class AutoIncrementIdGenerator implements IdGeneratorInterface
{
    public function __construct(
        private ManagerRegistry $registry,
        private CompanySelector $companySelector,
    ) {
    }

    public static function getName(): string
    {
        return 'auto_increment';
    }

    public function getConfigurationFormType(): ?string
    {
        return null;
    }

    public function generate(object $entity, array $options): string
    {
        [$connection, $company, $table, $identifier, $sequence] = $this->scope($entity);

        $prefix = (string) ($options['prefix'] ?? '');
        $suffix = (string) ($options['suffix'] ?? '');
        $lastNumber = $this->readSequence($connection, $company, $sequence)
            ?? $this->legacyMaximum($connection, $company, $table, $identifier, $prefix, $suffix);

        do {
            $lastNumber = $this->increment($lastNumber);
        } while ($this->identifierExists($connection, $company, $table, $identifier, $prefix . $lastNumber . $suffix));

        return (string) $lastNumber;
    }

    /**
     * Atomically allocate a distinct number for an actual new invoice/quote.
     * A failed transaction can leave an unused number; gaps are acceptable.
     * Gaps from abandoned allocations are preferable to reusing numbers.
     *
     * @param array<string, mixed> $options
     */
    public function allocate(Invoice|Quote $entity, array $options): string
    {
        [$connection, $company, $table, $identifier, $sequence] = $this->scope($entity);
        $prefix = (string) ($options['prefix'] ?? '');
        $suffix = (string) ($options['suffix'] ?? '');

        // Seed only an uninitialized counter; competing transactions can race
        // here safely because UPDATE evaluates the actual row after obtaining its
        // lock, and initializes a NULL counter only once.
        $seed = $this->readSequence($connection, $company, $sequence) === null
            ? $this->legacyMaximum($connection, $company, $table, $identifier, $prefix, $suffix)
            : 0;
        $first = $this->increment($seed);

        return $connection->transactional(function (Connection $connection) use ($company, $table, $identifier, $sequence, $prefix, $suffix, $first): string {
            do {
                $updated = $connection->executeStatement(
                    sprintf(
                        'UPDATE companies SET %1$s = CASE WHEN %1$s IS NULL THEN :first ELSE %1$s + 1 END '
                        . 'WHERE id = :company AND (%1$s IS NULL OR %1$s < :max)',
                        $sequence,
                    ),
                    ['first' => $first, 'company' => $company, 'max' => PHP_INT_MAX],
                    ['first' => ParameterType::INTEGER, 'company' => UlidType::NAME, 'max' => ParameterType::INTEGER],
                );

                if ($updated !== 1) {
                    throw new OverflowException('Unable to allocate another billing number for this company.');
                }

                $number = $this->readSequence($connection, $company, $sequence);
                assert($number !== null);
            } while ($this->identifierExists($connection, $company, $table, $identifier, $prefix . $number . $suffix));

            return (string) $number;
        });
    }

    /**
     * Includes archived rows and legacy rows, and never relies on the active
     * Doctrine company filter for numbering security.
     */
    public function isIdentifierTaken(Invoice|Quote $entity, string $number): bool
    {
        [$connection, $company, $table, $identifier] = $this->scope($entity);

        return $this->identifierExists($connection, $company, $table, $identifier, $number, $entity->getId());
    }

    /**
     * @return array{Connection, Ulid, string, string, string}
     */
    private function scope(object $entity): array
    {
        if (! $entity instanceof Invoice && ! $entity instanceof Quote) {
            throw new InvalidArgumentException('Invalid billing entity type.');
        }

        $company = $entity->getCompanyId() !== null
            ? $entity->getCompany()->getId()
            : $this->companySelector->getCompany();

        if (! $company instanceof Ulid) {
            throw new LogicException('A company is required to generate a billing number.');
        }

        $em = $this->registry->getManagerForClass($entity::class);
        assert($em instanceof EntityManagerInterface);

        [$table, $identifier, $sequence] = $entity instanceof Invoice
            ? ['invoices', 'invoice_id', 'invoice_number_sequence']
            : ['quotes', 'quote_id', 'quote_number_sequence'];

        return [$em->getConnection(), $company, $table, $identifier, $sequence];
    }

    private function readSequence(Connection $connection, Ulid $company, string $column): ?int
    {
        $value = $connection->fetchOne(sprintf('SELECT %s FROM companies WHERE id = :company', $column), ['company' => $company], ['company' => UlidType::NAME]);

        if ($value === false) {
            throw new LogicException('Unknown company for billing number generation.');
        }

        return $value === null ? null : (int) $value;
    }

    private function legacyMaximum(Connection $connection, Ulid $company, string $table, string $identifier, string $prefix, string $suffix): int
    {
        $pattern = '/\A' . preg_quote($prefix, '/') . '([0-9]+)' . preg_quote($suffix, '/') . '\z/';
        $maximum = 0;

        foreach ($connection->fetchFirstColumn(
            sprintf(
                'SELECT %s FROM %s WHERE company_id = :company AND (billing_number_automatic = :automatic OR (billing_number_automatic IS NULL AND status NOT IN (:new_status, :draft_status)))',
                $identifier,
                $table,
            ),
            ['company' => $company, 'automatic' => true, 'new_status' => 'new', 'draft_status' => 'draft'],
            ['company' => UlidType::NAME, 'automatic' => ParameterType::BOOLEAN],
        ) as $value) {
            if (! is_string($value) || ! preg_match($pattern, $value, $matches)) {
                continue;
            }

            $numeric = ltrim($matches[1], '0');
            if ($numeric === '') {
                continue;
            }

            $max = (string) PHP_INT_MAX;
            if (strlen($numeric) > strlen($max) || (strlen($numeric) === strlen($max) && strcmp($numeric, $max) > 0)) {
                throw new OverflowException('An existing automatic-format number is outside the supported integer range.');
            }

            $maximum = max($maximum, (int) $numeric);
        }

        return $maximum;
    }

    private function identifierExists(Connection $connection, Ulid $company, string $table, string $identifier, string $number, ?Ulid $excluded = null): bool
    {
        $query = sprintf('SELECT COUNT(*) FROM %s WHERE company_id = :company AND %s = :number', $table, $identifier);
        $parameters = ['company' => $company, 'number' => $number];
        $types = ['company' => UlidType::NAME, 'number' => ParameterType::STRING];

        if ($excluded instanceof Ulid) {
            $query .= ' AND id <> :excluded';
            $parameters['excluded'] = $excluded;
            $types['excluded'] = UlidType::NAME;
        }

        return (int) $connection->fetchOne($query, $parameters, $types) > 0;
    }

    private function increment(int $number): int
    {
        if ($number >= PHP_INT_MAX) {
            throw new OverflowException('No more automatic billing numbers are available.');
        }

        return $number + 1;
    }
}
