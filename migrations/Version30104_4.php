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

use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use SolidInvoice\CoreBundle\Doctrine\Type\BigIntegerType;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Uid\Ulid;
use function trim;

/**
 * Additive migration for ZFacture Centralized Email & Payment Requests:
 * - Creates company-scoped invoice_payment_requests audit/rate-limit table
 * - Seeds email/reply_to setting for existing companies (using existing contact email when present)
 */
final class Version30104_4 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add invoice_payment_requests table for payment request tracking/rate-limiting and seed company email/reply_to setting';
    }

    public function isTransactional(): bool
    {
        return ! $this->platform instanceof AbstractMySQLPlatform && ! $this->platform instanceof OraclePlatform;
    }

    public function up(Schema $schema): void
    {
        if (! $schema->hasTable('invoice_payment_requests')) {
            $table = $schema->createTable('invoice_payment_requests');
            $table->addColumn('id', UlidType::NAME, ['notnull' => true]);
            $table->addColumn('company_id', UlidType::NAME, ['notnull' => true]);
            $table->addColumn('invoice_id', UlidType::NAME, ['notnull' => true]);
            $table->addColumn('sent_at', Types::DATETIME_IMMUTABLE, ['notnull' => true]);
            $table->addColumn('status', Types::STRING, ['length' => 20, 'notnull' => true, 'default' => 'accepted']);
            $table->addColumn('balance_amount', BigIntegerType::NAME, ['notnull' => true, 'default' => 0]);
            $table->addColumn('currency_code', Types::STRING, ['length' => 3, 'notnull' => true, 'default' => 'CAD']);
            $table->addColumn('recipient_count', Types::INTEGER, ['notnull' => true, 'default' => 0]);
            $table->addColumn('failure_reason', Types::TEXT, ['notnull' => false]);
            $table->addColumn('created', Types::DATETIME_IMMUTABLE, ['notnull' => true]);
            $table->addColumn('updated', Types::DATETIME_IMMUTABLE, ['notnull' => true]);

            $table->setPrimaryKey(['id']);
            $table->addIndex(['company_id', 'invoice_id', 'sent_at'], 'IDX_PAYMENT_REQ_COMPANY_INVOICE_SENT');
            $table->addIndex(['invoice_id'], 'IDX_PAYMENT_REQ_INVOICE');

            if ($schema->hasTable('companies')) {
                $table->addForeignKeyConstraint('companies', ['company_id'], ['id'], ['onDelete' => 'CASCADE'], 'FK_PAYMENT_REQ_COMPANY');
            }
            if ($schema->hasTable('invoices')) {
                $table->addForeignKeyConstraint('invoices', ['invoice_id'], ['id'], ['onDelete' => 'CASCADE'], 'FK_PAYMENT_REQ_INVOICE');
            }
        }
    }

    /**
     * @throws Exception
     */
    public function postUp(Schema $schema): void
    {
        if (! $schema->hasTable('companies') || ! $schema->hasTable('app_config')) {
            return;
        }

        $companyIds = $this->connection->fetchFirstColumn('SELECT id FROM companies');

        foreach ($companyIds as $rawCompanyId) {
            $existing = $this->connection->fetchOne(
                'SELECT COUNT(*) FROM app_config WHERE company_id = :companyId AND setting_key = :key',
                [
                    'companyId' => $rawCompanyId,
                    'key' => 'email/reply_to',
                ]
            );

            if ((int) $existing > 0) {
                continue;
            }

            $contactEmail = $this->connection->fetchOne(
                'SELECT setting_value FROM app_config WHERE company_id = :companyId AND setting_key = :key',
                [
                    'companyId' => $rawCompanyId,
                    'key' => 'system/company/contact_details/email',
                ]
            );

            $replyTo = is_string($contactEmail) && trim($contactEmail) !== '' ? trim($contactEmail) : null;

            $this->connection->executeStatement(
                'INSERT INTO app_config (id, company_id, setting_key, setting_value, description, field_type, form_options, default_value)
                 VALUES (:id, :companyId, :key, :value, :description, :fieldType, :formOptions, :defaultValue)',
                [
                    'id' => new Ulid(),
                    'companyId' => $rawCompanyId,
                    'key' => 'email/reply_to',
                    'value' => $replyTo,
                    'description' => null,
                    'fieldType' => EmailType::class,
                    'formOptions' => null,
                    'defaultValue' => null,
                ],
                [
                    'id' => UlidType::NAME,
                    'key' => Types::STRING,
                    'value' => Types::TEXT,
                    'description' => Types::TEXT,
                    'fieldType' => Types::STRING,
                    'formOptions' => Types::JSON,
                    'defaultValue' => Types::TEXT,
                ]
            );
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('invoice_payment_requests')) {
            $schema->dropTable('invoice_payment_requests');
        }
    }
}
