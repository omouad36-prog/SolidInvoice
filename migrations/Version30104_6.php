<?php

declare(strict_types=1);

/*
 * This file is part of SolidInvoice project.
 * This source file is subject to the MIT license in LICENSE.
 */

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * Add only nullable columns and unique claims. Existing invoice/quote identifiers,
 * including any historical duplicates, are deliberately not modified.
 */
final class Version30104_6 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add company-scoped automatic invoice/quote sequences and nullable unique billing-number claims';
    }

    public function isTransactional(): bool
    {
        return ! $this->platform instanceof AbstractMySQLPlatform && ! $this->platform instanceof OraclePlatform;
    }

    public function up(Schema $schema): void
    {
        foreach (['invoices' => 'INVOICE', 'quotes' => 'QUOTE'] as $tableName => $kind) {
            $this->abortIf(! $schema->hasTable($tableName), 'Expected billing table is missing: ' . $tableName);
            $table = $schema->getTable($tableName);

            if (! $table->hasColumn('billing_number_automatic')) {
                $table->addColumn('billing_number_automatic', Types::BOOLEAN, ['notnull' => false]);
            }
            if (! $table->hasColumn('billing_number_claim')) {
                $table->addColumn('billing_number_claim', Types::STRING, ['length' => 255, 'notnull' => false]);
            }

            $index = 'UNIQ_' . $kind . '_COMPANY_NUMBER_CLAIM';
            if (! $table->hasIndex($index)) {
                $table->addUniqueIndex(['company_id', 'billing_number_claim'], $index);
            }
        }

        $this->abortIf(! $schema->hasTable('companies'), 'Expected companies table is missing.');
        $company = $schema->getTable('companies');
        foreach (['invoice_number_sequence', 'quote_number_sequence'] as $column) {
            if (! $company->hasColumn($column)) {
                $company->addColumn($column, Types::BIGINT, ['notnull' => false]);
            }
        }
    }

    public function down(Schema $schema): void
    {
        // The previous release can ignore these fields. Preserve numbering history on code rollback.
        $this->throwIrreversibleMigrationException('Preserve billing number claims and company sequences.');
    }
}
