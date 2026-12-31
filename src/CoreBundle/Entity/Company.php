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

use const PHP_URL_HOST;
use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use SolidInvoice\ClientBundle\Entity\Address;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Entity\Contact;
use SolidInvoice\ClientBundle\Entity\Credit;
use SolidInvoice\CoreBundle\Enum\CompanyAccessStatus;
use SolidInvoice\CoreBundle\Repository\CompanyRepository;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Entity\InvoiceReminder;
use SolidInvoice\InvoiceBundle\Entity\Line as InvoieLine;
use SolidInvoice\InvoiceBundle\Entity\RecurringInvoice;
use SolidInvoice\NotificationBundle\Entity\TransportSetting;
use SolidInvoice\NotificationBundle\Entity\UserNotification;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Entity\PaymentMethod;
use SolidInvoice\QuoteBundle\Entity\Line as QuoteLine;
use SolidInvoice\QuoteBundle\Entity\Quote;
use SolidInvoice\SettingsBundle\Entity\Setting;
use SolidInvoice\TaxBundle\Entity\Tax;
use SolidInvoice\UserBundle\Entity\ApiToken;
use SolidInvoice\UserBundle\Entity\ApiTokenHistory;
use SolidInvoice\UserBundle\Entity\User;
use SolidInvoice\UserBundle\Entity\UserInvitation;
use SolidWorx\Platform\PlatformBundle\Feature\SubscribableInterface;
use Stringable;
use Symfony\Bridge\Doctrine\IdGenerator\UlidGenerator;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Validator\Constraints as Assert;
use function function_exists;
use function idn_to_ascii;
use function is_string;
use function parse_url;
use function preg_replace;
use function rtrim;
use function str_contains;
use function strtolower;
use function trim;

