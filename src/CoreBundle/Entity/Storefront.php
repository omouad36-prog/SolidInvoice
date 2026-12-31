<?php

declare(strict_types=1);

namespace SolidInvoice\CoreBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\Uid\Ulid;

#[ORM\Entity]
#[ORM\Table(name: 'storefronts')]
class Storefront
{
    #[ORM\Id]
    #[ORM\Column(type: UlidType::NAME)]
    public Ulid $id;

    #[ORM\OneToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'company_id', nullable: false, unique: true, onDelete: 'CASCADE')]
    public Company $company;

    #[ORM\Column(length: 64, unique: true)]
    public string $slug = '';

    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    public bool $enabled = false;

    #[ORM\Column(length: 12, options: ['default' => 'shop'])]
    public string $mode = 'shop';

    #[ORM\Column(length: 16, options: ['default' => 'green'])]
    public string $palette = 'green';

    #[ORM\Column(type: Types::TEXT)]
    public string $description = '';

    #[ORM\Column(name: 'contact_email', length: 255)]
    public string $contactEmail = '';

    #[ORM\Column(name: 'contact_phone', length: 64)]
    public string $contactPhone = '';

    #[ORM\Column(type: Types::TEXT)]
    public string $hours = '';

    /** @var list<string> Explicitly published catalogue ULIDs; stale IDs are never displayed. */
    #[ORM\Column(name: 'product_ids', type: Types::JSON)]
    public array $productIds = [];

    #[ORM\Column(name: 'logo_mime', length: 16, nullable: true)]
    public ?string $logoMime = null;

    #[ORM\Column(name: 'logo_data', type: Types::TEXT, nullable: true)]
    public ?string $logoData = null;

    public function __construct(Company $company)
    {
        $this->id = new Ulid();
        $this->company = $company;
    }

    public function showsProducts(): bool
    {
        return in_array($this->mode, ['shop', 'both'], true);
    }

    public function showsServices(): bool
    {
        return in_array($this->mode, ['services', 'both'], true);
    }

    public function getLogoUrl(): ?string
    {
        if (! in_array($this->logoMime, ['image/png', 'image/jpeg', 'image/webp'], true) || $this->logoData === null) {
            return null;
        }

        return 'data:' . $this->logoMime . ';base64,' . $this->logoData;
    }
}
