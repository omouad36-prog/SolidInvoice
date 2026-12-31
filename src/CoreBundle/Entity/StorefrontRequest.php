<?php

declare(strict_types=1);

namespace SolidInvoice\CoreBundle\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use SolidInvoice\CoreBundle\Export\Attribute\ExportIgnore;
use SolidInvoice\QuoteBundle\Entity\Quote;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\Uid\Ulid;

#[ORM\Entity]
#[ORM\Table(name: 'storefront_requests')]
#[ORM\UniqueConstraint(name: 'UNIQ_STOREFRONT_REQUEST_KEY', columns: ['storefront_id', 'request_key'])]
#[ORM\Index(name: 'IDX_STOREFRONT_REQUEST_COMPANY_CREATED', columns: ['company_id', 'created_at'])]
class StorefrontRequest
{
    #[ORM\Id]
    #[ORM\Column(type: UlidType::NAME)]
    public Ulid $id;

    #[ORM\ManyToOne(targetEntity: Storefront::class)]
    #[ORM\JoinColumn(name: 'storefront_id', nullable: false, onDelete: 'CASCADE')]
    public Storefront $storefront;

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'company_id', nullable: false, onDelete: 'CASCADE')]
    public Company $company;

    #[ORM\Column(name: 'request_key', length: 64)]
    #[ExportIgnore]
    public string $requestKey;

    #[ORM\Column(length: 12)]
    public string $kind;

    #[ORM\Column(length: 12, options: ['default' => 'new'])]
    public string $status = 'new';

    #[ORM\Column(length: 125)]
    public string $name;

    #[ORM\Column(length: 255)]
    public string $email;

    #[ORM\Column(length: 64)]
    public string $phone = '';

    #[ORM\Column(type: Types::TEXT)]
    public string $details = '';

    #[ORM\Column(name: 'preferred_time', length: 32, nullable: true)]
    public ?string $preferredTime = null;

    #[ORM\Column(type: Types::INTEGER, nullable: true)]
    public ?int $quantity = null;

    /** @var array<string,mixed> Server-derived product/price/tax snapshot, never accepted from POST. */
    #[ORM\Column(name: 'product_snapshot', type: Types::JSON, nullable: true)]
    public ?array $productSnapshot = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    public DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'converted_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?DateTimeImmutable $convertedAt = null;

    #[ORM\ManyToOne(targetEntity: Quote::class)]
    #[ORM\JoinColumn(name: 'quote_id', nullable: true, onDelete: 'SET NULL')]
    public ?Quote $quote = null;

    public function __construct(Storefront $storefront, string $requestKey, string $kind, string $name, string $email)
    {
        $this->id = new Ulid();
        $this->storefront = $storefront;
        $this->company = $storefront->company;
        $this->requestKey = $requestKey;
        $this->kind = $kind;
        $this->name = $name;
        $this->email = $email;
        $this->createdAt = new DateTimeImmutable();
    }
}
