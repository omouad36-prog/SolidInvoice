<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Bridge\Doctrine\Types\UlidType;

final class Version30104_20 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add opt-in company storefront settings and tenant-scoped guest requests; no existing records are changed.';
    }

    public function isTransactional(): bool
    {
        return ! $this->platform instanceof AbstractMySQLPlatform && ! $this->platform instanceof OraclePlatform;
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(! $schema->hasTable('companies') || ! $schema->hasTable('quotes'), 'Expected company and quote tables missing.');
        if (! $schema->hasTable('storefronts')) {
            $table = $schema->createTable('storefronts');
            $table->addColumn('id', UlidType::NAME);
            $table->addColumn('company_id', UlidType::NAME);
            $table->addColumn('slug', Types::STRING, ['length' => 64]);
            $table->addColumn('enabled', Types::BOOLEAN, ['default' => false]);
            $table->addColumn('mode', Types::STRING, ['length' => 12, 'default' => 'shop']);
            $table->addColumn('palette', Types::STRING, ['length' => 16, 'default' => 'green']);
            $table->addColumn('description', Types::TEXT);
            $table->addColumn('contact_email', Types::STRING, ['length' => 255]);
            $table->addColumn('contact_phone', Types::STRING, ['length' => 64]);
            $table->addColumn('hours', Types::TEXT);
            $table->addColumn('product_ids', Types::JSON);
            $table->addColumn('logo_mime', Types::STRING, ['length' => 16, 'notnull' => false]);
            $table->addColumn('logo_data', Types::TEXT, ['notnull' => false]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['company_id'], 'UNIQ_STOREFRONT_COMPANY');
            $table->addUniqueIndex(['slug'], 'UNIQ_STOREFRONT_SLUG');
            $table->addForeignKeyConstraint('companies', ['company_id'], ['id'], ['onDelete' => 'CASCADE']);
        }
        if (! $schema->hasTable('storefront_requests')) {
            $table = $schema->createTable('storefront_requests');
            $table->addColumn('id', UlidType::NAME);
            $table->addColumn('storefront_id', UlidType::NAME);
            $table->addColumn('company_id', UlidType::NAME);
            $table->addColumn('request_key', Types::STRING, ['length' => 64]);
            $table->addColumn('kind', Types::STRING, ['length' => 12]);
            $table->addColumn('status', Types::STRING, ['length' => 12, 'default' => 'new']);
            $table->addColumn('name', Types::STRING, ['length' => 125]);
            $table->addColumn('email', Types::STRING, ['length' => 255]);
            $table->addColumn('phone', Types::STRING, ['length' => 64]);
            $table->addColumn('details', Types::TEXT);
            $table->addColumn('preferred_time', Types::STRING, ['length' => 32, 'notnull' => false]);
            $table->addColumn('quantity', Types::INTEGER, ['notnull' => false]);
            $table->addColumn('product_snapshot', Types::JSON, ['notnull' => false]);
            $table->addColumn('created_at', Types::DATETIME_IMMUTABLE);
            $table->addColumn('converted_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
            $table->addColumn('quote_id', UlidType::NAME, ['notnull' => false]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['storefront_id', 'request_key'], 'UNIQ_STOREFRONT_REQUEST_KEY');
            $table->addIndex(['company_id', 'created_at'], 'IDX_STOREFRONT_REQUEST_COMPANY_CREATED');
            $table->addForeignKeyConstraint('storefronts', ['storefront_id'], ['id'], ['onDelete' => 'CASCADE']);
            $table->addForeignKeyConstraint('companies', ['company_id'], ['id'], ['onDelete' => 'CASCADE']);
            $table->addForeignKeyConstraint('quotes', ['quote_id'], ['id'], ['onDelete' => 'SET NULL']);
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Preserve merchant storefront settings and submitted requests during code rollback.');
    }
}
