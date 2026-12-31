<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version30104_22 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add nullable automatic receipt delivery claim/status to invoices; no existing receipts are sent.';
    }

    public function isTransactional(): bool
    {
        return ! $this->platform instanceof AbstractMySQLPlatform && ! $this->platform instanceof OraclePlatform;
    }

    public function up(Schema $schema): void
    {
        $table = $schema->getTable('invoices');
        if (! $table->hasColumn('automatic_receipt_status')) {
            $table->addColumn('automatic_receipt_status', Types::STRING, ['length' => 12, 'notnull' => false]);
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Preserve receipt delivery claims during code rollback.');
    }
}
