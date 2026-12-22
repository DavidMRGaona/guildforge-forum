<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Support;

use Illuminate\Foundation\Bootstrap\RegisterProviders;
use PHPUnit\Event\Test\PreparationStarted;
use PHPUnit\Event\Test\PreparationStartedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Registered in phpunit.xml: adds FakePublicationSyncProcessProvider to the application of every
 * test, so the fake is in place before the module is enabled, whatever base class the test
 * extends. Laravel forgets merged providers after each test, hence once per test.
 */
final class FakesPublicationSyncProcess implements Extension
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $facade->registerSubscriber(new class implements PreparationStartedSubscriber
        {
            public function notify(PreparationStarted $event): void
            {
                RegisterProviders::merge([FakePublicationSyncProcessProvider::class]);
            }
        });
    }
}
