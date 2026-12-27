<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Integration\Moderation;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Forum\Application\Services\ForumModeration;
use Modules\Forum\Application\Services\ForumSuspensions;
use Modules\Forum\Application\Services\ReportService;
use Modules\Forum\Application\Services\SuspensionService;
use Modules\Forum\Console\Commands\PruneModerationCommand;
use Modules\Forum\Domain\Entities\Category;
use Modules\Forum\Domain\Entities\Discussion;
use Modules\Forum\Domain\Entities\Post;
use Modules\Forum\Domain\Enums\PostStatus;
use Modules\Forum\Domain\Enums\ReportReason;
use Modules\Forum\Domain\Enums\ReportResolution;
use Modules\Forum\Domain\Repositories\DiscussionRepositoryInterface;
use Modules\Forum\Domain\Repositories\PostRepositoryInterface;
use Modules\Forum\Domain\Repositories\SuspensionRepositoryInterface;
use Modules\Forum\Domain\ValueObjects\CategoryAudience;
use Modules\Forum\Infrastructure\PersonalData\ErasedAccountsCleaner;
use Modules\Forum\Infrastructure\PersonalData\PostsPersonalDataSource;
use Modules\Forum\Infrastructure\Services\ModerationPruner;
use Modules\Forum\Tests\Support\SeedsPersonalData;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Privacy\FakeRetentionPolicy;
use Tests\Support\Time\UsesUtcStorage;

/**
 * What moderation did leaves the forum once past the period of the site (forum#219), and nothing the
 * forum answers may change because of it: what is hidden, who is suspended, and above all what the
 * nightly cleaning takes for the words of an erased account.
 */
final class PruneModerationCommandTest extends ModuleTestCase
{
    use SeedsPersonalData;
    use UsesUtcStorage;

    private const string MODERATE = 'forum:forum.moderate';

    private const string NOW = '2030-06-01 12:00:00';

    /** Three years before NOW */
    private const string CUTOFF = '2027-06-01 12:00:00';

    protected ?string $moduleName = 'forum';

    protected bool $autoEnableModule = true;

    private Category $general;

