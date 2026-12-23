<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Integration\PersonalData;

use App\Application\Publications\DTOs\PublicationDTO;
use App\Application\Publications\DTOs\PublicationRosterDTO;
use App\Application\Publications\Enums\PublicationState;
use App\Application\Publications\Services\PublicationSourceRegistryInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Forum\Application\Contracts\FollowsInterface;
use Modules\Forum\Application\Publications\SpaceRosterFollows;
use Modules\Forum\Application\Services\ForumWriter;
use Modules\Forum\Domain\Repositories\CategoryRepositoryInterface;
use Modules\Forum\Domain\ValueObjects\CategoryAudience;
use Modules\Forum\Domain\ValueObjects\CategoryId;
use Modules\Forum\Domain\ValueObjects\PostId;
use Modules\Forum\Infrastructure\PersonalData\PostsPersonalDataSource;
use Modules\Forum\Tests\Support\BuildsForumContent;
use Modules\Forum\Tests\Support\FakeCampaignSource;
use Modules\Forum\Tests\Support\FakePublicationSource;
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
            $second->table('forum_categories')->where('id', $this->category)->update(['last_post_id' => null]);
            $second->table('forum_discussions')->where('id', $this->discussion)->delete();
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

    /** The account as the core holds and leaves it while it erases (core#1057) */
    private function beginErasure(): void
    {
        $this->second()->beginTransaction();
        $this->second()->select('select id from users where id = ? for no key update', [$this->person]);
        $this->second()->table('users')->where('id', $this->person)->update(['name' => 'Anónimo', 'display_name' => null, 'anonymized_at' => now()]);
    }

    /**
     * @param  Closure(): mixed  $attempt
     */
    private function assertWaits(Closure $attempt): void
    {
        try {
            DB::transaction(static function () use ($attempt): void {
                DB::statement("SET LOCAL lock_timeout = '300ms'");
                $attempt();
            });
            $this->fail('It did not wait for the other connection');
        } catch (QueryException $exception) {
            $this->assertSame('55P03', $exception->getCode(), 'Expected a lock timeout');
        }
    }

    private function second(): Connection
    {
        return DB::connection(self::SECOND);
    }
}
