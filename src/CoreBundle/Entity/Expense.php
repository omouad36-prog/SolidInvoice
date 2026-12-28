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

namespace SolidInvoice\CoreBundle\Entity;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use Brick\Math\BigInteger;
use Brick\Math\BigNumber;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use SolidInvoice\CoreBundle\Doctrine\Type\BigIntegerType;
use SolidInvoice\CoreBundle\Enum\ExpenseCategory;
use SolidInvoice\CoreBundle\Repository\ExpenseRepository;
use SolidInvoice\CoreBundle\Traits\Entity\CompanyAware;
use SolidInvoice\CoreBundle\Traits\Entity\TimeStampable;
use Stringable;
use Symfony\Bridge\Doctrine\IdGenerator\UlidGenerator;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Table(name: Expense::TABLE_NAME)]
#[ORM\Entity(repositoryClass: ExpenseRepository::class)]
#[ApiResource(
    shortName: 'Expense',
    operations: [
        new GetCollection(),
        new Post(),
        new Get(),
        new Patch(),
        new Delete(),
    ],
    normalizationContext: [
        'groups' => ['expense_api:read'],
        AbstractObjectNormalizer::SKIP_NULL_VALUES => false,
    ],
    denormalizationContext: [
        'groups' => ['expense_api:write'],
    ],
)]
class Expense implements Stringable
{
    final public const string TABLE_NAME = 'expenses';

    use CompanyAware;
    use TimeStampable;

    #[ORM\Column(name: 'id', type: UlidType::NAME)]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: UlidGenerator::class)]
    #[Groups(['expense_api:read'])]
    private ?Ulid $id = null;

    #[ORM\Column(name: 'description', type: Types::STRING, length: 255)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    #[Groups(['expense_api:read', 'expense_api:write'])]
    private string $description = '';

    #[ORM\Column(name: 'vendor', type: Types::STRING, length: 180, nullable: true)]
    #[Assert\Length(max: 180)]
    #[Groups(['expense_api:read', 'expense_api:write'])]
    private ?string $vendor = null;

    #[ORM\Column(name: 'category', type: Types::STRING, length: 64, options: ['default' => 'other'])]
    #[Assert\NotBlank]
    #[Assert\Length(max: 64)]
    #[Groups(['expense_api:read', 'expense_api:write'])]
    private string $category = ExpenseCategory::Other->value;

    #[ORM\Column(name: 'amount', type: BigIntegerType::NAME)]
    #[Groups(['expense_api:read', 'expense_api:write'])]
    #[ApiProperty(
        openapiContext: ['type' => 'number'],
        jsonSchemaContext: ['type' => 'number'],
    )]
    private BigNumber $amount;

    #[ORM\Column(name: 'tax_amount', type: BigIntegerType::NAME, nullable: true)]
    #[Groups(['expense_api:read', 'expense_api:write'])]
    #[ApiProperty(
        openapiContext: ['type' => 'number'],
        jsonSchemaContext: ['type' => 'number'],
    )]
    private ?BigNumber $taxAmount = null;

    #[ORM\Column(name: 'expense_date', type: Types::DATE_IMMUTABLE)]
    #[Assert\NotNull]
    #[Groups(['expense_api:read', 'expense_api:write'])]
    private DateTimeImmutable $expenseDate;

    #[ORM\Column(name: 'payment_method', type: Types::STRING, length: 64, options: ['default' => 'interac'])]
    #[Assert\NotBlank]
    #[Assert\Length(max: 64)]
    #[Groups(['expense_api:read', 'expense_api:write'])]
    private string $paymentMethod = 'interac';

    #[ORM\Column(name: 'reference', type: Types::STRING, length: 128, nullable: true)]
    #[Assert\Length(max: 128)]
    #[Groups(['expense_api:read', 'expense_api:write'])]
    private ?string $reference = null;

    #[ORM\Column(name: 'notes', type: Types::TEXT, nullable: true)]
    #[Groups(['expense_api:read', 'expense_api:write'])]
    private ?string $notes = null;

    public function __construct()
    {
        $this->amount = BigInteger::zero();
        $this->expenseDate = new DateTimeImmutable('today');
    }

    public function getId(): ?Ulid
    {
        return $this->id;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    public function setDescription(string $description): self
    {
        $this->description = trim($description);

        return $this;
    }

    public function getVendor(): ?string
    {
        return $this->vendor;
    }

    public function setVendor(?string $vendor): self
    {
        $trimmed = $vendor !== null ? trim($vendor) : null;
        $this->vendor = $trimmed === '' ? null : $trimmed;

        return $this;
    }

    public function getCategory(): string
    {
        return $this->category;
    }

    public function setCategory(string $category): self
    {
        $this->category = $category;

        return $this;
    }

    public function getCategoryLabelKey(): string
    {
        $enum = ExpenseCategory::tryFrom($this->category);

        return $enum?->labelKey() ?? ExpenseCategory::Other->labelKey();
    }

    public function getAmount(): BigNumber
    {
        return $this->amount;
    }

    /**
     * @throws MathException
     */
    public function setAmount(BigNumber | float | int | string | null $amount): self
    {
        if ($amount === null || $amount === '') {
            $this->amount = BigInteger::zero();

            return $this;
        }

        if ($amount instanceof BigNumber) {
            $this->amount = $amount->toBigDecimal()->toScale(0, RoundingMode::HalfUp)->toBigInteger();

            return $this;
        }

        $this->amount = BigNumber::of($amount)->toBigDecimal()->toScale(0, RoundingMode::HalfUp)->toBigInteger();

        return $this;
    }

    public function getTaxAmount(): ?BigNumber
    {
        return $this->taxAmount;
    }

    /**
     * @throws MathException
     */
    public function setTaxAmount(BigNumber | float | int | string | null $taxAmount): self
    {
        if ($taxAmount === null || $taxAmount === '') {
            $this->taxAmount = null;

            return $this;
        }

        if ($taxAmount instanceof BigNumber) {
            $this->taxAmount = $taxAmount->toBigDecimal()->toScale(0, RoundingMode::HalfUp)->toBigInteger();

            return $this;
        }

        $this->taxAmount = BigNumber::of($taxAmount)->toBigDecimal()->toScale(0, RoundingMode::HalfUp)->toBigInteger();

        return $this;
    }

    public function getExpenseDate(): DateTimeImmutable
    {
        return $this->expenseDate;
    }

    public function setExpenseDate(DateTimeImmutable $expenseDate): self
    {
        $this->expenseDate = $expenseDate;

        return $this;
    }

    public function getPaymentMethod(): string
    {
        return $this->paymentMethod;
    }

    public function setPaymentMethod(string $paymentMethod): self
    {
        $this->paymentMethod = $paymentMethod;

        return $this;
    }

    public function getReference(): ?string
    {
        return $this->reference;
    }

    public function setReference(?string $reference): self
    {
        $trimmed = $reference !== null ? trim($reference) : null;
        $this->reference = $trimmed === '' ? null : $trimmed;

        return $this;
    }

    public function getNotes(): ?string
    {
        return $this->notes;
    }

    public function setNotes(?string $notes): self
    {
        $trimmed = $notes !== null ? trim($notes) : null;
        $this->notes = $trimmed === '' ? null : $trimmed;

        return $this;
    }

    public function __toString(): string
    {
        return $this->description;
    }
}
