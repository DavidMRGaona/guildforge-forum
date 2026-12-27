<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\Services;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Forum\Application\Contracts\AccountHoldsInterface;
use Modules\Forum\Domain\ValueObjects\AccountId;
use Modules\Forum\Domain\ValueObjects\CategoryId;
use Modules\Forum\Domain\ValueObjects\DiscussionId;

/**
 * A shared lock: writers never wait for each other, only for whoever is changing the account (the
 * core erases it holding its row, core#1057). In id order, so two of them never cross.
 */
final readonly class EloquentAccountHolds implements AccountHoldsInterface
{
    private const int CHUNK = 500;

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

    public function holdEverybodyIn(DiscussionId $discussionId): void
    {
        $posts = static fn (Builder $query): Builder => $query->select('id')->from('forum_posts')->where('discussion_id', $discussionId->value);

        $this->holdAll(
            DB::table('forum_posts')->select('author_id as account')->where('discussion_id', $discussionId->value)
                ->union(DB::table(EloquentFollows::DISCUSSIONS)->select('user_id')->where('discussion_id', $discussionId->value))
                ->union(DB::table(EloquentDiscussionReads::DISCUSSIONS)->select('user_id')->where('discussion_id', $discussionId->value))
                ->union(DB::table('forum_post_likes')->select('user_id')->whereIn('post_id', $posts))
                ->union(DB::table('forum_reports')->select('reporter_id')->whereIn('post_id', $posts)),
        );
    }

    public function holdEverybodyOf(CategoryId $categoryId): void
    {
        $this->holdAll(
            DB::table(EloquentFollows::CATEGORIES)->select('user_id as account')->where('category_id', $categoryId->value)
                ->union(DB::table(EloquentDiscussionReads::CATEGORIES)->select('user_id')->where('category_id', $categoryId->value))
                ->union(DB::table('forum_characters')->select('owner_id')->where('category_id', $categoryId->value)),
        );
    }

    private function holdAll(Builder $accounts): void
    {
        $ids = array_values(array_filter($accounts->pluck('account')->all(), is_string(...)));
        sort($ids, SORT_STRING);
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $this->hold($chunk);
        }
    }
}
