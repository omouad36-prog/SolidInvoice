<?php

declare(strict_types=1);

namespace SolidInvoice\QuoteBundle\Security;

use DateTimeImmutable;
use DateTimeZone;
use SolidInvoice\ClientBundle\Entity\Contact;
use SolidInvoice\QuoteBundle\Entity\Quote;
use SolidInvoice\QuoteBundle\Enum\QuoteStatus;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Ulid;

final readonly class QuoteResponseToken
{
    public function __construct(#[Autowire('%kernel.secret%')] private string $secret)
    {
    }

    public function issue(Quote $quote, Contact $contact, string $locale, string $timezone = 'America/Toronto'): ?string
    {
        if ($quote->getStatus() !== QuoteStatus::Pending || ! $quote->getId() instanceof Ulid || ! $contact->getId() instanceof Ulid
            || $quote->getClientResponseRevision() === null || ! $quote->getUsers()->contains($contact)
            || ! in_array($locale, ['fr', 'en'], true)) {
            return null;
        }

        $expires = time() + 7 * 86400;
        if ($quote->getDue() !== null) {
            try {
                $zone = new DateTimeZone($timezone);
            } catch (\Throwable) {
                $zone = new DateTimeZone('America/Toronto');
            }
            $deadline = new DateTimeImmutable($quote->getDue()->format('Y-m-d') . ' 23:59:59', $zone);
            $expires = min($expires, $deadline->getTimestamp());
        }
        if ($expires <= time()) {
            return null;
        }

        $data = json_encode([
            'q' => $quote->getId()->toBase32(),
            'company' => $quote->getCompany()->getId()->toBase32(),
            'contact' => $contact->getId()->toBase32(),
            'email' => hash('sha256', mb_strtolower(trim((string) $contact->getEmail()))),
            'revision' => $quote->getClientResponseRevision(),
            'fingerprint' => $this->fingerprint($quote),
            'locale' => $locale,
            'exp' => $expires,
        ], JSON_THROW_ON_ERROR);
        $nonce = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($data, 'aes-256-gcm', $this->key(), OPENSSL_RAW_DATA, $nonce, $tag);
        return $cipher === false ? null : rtrim(strtr(base64_encode($nonce . $tag . $cipher), '+/', '-_'), '=');
    }

    /** @return array{q: string, company: string, contact: string, email: string, revision: string, fingerprint: string, locale: string, exp: int}|null */
    public function verify(string $token): ?array
    {
        if (strlen($token) > 2048 || ! preg_match('/^[A-Za-z0-9_-]+$/D', $token)) {
            return null;
        }
        $raw = base64_decode(strtr($token, '-_', '+/'), true);
        if ($raw === false || strlen($raw) <= 28) {
            return null;
        }
        $data = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $this->key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        if ($data === false) {
            return null;
        }
        $p = json_decode($data, true);
        if (! is_array($p) || ! is_string($p['q'] ?? null) || ! Ulid::isValid($p['q'])
            || ! is_string($p['company'] ?? null) || ! Ulid::isValid($p['company'])
            || ! is_string($p['contact'] ?? null) || ! Ulid::isValid($p['contact'])
            || ! is_string($p['email'] ?? null) || ! is_string($p['revision'] ?? null)
            || ! is_string($p['fingerprint'] ?? null) || ! in_array($p['locale'] ?? null, ['fr', 'en'], true)
            || ! is_int($p['exp'] ?? null) || $p['exp'] <= time()) {
            return null;
        }

        return $p;
    }

    public function matches(Quote $quote, array $payload): ?Contact
    {
        if ($quote->getStatus() !== QuoteStatus::Pending || $quote->getId()?->toBase32() !== $payload['q']
            || $quote->getCompany()->getId()->toBase32() !== $payload['company']
            || $quote->getClientResponseRevision() !== $payload['revision']
            || ! hash_equals($this->fingerprint($quote), $payload['fingerprint'])) {
            return null;
        }
        foreach ($quote->getUsers() as $contact) {
            if ($contact->getId()?->toBase32() === $payload['contact']
                && hash_equals(hash('sha256', mb_strtolower(trim((string) $contact->getEmail()))), $payload['email'])) {
                return $contact;
            }
        }
        return null;
    }

    private function key(): string
    {
        return hash('sha256', 'zfacture-quote-response-v1:' . $this->secret, true);
    }

    private function fingerprint(Quote $quote): string
    {
        $rows = [];
        foreach ($quote->getLines() as $line) {
            $taxes = [];
            foreach ($line->getTaxes() as $tax) {
                $taxes[] = [$tax->getNameSnapshot(), $tax->getRateSnapshot(), $tax->getTypeSnapshot()->value, $tax->getCategorySnapshot()->value, $tax->isCompound(), $tax->getSequence(), (string) $tax->getAmount()];
            }
            $rows[] = [$line->getName(), $line->getDescription(), (string) $line->getPrice(), (string) $line->getQty(), (string) $line->getTotal(), $taxes];
        }
        $invoiceTaxes = [];
        foreach ($quote->getInvoiceTaxes() as $tax) {
            $invoiceTaxes[] = [$tax->getNameSnapshot(), $tax->getRateSnapshot(), $tax->getTypeSnapshot()->value, $tax->getCategorySnapshot()->value, $tax->getDirection()->value, $tax->getNote(), (string) $tax->getAmount()];
        }
        $contacts = [];
        foreach ($quote->getUsers() as $contact) {
            $contacts[] = [$contact->getId()?->toBase32(), mb_strtolower(trim((string) $contact->getEmail()))];
        }
        sort($contacts);
        return hash('sha256', json_encode([
            $quote->getQuoteId(), $quote->getClient()?->getId()?->toBase32(), $quote->getClient()?->getName(),
            $quote->getCurrency()->getCode(), $quote->getDue()?->format('Y-m-d'), $quote->getTerms(), $quote->getNotes(),
            (string) $quote->getBaseTotal(), (string) $quote->getTax(), (string) $quote->getTotal(), (string) $quote->getPayableAmount(),
            $quote->getDiscount()->getType(), (string) $quote->getDiscount()->getValue(),
            $rows, $invoiceTaxes, $contacts,
        ], JSON_THROW_ON_ERROR));
    }
}
