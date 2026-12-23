<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\Services;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Modules\Forum\Application\Contracts\AccountHoldsInterface;
use Modules\Forum\Domain\ValueObjects\AccountId;

/**
 * A shared lock: writers never wait for each other, only for whoever is changing the account (the
 * core erases it holding its row, core#1057). In id order, so two of them never cross.
 */
final readonly class EloquentAccountHolds implements AccountHoldsInterface
{
    public function hold(array $accountIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn (?string $id): ?string => $id === null ? null : AccountId::normalize($id), $accountIds),
            is_string(...),
        )));
        if ($ids === []) {
            return [];
        }

        $anonymized = [];
        foreach (UserModel::query()->withBots()->withTrashed()->whereKey($ids)->orderBy('id')->sharedLock()->get(['id', 'anonymized_at']) as $user) {
            if ($user->anonymized_at !== null) {
                $anonymized[] = strtolower($user->id);
            }
        }

        return $anonymized;
    }
}
