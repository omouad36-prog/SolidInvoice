<?php

declare(strict_types=1);

namespace SolidInvoice\PaymentBundle\Tests\Gateway;

use PHPUnit\Framework\TestCase;
use SolidInvoice\PaymentBundle\Gateway\HostedCardLink;

final class HostedCardLinkTest extends TestCase
{
    public function testOnlyApprovedProviderHostedUrls(): void
    {
        foreach ([
            ['helcim', 'https://example-merchant.helcim.app/pay-invoice'],
            ['stripe', 'https://buy.stripe.com/aB7cD9eFgH'],
            ['square', 'https://square.link/u/Ab9C7D2f'],
        ] as [$provider, $url]) {
            self::assertSame($url, HostedCardLink::validate($provider, $url));
        }

        foreach ([
            ['helcim', 'http://merchant.helcim.app/pay-invoice'],
            ['helcim', 'https://merchant.helcim.app.example.com/pay-invoice'],
            ['helcim', 'https://evil-helcim.app/pay-invoice'],
            ['helcim', 'https://api.helcim.app/v1'],
            ['helcim', 'https://merchant.helcim.app/redirect'],
            ['helcim', 'https://merchant.helcim.app/pay?next=https://evil.test'],
            ['helcim', 'https://merchant.helcim.app/pay#evil'],
            ['helcim', 'https://merchant.helcim.app:443/pay'],
            ['helcim', 'https://merchant.helcim.app@evil.test/pay'],
            ['helcim', 'https://merchant.helcim.app/%2f%2fevil.test'],
            ['stripe', 'https://buy.stripe.com/test_FooBarBaz'],
            ['stripe', 'https://checkout.stripe.com/c/session'],
            ['stripe', 'https://buy.stripe.com/Ab9C7D2f?redirect=evil.test'],
            ['square', 'https://square.link/u/Ab9C7D2f#unsafe'],
            ['square', 'https://square.link/random'],
            ['square', 'https://buy.stripe.com/aB7cD9eFgH'],
            ['unknown', 'https://merchant.helcim.app/pay-invoice'],
        ] as [$provider, $url]) {
            self::assertNull(HostedCardLink::validate($provider, $url), $url);
        }
    }
}
