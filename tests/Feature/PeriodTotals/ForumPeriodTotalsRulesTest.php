<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Feature\PeriodTotals;

use App\Application\Modules\Services\ModuleSettingsStoreInterface;
use App\Application\PeriodTotals\DTOs\PeriodTotalDTO;
use App\Application\PeriodTotals\Services\PeriodTotalsInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Application\Services\UserServiceInterface;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Modules\Forum\Application\Contracts\SystemAccountInterface;
use Modules\Forum\Application\Services\DeletedPostPurger;
use Modules\Forum\Application\Services\ForumModeration;
use Modules\Forum\Application\Services\ForumWriter;
use Modules\Forum\Domain\Entities\Category;
use Modules\Forum\Domain\Entities\Discussion;
use Modules\Forum\Domain\Entities\Post;
use Modules\Forum\Domain\Repositories\CategoryRepositoryInterface;
use Modules\Forum\Domain\ValueObjects\CategoryAudience;
use Modules\Forum\Domain\ValueObjects\CategoryId;
use Modules\Forum\Domain\ValueObjects\CategorySlug;
use Modules\Forum\Domain\ValueObjects\CategorySubject;
use Modules\Forum\Domain\ValueObjects\CharacterId;
use Modules\Forum\Domain\ValueObjects\PostId;
use Modules\Forum\Infrastructure\Activity\PostActivitySource;
use Modules\Forum\Infrastructure\PeriodTotals\ForumPeriodTotalsSource;
use Modules\Forum\Tests\Support\BuildsCharacters;
use Modules\Forum\Tests\Support\BuildsForumContent;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Time\UsesUtcStorage;

/**
 * What the forum counts for a report (forum#225): everything people wrote that is still there,
 * wherever and as whoever it was written, in the period they wrote it.
 */
final class ForumPeriodTotalsRulesTest extends ModuleTestCase
{
    use BuildsCharacters;
    use BuildsForumContent;
    use UsesUtcStorage;

    protected ?string $moduleName = 'forum';

    protected bool $autoEnableModule = true;

    private Category $general;

    private UserModel $ana;

