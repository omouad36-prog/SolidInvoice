<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version30104_21 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add nullable quote-response revision and client decision audit metadata.';
    }

    public function isTransactional(): bool
    {
        return ! $this->platform instanceof AbstractMySQLPlatform && ! $this->platform instanceof OraclePlatform;
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(! $schema->hasTable('quotes'), 'Missing quote table.');
        $table = $schema->getTable('quotes');
        if (! $table->hasColumn('client_response_revision')) {
            $table->addColumn('client_response_revision', Types::STRING, ['length' => 64, 'notnull' => false]);
        }
        if (! $table->hasColumn('client_response_contact')) {
            $table->addColumn('client_response_contact', Types::STRING, ['length' => 26, 'notnull' => false]);
        }
        if (! $table->hasColumn('client_response_at')) {
            $table->addColumn('client_response_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        }
        if (! $table->hasColumn('automatic_invoice_delivery')) {
            $table->addColumn('automatic_invoice_delivery', Types::STRING, ['length' => 20, 'notnull' => false]);
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Preserve recorded client quote decisions.');
    }
}
