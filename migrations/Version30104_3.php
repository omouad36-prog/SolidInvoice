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

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use SolidInvoice\CoreBundle\Doctrine\Type\BigIntegerType;
use Symfony\Bridge\Doctrine\Types\UlidType;

/**
 * Additive migration for Canadian Invoicing SaaS V1 Completion:
 * - Advanced product catalogue columns (SKU, category, purchase cost, size/colour variants, image path, optional inventory tracking)
 * - Company-scoped expenses table for expense tracking and profit reporting
 */
final class Version30104_3 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Additive schema changes for advanced product catalogue fields and company-scoped expenses table';
    }

    public function isTransactional(): bool
    {
        return ! $this->platform instanceof AbstractMySQLPlatform && ! $this->platform instanceof OraclePlatform;
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('products')) {
            $products = $schema->getTable('products');

            if (! $products->hasColumn('sku')) {
                $products->addColumn('sku', Types::STRING, ['length' => 64, 'notnull' => false]);
            }
            if (! $products->hasColumn('category')) {
                $products->addColumn('category', Types::STRING, ['length' => 120, 'notnull' => false]);
            }
            if (! $products->hasColumn('purchase_cost')) {
                $products->addColumn('purchase_cost', BigIntegerType::NAME, ['notnull' => false]);
            }
            if (! $products->hasColumn('size')) {
                $products->addColumn('size', Types::STRING, ['length' => 64, 'notnull' => false]);
            }
            if (! $products->hasColumn('colour')) {
                $products->addColumn('colour', Types::STRING, ['length' => 64, 'notnull' => false]);
            }
            if (! $products->hasColumn('image_path')) {
                $products->addColumn('image_path', Types::STRING, ['length' => 255, 'notnull' => false]);
            }
            if (! $products->hasColumn('track_inventory')) {
                $products->addColumn('track_inventory', Types::BOOLEAN, ['notnull' => true, 'default' => false]);
            }
            if (! $products->hasColumn('stock_quantity')) {
                $products->addColumn('stock_quantity', Types::INTEGER, ['notnull' => false]);
            }
            if (! $products->hasIndex('IDX_PRODUCTS_COMPANY_SKU')) {
                $products->addIndex(['company_id', 'sku'], 'IDX_PRODUCTS_COMPANY_SKU');
            }
        }

        if (! $schema->hasTable('expenses')) {
            $expenses = $schema->createTable('expenses');
            $expenses->addColumn('id', UlidType::NAME, ['notnull' => true]);
            $expenses->addColumn('company_id', UlidType::NAME, ['notnull' => true]);
            $expenses->addColumn('description', Types::STRING, ['length' => 255, 'notnull' => true]);
            $expenses->addColumn('vendor', Types::STRING, ['length' => 180, 'notnull' => false]);
            $expenses->addColumn('category', Types::STRING, ['length' => 64, 'notnull' => true, 'default' => 'other']);
            $expenses->addColumn('amount', BigIntegerType::NAME, ['notnull' => true]);
            $expenses->addColumn('tax_amount', BigIntegerType::NAME, ['notnull' => false]);
            $expenses->addColumn('expense_date', Types::DATE_IMMUTABLE, ['notnull' => true]);
            $expenses->addColumn('payment_method', Types::STRING, ['length' => 64, 'notnull' => true, 'default' => 'interac']);
            $expenses->addColumn('reference', Types::STRING, ['length' => 128, 'notnull' => false]);
            $expenses->addColumn('notes', Types::TEXT, ['notnull' => false]);
            $expenses->addColumn('created', Types::DATETIME_IMMUTABLE, ['notnull' => true]);
            $expenses->addColumn('updated', Types::DATETIME_IMMUTABLE, ['notnull' => true]);
            $expenses->setPrimaryKey(['id']);
            $expenses->addIndex(['company_id'], 'IDX_EXPENSES_COMPANY');
            $expenses->addIndex(['company_id', 'expense_date'], 'IDX_EXPENSES_COMPANY_DATE');

            if ($schema->hasTable('companies')) {
                $expenses->addForeignKeyConstraint('companies', ['company_id'], ['id'], ['onDelete' => 'CASCADE'], 'FK_EXPENSES_COMPANY');
            }
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('expenses')) {
            $schema->dropTable('expenses');
        }

        if ($schema->hasTable('products')) {
            $products = $schema->getTable('products');
            if ($products->hasIndex('IDX_PRODUCTS_COMPANY_SKU')) {
                $products->dropIndex('IDX_PRODUCTS_COMPANY_SKU');
            }
            foreach (['sku', 'category', 'purchase_cost', 'size', 'colour', 'image_path', 'track_inventory', 'stock_quantity'] as $col) {
                if ($products->hasColumn($col)) {
                    $products->dropColumn($col);
                }
            }
        }
    }
}
