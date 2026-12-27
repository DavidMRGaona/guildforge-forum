<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\PeriodTotals;

use App\Application\PeriodTotals\Contracts\PeriodTotalsSourceInterface;
use App\Application\PeriodTotals\DTOs\PeriodTotalDTO;
use App\Application\Services\SettingsServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Forum\Domain\Enums\PostStatus;
use Modules\Forum\Infrastructure\Services\EloquentSystemAccount;

/**
 * `forum.activity` (forum#225): how many discussions were started and how many posts were written
 * in a period, for reports. Only the two figures leave the module, so they count everything people
 * wrote that is still there: in every category, whoever reads it, and as whoever it was written
 * (a shared character, an account without a public name, erased or deleted since). That is why it
 * asks neither the access rules nor «Acceso al foro», and why its sum is not the activity
 * contract's, which leaves all of that out.
 *
 * - A post counts while it is visible in a discussion that is not hidden; the one that opens a
 *   discussion is a post like any other. A discussion counts while it holds a visible post.
 * - Both count when they were written (`created_at`), never when they were approved, edited or
 *   moved. A discussion split from another keeps the date its first post was published.
 * - What the site writes does not count: the forum's own account and any other bot.
 */
final readonly class ForumPeriodTotalsSource implements PeriodTotalsSourceInterface
{
    public const string TYPE = 'forum.activity';

    public function __construct(
        private TimezoneServiceInterface $timezone,
        private SettingsServiceInterface $settings,
    ) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function label(): string
    {
        return __('forum::messages.period_totals.label');
    }

    public function totals(ActivityPeriod $period): array
    {
        $system = $this->systemAccountId();

        // One awaiting approval holds no visible post yet: its counter is 0
        $discussions = $this->writtenByPeople(DB::table('forum_discussions as d'), 'd', $period, $system)
            ->where('d.is_hidden', false)
            ->where('d.post_count', '>', 0)
            ->count();

        $posts = $this->writtenByPeople(DB::table('forum_posts as p')->join('forum_discussions as d', 'd.id', '=', 'p.discussion_id'), 'p', $period, $system)
            ->where('d.is_hidden', false)
            ->where('p.status', PostStatus::Visible->value)
            ->count();

        return [
            new PeriodTotalDTO('discussions', __('forum::messages.period_totals.discussions'), $discussions),
            new PeriodTotalDTO('posts', __('forum::messages.period_totals.posts'), $posts),
        ];
    }

    /**
     * Keeps the rows of `$table` written in the period by a person, or by an account deleted since.
     */
    private function writtenByPeople(Builder $query, string $table, ActivityPeriod $period, ?string $system): Builder
    {
        $query->where("{$table}.created_at", '>=', $this->timezone->toStorage($period->start))
            ->where("{$table}.created_at", '<', $this->timezone->toStorage($period->end))
            ->leftJoin('users as u', 'u.id', '=', "{$table}.author_id")
            ->whereNull('u.bot_key');

        if ($system !== null) {
            // An account deleted since left no author, which no comparison lets through
            $query->where(static fn (Builder $author): Builder => $author->whereNull("{$table}.author_id")->orWhere("{$table}.author_id", '!=', $system));
        }

        return $query;
    }

    /**
     * The forum's own account: until it is adopted as the bot it is still an ordinary row. Read from
     * the table, so a failure goes up instead of counting what the site wrote.
     */
    private function systemAccountId(): ?string
    {
        $stored = $this->settings->getStored(EloquentSystemAccount::SETTING);

        return is_string($stored) && Str::isUuid($stored) ? strtolower($stored) : null;
    }
}