#[ORM\Table(name: Company::TABLE_NAME)]
#[ORM\Entity(repositoryClass: CompanyRepository::class)]
#[UniqueEntity(fields: ['customDomain'], ignoreNull: true)]
class Company implements Stringable, SubscribableInterface
{
    final public const string TABLE_NAME = 'companies';

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: UlidGenerator::class)]
    #[ORM\Column(type: UlidType::NAME, unique: true)]
    private Ulid $id;

    #[ORM\Column(type: Types::STRING, length: 255)]
    #[Assert\NotBlank()]
    #[Assert\Length(max: 45, maxMessage: 'The company name cannot be longer than {{ limit }} characters.')]
    private string $name;

    /**
     * @var Collection<int, User>
     */
    #[ORM\ManyToMany(targetEntity: User::class, mappedBy: 'companies')]
    private Collection $users;

    #[Assert\NotBlank()]
    public ?string $currency = '';

    #[ORM\Column(name: 'custom_domain', type: Types::STRING, length: 253, unique: true, nullable: true)]
    #[Assert\Length(max: 253)]
    #[Assert\Hostname(requireTld: true)]
    private ?string $customDomain = null;

    #[ORM\Column(name: 'access_status', type: Types::STRING, length: 20, enumType: CompanyAccessStatus::class, options: ['default' => CompanyAccessStatus::Pending->value])]
    private CompanyAccessStatus $accessStatus = CompanyAccessStatus::Pending;

    #[ORM\Column(name: 'access_activated_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $accessActivatedAt = null;

    #[ORM\Column(name: 'access_expires_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $accessExpiresAt = null;

    #[ORM\Column(name: 'access_is_pilot', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $accessIsPilot = false;

    #[ORM\Column(name: 'access_payment_reference', type: Types::STRING, length: 128, nullable: true)]
    private ?string $accessPaymentReference = null;

    /** @var list<string>|null Hashes of references previously applied to this entitlement. */
    #[ORM\Column(name: 'access_payment_reference_history', type: Types::JSON, nullable: true)]
    private ?array $accessPaymentReferenceHistory = null;

    #[ORM\Column(name: 'access_notes', type: Types::TEXT, nullable: true)]
    private ?string $accessNotes = null;

    // Updated atomically with a row lock by AutoIncrementIdGenerator, not by ordinary company settings edits.
    #[ORM\Column(name: 'invoice_number_sequence', type: Types::BIGINT, nullable: true)]
    private int|string|null $invoiceNumberSequence = null;

    #[ORM\Column(name: 'quote_number_sequence', type: Types::BIGINT, nullable: true)]
    private int|string|null $quoteNumberSequence = null;

    public function getInvoiceNumberSequence(): int|string|null
    {
        return $this->invoiceNumberSequence;
    }

    public function getQuoteNumberSequence(): int|string|null
    {
        return $this->quoteNumberSequence;
    }

    // Related entities: Only added here to enable orphan removal
    /**
     * @var Collection<int, ApiTokenHistory>
     */
    #[ORM\OneToMany(targetEntity: ApiTokenHistory::class, mappedBy: 'company', cascade: ['persist'], orphanRemoval: true)]
    public Collection $apiTokenHistories;

    /**
     * @var Collection<int, Tax>
     */
    #[ORM\OneToMany(targetEntity: Tax::class, mappedBy: 'company', cascade: ['persist'], orphanRemoval: true)]
    public Collection $taxes;

    /**
     * @var Collection<int, Address>
     */
    #[ORM\OneToMany(targetEntity: Address::class, mappedBy: 'company', cascade: ['persist'], orphanRemoval: true)]
    public Collection $addresses;

    /**
     * @var Collection<int, Client>
     */
    #[ORM\OneToMany(targetEntity: Client::class, mappedBy: 'company', cascade: ['persist'], orphanRemoval: true)]
    public Collection $clients;

    /**
     * @var Collection<int, Contact>
     */
    #[ORM\OneToMany(targetEntity: Contact::class, mappedBy: 'company', cascade: ['persist'], orphanRemoval: true)]
    public Collection $contacts;

    /**
     * @var Collection<int, Credit>
     */
    #[ORM\OneToMany(targetEntity: Credit::class, mappedBy: 'company', cascade: ['persist'], orphanRemoval: true)]
    public Collection $credit;

    /**
     * @var Collection<int, UserInvitation>
     */
    #[ORM\OneToMany(targetEntity: UserInvitation::class, mappedBy: 'company', cascade: ['persist'], orphanRemoval: true)]
    public Collection $userInvitations;

    /**
     * @var Collection<int, ApiToken>
     */
    #[ORM\OneToMany(targetEntity: ApiToken::class, mappedBy: 'company', cascade: ['persist'], orphanRemoval: true)]
    public Collection $apiTokens;

    /**
     * @var Collection<int, Setting>
     */
    #[ORM\OneToMany(targetEntity: Setting::class, mappedBy: 'company', cascade: ['persist'], orphanRemoval: true)]
    public Collection $settings;

    /**
     * @var Collection<int, Quote>
     */
    #[ORM\OneToMany(targetEntity: Quote::class, mappedBy: 'company', cascade: ['persist'], orphanRemoval: true)]
    public Collection $quotes;

    /**
     * @var Collection<int, QuoteLine>
     */
    #[ORM\OneToMany(targetEntity: QuoteLine::class, mappedBy: 'company', cascade: ['persist'], orphanRemoval: true)]
    public Collection $quoteLines;

    /**
     * @var Collection<int, PaymentMethod>
     */
    #[ORM\OneToMany(targetEntity: PaymentMethod::class, mappedBy: 'company', cascade: ['persist'], orphanRemoval: true)]
    public Collection $paymentMethods;

    /**
     * @var Collection<int, Payment>
     */
    #[ORM\OneToMany(targetEntity: Payment::class, mappedBy: 'company', cascade: ['persist'], orphanRemoval: true)]
    public Collection $payments;

    /**
     * @var Collection<int, UserNotification>
     */
    #[ORM\OneToMany(targetEntity: UserNotification::class, mappedBy: 'company', cascade: ['persist'], orphanRemoval: true)]
    public Collection $userNotifications;

    /**
     * @var Collection<int, TransportSetting>
     */
    #[ORM\OneToMany(targetEntity: TransportSetting::class, mappedBy: 'company', cascade: ['persist'], orphanRemoval: true)]
    public Collection $transportSettings;

    /**
     * @var Collection<int, Invoice>
     */
    #[ORM\OneToMany(targetEntity: Invoice::class, mappedBy: 'company', cascade: ['persist'], orphanRemoval: true)]
    public Collection $invoices;

    /**
     * @var Collection<int, RecurringInvoice>
     */
    #[ORM\OneToMany(targetEntity: RecurringInvoice::class, mappedBy: 'company', cascade: ['persist'], orphanRemoval: true)]
    public Collection $recurringInvoices;

    /**
     * @var Collection<int, InvoieLine>
     */
    #[ORM\OneToMany(targetEntity: InvoieLine::class, mappedBy: 'company', cascade: ['persist'], orphanRemoval: true)]
    public Collection $invoiceLines;

    /**
     * @var Collection<int, InvoiceReminder>
     */
    #[ORM\OneToMany(targetEntity: InvoiceReminder::class, mappedBy: 'company', cascade: ['persist'], orphanRemoval: true)]
    public Collection $invoiceReminders;

    public function __construct()
    {
        $this->apiTokenHistories = new ArrayCollection();
        $this->taxes = new ArrayCollection();
        $this->addresses = new ArrayCollection();
        $this->clients = new ArrayCollection();
        $this->contacts = new ArrayCollection();
        $this->credit = new ArrayCollection();
        $this->userInvitations = new ArrayCollection();
        $this->apiTokens = new ArrayCollection();
        $this->settings = new ArrayCollection();
        $this->quotes = new ArrayCollection();
        $this->quoteLines = new ArrayCollection();
        $this->paymentMethods = new ArrayCollection();
        $this->payments = new ArrayCollection();
        $this->userNotifications = new ArrayCollection();
        $this->transportSettings = new ArrayCollection();
        $this->invoices = new ArrayCollection();
        $this->recurringInvoices = new ArrayCollection();
        $this->invoiceLines = new ArrayCollection();
        $this->users = new ArrayCollection();
        $this->invoiceReminders = new ArrayCollection();
        $this->id = new Ulid();
    }

    public function getId(): Ulid
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): self
    {
        $this->name = $name;

        return $this;
    }

    public function __toString(): string
    {
        return $this->name;
    }

    /**
     * @return Collection<int, User>
     */
    public function getUsers(): Collection
    {
        return $this->users;
    }

    public function addUser(User $user): self
    {
        if (! $this->users->contains($user)) {
            $this->users->add($user);
            $user->addCompany($this);
        }

        return $this;
    }

    public function removeUser(User $user): self
    {
        if ($this->users->removeElement($user)) {
            $user->removeCompany($this);
        }

        return $this;
    }

    public function getCustomDomain(): ?string
    {
        return $this->customDomain;
    }

    public function setCustomDomain(?string $customDomain): self
    {
        $this->customDomain = self::normalizeCustomDomain($customDomain);

        return $this;
    }

    public static function normalizeCustomDomain(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        if (str_contains($value, '://')) {
            $host = parse_url($value, PHP_URL_HOST);
            if (is_string($host) && $host !== '') {
                $value = $host;
            }
        }

        // strip path / query / fragment if any leaked in
        $value = preg_replace('~[/?#].*$~', '', $value) ?? $value;
        $value = preg_replace('~:\d+$~', '', $value) ?? $value;
        $value = rtrim($value, '.');
        $value = strtolower($value);

        if (function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($value);
            if (is_string($ascii) && $ascii !== '') {
                $value = $ascii;
            }
        }

        return $value === '' ? null : $value;
    }

    public function getAccessStatus(): CompanyAccessStatus
    {
        return $this->accessStatus;
    }

    public function setAccessStatus(CompanyAccessStatus $accessStatus): self
    {
        $this->accessStatus = $accessStatus;

        return $this;
    }

    public function getEffectiveAccessStatus(?DateTimeImmutable $now = null): CompanyAccessStatus
    {
        $now ??= new DateTimeImmutable('now');

        if (
            $this->accessStatus === CompanyAccessStatus::Active
            && $this->accessExpiresAt instanceof DateTimeImmutable
            && $this->accessExpiresAt <= $now
        ) {
            return CompanyAccessStatus::Expired;
        }

        return $this->accessStatus;
    }

    public function getAccessActivatedAt(): ?DateTimeImmutable
    {
        return $this->accessActivatedAt;
    }

    public function setAccessActivatedAt(?DateTimeImmutable $accessActivatedAt): self
    {
        $this->accessActivatedAt = $accessActivatedAt;

        return $this;
    }

    public function getAccessExpiresAt(): ?DateTimeImmutable
    {
        return $this->accessExpiresAt;
    }

    public function setAccessExpiresAt(?DateTimeImmutable $accessExpiresAt): self
    {
        $this->accessExpiresAt = $accessExpiresAt;

        return $this;
    }

    public function isAccessIsPilot(): bool
    {
        return $this->accessIsPilot;
    }

    public function setAccessIsPilot(bool $accessIsPilot): self
    {
        $this->accessIsPilot = $accessIsPilot;

        return $this;
    }

    public function getAccessPaymentReference(): ?string
    {
        return $this->accessPaymentReference;
    }

    public function setAccessPaymentReference(?string $accessPaymentReference): self
    {
        // Preserve the pre-upgrade current reference on the next paid action.
        foreach ([$this->accessPaymentReference, $accessPaymentReference] as $reference) {
            if ($reference !== null && trim($reference) !== '') {
                $hash = self::referenceHash($reference);
                if (! in_array($hash, $this->accessPaymentReferenceHistory ?? [], true)) {
                    $this->accessPaymentReferenceHistory[] = $hash;
                }
            }
        }
        $this->accessPaymentReference = $accessPaymentReference;

        return $this;
    }

    public function hasUsedAccessPaymentReference(string $reference): bool
    {
        $hash = self::referenceHash($reference);

        return in_array($hash, $this->accessPaymentReferenceHistory ?? [], true)
            || ($this->accessPaymentReference !== null && hash_equals(self::referenceHash($this->accessPaymentReference), $hash));
    }

    private static function referenceHash(string $reference): string
    {
        return hash('sha256', mb_strtolower(trim($reference)));
    }

    public function getAccessNotes(): ?string
    {
        return $this->accessNotes;
    }

    public function setAccessNotes(?string $accessNotes): self
    {
        $this->accessNotes = $accessNotes;

        return $this;
    }

    /**
     * State seen by an administrator before submitting an access change.
     * Store no additional data: the comparison is made under a database row lock.
     */
    public function getAccessRevision(): string
    {
        return hash('sha256', serialize([
            $this->accessStatus->value,
            $this->accessActivatedAt?->getTimestamp(),
            $this->accessExpiresAt?->getTimestamp(),
            $this->accessIsPilot,
            $this->accessPaymentReference,
            $this->accessNotes,
        ]));
    }

    /**
     * Commercial enforcement also applies to unattended billing tasks.
     */
    public function allowsCommercialOperations(string $enforcement, ?DateTimeImmutable $now = null): bool
    {
        return in_array(strtolower(trim($enforcement)), ['', '0', 'false', 'off', 'no'], true)
            || $this->getEffectiveAccessStatus($now) === CompanyAccessStatus::Active;
    }

    public function activateAnnual(
        DateTimeImmutable $now,
        ?string $paymentReference = null,
        ?string $notes = null,
    ): self {
        $this->accessStatus = CompanyAccessStatus::Active;
        $this->accessActivatedAt = $now;
        $this->accessExpiresAt = $now->modify('+12 months');
        $this->accessIsPilot = false;
        if ($paymentReference !== null) {
            $this->setAccessPaymentReference($paymentReference);
        }
        if ($notes !== null) {
            $this->accessNotes = $notes;
        }

        return $this;
    }

    public function renewAnnual(
        DateTimeImmutable $now,
        ?string $paymentReference = null,
        ?string $notes = null,
    ): self {
        $base = ($this->accessExpiresAt instanceof DateTimeImmutable && $this->accessExpiresAt > $now)
            ? $this->accessExpiresAt
            : $now;

        $this->accessStatus = CompanyAccessStatus::Active;
        $this->accessActivatedAt ??= $now;
        $this->accessExpiresAt = $base->modify('+12 months');
        $this->accessIsPilot = false;
        if ($paymentReference !== null) {
            $this->setAccessPaymentReference($paymentReference);
        }
        if ($notes !== null) {
            $this->accessNotes = $notes;
        }

        return $this;
    }

    public function grantPilot(
        DateTimeImmutable $now,
        ?DateTimeImmutable $expiresAt = null,
        ?string $notes = null,
    ): self {
        $this->accessStatus = CompanyAccessStatus::Active;
        $this->accessActivatedAt = $now;
        $this->accessExpiresAt = $expiresAt ?? $now->modify('+12 months');
        $this->accessIsPilot = true;
        if ($notes !== null) {
            $this->accessNotes = $notes;
        }

        return $this;
    }

    public function suspend(?string $notes = null): self
    {
        $this->accessStatus = CompanyAccessStatus::Suspended;
        if ($notes !== null) {
            $this->accessNotes = $notes;
        }

        return $this;
    }

    public function markExpired(?DateTimeImmutable $expiredAt = null, ?string $notes = null): self
    {
        $this->accessStatus = CompanyAccessStatus::Expired;
        if ($expiredAt instanceof DateTimeImmutable) {
            $this->accessExpiresAt = $expiredAt;
        }
        if ($notes !== null) {
            $this->accessNotes = $notes;
        }

        return $this;
    }

    public function markPending(?string $notes = null): self
    {
        $this->accessStatus = CompanyAccessStatus::Pending;
        if ($notes !== null) {
            $this->accessNotes = $notes;
        }

        return $this;
    }
}
