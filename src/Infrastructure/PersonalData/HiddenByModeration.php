<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\PersonalData;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Forum\Domain\Enums\ModerationAction;

/**
 * What moderation keeps from readers, posts and whole discussions, and whether it did so before the
 * account was anonymized: only then is it the person's to be erased. Later it is a decision about
 * something that names nobody, and moderation may still need it.
 *
 * The moderation log says when. A row may change for other reasons (a move, a merge), so its own
 * date does not; without an entry it counts as before.
 */
final class HiddenByModeration
{
    private const string LOG = 'forum_moderation_log';

    /** Where each post that left a discussion went, and when */
    private const string MOVES = 'forum_post_redirects';

    /**
     * The person's discussions, and the ones they wrote in, that are hidden.
     *
     * @return array<string, true> by id
     */
    public function discussions(ErasedPerson $person): array
    {
        $hidden = DB::table('forum_discussions')
            ->where('is_hidden', true)
            ->where(static fn (Builder $theirs): Builder => $theirs
                ->where('author_id', $person->userId)
                ->orWhereExists(static fn (Builder $posts): Builder => $posts->selectRaw('1')->from('forum_posts')->whereColumn('forum_posts.discussion_id', 'forum_discussions.id')->where('forum_posts.author_id', $person->userId)))
            ->pluck('id')
            ->all();

        return array_diff_key($this->set($hidden), $this->since($person, 'discussion_id', ModerationAction::DiscussionHidden));
    }

    /**
     * The person's posts hidden once their account was anonymized.
     *
     * @return array<string, true> by id
     */
    public function laterPosts(ErasedPerson $person): array
    {
        return $this->since($person, 'post_id', ModerationAction::PostHidden);
    }

    /**
     * The person's posts a split or a merge moved into their discussion once their account was
     * anonymized: that a hidden one holds them now is a later decision too.
     *
     * @return array<string, true> by id
     */
    public function laterArrivals(ErasedPerson $person): array
    {
        if ($person->anonymizedAt === null) {
            return [];
        }

        return $this->set(DB::table(self::MOVES.' as moves')
            ->join('forum_posts as posts', 'posts.id', '=', 'moves.post_id')
            ->where('posts.author_id', $person->userId)
            ->where('moves.created_at', '>', $person->anonymizedAt)
            ->distinct()
            ->pluck('moves.post_id')
            ->all());
    }

    /**
     * Leaves out the posts moved into their discussion once the account was anonymized. The query
     * joins `users`.
     */
    public static function notMovedLater(Builder $query, string $postId): Builder
    {
        return $query->whereNotExists(static fn (Builder $moves): Builder => $moves
            ->selectRaw('1')
            ->from(self::MOVES.' as moves')
            ->whereColumn('moves.post_id', $postId)
            ->whereColumn('moves.created_at', '>', 'users.anonymized_at'));
    }

    /**
     * The discussions moderation renamed once the account was anonymized: that title is theirs.
     *
     * @return array<string, true> by id
     */
    public function laterTitles(ErasedPerson $person): array
    {
        return $this->since($person, 'discussion_id', ModerationAction::DiscussionRenamed);
    }

    /**
     * Leaves out the rows about which moderation did this once the account was anonymized. The
     * query joins `users`.
     *
     * @param  string  $key  the log's column that names the row (`post_id` or `discussion_id`)
     */
    public static function notLater(Builder $query, string $key, string $id, ModerationAction ...$actions): Builder
    {
        return $query->whereNotExists(static fn (Builder $log): Builder => $log
            ->selectRaw('1')
            ->from(self::LOG.' as later')
            ->whereColumn('later.'.$key, $id)
            ->whereIn('later.action', array_column($actions, 'value'))
            ->whereColumn('later.created_at', '>', 'users.anonymized_at'));
    }

    /**
     * @return array<string, true>
     */
    private function since(ErasedPerson $person, string $key, ModerationAction $action): array
    {
        if ($person->anonymizedAt === null) {
            return [];
        }

        return $this->set(DB::table(self::LOG)
            ->where('action', $action->value)
            ->where('created_at', '>', $person->anonymizedAt)
            ->whereNotNull($key)
            ->distinct()
            ->pluck($key)
            ->all());
    }

    /**
     * @param  array<array-key, mixed>  $ids
     * @return array<string, true>
     */
    private function set(array $ids): array
    {
        return array_fill_keys(array_map(strtolower(...), array_filter($ids, is_string(...))), true);
    }
}
