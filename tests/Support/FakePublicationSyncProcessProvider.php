<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Support;

use Illuminate\Support\Facades\Process;
use Illuminate\Support\ServiceProvider;

/**
 * Fakes the reconciliation command alone: any other process a test runs stays real.
 */
final class FakePublicationSyncProcessProvider extends ServiceProvider
{
    public const string COMMAND = '*forum:sync-publications*';

    public function boot(): void
    {
        Process::fake([self::COMMAND => Process::result()]);
    }
}
