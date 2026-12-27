<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Integration\PersonalData;

use App\Application\Publications\DTOs\PublicationDTO;
use App\Application\Publications\DTOs\PublicationRosterDTO;
use App\Application\Publications\Enums\PublicationState;
use App\Application\Publications\Services\PublicationSourceRegistryInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Forum\Application\Contracts\FollowsInterface;
use Modules\Forum\Application\Publications\SpaceRosterFollows;
use Modules\Forum\Application\Services\CategoryAccessPolicy;
use Modules\Forum\Application\Services\CategoryManager;
use Modules\Forum\Application\Services\ForumModeration;
use Modules\Forum\Application\Services\ForumWriter;
use Modules\Forum\Domain\Enums\ReportResolution;
use Modules\Forum\Domain\Repositories\CategoryRepositoryInterface;
use Modules\Forum\Domain\ValueObjects\CategoryAudience;
use Modules\Forum\Domain\ValueObjects\CategoryId;
use Modules\Forum\Domain\ValueObjects\DiscussionId;
use Modules\Forum\Domain\ValueObjects\PostId;
use Modules\Forum\Infrastructure\PersonalData\ModerationPersonalDataSource;
use Modules\Forum\Infrastructure\PersonalData\PostsPersonalDataSource;
use Modules\Forum\Tests\Support\BuildsForumContent;
use Modules\Forum\Tests\Support\FakeCampaignSource;
use Modules\Forum\Tests\Support\FakePublicationSource;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;

/**
 * An erasure and somebody writing at the same time, on two real connections (PostgreSQL only: SQLite
 * has no row locks). One holds what the other needs, so the other waits (it gives up after a moment,
 * which proves it waited) and then works on what the first one committed (forum#184).
 *
 * What both see is written and committed by the second connection, and deleted at the end; the
 * test's own connection stays in its usual transaction.
 */
final class ErasureRaceTest extends ModuleTestCase
{
    use BuildsForumContent;

    private const string SECOND = 'forum_race';

    protected ?string $moduleName = 'forum';

    protected bool $autoEnableModule = true;

    private string $person;

    private string $writer;

    private string $category;

    private string $discussion;

