<?php

declare(strict_types=1);

/*
 * This file is part of SolidInvoice project.
 * (c) Pierre du Plessis <open-source@solidworx.co>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace SolidInvoice\Test\Mail;

use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mailer\Transport\TransportFactoryInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class CapturedMailTransportFactory implements TransportFactoryInterface
{
    public function __construct(
        private EventDispatcherInterface $dispatcher,
        private LoggerInterface $logger,
    ) {
    }

    public function supports(Dsn $dsn): bool
    {
        return $dsn->getScheme() === 'test-capture';
    }

    public function create(Dsn $dsn): TransportInterface
    {
        // Symfony's AbstractTransport dispatches normal mailer events, observed
        // by Zenstruck/the profiler. NullTransport performs no external delivery.
        return new NullTransport($this->dispatcher, $this->logger);
    }
}
