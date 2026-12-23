<?php

declare(strict_types=1);

namespace Modules\Forum\Console\Commands;

use Illuminate\Console\Command;
use Modules\Forum\Infrastructure\PersonalData\ErasedAccountsCleaner;

final class CleanErasedAccountsCommand extends Command
{
    protected $signature = 'forum:clean-erased-accounts';

    protected $description = 'Erase what the forum still keeps of accounts already anonymized';

    public function handle(ErasedAccountsCleaner $cleaner): int
    {
        ['cleaned' => $cleaned, 'failed' => $failed] = $cleaner->clean();
        $this->info("Cleaned {$cleaned} anonymized accounts, {$failed} failures.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