    private UserModel $moderator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useUtcStorage();
        $this->app->make(Kernel::class)->registerCommand($this->app->make(PruneModerationCommand::class));
        $this->general = $this->aCategoryFor(CategoryAudience::everyone(), 'general');
        $this->moderator = $this->anAccount(self::MODERATE);
        $this->travelTo(self::NOW);
    }

    public function test_each_record_goes_by_its_own_date(): void
    {
        $this->aLogEntry(['action' => 'discussion_pinned', 'created_at' => '2027-06-01 11:59:59']);
        $kept = $this->aLogEntry(['action' => 'discussion_pinned', 'created_at' => self::CUTOFF]);

        $settledLongAgo = $this->aReport(created: '2026-12-01', resolved: '2027-05-31');
        $settledInside = $this->aReport(created: '2026-12-01', resolved: '2027-06-02');
        $open = $this->aReport(created: '2026-12-01', resolved: null);

        $endedLongAgo = $this->aSuspension('2026-12-01', ends: '2027-05-31');
        $endedInside = $this->aSuspension('2026-12-01', ends: '2027-06-02');
        $liftedLongAgo = $this->aSuspension('2026-12-01', ends: null, lifted: '2027-05-31');
        $liftedInside = $this->aSuspension('2026-12-01', ends: '2027-12-01', lifted: '2027-06-02');
        $noEnd = $this->aSuspension('2026-12-01', ends: null);
        $stillOn = $this->aSuspension('2026-12-01', ends: '2030-06-02');

        $this->prune();

        $this->assertSame([$kept], DB::table('forum_moderation_log')->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$settledInside, $open], DB::table('forum_reports')->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$endedInside, $liftedInside, $noEnd, $stillOn], DB::table('forum_suspensions')->pluck('id')->all());
        $this->assertNotContains($settledLongAgo, DB::table('forum_reports')->pluck('id')->all());
        $this->assertDatabaseMissing('forum_suspensions', ['id' => $endedLongAgo]);
        $this->assertDatabaseMissing('forum_suspensions', ['id' => $liftedLongAgo]);
    }

    public function test_it_follows_the_period_of_the_site_and_reads_it_every_time(): void
    {
        $this->aLogEntry(['action' => 'discussion_pinned', 'created_at' => '2028-06-01 10:00:00']);
        $this->aReport(created: '2028-05-01', resolved: '2028-06-01');
        $this->aSuspension('2028-05-01', ends: '2028-06-01');

        foreach ([FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::InternalLogs), FakeRetentionPolicy::failing(), FakeRetentionPolicy::defaults()] as $policy) {
            $this->policy($policy);
            $this->prune();
            $this->assertSame([1, 1, 1], $this->counts());
        }

        $this->policy(FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::InternalLogs, 1));
        $this->prune();
        $this->assertSame([0, 0, 0], $this->counts());
    }

    public function test_it_goes_in_batches_and_logs_only_how_many(): void
    {
        $many = ModerationPruner::BATCH + 1;
        DB::table('forum_moderation_log')->insert(array_map(
            static fn (): array => ['id' => (string) Str::uuid7(), 'action' => 'discussion_pinned', 'created_at' => '2026-12-01 10:00:00'],
            range(1, $many),
        ));
        $this->aReport(created: '2026-12-01', resolved: '2026-12-02');
        $log = Log::spy();

        $this->prune();
        $this->prune();

        $this->assertSame([0, 0, 0], $this->counts());
        $log->shouldHaveReceived('info')->once()->with('[Forum] Moderation records pruned.', ['log' => $many, 'reports' => 1, 'suspensions' => 0]);
    }

    /**
     * As an erasure does, which goes over the same entries: each could hold what the other needs (forum#202).
     */
    public function test_it_holds_what_it_deletes_by_id(): void
    {
        $asked = [];
        DB::listen(static function (object $query) use (&$asked): void {
            if (preg_match('/^(select|delete).* "(forum_moderation_log|forum_reports|forum_suspensions)" where .*"id" in \(\?/', (string) $query->sql) === 1) {
                $asked[] = [strtok((string) $query->sql, ' '), str_contains((string) $query->sql, 'order by "id" asc'), $query->connection->transactionLevel()];
            }
        });
        $around = DB::transactionLevel();
        $this->aReport(created: '2026-12-01', resolved: '2026-12-02');
        $this->aSuspension('2026-12-01', ends: '2026-12-02');
        $this->moderation()->pin($this->moderator, $this->started('Viejo')->id());
        DB::table('forum_moderation_log')->update(['created_at' => '2026-12-01 10:00:00']);

        $this->prune();

        $this->assertSame([['select', true, $around + 1], ['delete', false, $around + 1]], array_values(array_unique($asked, SORT_REGULAR)));
        $this->assertCount(6, $asked);
    }

    public function test_only_what_it_deleted_itself_is_counted(): void
    {
        $this->aLogEntry(['action' => 'discussion_pinned', 'created_at' => '2026-12-01 10:00:00']);
        $cut = false;
        DB::listen(static function (object $query) use (&$cut): void {
            // Another run gets there first, between reading the batch and deleting it
            if (! $cut && str_starts_with((string) $query->sql, 'select "id" from "forum_moderation_log"') && str_contains((string) $query->sql, 'limit')) {
                $cut = true;
                DB::table('forum_moderation_log')->delete();
            }
        });

        $this->assertSame(['log' => 0, 'reports' => 0, 'suspensions' => 0], app(ModerationPruner::class)->prune(CarbonImmutable::parse(self::CUTOFF)));
        $this->assertTrue($cut);
    }

    /** Hidden, moved, merged or closed: it stays so, and moderation can still undo what can be undone */
    public function test_what_moderation_did_stays_done_and_can_be_undone(): void
    {
        [$hidden, $closed, $merged, $into] = array_map(fn (string $title): Discussion => $this->started($title), ['Oculto', 'Cerrado', 'Unido', 'Destino']);
        $post = $this->aReply($closed, '2026-12-01 10:00:00');
        $oldNumber = $merged->number();
        $this->on('2026-12-02', function () use ($hidden, $closed, $merged, $into, $post): void {
            $this->moderation()->hide($this->moderator, $hidden->id(), 'Repite otro');
            $this->moderation()->close($this->moderator, $closed->id());
            $this->moderation()->hidePost($this->moderator, $post->id(), 'Insulta');
            $this->moderation()->merge($this->moderator, $merged->id(), $into->id());
        });

        $this->prune();

        $this->assertEqualsCanonicalizing(['discussion_hidden', 'post_hidden'], DB::table('forum_moderation_log')->pluck('action')->all());
        $this->assertSame(['Repite otro', $this->moderator->id], array_values((array) DB::table('forum_moderation_log')->where('action', 'discussion_hidden')->first(['reason', 'moderator_id'])));
        $this->assertTrue($this->discussion($hidden)->isHidden());
        $this->assertSame('Insulta', app(PostRepositoryInterface::class)->findOrFail($post->id())->hiddenReason());
        $this->assertSame($into->id()->value, $this->moderation()->mergeTarget($this->moderator, $hidden, (int) $oldNumber)->id()->value);

        $this->moderation()->show($this->moderator, $hidden->id());
        $this->moderation()->reopen($this->moderator, $closed->id());
        $this->moderation()->showPost($this->moderator, $post->id());

        $this->assertFalse($this->discussion($hidden)->isHidden());
        // What explained that they were hidden has nothing left to explain
        $this->prune();
        $this->assertEqualsCanonicalizing(['discussion_shown', 'discussion_reopened', 'post_shown'], DB::table('forum_moderation_log')->pluck('action')->all());
    }

    public function test_only_the_last_time_something_was_hidden_stays(): void
    {
        $discussion = $this->started('Va y viene');
        foreach (['2026-12-02', '2027-01-02'] as $day) {
            $this->on($day, fn () => $this->moderation()->hide($this->moderator, $discussion->id(), $day));
            if ($day === '2026-12-02') {
                $this->on('2026-12-20', fn () => $this->moderation()->show($this->moderator, $discussion->id()));
            }
        }

        $this->prune();

        $this->assertSame(['2027-01-02'], DB::table('forum_moderation_log')->pluck('reason')->all());
    }

    /**
     * The nightly cleaning erases what an anonymized account has out of sight, unless moderation put it
     * there afterwards, and only the log says when.
     */
    public function test_what_moderation_hid_of_an_erased_account_is_never_taken_for_theirs(): void
    {
        $author = $this->anAccount();
        $discussion = $this->started('Título de la moderación', $author->id);
        $post = $this->aReply($this->started('De otra persona'), '2026-12-01 10:00:00');
        DB::table('forum_posts')->where('id', $post->id()->value)->update(['author_id' => $author->id]);
        $author->forceFill(['anonymized_at' => '2026-12-02 10:00:00'])->saveQuietly();
        $this->on('2026-12-03', function () use ($discussion, $post): void {
            $this->moderation()->rename($this->moderator, $discussion->id(), 'Renombrado por la moderación', 'Título de la moderación');
            $this->moderation()->hide($this->moderator, $discussion->id(), 'Spam');
            $this->moderation()->hidePost($this->moderator, $post->id(), 'Spam');
        });

        $this->prune();
        app(ErasedAccountsCleaner::class)->clean();

        $this->assertSame('Renombrado por la moderación', $this->discussion($discussion)->title()->value);
        $this->assertSame([null, null], DB::table('forum_posts')->where('author_id', $author->id)->pluck('content_purged_at')->all());
        $this->assertNotSame('', app(PostRepositoryInterface::class)->findOrFail($post->id())->body()->plainText);
    }

    /** Hidden while the account was still theirs, so its posts go, but the title is moderation's */
    public function test_a_title_moderation_gave_a_hidden_discussion_afterwards_stays(): void
    {
        $author = $this->anAccount();
        $discussion = $this->started('Vivo en la calle Mayor', $author->id);
        $this->on('2026-12-02', fn () => $this->moderation()->hide($this->moderator, $discussion->id(), 'Spam'));
        $author->forceFill(['anonymized_at' => '2026-12-03 10:00:00'])->saveQuietly();
        $this->on('2026-12-04', fn () => $this->moderation()->rename($this->moderator, $discussion->id(), 'Título de la moderación', 'Vivo en la calle Mayor'));

        $this->prune();
        app(ErasedAccountsCleaner::class)->clean();

        $this->assertSame('Título de la moderación', $this->discussion($discussion)->title()->value);
    }

    /** Once nothing else tells whose a discussion was, its title cannot be erased from the entry that stays */
    public function test_an_entry_that_stays_forgets_the_title_of_a_discussion_that_is_gone(): void
    {
        $discussion = $this->started('Mesa de Ana Pérez');
        $post = $this->aReply($discussion, '2026-12-01 10:00:00');
        $into = $this->started('Destino');
        $this->on('2026-12-02', fn () => $this->moderation()->hidePost($this->moderator, $post->id(), 'Insulta'));
        $this->on('2026-12-03', fn () => $this->moderation()->merge($this->moderator, $discussion->id(), $into->id()));

        $this->prune();

        $entry = DB::table('forum_moderation_log')->sole();
        $this->assertSame(['post_hidden', 'Insulta'], [$entry->action, $entry->reason]);
        $this->assertStringNotContainsString('Mesa de Ana', (string) $entry->details);
    }

    public function test_the_forum_answers_the_same_about_who_is_suspended_and_what_is_reported(): void
    {
        $suspended = $this->anAccount();
        $past = $this->anAccount();
        $post = $this->aReply($this->started('Tema'), '2026-12-01 10:00:00');
        $reporter = $this->anAccount();
        $this->on('2026-12-02', function () use ($suspended, $past, $post, $reporter): void {
            app(SuspensionService::class)->suspend($this->moderator, $suspended->id, 'Sin fin', null);
            app(SuspensionService::class)->suspend($this->moderator, $past->id, 'Una semana', CarbonImmutable::parse('2026-12-09'));
            app(ReportService::class)->report($reporter, $post->id(), ReportReason::Spam, null);
        });
        $this->on('2026-12-03', fn () => $this->moderation()->settleReports($this->moderator, $post->id(), ReportResolution::NoAction));

        $this->prune();
        $this->app->forgetScopedInstances();

        $this->assertTrue(app(ForumSuspensions::class)->isBarred($suspended));
        $this->assertFalse(app(ForumSuspensions::class)->isBarred($past));
        $this->assertSame([0, 0, 1], $this->counts());
        // Reported again after the first report was settled and forgotten
        app(ReportService::class)->report($reporter, $post->id(), ReportReason::Spam, null);
        $this->assertSame([0, 1, 1], $this->counts());

        $current = app(SuspensionRepositoryInterface::class)->activeFor($suspended->id, CarbonImmutable::now());
        $this->assertSame('Sin fin', $current?->reason());
    }

    /** @return iterable<string, array{int}> */
    public static function histories(): iterable
    {
        foreach (range(1, 8) as $seed) {
            yield "history {$seed}" => [$seed];
        }
    }

    /**
     * Made up histories of moderation over accounts erased at some point, through the forum's own services.
     * The nightly cleaning does the same to every post and discussion with the old records and without them,
     * and with more moderation after they are gone. Fixed seeds, so a failure is always the same.
     */
    #[DataProvider('histories')]
    public function test_the_cleaning_of_erased_accounts_does_the_same_without_the_old_records(int $seed): void
    {
        mt_srand($seed);
        $authors = array_map(fn (): UserModel => $this->anAccount(), range(1, 4));
        $discussions = [];
        foreach (range(1, 8) as $number) {
            $discussion = $this->started("Tema {$number}", $authors[mt_rand(0, 3)]->id);
            foreach (range(1, 3) as $reply) {
                $post = $this->aReply($discussion, "2026-12-01 1{$reply}:00:00", text: "Respuesta {$number}.{$reply}");
                DB::table('forum_posts')->where('id', $post->id()->value)->update(['author_id' => $authors[mt_rand(0, 3)]->id]);
            }
            $discussions[] = $discussion;
        }
        foreach (array_slice($authors, 0, 3) as $author) {
            $author->forceFill(['anonymized_at' => CarbonImmutable::parse('2026-12-15')->addDays(mt_rand(0, 80))->format('Y-m-d H:i:s')])->saveQuietly();
        }

        $this->moderateAtRandom(CarbonImmutable::parse('2026-12-05'), CarbonImmutable::parse('2027-08-01'));
        $rows = DB::table('forum_moderation_log')->get()->map(static fn (stdClass $entry): array => (array) $entry)->all();
        $this->travelTo(self::NOW);
        $this->prune();
        $this->assertLessThan(count($rows), DB::table('forum_moderation_log')->count());

        foreach (['right after', 'with more moderation later'] as $moment) {
            if ($moment !== 'right after') {
                $this->moderateAtRandom(CarbonImmutable::parse('2030-06-02'), CarbonImmutable::parse('2030-08-01'));
            }

            $pruned = $this->afterCleaning(static fn () => null);
            $whole = $this->afterCleaning(static function () use ($rows): void {
                DB::table('forum_moderation_log')->whereIn('id', array_column($rows, 'id'))->delete();
                DB::table('forum_moderation_log')->insert($rows);
            });
            $this->assertSame($whole, $pruned, $moment);
        }
    }

    /**
     * What the cleaning leaves, undone afterwards.
     *
     * @param  Closure(): void  $before
     * @return array<string, mixed>
     */
    private function afterCleaning(Closure $before): array
    {
        DB::beginTransaction();
        try {
            $before();
            $left = app(PostsPersonalDataSource::class)->accountsLeftBehind();
            sort($left);
            app(ErasedAccountsCleaner::class)->clean();

            return [
                'left' => $left,
                'posts' => DB::table('forum_posts')->orderBy('id')->get(['id', 'status', 'plain_text', 'hidden_reason', 'discussion_id'])->map(static fn (stdClass $row): array => (array) $row)->all(),
                'purged' => DB::table('forum_posts')->whereNotNull('content_purged_at')->orderBy('id')->pluck('id')->all(),
                'discussions' => DB::table('forum_discussions')->orderBy('id')->get(['id', 'title', 'is_hidden', 'status'])->map(static fn (stdClass $row): array => (array) $row)->all(),
            ];
        } finally {
            DB::rollBack();
        }
    }

    private function moderateAtRandom(CarbonImmutable $day, CarbonImmutable $until): void
    {
        while ($day < $until) {
            $this->travelTo($day->setTime(10, 0));
            $discussions = DB::table('forum_discussions')->orderBy('number')->pluck('id')->all();
            $discussion = app(DiscussionRepositoryInterface::class)->findByNumber((int) DB::table('forum_discussions')->where('id', $discussions[mt_rand(0, count($discussions) - 1)])->value('number'));
            $this->assertInstanceOf(Discussion::class, $discussion);
            $moderation = $this->moderation();

            match (mt_rand(1, 6)) {
                1, 2 => $discussion->isHidden() ? $moderation->show($this->moderator, $discussion->id()) : $moderation->hide($this->moderator, $discussion->id(), 'Spam'),
                3, 4 => $this->togglePost($discussion),
                5 => $moderation->rename($this->moderator, $discussion->id(), 'Título '.$day->format('Y-m-d'), $discussion->title()->value),
                default => $this->mergeInto($discussion, $discussions),
            };
            $day = $day->addDays(mt_rand(3, 12));
        }
        $this->travelTo($until);
    }

    private function togglePost(Discussion $discussion): void
    {
        $posts = array_values(array_filter(app(PostRepositoryInterface::class)->inDiscussion($discussion->id()), static fn (Post $post): bool => in_array($post->status(), [PostStatus::Visible, PostStatus::Hidden], true)));
        $post = $posts[mt_rand(0, count($posts) - 1)];
        $post->status() === PostStatus::Hidden ? $this->moderation()->showPost($this->moderator, $post->id()) : $this->moderation()->hidePost($this->moderator, $post->id(), 'Spam');
    }

    /**
     * @param  array<array-key, mixed>  $discussions
     */
    private function mergeInto(Discussion $discussion, array $discussions): void
    {
        $others = array_values(array_diff($discussions, [$discussion->id()->value]));
        if (count($others) < 4) {
            return;
        }
        $into = app(DiscussionRepositoryInterface::class)->findByNumber((int) DB::table('forum_discussions')->where('id', $others[mt_rand(0, count($others) - 1)])->value('number'));
        $this->assertInstanceOf(Discussion::class, $into);
        $this->moderation()->merge($this->moderator, $discussion->id(), $into->id());
    }

    private function started(string $title, ?string $authorId = null): Discussion
    {
        return $this->aDiscussion($this->general, '2026-12-01 09:00:00', $authorId, title: $title)[0];
    }

    private function discussion(Discussion $discussion): Discussion
    {
        return app(DiscussionRepositoryInterface::class)->findOrFail($discussion->id());
    }

    /**
     * @param  Closure(): mixed  $do
     */
    private function on(string $day, Closure $do): void
    {
        $this->travelTo($day.' 10:00:00');
        $do();
        $this->travelTo(self::NOW);
    }

    private function moderation(): ForumModeration
    {
        return $this->app->make(ForumModeration::class);
    }

    private function policy(FakeRetentionPolicy $policy): void
    {
        $this->app->instance(RetentionPolicyInterface::class, $policy);
    }

    private function prune(): void
    {
        $this->assertSame(0, Artisan::call('forum:prune-moderation'));
    }

    /** @return array{int, int, int} */
    private function counts(): array
    {
        return [DB::table('forum_moderation_log')->count(), DB::table('forum_reports')->count(), DB::table('forum_suspensions')->count()];
    }

    private function aReport(string $created, ?string $resolved): string
    {
        $id = (string) Str::uuid7();
        DB::table('forum_reports')->insert(['id' => $id, 'post_id' => $this->aPlaceOfOthers()->id()->value, 'reason' => 'spam', 'resolution' => $resolved === null ? null : 'no_action', 'resolved_at' => $resolved === null ? null : $resolved.' 10:00:00', 'created_at' => $created.' 10:00:00']);

        return $id;
    }

    private function aSuspension(string $starts, ?string $ends, ?string $lifted = null): string
    {
        $id = (string) Str::uuid7();
        $at = static fn (?string $day): ?string => $day === null ? null : $day.' 10:00:00';
        DB::table('forum_suspensions')->insert(['id' => $id, 'user_id' => $this->anAccount()->id, 'reason' => 'Insultos', 'starts_at' => $at($starts), 'ends_at' => $at($ends), 'lifted_at' => $at($lifted), 'created_at' => $at($starts), 'updated_at' => $at($starts)]);

        return $id;
    }

    public function test_it_runs_every_day(): void
    {
        $event = collect(app(Schedule::class)->events())->first(static fn (Event $event): bool => str_contains((string) $event->command, 'forum:prune-moderation'));

        $this->assertInstanceOf(Event::class, $event);
        $this->assertSame('55 4 * * *', $event->expression);
    }
}
