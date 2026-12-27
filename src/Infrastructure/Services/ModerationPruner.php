<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\Services;

use App\Application\Services\TimezoneServiceInterface;
use Closure;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Modules\Forum\Domain\Enums\ModerationAction;
use Modules\Forum\Domain\Enums\PostStatus;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\ModerationLogModel;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\ReportModel;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\SuspensionModel;

/**
 * Deletes what moderation did long ago (forum#219), and only this does: entries of the log by their
 * date, reports since they were settled and suspensions since they ended. An open report and a
 * suspension in force stay, whatever their age.
 *
 * So does the last entry that hid something still hidden, and the last that renamed a hidden
 * discussion. They say who did it and why, and the erasure of an account needs them: without them it
 * would take what moderation hid or wrote afterwards for the person's own words, and erase it
 * (HiddenByModeration). What is closed, moved, merged or split needs no entry to stay so or be undone.
 */
final readonly class ModerationPruner
{
    public const int BATCH = 500;

    public function __construct(
        private TimezoneServiceInterface $timezone,
    ) {}

    /**
     * @return array{log: int, reports: int, suspensions: int} how many were deleted
     */
    public function prune(DateTimeImmutable $before): array
    {
        // Bindings skip the models' zone handling: the bound goes in the storage zone
        $before = $this->timezone->toStorage($before);
        // Before the entries that tell whose they were go
        $this->forgetTitlesOfGoneDiscussions($before);

        return [
            'log' => $this->delete(static fn (): Builder => ModerationLogModel::query()->where('created_at', '<', $before)->whereNot(self::explainsWhatIsHidden(...)), 'created_at'),
            'reports' => $this->delete(static fn (): Builder => ReportModel::query()->whereNotNull('resolution')->where('resolved_at', '<', $before), 'resolved_at'),
            'suspensions' => $this->delete(static fn (): Builder => SuspensionModel::query()->where(static fn (Builder $ended): Builder => $ended->where('lifted_at', '<', $before)->orWhere('ends_at', '<', $before)), 'created_at'),
        ];
    }

    /**
     * The entries that stay while what they are about is hidden.
     *
     * @param  Builder<ModerationLogModel>  $query
     */
    public static function explainsWhatIsHidden(Builder $query): void
    {
        $query
            ->where(static fn (Builder $post): Builder => $post
                ->where('action', ModerationAction::PostHidden->value)
                ->whereExists(static fn (QueryBuilder $hidden): QueryBuilder => $hidden->selectRaw('1')->from('forum_posts')
                    ->whereColumn('forum_posts.id', 'forum_moderation_log.post_id')
                    ->where('forum_posts.status', PostStatus::Hidden->value))
                ->whereNotExists(self::laterAbout('post_id')))
            ->orWhere(static fn (Builder $discussion): Builder => $discussion
                ->whereIn('action', [ModerationAction::DiscussionHidden->value, ModerationAction::DiscussionRenamed->value])
                ->whereExists(static fn (QueryBuilder $hidden): QueryBuilder => $hidden->selectRaw('1')->from('forum_discussions')
                    ->whereColumn('forum_discussions.id', 'forum_moderation_log.discussion_id')
                    ->where('forum_discussions.is_hidden', true))
                ->whereNotExists(self::laterAbout('discussion_id')));
    }

    /**
     * The same done again later to the same thing.
     *
     * @return Closure(QueryBuilder): QueryBuilder
     */
    private static function laterAbout(string $key): Closure
    {
        return static fn (QueryBuilder $later): QueryBuilder => $later->selectRaw('1')->from('forum_moderation_log as later')
            ->whereColumn('later.'.$key, 'forum_moderation_log.'.$key)
            ->whereColumn('later.action', 'forum_moderation_log.action')
            ->where(static fn (QueryBuilder $after): QueryBuilder => $after
                ->whereColumn('later.created_at', '>', 'forum_moderation_log.created_at')
                ->orWhere(static fn (QueryBuilder $same): QueryBuilder => $same
                    ->whereColumn('later.created_at', 'forum_moderation_log.created_at')
                    ->whereColumn('later.id', '>', 'forum_moderation_log.id')));
    }

    /**
     * The title of a discussion that is gone (its posts went to another one) in an entry that stays. Whose
     * it was is only told by the entry that says it went away, so once that one is deleted nobody could
     * take the person's name out of the title when their account is erased.
     */
    private function forgetTitlesOfGoneDiscussions(DateTimeImmutable $before): void
    {
        ModerationLogModel::query()
            ->where('created_at', '<', $before)
            ->where(self::explainsWhatIsHidden(...))
            ->whereNotExists(static fn (QueryBuilder $discussion): QueryBuilder => $discussion->selectRaw('1')->from('forum_discussions')
                ->whereColumn('forum_discussions.id', 'forum_moderation_log.discussion_id'))
            ->lazyById(self::BATCH)
            ->each(static function (ModerationLogModel $entry): void {
                if (isset($entry->details['discussion_title'])) {
                    $entry->update(['details' => [...$entry->details, 'discussion_title' => null]]);
                }
            });
    }

    /**
     * @template TModel of Model
     *
     * @param  Closure(): Builder<TModel>  $past
     * @return int what it deleted itself: another run may get there first
     */
    private function delete(Closure $past, string $oldest): int
    {
        $deleted = 0;

        do {
            // By id: PostgreSQL deletes have no limit. Asked again on deleting, since moderation goes on
            $ids = $past()->orderBy($oldest)->orderBy('id')->limit(self::BATCH)->pluck('id')->all();
            $deleted += $ids === [] ? 0 : DB::transaction(static function () use ($past, $ids): int {
                // In id order, as an erasure holds the same entries: neither has what the other waits for (forum#202)
                $past()->whereKey($ids)->reorder('id')->lockForUpdate()->pluck('id');

                return (int) $past()->whereKey($ids)->toBase()->delete();
            });
        } while (count($ids) === self::BATCH);

        return $deleted;
    }
}
