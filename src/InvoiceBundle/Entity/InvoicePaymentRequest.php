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

namespace SolidInvoice\InvoiceBundle\Entity;

use Brick\Math\BigInteger;
use Brick\Math\BigNumber;
use Brick\Math\RoundingMode;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use SolidInvoice\CoreBundle\Doctrine\Type\BigIntegerType;
use SolidInvoice\CoreBundle\Traits\Entity\CompanyAware;
use SolidInvoice\CoreBundle\Traits\Entity\TimeStampable;
use SolidInvoice\InvoiceBundle\Repository\InvoicePaymentRequestRepository;
use Symfony\Bridge\Doctrine\IdGenerator\UlidGenerator;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\Uid\Ulid;

#[ORM\Table(name: InvoicePaymentRequest::TABLE_NAME)]
#[ORM\Index(name: 'IDX_PAYMENT_REQ_COMPANY_INVOICE_SENT', columns: ['company_id', 'invoice_id', 'sent_at'])]
#[ORM\Entity(repositoryClass: InvoicePaymentRequestRepository::class)]
class InvoicePaymentRequest
{
    final public const string TABLE_NAME = 'invoice_payment_requests';

    public const string STATUS_ACCEPTED = 'accepted';
    public const string STATUS_FAILED = 'failed';

    use CompanyAware;
    use TimeStampable;

    #[ORM\Column(name: 'id', type: UlidType::NAME)]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: UlidGenerator::class)]
    private ?Ulid $id = null;

    #[ORM\ManyToOne(targetEntity: Invoice::class)]
    #[ORM\JoinColumn(name: 'invoice_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Invoice $invoice;

    #[ORM\Column(name: 'sent_at', type: Types::DATETIME_IMMUTABLE, nullable: false)]
    private DateTimeImmutable $sentAt;

    #[ORM\Column(name: 'status', type: Types::STRING, length: 20, nullable: false)]
    private string $status = self::STATUS_ACCEPTED;

    #[ORM\Column(name: 'balance_amount', type: BigIntegerType::NAME, nullable: false)]
    private BigInteger $balanceAmount;

    #[ORM\Column(name: 'currency_code', type: Types::STRING, length: 3, nullable: false)]
    private string $currencyCode = 'CAD';

    #[ORM\Column(name: 'recipient_count', type: Types::INTEGER, nullable: false)]
    private int $recipientCount = 0;

    #[ORM\Column(name: 'failure_reason', type: Types::TEXT, nullable: true)]
    private ?string $failureReason = null;

    public function __construct()
    {
        $this->sentAt = new DateTimeImmutable();
        $this->balanceAmount = BigInteger::zero();
    }

    public function getId(): ?Ulid
    {
        return $this->id;
    }

    public function getInvoice(): Invoice
    {
        return $this->invoice;
    }

    public function setInvoice(Invoice $invoice): self
    {
        $this->invoice = $invoice;

        return $this;
    }

    public function getSentAt(): DateTimeImmutable
    {
        return $this->sentAt;
    }

    public function setSentAt(DateTimeImmutable $sentAt): self
    {
        $this->sentAt = $sentAt;

        return $this;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): self
    {
        $this->status = $status;

        return $this;
    }

    public function getBalanceAmount(): BigInteger
    {
        return $this->balanceAmount;
    }

    public function setBalanceAmount(BigNumber | int | string $balanceAmount): self
    {
        $this->balanceAmount = $balanceAmount instanceof BigNumber
            ? $balanceAmount->toBigDecimal()->toScale(0, RoundingMode::HalfUp)->toBigInteger()
            : BigInteger::of($balanceAmount);

        return $this;
    }

    public function getCurrencyCode(): string
    {
        return $this->currencyCode;
    }

    public function setCurrencyCode(string $currencyCode): self
    {
        $this->currencyCode = $currencyCode;

        return $this;
    }

    public function getRecipientCount(): int
    {
        return $this->recipientCount;
    }

    public function setRecipientCount(int $recipientCount): self
    {
        $this->recipientCount = $recipientCount;

        return $this;
    }

    public function getFailureReason(): ?string
    {
        return $this->failureReason;
    }

    public function setFailureReason(?string $failureReason): self
    {
        $this->failureReason = $failureReason;

        return $this;
    }
}
