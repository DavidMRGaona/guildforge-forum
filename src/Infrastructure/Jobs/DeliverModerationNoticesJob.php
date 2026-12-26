<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\Jobs;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Modules\Forum\Notifications\ContentModeratedNotification;
use Throwable;

/**
 * Tells one batch of people of a moderation decision. Bots and deactivated accounts are not found; each
 * notice checks the rest again when delivered.
 */
final class DeliverModerationNoticesJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** A retry would tell again whoever was told already */
    public int $tries = 1;

    /**
     * @param  list<string>  $accountIds
     */
    public function __construct(
        public readonly string $entryId,
        public readonly array $accountIds,
    ) {}

    public function handle(): void
    {
        foreach (UserModel::query()->whereKey($this->accountIds)->whereNull('anonymized_at')->get() as $account) {
            try {
                $account->notify(new ContentModeratedNotification($this->entryId));
            } catch (Throwable $exception) {
                // One account that cannot be told does not leave the rest of the batch without it
                Log::warning('[Forum] A moderation notice could not be sent.', ['entry_id' => $this->entryId, 'user_id' => $account->id, 'exception' => $exception::class]);
            }
        }
    }
}
