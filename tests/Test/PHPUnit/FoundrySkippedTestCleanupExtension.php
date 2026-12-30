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

namespace SolidInvoice\Test\PHPUnit;

use PHPUnit\Event;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration as PhpUnitConfiguration;
use Zenstruck\Foundry\Configuration as FoundryConfiguration;

/**
 * Works around a PHPUnit 13 + zenstruck/foundry 2.14 lifecycle mismatch:
 *
 * When a non-KernelTestCase unit test calls markTestSkipped() inside setUp(),
 * BootFoundryOnPreparationStarted has already booted Foundry with UnitTestConfig
 * (persistence = null), but PHPUnit does not emit Event\Test\Finished because
 * $test->wasPrepared() is false. As a result, ShutdownFoundryOnTestFinished never
 * runs and the next KernelTestCase suite's ResetDatabaseOnTestSuiteStarted fails
 * with PersistenceNotAvailable.
 *
 * Register this extension BEFORE FoundryExtension so stale Foundry state is
 * always shut down on skipped tests and before any test suite starts.
 */
final class FoundrySkippedTestCleanupExtension implements Extension
{
    public function bootstrap(
        PhpUnitConfiguration $configuration,
        Facade $facade,
        ParameterCollection $parameters,
    ): void {
        $facade->registerSubscribers(
            new class() implements Event\Test\SkippedSubscriber {
                public function notify(Event\Test\Skipped $event): void
                {
                    if (FoundryConfiguration::isBooted()) {
                        FoundryConfiguration::shutdown();
                    }
                }
            },
            new class() implements Event\TestSuite\StartedSubscriber {
                public function notify(Event\TestSuite\Started $event): void
                {
                    if ($event->testSuite()->isForTestClass() && FoundryConfiguration::isBooted()) {
                        FoundryConfiguration::shutdown();
                    }
                }
            },
        );
    }
}
