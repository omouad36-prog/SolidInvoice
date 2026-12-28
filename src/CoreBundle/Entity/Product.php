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
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use SolidInvoice\CoreBundle\Doctrine\Type\BigIntegerType;
use SolidInvoice\CoreBundle\Repository\ProductRepository;
use SolidInvoice\CoreBundle\Traits\Entity\CompanyAware;
use SolidInvoice\CoreBundle\Traits\Entity\TimeStampable;
use SolidInvoice\TaxBundle\Entity\Tax;
use Stringable;
use Symfony\Bridge\Doctrine\IdGenerator\UlidGenerator;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Table(name: Product::TABLE_NAME)]
#[ORM\Entity(repositoryClass: ProductRepository::class)]
#[ApiResource(
    shortName: 'Product',
    operations: [
        new GetCollection(),
        new Post(),
        new Get(),
        new Patch(),
        new Delete(),
    ],
    normalizationContext: [
        'groups' => ['product_api:read'],
        AbstractObjectNormalizer::SKIP_NULL_VALUES => false,
    ],
    denormalizationContext: [
        'groups' => ['product_api:write'],
    ],
)]
class Product implements Stringable
{
    final public const string TABLE_NAME = 'products';

    use CompanyAware;
    use TimeStampable;

    #[ORM\Column(name: 'id', type: UlidType::NAME)]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: UlidGenerator::class)]
    #[Groups(['product_api:read'])]
    private ?Ulid $id = null;

    #[ORM\Column(name: 'name', type: Types::STRING, length: 255)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    #[Groups(['product_api:read', 'product_api:write'])]
    private string $name = '';

    #[ORM\Column(name: 'sku', type: Types::STRING, length: 64, nullable: true)]
    #[Assert\Length(max: 64)]
    #[Groups(['product_api:read', 'product_api:write'])]
    private ?string $sku = null;

    #[ORM\Column(name: 'category', type: Types::STRING, length: 120, nullable: true)]
    #[Assert\Length(max: 120)]
    #[Groups(['product_api:read', 'product_api:write'])]
    private ?string $category = null;

    #[ORM\Column(name: 'description', type: Types::TEXT, nullable: true)]
    #[Groups(['product_api:read', 'product_api:write'])]
    private ?string $description = null;

