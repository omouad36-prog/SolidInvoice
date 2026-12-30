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
 * Match the three nullable fields added to the locked SolidWorx user model.
 * Existing users inherit the application/company locale and timezone defaults.
 */
final class Version30104_5 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add nullable user timezone, locale and preferences for upgraded platform authentication';
    }

    public function isTransactional(): bool
    {
        return ! $this->platform instanceof AbstractMySQLPlatform && ! $this->platform instanceof OraclePlatform;
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(! $schema->hasTable('users'), 'Expected existing users table is missing.');

        $table = $schema->getTable('users');

        if (! $table->hasColumn('timezone')) {
            $table->addColumn('timezone', Types::STRING, ['length' => 64, 'notnull' => false]);
        }

        if (! $table->hasColumn('locale')) {
            $table->addColumn('locale', Types::STRING, ['length' => 16, 'notnull' => false]);
        }

        if (! $table->hasColumn('preferences')) {
            $table->addColumn('preferences', Types::JSON, ['notnull' => false]);
        }
    }

    public function down(Schema $schema): void
    {
        // An older application can ignore these nullable fields. Never erase
        // saved preferences during a code rollback.
        $this->throwIrreversibleMigrationException('Preserve user locale, timezone and preferences.');
    }
}
