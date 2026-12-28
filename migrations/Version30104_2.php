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

namespace DoctrineMigrations;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use SolidInvoice\CoreBundle\Doctrine\Type\BigIntegerType;
use SolidInvoice\CoreBundle\Enum\CompanyAccessStatus;
use Symfony\Bridge\Doctrine\Types\UlidType;

/**
 * Additive migration for Canadian Invoicing SaaS V1:
 * - Client phone and internal notes
 * - Address billing/shipping type
 * - Company commercial access status, activation/expiration dates, pilot flag, and notes
 * - Reusable company-scoped products/services catalog table
 *
 * Existing companies are preserved as active pilot workspaces so upgrading production
 * never locks out existing tenants.
 */
final class Version30104_2 extends AbstractMigration
{
    private bool $shouldBackfillCompanies = false;

    public function getDescription(): string
    {
        return 'Additive schema changes for Canadian localization, client phone/notes, address types, products catalog, and commercial access control';
    }

    public function isTransactional(): bool
    {
        return ! $this->platform instanceof AbstractMySQLPlatform && ! $this->platform instanceof OraclePlatform;
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('clients')) {
            $clients = $schema->getTable('clients');
            if (! $clients->hasColumn('phone')) {
                $clients->addColumn('phone', Types::STRING, ['length' => 64, 'notnull' => false]);
            }
            if (! $clients->hasColumn('notes')) {
                $clients->addColumn('notes', Types::TEXT, ['notnull' => false]);
            }
        }

        if ($schema->hasTable('addresses')) {
            $addresses = $schema->getTable('addresses');
            if (! $addresses->hasColumn('type')) {
                $addresses->addColumn('type', Types::STRING, ['length' => 20, 'notnull' => false, 'default' => 'billing']);
            }
        }

        if ($schema->hasTable('companies')) {
            $companies = $schema->getTable('companies');

            if (! $companies->hasColumn('access_status')) {
                $companies->addColumn('access_status', Types::STRING, ['length' => 20, 'notnull' => true, 'default' => 'pending']);
                $this->shouldBackfillCompanies = true;
            }
            if (! $companies->hasColumn('access_activated_at')) {
                $companies->addColumn('access_activated_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
            }
            if (! $companies->hasColumn('access_expires_at')) {
                $companies->addColumn('access_expires_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
            }
            if (! $companies->hasColumn('access_is_pilot')) {
                $companies->addColumn('access_is_pilot', Types::BOOLEAN, ['notnull' => true, 'default' => false]);
            }
            if (! $companies->hasColumn('access_payment_reference')) {
                $companies->addColumn('access_payment_reference', Types::STRING, ['length' => 128, 'notnull' => false]);
            }
            if (! $companies->hasColumn('access_notes')) {
                $companies->addColumn('access_notes', Types::TEXT, ['notnull' => false]);
            }
        }

        if (! $schema->hasTable('products')) {
            $products = $schema->createTable('products');
            $products->addColumn('id', UlidType::NAME, ['notnull' => true]);
            $products->addColumn('company_id', UlidType::NAME, ['notnull' => true]);
            $products->addColumn('name', Types::STRING, ['length' => 255, 'notnull' => true]);
            $products->addColumn('description', Types::TEXT, ['notnull' => false]);
            $products->addColumn('price', BigIntegerType::NAME, ['notnull' => true]);
            $products->addColumn('default_tax_id', UlidType::NAME, ['notnull' => false]);
            $products->addColumn('secondary_tax_id', UlidType::NAME, ['notnull' => false]);
            $products->addColumn('active', Types::BOOLEAN, ['notnull' => true, 'default' => true]);
            $products->addColumn('created', Types::DATETIME_IMMUTABLE, ['notnull' => true]);
            $products->addColumn('updated', Types::DATETIME_IMMUTABLE, ['notnull' => true]);
            $products->setPrimaryKey(['id']);
            $products->addIndex(['company_id'], 'IDX_PRODUCTS_COMPANY');
            $products->addIndex(['default_tax_id'], 'IDX_PRODUCTS_DEFAULT_TAX');
            $products->addIndex(['secondary_tax_id'], 'IDX_PRODUCTS_SECONDARY_TAX');

            if ($schema->hasTable('companies')) {
                $products->addForeignKeyConstraint('companies', ['company_id'], ['id'], ['onDelete' => 'CASCADE'], 'FK_PRODUCTS_COMPANY');
            }
            if ($schema->hasTable('tax_rates')) {
                $products->addForeignKeyConstraint('tax_rates', ['default_tax_id'], ['id'], ['onDelete' => 'SET NULL'], 'FK_PRODUCTS_DEFAULT_TAX');
                $products->addForeignKeyConstraint('tax_rates', ['secondary_tax_id'], ['id'], ['onDelete' => 'SET NULL'], 'FK_PRODUCTS_SECONDARY_TAX');
            }
        }
    }

    /**
     * @throws Exception
     */
    public function postUp(Schema $schema): void
    {
        if (! $this->shouldBackfillCompanies || ! $schema->hasTable('companies')) {
            return;
        }

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        $this->connection->executeStatement(
            'UPDATE companies
             SET access_status = :active,
                 access_is_pilot = :isPilot,
                 access_activated_at = :activatedAt
             WHERE access_status = :pending
               AND access_is_pilot = :notPilot
               AND access_activated_at IS NULL
               AND access_expires_at IS NULL
               AND access_payment_reference IS NULL
               AND access_notes IS NULL',
            [
                'active' => CompanyAccessStatus::Active->value,
                'isPilot' => true,
                'activatedAt' => $now,
                'pending' => CompanyAccessStatus::Pending->value,
                'notPilot' => false,
            ],
            [
                'active' => Types::STRING,
                'isPilot' => Types::BOOLEAN,
                'activatedAt' => Types::DATETIME_IMMUTABLE,
                'pending' => Types::STRING,
                'notPilot' => Types::BOOLEAN,
            ]
        );
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('products')) {
            $schema->dropTable('products');
        }

        if ($schema->hasTable('companies')) {
            $companies = $schema->getTable('companies');
            foreach (['access_status', 'access_activated_at', 'access_expires_at', 'access_is_pilot', 'access_payment_reference', 'access_notes'] as $col) {
                if ($companies->hasColumn($col)) {
                    $companies->dropColumn($col);
                }
            }
        }

        if ($schema->hasTable('addresses')) {
            $addresses = $schema->getTable('addresses');
            if ($addresses->hasColumn('type')) {
                $addresses->dropColumn('type');
            }
        }

        if ($schema->hasTable('clients')) {
            $clients = $schema->getTable('clients');
            foreach (['phone', 'notes'] as $col) {
                if ($clients->hasColumn($col)) {
                    $clients->dropColumn($col);
                }
            }
        }
    }
}