    #[ORM\Column(name: 'price', type: BigIntegerType::NAME)]
    #[Groups(['product_api:read', 'product_api:write'])]
    #[ApiProperty(
        openapiContext: ['type' => 'number'],
        jsonSchemaContext: ['type' => 'number'],
    )]
    private BigNumber $price;

    #[ORM\Column(name: 'purchase_cost', type: BigIntegerType::NAME, nullable: true)]
    #[Groups(['product_api:read', 'product_api:write'])]
    #[ApiProperty(
        openapiContext: ['type' => 'number'],
        jsonSchemaContext: ['type' => 'number'],
    )]
    private ?BigNumber $purchaseCost = null;

    #[ORM\Column(name: 'size', type: Types::STRING, length: 64, nullable: true)]
    #[Assert\Length(max: 64)]
    #[Groups(['product_api:read', 'product_api:write'])]
    private ?string $size = null;

    #[ORM\Column(name: 'colour', type: Types::STRING, length: 64, nullable: true)]
    #[Assert\Length(max: 64)]
    #[Groups(['product_api:read', 'product_api:write'])]
    private ?string $colour = null;

    #[ORM\Column(name: 'image_path', type: Types::STRING, length: 255, nullable: true)]
    #[Groups(['product_api:read'])]
    private ?string $imagePath = null;

    #[ORM\Column(name: 'track_inventory', type: Types::BOOLEAN, options: ['default' => false])]
    #[Groups(['product_api:read', 'product_api:write'])]
    private bool $trackInventory = false;

    #[ORM\Column(name: 'stock_quantity', type: Types::INTEGER, nullable: true)]
    #[Assert\PositiveOrZero]
    #[Groups(['product_api:read', 'product_api:write'])]
    private ?int $stockQuantity = null;

    #[ORM\ManyToOne(targetEntity: Tax::class)]
    #[ORM\JoinColumn(name: 'default_tax_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    #[Groups(['product_api:read', 'product_api:write'])]
    private ?Tax $defaultTax = null;

    #[ORM\ManyToOne(targetEntity: Tax::class)]
    #[ORM\JoinColumn(name: 'secondary_tax_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    #[Groups(['product_api:read', 'product_api:write'])]
    private ?Tax $secondaryTax = null;

    #[ORM\Column(name: 'active', type: Types::BOOLEAN, options: ['default' => true])]
    #[Groups(['product_api:read', 'product_api:write'])]
    private bool $active = true;

    public function __construct()
    {
        $this->price = BigInteger::zero();
    }

    public function getId(): ?Ulid
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): self
    {
        $this->name = trim($name);

        return $this;
    }

    public function getSku(): ?string
    {
        return $this->sku;
    }

    public function setSku(?string $sku): self
    {
        $trimmed = $sku !== null ? trim($sku) : null;
        $this->sku = $trimmed === '' ? null : $trimmed;

        return $this;
    }

    public function getCategory(): ?string
    {
        return $this->category;
    }

    public function setCategory(?string $category): self
    {
        $trimmed = $category !== null ? trim($category) : null;
        $this->category = $trimmed === '' ? null : $trimmed;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): self
    {
        $this->description = $description;

        return $this;
    }

    public function getPrice(): BigNumber
    {
        return $this->price;
    }

    /**
     * @throws MathException
     */
    public function setPrice(BigNumber | float | int | string | null $price): self
    {
        if ($price === null || $price === '') {
            $this->price = BigInteger::zero();

            return $this;
        }

        if ($price instanceof BigNumber) {
            $this->price = $price->toBigDecimal()->toScale(0, RoundingMode::HalfUp)->toBigInteger();

            return $this;
        }

        $this->price = BigNumber::of($price)->toBigDecimal()->toScale(0, RoundingMode::HalfUp)->toBigInteger();

        return $this;
    }

    public function getPurchaseCost(): ?BigNumber
    {
        return $this->purchaseCost;
    }

    /**
     * @throws MathException
     */
    public function setPurchaseCost(BigNumber | float | int | string | null $purchaseCost): self
    {
        if ($purchaseCost === null || $purchaseCost === '') {
            $this->purchaseCost = null;

            return $this;
        }

        if ($purchaseCost instanceof BigNumber) {
            $this->purchaseCost = $purchaseCost->toBigDecimal()->toScale(0, RoundingMode::HalfUp)->toBigInteger();

            return $this;
        }

        $this->purchaseCost = BigNumber::of($purchaseCost)->toBigDecimal()->toScale(0, RoundingMode::HalfUp)->toBigInteger();

        return $this;
    }

    public function getProfit(): ?BigInteger
    {
        if (! $this->purchaseCost instanceof BigNumber) {
            return null;
        }

        return $this->price->toBigInteger()->minus($this->purchaseCost->toBigInteger());
    }

    public function getProfitMarginPercent(): ?float
    {
        $profit = $this->getProfit();
        if ($profit === null || $this->price->isZero()) {
            return null;
        }

        return round(($profit->toFloat() / $this->price->toFloat()) * 100, 1);
    }

    public function getSize(): ?string
    {
        return $this->size;
    }

    public function setSize(?string $size): self
    {
        $trimmed = $size !== null ? trim($size) : null;
        $this->size = $trimmed === '' ? null : $trimmed;

        return $this;
    }

    public function getColour(): ?string
    {
        return $this->colour;
    }

    public function setColour(?string $colour): self
    {
        $trimmed = $colour !== null ? trim($colour) : null;
        $this->colour = $trimmed === '' ? null : $trimmed;

        return $this;
    }

    public function getImagePath(): ?string
    {
        return $this->imagePath;
    }

    public function setImagePath(?string $imagePath): self
    {
        $trimmed = $imagePath !== null ? trim($imagePath) : null;
        $this->imagePath = $trimmed === '' ? null : $trimmed;

        return $this;
    }

    public function isTrackInventory(): bool
    {
        return $this->trackInventory;
    }

    public function setTrackInventory(bool $trackInventory): self
    {
        $this->trackInventory = $trackInventory;
        if (! $trackInventory) {
            $this->stockQuantity = null;
        }

        return $this;
    }

    public function getStockQuantity(): ?int
    {
        return $this->stockQuantity;
    }

    public function setStockQuantity(?int $stockQuantity): self
    {
        $this->stockQuantity = $stockQuantity;

        return $this;
    }

    public function getDefaultTax(): ?Tax
    {
        return $this->defaultTax;
    }

    public function setDefaultTax(?Tax $defaultTax): self
    {
        $this->defaultTax = $defaultTax;

        return $this;
    }

    public function getSecondaryTax(): ?Tax
    {
        return $this->secondaryTax;
    }

    public function setSecondaryTax(?Tax $secondaryTax): self
    {
        $this->secondaryTax = $secondaryTax;

        return $this;
    }

    /**
     * @return list<Tax>
     */
    public function getConfiguredTaxes(): array
    {
        $taxes = [];

        if ($this->defaultTax instanceof Tax) {
            $taxes[] = $this->defaultTax;
        }

        if (
            $this->secondaryTax instanceof Tax
            && ($this->defaultTax === null || ! $this->secondaryTax->getId()->equals($this->defaultTax->getId()))
        ) {
            $taxes[] = $this->secondaryTax;
        }

        return $taxes;
    }

    public function getDisplayLabel(): string
    {
        $parts = [$this->name];
        $variants = array_filter([$this->size, $this->colour], static fn (?string $v): bool => $v !== null && $v !== '');
        if ($variants !== []) {
            $parts[] = '(' . implode(' / ', $variants) . ')';
        }
        if ($this->sku !== null && $this->sku !== '') {
            $parts[] = '[' . $this->sku . ']';
        }

        return implode(' ', $parts);
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function setActive(bool $active): self
    {
        $this->active = $active;

        return $this;
    }

    public function __toString(): string
    {
        return $this->getDisplayLabel();
    }
}
