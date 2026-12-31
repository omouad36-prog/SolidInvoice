<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version30104_23 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Preserve per-company payment reference history to prevent repeated annual activation or renewal.';
    }

    public function isTransactional(): bool
    {
        return ! $this->platform instanceof AbstractMySQLPlatform && ! $this->platform instanceof OraclePlatform;
    }

    public function up(Schema $schema): void
    {
        $table = $schema->getTable('companies');
        if (! $table->hasColumn('access_payment_reference_history')) {
            $table->addColumn('access_payment_reference_history', Types::JSON, ['notnull' => false]);
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Preserve previously applied annual payment reference hashes during code rollback.');
    }
}
