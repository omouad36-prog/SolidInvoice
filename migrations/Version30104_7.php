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

/** Preserve historic documents while versioning the corrected Canadian sale-discount policy. */
final class Version30104_7 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add Canadian sale-discount calculation policy without modifying historical totals';
    }

    public function isTransactional(): bool
    {
        return ! $this->platform instanceof AbstractMySQLPlatform && ! $this->platform instanceof OraclePlatform;
    }

    public function up(Schema $schema): void
    {
        foreach (['invoices', 'recurring_invoices', 'quotes'] as $name) {
            $this->abortIf(! $schema->hasTable($name), 'Expected billing table missing: ' . $name);
            $table = $schema->getTable($name);
            if (! $table->hasColumn('discount_percentage_basis_points')) {
                $table->addColumn('discount_percentage_basis_points', Types::BOOLEAN, ['default' => true, 'notnull' => true]);
            }
            if (! $table->hasColumn('canadian_sale_discount')) {
                $table->addColumn('canadian_sale_discount', Types::BOOLEAN, ['default' => false, 'notnull' => true]);
            }
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Preserve the calculation policy of issued documents.');
    }
}