    private string $post;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Row locks need PostgreSQL');
        }

        config(['database.connections.'.self::SECOND => config('database.connections.'.config('database.default'))]);
        [$this->person, $this->writer, $this->category, $this->discussion, $this->post] = array_map(static fn (): string => (string) Str::uuid(), range(1, 5));
        $at = '2026-11-10 10:00:00';
        $dates = ['created_at' => $at, 'updated_at' => $at];
        $this->second()->table('users')->insert([
            ['id' => $this->person, 'name' => 'Ana Pérez', 'email' => "{$this->person}@example.test", 'password' => 'x', ...$dates],
            ['id' => $this->writer, 'name' => 'Luis Gómez', 'email' => "{$this->writer}@example.test", 'password' => 'x', ...$dates],
        ]);
        $this->second()->table('forum_categories')->insert(['id' => $this->category, 'name' => 'Carreras', 'slug' => "c-{$this->category}", 'view_rule' => json_encode(CategoryAudience::everyone()->toArray()), 'write_rule' => json_encode(CategoryAudience::signedIn()->toArray()), ...$dates]);
        $this->second()->table('forum_discussions')->insert(['id' => $this->discussion, 'category_id' => $this->category, 'author_id' => $this->writer, 'number' => random_int(1_000_000, 9_000_000), 'title' => 'Carrera', 'status' => 'open', ...$dates]);
        $this->second()->table('forum_posts')->insert(['id' => $this->post, 'discussion_id' => $this->discussion, 'number' => 1, 'author_id' => $this->person, 'status' => 'visible', 'body' => json_encode(self::aBody('Soy Ana Pérez')->document), 'plain_text' => 'Soy Ana Pérez', 'published_at' => $at, ...$dates]);

        // Once the test's own transaction is undone, which holds locks on these rows until then
        $this->beforeApplicationDestroyed(function (): void {
            $second = $this->second();
            while ($second->transactionLevel() > 0) {
                $second->rollBack();
            }
            $second->table('forum_moderation_log')->where('discussion_id', $this->discussion)->delete();
            $second->table('forum_categories')->where('id', $this->category)->update(['last_post_id' => null]);
            $second->table('forum_discussions')->where('category_id', $this->category)->delete();
            $second->table('forum_categories')->where('id', $this->category)->delete();
            $second->table('users')->whereIn('id', [$this->person, $this->writer])->delete();
            DB::purge(self::SECOND);
        });
    }

    public function test_an_erasure_waits_for_whoever_is_writing_in_the_discussion(): void
    {
        $erase = fn (): mixed => $this->app->make(PostsPersonalDataSource::class)->eraseFor(PersonalDataSubject::forAccount($this->person));
        $this->second()->beginTransaction();
        $this->second()->table('forum_discussions')->where('id', $this->discussion)->lockForUpdate()->get();
        $this->second()->table('forum_discussions')->where('id', $this->discussion)->update(['is_pinned' => true]);

        $this->assertWaits($erase);

        $this->second()->commit();
        DB::transaction($erase);
        $this->assertSame('Soy [dato retirado]', DB::table('forum_posts')->where('id', $this->post)->value('plain_text'));
    }

    /**
     * Opening the dialog to delete an account goes over all of this: whoever writes where the person is only
     * quoted, without their name, does not wait for it (forum#202).
     */
    public function test_an_erasure_does_not_wait_for_a_discussion_where_nothing_changes(): void
    {
        $quote = static fn (string $words): string => (string) json_encode(['type' => 'doc', 'content' => [['type' => 'postQuote', 'attrs' => ['postId' => 'POST'], 'content' => self::aBody($words)->document['content']]]]);
        $elsewhere = (string) Str::uuid();
        $quoting = (string) Str::uuid();
        $at = '2026-11-10 10:00:00';
        $this->second()->table('forum_discussions')->insert(['id' => $elsewhere, 'category_id' => $this->category, 'author_id' => $this->writer, 'number' => random_int(1_000_000, 9_000_000), 'title' => 'Aparte', 'status' => 'open', 'created_at' => $at, 'updated_at' => $at]);
        $this->second()->table('forum_posts')->insert(['id' => $quoting, 'discussion_id' => $elsewhere, 'number' => 1, 'author_id' => $this->writer, 'status' => 'visible', 'body' => str_replace('POST', $this->post, $quote('Traed dados')), 'plain_text' => '> Traed dados', 'published_at' => $at, 'created_at' => $at, 'updated_at' => $at]);
        $this->second()->table('forum_post_references')->insert(['source_post_id' => $quoting, 'target_post_id' => $this->post, 'kind' => 'quote']);
        $erase = fn (): mixed => $this->app->make(PostsPersonalDataSource::class)->eraseFor(PersonalDataSubject::forAccount($this->person));
        $this->second()->beginTransaction();
        $this->second()->table('forum_discussions')->where('id', $elsewhere)->lockForUpdate()->get();

        DB::transaction(static function () use ($erase): void {
            DB::statement("SET LOCAL lock_timeout = '300ms'");
            $erase();
        });
        $this->assertSame('Soy [dato retirado]', DB::table('forum_posts')->where('id', $this->post)->value('plain_text'));
        $this->assertSame('> Traed dados', DB::table('forum_posts')->where('id', $quoting)->value('plain_text'));

        // With their name in it, it does
        $this->second()->table('forum_posts')->where('id', $quoting)->update(['body' => str_replace('POST', $this->post, $quote('Soy Ana Pérez'))]);
        $this->second()->commit();
        $this->second()->beginTransaction();
        $this->second()->table('forum_discussions')->where('id', $elsewhere)->lockForUpdate()->get();
        $this->assertWaits($erase);
    }

    public function test_a_post_that_mentions_the_person_is_written_again_only_once_they_are_erased(): void
    {
        $body = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'mention', 'attrs' => ['id' => $this->person]]]]]];
        $this->second()->table('forum_posts')->where('id', $this->post)->update(['author_id' => $this->writer, 'body' => json_encode($body), 'plain_text' => '@Ana Pérez']);
        $write = fn (): mixed => $this->app->make(ForumWriter::class)->changePlainText(PostId::fromString($this->post), static function (): void {});
        $this->beginErasure();

        $this->assertWaits($write);

        $this->second()->commit();
        $write();
        $this->assertSame('@Anónimo', DB::table('forum_posts')->where('id', $this->post)->value('plain_text'));
    }

    public function test_a_roster_makes_nobody_follow_a_space_while_they_are_erased(): void
    {
        FakePublicationSource::reset();
        FakeCampaignSource::resetRosters();
        app(PublicationSourceRegistryInterface::class)->register(FakeCampaignSource::class, 'example');
        $campaign = (string) Str::uuid();
        FakePublicationSource::put(new PublicationDTO(type: FakeCampaignSource::TYPE, id: $campaign, title: 'Arrakis', summary: '', url: 'https://example.test/campanas/arrakis', state: PublicationState::Active));
        FakeCampaignSource::$rosters[$campaign] = new PublicationRosterDTO([$this->person], []);
        $this->second()->table('forum_categories')->where('id', $this->category)->update(['subject_type' => FakeCampaignSource::TYPE, 'subject_id' => $campaign]);
        $sync = function () use ($campaign): void {
            $this->app->make(SpaceRosterFollows::class)->sync(FakeCampaignSource::TYPE, $campaign, [$this->person]);
        };
        $this->beginErasure();

        $this->assertWaits($sync);

        $this->second()->commit();
        $sync();
        $space = $this->app->make(CategoryRepositoryInterface::class)->findOrFail(CategoryId::fromString($this->category));
        $this->assertFalse($this->app->make(FollowsInterface::class)->followsCategory($this->person, $space->id()));
        FakePublicationSource::reset();
        FakeCampaignSource::resetRosters();
    }

    /**
     * The sources run in the order of their keys: the log is gone over before the discussion is held.
     * An action that slipped in between would leave the name in the log for good, and one that held
     * the discussion first could wait for the log while the erasure waits for the discussion. So
     * moderation waits for the account, before it holds anything else.
     *
     * @param  Closure(ForumModeration, UserModel, DiscussionId, PostId, DiscussionId): mixed  $act
     */
    #[DataProvider('actionsOfModeration')]
    public function test_moderation_waits_for_the_account_before_anything_else(bool $aboutTheDiscussion, string $status, Closure $act): void
    {
        [$ofDiscussion, $ofPost] = $aboutTheDiscussion ? [$this->person, $this->writer] : [$this->writer, $this->person];
        $this->second()->table('forum_discussions')->where('id', $this->discussion)->update(['author_id' => $ofDiscussion, 'title' => 'Mesa de Ana Pérez']);
        $reply = (string) Str::uuid();
        $at = '2026-11-10 11:00:00';
        $this->second()->table('forum_posts')->insert(['id' => $reply, 'discussion_id' => $this->discussion, 'number' => $status === 'pending' ? null : 2, 'author_id' => $ofPost, 'status' => $status, 'body' => json_encode(self::aBody('Hola')->document), 'plain_text' => 'Hola', 'published_at' => $status === 'pending' ? null : $at, 'created_at' => $at, 'updated_at' => $at]);
        $this->second()->table('forum_reports')->insert(['id' => (string) Str::uuid(), 'post_id' => $reply, 'reason' => 'spam', 'created_at' => $at]);
        $moderator = $this->anAccount(CategoryAccessPolicy::MODERATE_FORUM);
        [$other] = $this->aDiscussion($this->app->make(CategoryRepositoryInterface::class)->findOrFail(CategoryId::fromString($this->category)), title: 'Otro tema');
        $run = fn (): mixed => $act($this->app->make(ForumModeration::class), $moderator, DiscussionId::fromString($this->discussion), PostId::fromString($reply), $other->id());
        $this->beginErasure();

        $this->assertWaits($run, for: 'users');

        $this->second()->table('forum_discussions')->where('id', $this->discussion)->update(['title' => 'Mesa de [dato retirado]']);
        $this->second()->commit();
        $run();
        $this->assertGreaterThan(0, DB::table('forum_moderation_log')->count());
        $this->assertSame(0, DB::table('forum_moderation_log')->whereRaw('CAST(details AS TEXT) LIKE ?', ['%Mesa de Ana%'])->count());
    }

    public function test_deleting_a_discussion_asks_who_wrote_in_it_only_once_it_is_held(): void
    {
        $asked = false;
        DB::listen(static function (QueryExecuted $query) use (&$asked): void {
            $asked = $asked || str_contains($query->sql, 'distinct "author_id"');
        });
        $moderator = $this->anAccount('forum:forum.moderate');
        $this->second()->beginTransaction();
        $this->second()->table('forum_discussions')->where('id', $this->discussion)->lockForUpdate()->get();

        // Somebody is replying: until they finish, nobody is counted
        $this->assertWaits(fn () => $this->app->make(ForumModeration::class)->delete($moderator, DiscussionId::fromString($this->discussion), 'Spam'));

        $this->assertFalse($asked);
    }

    public function test_deleting_a_discussion_holds_its_category_before_it_as_every_writer_does(): void
    {
        $holdsTheDiscussion = false;
        DB::listen(static function (QueryExecuted $query) use (&$holdsTheDiscussion): void {
            $holdsTheDiscussion = $holdsTheDiscussion || (str_contains($query->sql, 'from "forum_discussions"') && str_contains($query->sql, 'for update'));
        });
        $moderator = $this->anAccount('forum:forum.moderate');
        // Somebody is replying: they hold the category and will want the discussion next
        $this->second()->beginTransaction();
        $this->second()->table('forum_categories')->where('id', $this->category)->lockForUpdate()->get();

        $this->assertWaits(fn () => $this->app->make(ForumModeration::class)->delete($moderator, DiscussionId::fromString($this->discussion), 'Spam'));

        $this->assertFalse($holdsTheDiscussion, 'Each would wait for what the other holds');
    }

    /**
     * The erasure took away what the person follows and reads, and will want the discussion next: copying
     * it to the new one neither waits for it, holding the discussion, nor brings it back (forum#202).
     */
    public function test_splitting_a_discussion_passes_over_whoever_is_being_erased(): void
    {
        $at = '2026-11-10 11:00:00';
        $this->second()->table('forum_posts')->insert(['id' => (string) Str::uuid(), 'discussion_id' => $this->discussion, 'number' => 2, 'author_id' => $this->writer, 'status' => 'visible', 'body' => json_encode(self::aBody('Hola')->document), 'plain_text' => 'Hola', 'published_at' => $at, 'created_at' => $at, 'updated_at' => $at]);
        foreach ([$this->person, $this->writer] as $reader) {
            $this->second()->table('forum_discussion_follows')->insert(['user_id' => $reader, 'discussion_id' => $this->discussion, 'level' => 'following', 'updated_at' => $at]);
            $this->second()->table('forum_discussion_reads')->insert(['user_id' => $reader, 'discussion_id' => $this->discussion, 'last_read_number' => 2, 'read_at' => $at]);
        }
        $moderator = $this->anAccount('forum:forum.moderate');
        $this->beginErasure();
        foreach (['forum_discussion_follows', 'forum_discussion_reads'] as $table) {
            $this->second()->table($table)->where('user_id', $this->person)->delete();
        }

        DB::statement("SET LOCAL lock_timeout = '300ms'");
        $new = $this->app->make(ForumModeration::class)->split($moderator, DiscussionId::fromString($this->discussion), [2], 'Aparte', CategoryId::fromString($this->category));

        foreach (['forum_discussion_follows', 'forum_discussion_reads'] as $table) {
            $this->assertSame([$this->writer], DB::table($table)->where('discussion_id', $new->id()->value)->pluck('user_id')->all());
        }
    }

    /**
     * What goes with a discussion, a post or a category, or moves with it, has rows of the account that the
     * erasure took away or changed before it wants the discussion (forum#202).
     *
     * @return iterable<string, array{string, array<string, mixed>, Closure(self, UserModel, DiscussionId): mixed}>
     */
    public static function whatGoesWithRowsOfTheAccount(): iterable
    {
        $merge = static function (self $test, UserModel $moderator, DiscussionId $id): mixed {
            [$other] = $test->aDiscussion($test->app->make(CategoryRepositoryInterface::class)->findOrFail(CategoryId::fromString($test->category)), title: 'Otro tema');

            return static fn (): mixed => $test->app->make(ForumModeration::class)->merge($moderator, $id, $other->id());
        };
        $delete = static fn (self $test, UserModel $moderator, DiscussionId $id): Closure => static function () use ($test, $moderator, $id): void {
            $test->app->make(ForumModeration::class)->delete($moderator, $id, 'Spam');
        };
        $purge = static fn (self $test, UserModel $moderator, DiscussionId $id): Closure => static fn (): mixed => $test->app->make(ForumWriter::class)->purgeDeletedPost(PostId::fromString($test->post), CarbonImmutable::now());
        $category = static function (self $test): mixed {
            $to = $test->aCategoryFor(CategoryAudience::everyone(), 'destino');

            return static function () use ($test, $to): void {
                $test->app->make(CategoryManager::class)->delete(CategoryId::fromString($test->category), $to->id());
            };
        };

        $follow = ['forum_discussion_follows', ['level' => 'following', 'updated_at' => '2026-11-10 11:00:00']];
        $read = ['forum_discussion_reads', ['last_read_number' => 1, 'read_at' => '2026-11-10 11:00:00']];
        yield 'merge, a follow' => [...$follow, $merge];
        yield 'merge, a read' => [...$read, $merge];
        yield 'merge, a post awaiting approval' => ['forum_posts', ['status' => 'pending', 'number' => null, 'published_at' => null], $merge];
        // Whoever wrote the first of the posts that leave starts the new discussion, with a title that may name them
        $split = static fn (self $test, UserModel $moderator, DiscussionId $id): Closure => static fn (): mixed => $test->app->make(ForumModeration::class)->split($moderator, $id, [2], 'Mesa de Ana Pérez', CategoryId::fromString($test->category));
        yield 'split, the first post' => ['forum_posts', ['status' => 'visible', 'number' => 2], $split];
        yield 'delete, a follow' => [...$follow, $delete];
        yield 'delete, a like' => ['forum_post_likes', ['created_at' => '2026-11-10 11:00:00'], $delete];
        yield 'delete, a report' => ['forum_reports', ['reason' => 'spam', 'created_at' => '2026-11-10 11:00:00'], $delete];
        yield 'delete, a post' => ['forum_posts', ['status' => 'visible', 'number' => 1], $delete];
        yield 'purge' => ['forum_posts', ['status' => 'deleted', 'number' => 1, 'deleted_at' => '2026-11-10 11:00:00'], $purge];
        yield 'delete the category, a follow' => ['forum_category_follows', ['origin' => 'person', 'created_at' => '2026-11-10 11:00:00'], $category];
        yield 'delete the category, a character' => ['forum_characters', ['name' => 'Arwen', 'created_at' => '2026-11-10 11:00:00', 'updated_at' => '2026-11-10 11:00:00'], $category];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  Closure(self, UserModel, DiscussionId): (Closure(): mixed)  $prepare
     */
    #[DataProvider('whatGoesWithRowsOfTheAccount')]
    public function test_whoever_takes_rows_of_an_account_away_waits_for_it_before_anything_else(string $table, array $row, Closure $prepare): void
    {
        $second = $this->second();
        $second->table('forum_posts')->where('id', $this->post)->update($table === 'forum_posts' ? $row : ['author_id' => $this->writer]);
        if ($table !== 'forum_posts') {
            $second->table($table)->insert([...match ($table) {
                'forum_post_likes' => ['user_id' => $this->person, 'post_id' => $this->post],
                'forum_reports' => ['id' => (string) Str::uuid(), 'reporter_id' => $this->person, 'post_id' => $this->post],
                'forum_category_follows' => ['user_id' => $this->person, 'category_id' => $this->category],
                'forum_characters' => ['id' => (string) Str::uuid(), 'owner_id' => $this->person, 'category_id' => $this->category],
                default => ['user_id' => $this->person, 'discussion_id' => $this->discussion],
            }, ...$row]);
        }
        $act = $prepare($this, $this->anAccount(CategoryAccessPolicy::MODERATE_FORUM), DiscussionId::fromString($this->discussion));
        $this->beginErasure();

        $this->assertWaits($act, for: 'users');

        $second->commit();
        $act();
    }

    /**
     * Two erasures share the entries about one's post in the other's discussion. Gone over in several
     * passes, each could hold what the other needs: they are held once, in order, before any changes (forum#202).
     */
    public function test_an_erasure_holds_every_entry_of_the_log_before_it_changes_any(): void
    {
        $this->second()->table('forum_discussions')->where('id', $this->discussion)->update(['author_id' => $this->person, 'title' => 'Mesa de Ana Pérez']);
        $about = '00000000-0000-4000-8000-000000000001';
        $inHers = 'ffffffff-ffff-4fff-bfff-ffffffffffff';
        $entry = ['action' => 'post_hidden', 'discussion_id' => $this->discussion, 'reason' => 'Spam', 'details' => json_encode(['discussion_title' => 'Mesa de Ana Pérez']), 'created_at' => '2026-11-10 11:00:00'];
        $this->second()->table('forum_moderation_log')->insert([['id' => $about, 'subject_user_id' => $this->person, ...$entry], ['id' => $inHers, 'subject_user_id' => $this->writer, ...$entry]]);
        $changed = false;
        DB::listen(static function (QueryExecuted $query) use (&$changed): void {
            $changed = $changed || str_starts_with($query->sql, 'update "forum_moderation_log"');
        });
        $erase = fn (): mixed => $this->app->make(ModerationPersonalDataSource::class)->eraseFor(PersonalDataSubject::forAccount($this->person));
        $this->second()->beginTransaction();
        $this->second()->table('forum_moderation_log')->where('id', $inHers)->lockForUpdate()->get();

        $this->assertWaits($erase);
        $this->assertFalse($changed, 'It held an entry it had changed while it waited for another');

        $this->second()->commit();
        DB::transaction($erase);
        $this->assertSame(0, DB::table('forum_moderation_log')->whereRaw('CAST(details AS TEXT) LIKE ?', ['%Ana P%'])->count());
    }

    /**
     * @return iterable<string, array{bool, string, Closure}>
     */
    public static function actionsOfModeration(): iterable
    {
        $discussion = [
            'pin' => static fn (ForumModeration $m, UserModel $by, DiscussionId $d) => $m->pin($by, $d),
            'close' => static fn (ForumModeration $m, UserModel $by, DiscussionId $d) => $m->close($by, $d),
            'delete' => static fn (ForumModeration $m, UserModel $by, DiscussionId $d) => $m->delete($by, $d, 'Spam'),
            'split' => static fn (ForumModeration $m, UserModel $by, DiscussionId $d) => $m->split($by, $d, [2], 'Aparte', $m->moderated($by, $d)->categoryId()),
            'merge it' => static fn (ForumModeration $m, UserModel $by, DiscussionId $d, PostId $p, DiscussionId $other) => $m->merge($by, $d, $other),
            'merge into it' => static fn (ForumModeration $m, UserModel $by, DiscussionId $d, PostId $p, DiscussionId $other) => $m->merge($by, $other, $d),
        ];
        foreach ($discussion as $name => $act) {
            yield $name => [true, 'visible', $act];
        }

        $post = [
            'hide a post' => ['visible', static fn (ForumModeration $m, UserModel $by, DiscussionId $d, PostId $p) => $m->hidePost($by, $p, 'Spam')],
            'show a post' => ['hidden', static fn (ForumModeration $m, UserModel $by, DiscussionId $d, PostId $p) => $m->showPost($by, $p)],
            'empty a post' => ['hidden', static fn (ForumModeration $m, UserModel $by, DiscussionId $d, PostId $p) => $m->emptyPost($by, $p, 'Spam')],
            'approve a post' => ['pending', static fn (ForumModeration $m, UserModel $by, DiscussionId $d, PostId $p) => $m->approve($by, $p)],
            'reject a post' => ['pending', static fn (ForumModeration $m, UserModel $by, DiscussionId $d, PostId $p) => $m->reject($by, $p, 'Spam')],
            'settle reports' => ['visible', static fn (ForumModeration $m, UserModel $by, DiscussionId $d, PostId $p) => $m->settleReports($by, $p, ReportResolution::NoAction)],
        ];
        foreach ($post as $name => [$status, $act]) {
            yield "{$name}, of the discussion's author" => [true, $status, $act];
            yield "{$name}, of the post's author" => [false, $status, $act];
        }

        // One's own edit is about nobody else, so only the discussion's author is told apart
        yield "edit a post, of the discussion's author" => [true, 'visible', static fn (ForumModeration $m, UserModel $by, DiscussionId $d, PostId $p) => $m->editPost($by, $p, self::aBody('Otra cosa'))];
    }

    /** The account as the core holds and leaves it while it erases (core#1057) */
    private function beginErasure(): void
    {
        $this->second()->beginTransaction();
        $this->second()->select('select id from users where id = ? for no key update', [$this->person]);
        $this->second()->table('users')->where('id', $this->person)->update(['name' => 'Anónimo', 'display_name' => null, 'anonymized_at' => now()]);
    }

    /**
     * @param  Closure(): mixed  $attempt
     * @param  string|null  $for  the table it waits for, with nothing else held by then
     */
    private function assertWaits(Closure $attempt, ?string $for = null): void
    {
        $held = [];
        DB::listen(static function (QueryExecuted $query) use (&$held): void {
            if (str_contains($query->sql, 'for update')) {
                $held[] = $query->sql;
            }
        });

        try {
            DB::transaction(static function () use ($attempt): void {
                DB::statement("SET LOCAL lock_timeout = '300ms'");
                $attempt();
            });
            $this->fail('It did not wait for the other connection');
        } catch (QueryException $exception) {
            $this->assertSame('55P03', $exception->getCode(), 'Expected a lock timeout');
            if ($for !== null) {
                $this->assertStringContainsString("from \"{$for}\"", $exception->getSql());
                $this->assertSame([], $held, 'It held something before it waited');
            }
        }
    }

    private function second(): Connection
    {
        return DB::connection(self::SECOND);
    }
}
