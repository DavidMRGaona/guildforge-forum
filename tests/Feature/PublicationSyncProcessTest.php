<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Feature;

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Tests\Support\Modules\ModuleTestCase;

/**
 * Enabling a module queues the publications reconciliation, which runs inline in tests and would
 * boot a whole application in a child process. The suite fakes that one command before any test
 * enables the module (see FakesPublicationSyncProcess).
 */
final class PublicationSyncProcessTest extends ModuleTestCase
{
    protected ?string $moduleName = 'forum';

    protected bool $autoEnableModule = true;

    public function test_enabling_the_forum_runs_the_reconciliation_against_a_fake(): void
    {
        Process::assertRan(static fn (PendingProcess $process): bool => is_array($process->command) && in_array('forum:sync-publications', $process->command, true));
    }
}
