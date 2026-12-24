<?php

declare(strict_types=1);

namespace Modules\Forum\Console\Commands;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use App\Domain\Privacy\ValueObjects\RetentionPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Modules\Forum\Infrastructure\Services\ModerationPruner;

/**
 * Daily: deletes the moderation log, the settled reports and the ended suspensions once past the period
 * the site keeps its internal logs («Privacidad», core#1266). Switched off it keeps them all; while it
 * cannot be read, nothing goes.
 */
final class PruneModerationCommand extends Command
{
    protected $signature = 'forum:prune-moderation';

    protected $description = 'Delete the forum moderation records older than the site keeps its internal logs';

    public function handle(RetentionPolicyInterface $retention, ModerationPruner $pruner): int
    {
        try {
            $period = $retention->period(RetentionPeriodKey::InternalLogs);
        } catch (RetentionPolicyUnavailableException) {
            // The core warns about it already, once a day
            $this->warn('The retention period could not be read: nothing was deleted.');

            return self::SUCCESS;
        }

        if (! $period instanceof RetentionPeriod) {
            $this->info('The period is switched off: nothing was deleted.');

            return self::SUCCESS;
        }

        $deleted = $pruner->prune($period->before(CarbonImmutable::now()));
        if (array_sum($deleted) > 0) {
            Log::info('[Forum] Moderation records pruned.', $deleted);
        }

        $this->info("Pruned {$deleted['log']} log entries, {$deleted['reports']} reports and {$deleted['suspensions']} suspensions.");

        return self::SUCCESS;
    }
}