    private UserModel $moderator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useUtcStorage();
        $this->general = $this->aCategoryFor(CategoryAudience::everyone(), 'general');
        $this->ana = UserModel::factory()->create();
        $this->moderator = $this->anAccount('forum:forum.moderate');
    }

    public function test_keys_and_names_are_the_ones_reports_keep(): void
    {
        $this->app->setLocale('es');
        $this->assertSame(['forum.activity', 'Foro'], [$this->source()->type(), $this->source()->label()]);
        $this->assertSame([
            ['discussions', 'Conversaciones nuevas'],
            ['posts', 'Mensajes, incluido el que abre cada conversación'],
        ], $this->names());

        $this->app->setLocale('en');
        $this->assertSame('Forum', $this->source()->label());
        $this->assertSame([
            ['discussions', 'New discussions'],
            ['posts', 'Posts, including the one that opens each discussion'],
        ], $this->names());
    }

    public function test_the_opening_post_counts_as_a_post_too(): void
    {
        [$discussion] = $this->aDiscussion($this->general, authorId: $this->anaId());
        $this->assertTotals(1, 1);

        $this->replyBy($discussion, $this->anaId());
        $this->assertTotals(1, 2);
    }

    public function test_a_discussion_of_another_year_brings_only_the_posts_of_this_one(): void
    {
        [$discussion] = $this->aDiscussion($this->general, '2025-11-10 18:00:00', $this->anaId());
        $this->replyBy($discussion, $this->anaId());

        $this->assertTotals(0, 1);
        $this->assertTotals(1, 1, 2025);
    }

    public function test_every_category_counts_whoever_reads_it(): void
    {
        $members = $this->aCategoryFor(CategoryAudience::associationMembers(), 'socios');
        $space = new Category(
            CategoryId::generate(),
            'Campaña',
            new CategorySlug('campana'),
            null,
            0,
            viewAudience: CategoryAudience::roster(),
            writeAudience: CategoryAudience::roster(),
            // Its campaign does not exist: nobody but the forum's moderators reads it now
            subject: new CategorySubject('campaign', (string) Str::uuid()),
        );
        app(CategoryRepositoryInterface::class)->save($space);

        $categories = [
            $this->general,
            $this->aCategoryFor(CategoryAudience::signedIn(), 'cuentas'),
            $members,
            $this->aCategoryFor(CategoryAudience::associationMembers(), 'bajo-socios', parent: $members),
            $this->aCategoryFor(CategoryAudience::roles([(string) Str::uuid()]), 'junta'),
            $space,
        ];
        foreach ($categories as $category) {
            $this->aDiscussion($category, authorId: $this->anaId());
        }

        $this->assertTotals(count($categories), count($categories));
    }

    public function test_what_was_written_as_any_character_counts(): void
    {
        $space = $this->aCategoryFor(CategoryAudience::everyone(), 'espacio');
        [$discussion] = $this->aDiscussion($space, authorId: $this->anaId());

        $this->replyBy($discussion, $this->anaId(), characterId: $this->aSharedCharacterIn($space)->id());
        $this->replyBy($discussion, $this->anaId(), characterId: $this->aCharacterOf($this->anaId())->id());

        $this->assertTotals(1, 3);
    }

    public function test_what_an_account_wrote_counts_whatever_became_of_it(): void
    {
        $unnamed = UserModel::factory()->create(['display_name' => null]);
        $deactivated = UserModel::factory()->create();
        $anonymized = UserModel::factory()->create();
        $removed = UserModel::factory()->create();
        foreach ([$unnamed, $deactivated, $anonymized, $removed] as $account) {
            $this->aDiscussion($this->general, authorId: strtolower((string) $account->id));
        }

        $deactivated->delete();
        app(UserServiceInterface::class)->anonymize((string) $anonymized->id);
        $removed->forceDelete();

        $this->assertDatabaseMissing('users', ['id' => $removed->id]);
        $this->assertSame(1, DB::table('forum_posts')->whereNull('author_id')->count());
        $this->assertTotals(4, 4);
    }

    public function test_what_was_written_in_a_preview_counts_while_it_is_there(): void
    {
        app(ModuleSettingsStoreInterface::class)->store('forum', ['access' => 'preview']);
        $this->aDiscussion($this->general, authorId: $this->anaId());

        $this->assertTotals(1, 1);

        app(ModuleSettingsStoreInterface::class)->store('forum', ['access' => 'open']);
        $this->assertTotals(1, 1);
    }

    public function test_what_awaits_approval_does_not_count(): void
    {
        [$discussion] = $this->aDiscussion($this->general, authorId: $this->anaId());
        $this->replyBy($discussion, $this->anaId(), needsApproval: true);
        $this->aDiscussion($this->general, authorId: $this->anaId(), needsApproval: true);

        $this->assertTotals(1, 1);
    }

    public function test_what_was_approved_counts_when_it_was_written(): void
    {
        [, $opening] = $this->aDiscussion($this->general, '2026-12-31 10:00:00', $this->anaId(), needsApproval: true);
        [$discussion] = $this->aDiscussion($this->general, '2026-12-30 10:00:00', $this->anaId());
        $reply = $this->replyBy($discussion, $this->anaId(), '2026-12-31 11:00:00', needsApproval: true);

        foreach ([$opening, $reply] as $post) {
            app(ForumWriter::class)->approvePost($post->id(), new DateTimeImmutable('2027-01-02 09:00:00'));
        }

        $this->assertTotals(2, 3);
        $this->assertTotals(0, 0, 2027);
    }

    public function test_an_edited_post_counts_once_when_it_was_written(): void
    {
        [, $opening] = $this->aDiscussion($this->general, authorId: $this->anaId());

        app(ForumWriter::class)->editPost($opening->id(), self::aBody('Corregido'), $this->anaId(), new DateTimeImmutable('2027-02-01 10:00:00'));

        $this->assertTotals(1, 1);
        $this->assertTotals(0, 0, 2027);
    }

    public function test_a_hidden_post_does_not_count_until_it_is_shown_again(): void
    {
        [$discussion] = $this->aDiscussion($this->general, authorId: $this->anaId());
        $reply = $this->replyBy($discussion, $this->anaId());

        app(ForumModeration::class)->hidePost($this->moderator, $reply->id(), 'Spam');
        $this->assertTotals(1, 1);

        app(ForumModeration::class)->showPost($this->moderator, $reply->id());
        $this->assertTotals(1, 2);
    }

    public function test_a_hidden_discussion_does_not_count_nor_does_any_post_in_it(): void
    {
        [$discussion] = $this->aDiscussion($this->general, authorId: $this->anaId());
        $this->replyBy($discussion, $this->anaId());

        app(ForumModeration::class)->hide($this->moderator, $discussion->id(), 'Spam');
        $this->assertTotals(0, 0);

        app(ForumModeration::class)->show($this->moderator, $discussion->id());
        $this->assertTotals(1, 2);
    }

    public function test_a_deleted_post_does_not_count_before_nor_after_it_is_emptied(): void
    {
        [$discussion] = $this->aDiscussion($this->general, authorId: $this->anaId());
        $reply = $this->replyBy($discussion, $this->anaId());

        app(ForumWriter::class)->deletePostByAuthor($reply->id(), new DateTimeImmutable('2026-11-12 10:00:00'));
        $this->assertTotals(1, 1);

        $this->assertSame(1, app(DeletedPostPurger::class)->purge(new DateTimeImmutable('2027-02-01 10:00:00')));
        $this->assertTotals(1, 1);
    }

    public function test_a_discussion_counts_while_a_post_of_it_can_be_read(): void
    {
        [$discussion, $opening] = $this->aDiscussion($this->general, authorId: $this->anaId());
        $reply = $this->replyBy($discussion, $this->anaId());

        app(ForumWriter::class)->deletePostByAuthor($opening->id(), new DateTimeImmutable('2026-11-12 10:00:00'));
        $this->assertTotals(1, 1);

        app(ForumWriter::class)->deletePostByAuthor($reply->id(), new DateTimeImmutable('2026-11-12 11:00:00'));
        $this->assertTotals(0, 0);
    }

    public function test_what_the_site_writes_does_not_count_and_the_replies_of_people_do(): void
    {
        $system = app(SystemAccountInterface::class)->id();
        [$automatic] = $this->aDiscussion($this->general, authorId: $system);
        $this->replyBy($automatic, $system);
        $this->assertTotals(0, 0);

        $this->replyBy($automatic, $this->anaId());
        $this->assertTotals(0, 1);
    }

    public function test_what_any_other_bot_writes_does_not_count(): void
    {
        $bot = $this->aBareAccount();
        $this->assertSame(1, DB::table('users')->where('id', $bot)->update(['bot_key' => 'other.helper']));

        $this->aDiscussion($this->general, authorId: $bot);

        $this->assertTotals(0, 0);
    }

    /**
     * A site that had the forum's own account before bots existed, until it is adopted as one. What
     * accounts deleted since wrote has no author, and still counts.
     */
    public function test_what_the_not_yet_adopted_system_account_wrote_does_not_count(): void
    {
        $old = $this->aBareAccount();
        app(SettingsServiceInterface::class)->set('forum_system_account_id', $old);

        $this->aDiscussion($this->general, authorId: $old);
        $this->assertTotals(0, 0);

        $this->aDiscussion($this->general);
        $this->assertTotals(1, 1);
    }

    /**
     * PostgreSQL compares UUIDs whatever their case; SQLite compares their text.
     */
    public function test_the_system_account_is_recognised_however_its_id_was_stored(): void
    {
        $old = $this->aBareAccount();
        app(SettingsServiceInterface::class)->set('forum_system_account_id', strtoupper($old));

        $this->aDiscussion($this->general, authorId: $old);

        $this->assertTotals(0, 0);
    }

    /**
     * A known limit, the same one the activity contract has: once the core refuses to adopt the
     * account the forum wrote with, the setting names the new bot and nothing tells the old one from
     * a person.
     */
    public function test_an_old_system_account_the_core_refused_to_adopt_counts_as_a_person(): void
    {
        $old = $this->aBareAccount();
        DB::table('users')->where('id', $old)->update(['email_verified_at' => now()]);
        app(SettingsServiceInterface::class)->set('forum_system_account_id', $old);
        [, $opening] = $this->aDiscussion($this->general, authorId: $old);
        $this->assertTotals(0, 0);

        $this->assertNotSame($old, app(SystemAccountInterface::class)->id());

        $this->assertTotals(1, 1);
        $this->assertCount(1, app(PostActivitySource::class)->facts($opening->id()->value));
    }

    public function test_moving_a_discussion_changes_nothing(): void
    {
        $members = $this->aCategoryFor(CategoryAudience::associationMembers(), 'socios');
        [$discussion] = $this->aDiscussion($this->general, authorId: $this->anaId());

        app(ForumModeration::class)->move($this->moderator, $discussion->id(), $members->id());

        $this->assertTotals(1, 1);
    }

    public function test_split_posts_count_when_they_were_written_and_so_does_their_new_discussion(): void
    {
        [$discussion] = $this->aDiscussion($this->general, '2025-11-10 18:00:00', $this->anaId());
        $this->replyBy($discussion, $this->anaId(), '2026-03-01 10:00:00');
        $this->replyBy($discussion, $this->anaId(), '2026-03-02 10:00:00');
        $this->travelTo(new DateTimeImmutable('2027-05-01 10:00:00'));

        app(ForumModeration::class)->split($this->moderator, $discussion->id(), [2, 3], 'Aparte', $this->general->id());

        $this->assertTotals(1, 1, 2025);
        $this->assertTotals(1, 2);
        $this->assertTotals(0, 0, 2027);
    }

    public function test_merged_posts_count_when_they_were_written_and_one_discussion_is_left(): void
    {
        [$absorbed] = $this->aDiscussion($this->general, '2026-03-01 10:00:00', $this->anaId());
        [$into] = $this->aDiscussion($this->general, '2026-02-01 10:00:00', $this->anaId(), title: 'La otra');
        $this->travelTo(new DateTimeImmutable('2027-05-01 10:00:00'));

        app(ForumModeration::class)->merge($this->moderator, $absorbed->id(), $into->id());

        $this->assertTotals(1, 2);
        $this->assertTotals(0, 0, 2027);
    }

    public function test_each_figure_is_counted_in_the_database_without_reading_any_row(): void
    {
        [$discussion] = $this->aDiscussion($this->general, authorId: $this->anaId());
        $this->replyBy($discussion, $this->anaId());

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertTotals(1, 2);
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        foreach (['forum_discussions', 'forum_posts'] as $table) {
            $asked = array_values(array_filter($queries, static fn (string $query): bool => str_contains($query, "from \"{$table}\"")));
            $this->assertCount(1, $asked, $table);
            $this->assertStringStartsWith('select count(*) ', $asked[0]);
        }
    }

    public function test_what_cannot_be_counted_throws_and_the_core_reads_no_figure(): void
    {
        $this->aDiscussion($this->general, authorId: $this->anaId());
        $this->partialMock(SettingsServiceInterface::class, static function (MockInterface $mock): void {
            $mock->shouldReceive('getStored')->andThrow(new RuntimeException('The table cannot be read.'));
        });

        $result = app(PeriodTotalsInterface::class)->totals($this->year(2026))->find('forum.activity');
        $this->assertNotNull($result);
        $this->assertFalse($result->isRead());
        $this->assertSame([], $result->totals);

        $this->expectException(RuntimeException::class);
        $this->source()->totals($this->year(2026));
    }

    #[TestWith(['forum_posts'])]
    #[TestWith(['forum_discussions'])]
    public function test_a_failing_query_is_never_a_zero(string $table): void
    {
        Schema::rename($table, "{$table}_gone");

        $this->expectException(QueryException::class);
        $this->source()->totals($this->year(2026));
    }

    private function assertTotals(int $discussions, int $posts, int $year = 2026): void
    {
        $this->assertSame(
            ['discussions' => $discussions, 'posts' => $posts],
            array_column($this->source()->totals($this->year($year)), 'count', 'key'),
            "Totals of {$year}",
        );
    }

    /**
     * @return list<array{string, string}>
     */
    private function names(): array
    {
        return array_map(static fn (PeriodTotalDTO $total): array => [$total->key, $total->label], $this->source()->totals($this->year(2026)));
    }

    private function source(): ForumPeriodTotalsSource
    {
        return app(ForumPeriodTotalsSource::class);
    }

    private function year(int $year): ActivityPeriod
    {
        $timezone = app(TimezoneServiceInterface::class);

        return new ActivityPeriod($timezone->fromDisplayWallTime("{$year}-01-01 00:00"), $timezone->fromDisplayWallTime(($year + 1).'-01-01 00:00'));
    }

    private function anaId(): string
    {
        return strtolower((string) $this->ana->id);
    }

    private function aBareAccount(): string
    {
        $id = (string) Str::uuid();
        UserModel::query()->create(['id' => $id, 'name' => 'Club', 'email' => "account-{$id}@system.invalid", 'password' => Str::random(64)]);

        return $id;
    }

    private function replyBy(Discussion $discussion, string $authorId, string $at = '2026-11-11 09:30:00', bool $needsApproval = false, ?CharacterId $characterId = null): Post
    {
        return app(ForumWriter::class)->reply($discussion->id(), PostId::generate(), $authorId, self::aBody('Respuesta'), new DateTimeImmutable($at), $needsApproval, $characterId);
    }
}
