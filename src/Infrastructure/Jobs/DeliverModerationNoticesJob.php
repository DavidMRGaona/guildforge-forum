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
 *
 * It is tried again only while nobody of the batch was told. Once somebody was, whoever is missing goes on
 * in a job of their own, so nobody is left out and nobody else is told twice.
 */
final class DeliverModerationNoticesJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    /**
     * @param  list<string>  $accountIds
     */
    public function __construct(
        public readonly string $entryId,
        public readonly array $accountIds,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 300];
    }

    public function handle(): void
    {
        $accounts = UserModel::query()->whereKey($this->accountIds)->whereNull('anonymized_at')->get();
        $missing = [];
        $failure = null;
        foreach ($accounts as $account) {
            try {
                $account->notify(new ContentModeratedNotification($this->entryId));
            } catch (Throwable $exception) {
                $missing[] = strtolower($account->id);
                $failure = $exception;
            }
        }

        if (! $failure instanceof Throwable) {
            return;
        }
        if (count($missing) === $accounts->count()) {
            throw $failure;
        }

        Log::warning('[Forum] Some moderation notices could not be sent and are tried again.', ['entry_id' => $this->entryId, 'user_ids' => $missing, 'exception' => $failure::class]);
        try {
            self::dispatch($this->entryId, $missing);
        } catch (Throwable $exception) {
            // Failing here would tell the others again
            report($exception);
        }
    }

    public function failed(Throwable $exception): void
    {
        report($exception);
    }
}
