<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Integration\PersonalData;

use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Forum\Application\Services\CategoryAccessPolicy;
use Modules\Forum\Application\Services\ForumModeration;
use Modules\Forum\Application\Services\ForumWriter;
use Modules\Forum\Domain\Entities\Category;
use Modules\Forum\Domain\Entities\Discussion;
use Modules\Forum\Domain\Entities\Post;
use Modules\Forum\Domain\ValueObjects\CategoryAudience;
use Modules\Forum\Domain\ValueObjects\PostBody;
use Modules\Forum\Domain\ValueObjects\PostId;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\PostModel;
use Modules\Forum\Infrastructure\PersonalData\PostsEraser;
use Modules\Forum\Infrastructure\PersonalData\PostsPersonalDataSource;
use Modules\Forum\Tests\Support\BuildsForumContent;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use stdClass;
use Tests\Support\Modules\ModuleTestCase;

/**
 * An erasure works out what each text will say before it holds the discussions, and then writes them in
 * blocks (forum#202): what changed in between counts, and whoever listens is told as before.
 */
final class ErasureInBlocksTest extends ModuleTestCase
{
    use BuildsForumContent;

    protected ?string $moduleName = 'forum';

    protected bool $autoEnableModule = true;

    private Category $category;

    private UserModel $ana;

    private UserModel $luis;

    private Discussion $discussion;

    /** Without locks (SQLite) it is the same query */
    private const string HOLDS = '/^select "id" from "forum_discussions" where "forum_discussions"."id" in .* order by "id" asc( for update)?$/';

    /** The last thing read of others before their texts are worked out */
    private const string READS_VERSIONS = '/^select "post_id", "id" from "forum_post_revisions" where/';

    /** What somebody else commits meanwhile, as soon as a query is made */
    private ?Closure $meanwhile = null;

    private string $after = self::HOLDS;

    private int $queries = 0;

    /** @var array<string, list<array{string, mixed}>> what was told of each post */
    private array $told = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->category = $this->aCategoryFor(CategoryAudience::everyone(), 'general');
        $this->ana = UserModel::factory()->create(['name' => 'Ana Pérez', 'display_name' => 'Ana Pérez']);
        $this->luis = UserModel::factory()->create(['name' => 'Luis Gómez', 'display_name' => 'Luis']);
        [$this->discussion] = $this->aDiscussion($this->category, authorId: $this->luis->id, title: 'La tumba');
        DB::listen(function (QueryExecuted $query): void {
            if ($this->meanwhile instanceof Closure && preg_match($this->after, $query->sql) === 1) {
                $meanwhile = $this->meanwhile;
                $this->meanwhile = null;
                $meanwhile();
            }
        });
    }

    public function test_a_text_that_changed_while_the_discussion_was_waited_for_is_worked_out_again(): void
    {
        $marta = UserModel::factory()->create(['name' => 'Marta Gil', 'display_name' => 'Marta']);
        $post = $this->replyBy($this->luis, mentions: [$this->ana, $marta]);
        $this->assertSame('@Ana Pérez@Marta', $this->textOf($post));
        // Marta's own erasure ended first
        $this->meanwhile = function () use ($marta, $post): void {
            DB::table('users')->where('id', $marta->id)->update(['name' => 'Anónimo', 'display_name' => null, 'anonymized_at' => now()]);
            DB::table('forum_posts')->where('id', $post->id()->value)->update(['plain_text' => '@Ana Pérez@Anónimo']);
        };

        $this->erase();

        $this->assertNull($this->meanwhile);
        $this->assertSame('@Anónimo@Anónimo', $this->textOf($post));
    }

    /**
     * Whoever takes the person out of their own post does not wait for her account, and what it said is kept as
     * an earlier version that was not there when they were read.
     */
    #[TestWith([self::READS_VERSIONS])]
    #[TestWith([self::HOLDS])]
    public function test_a_version_kept_while_the_texts_are_worked_out_does_not_keep_her_name(string $after): void
    {
        $quoting = $this->replyBy($this->luis, 'Vale', quoting: $this->replyBy($this->ana, 'Soy Ana Pérez'));
        $mentioning = $this->replyBy($this->luis, mentions: [$this->ana]);
        $this->after = $after;
        $this->meanwhile = function () use ($quoting, $mentioning): void {
            foreach ([$quoting, $mentioning] as $post) {
                $this->app->make(ForumWriter::class)->editPost($post->id(), self::aBody('Nada'), strtolower((string) $this->luis->id), CarbonImmutable::now());
            }
        };

        $this->erase();

        $this->assertNull($this->meanwhile);
        $this->assertEqualsCanonicalizing(['> Soy [dato retirado]\nVale', '@Anónimo'], DB::table('forum_post_revisions')->pluck('plain_text')->map(static fn (mixed $text): string => str_replace("\n", '\n', (string) $text))->all());
        $this->assertSame(0, DB::table('forum_post_revisions')->whereRaw('CAST(body AS TEXT) LIKE ?', ['%Ana P%'])->count());
        $this->assertSame('Nada', $this->textOf($quoting));
    }

    public function test_more_than_one_block_is_written_whole_and_told_whole(): void
    {
        $many = 503;
        $at = now()->format('Y-m-d H:i:s');
        $mention = json_encode(['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'mention', 'attrs' => ['id' => strtolower((string) $this->ana->id)]]]]]]);
        $named = json_encode(self::aBody('Soy Ana Pérez')->document);
        $rows = [];
        foreach (range(1, $many) as $n) {
            foreach ([[$this->ana, 'visible', $named, 'Soy Ana Pérez'], [$this->ana, 'deleted', $named, 'Soy Ana Pérez'], [$this->luis, 'visible', $mention, '@Ana Pérez']] as $kind => [$author, $status, $body, $text]) {
                $rows[] = ['id' => (string) Str::uuid(), 'discussion_id' => $this->discussion->id()->value, 'number' => $n * 3 + $kind, 'author_id' => $author->id, 'status' => $status, 'body' => $body, 'plain_text' => $text, 'published_at' => $at, 'created_at' => $at, 'updated_at' => $at];
            }
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('forum_posts')->insert($chunk);
        }
        $this->listenToPosts();

        $this->app->make(PersonalDataReaderInterface::class)->eraseFor($this->subject());

        $texts = DB::table('forum_posts')->where('discussion_id', $this->discussion->id()->value)->where('number', '>', 1)->selectRaw('plain_text, status, count(*) as posts')->groupBy('plain_text', 'status')->orderBy('plain_text')->get()->map(static fn (stdClass $row): array => [$row->plain_text, $row->status, (int) $row->posts])->all();
        $this->assertEqualsCanonicalizing([['', 'deleted', $many], ['@Anónimo', 'visible', $many], ['Soy [dato retirado]', 'visible', $many]], $texts);
        $this->assertSame(0, DB::table('forum_posts')->whereRaw('CAST(body AS TEXT) LIKE ?', ['%Ana P%'])->count());
        $this->assertCount($many * 3, $this->told);
        $this->assertSame([1], array_values(array_unique(array_map(count(...), $this->told))));
    }

    /**
     * The posts of others, their earlier versions and her own posts share one limit (forum#240): what the first
     * ones take is not there for the rest, which are looked at once their discussions are held.
     */
    #[TestWith([1, true])]
    #[TestWith([PostsEraser::MAX_PREPARED, false])]
    public function test_what_is_prepared_has_one_limit_for_everything(int $limit, bool $isSpent): void
    {
        $this->app->when(PostsEraser::class)->needs('$preparedAtMost')->give(static fn (): int => $limit);
        $named = $this->replyBy($this->ana, 'Soy Ana Pérez');
        $unnamed = $this->replyBy($this->ana, 'Traed dados');
        $mentioning = $this->replyBy($this->luis, mentions: [$this->ana]);
        // An earlier version that quotes her without her name: nothing to write, which is only known once worked out
        [$elsewhere] = $this->aDiscussion($this->category, authorId: $this->luis->id, title: 'Aparte');
        $this->discussion = $elsewhere;
        $edited = $this->replyBy($this->luis, 'Vale', quoting: $unnamed);
        $this->app->make(ForumWriter::class)->editPost($edited->id(), self::aBody('Nada'), strtolower((string) $this->luis->id), CarbonImmutable::now());
        $held = [];
        $readBefore = [];
        DB::listen(static function (QueryExecuted $query) use (&$held, &$readBefore): void {
            if (preg_match(self::HOLDS, $query->sql) === 1) {
                $held = [...$held, ...$query->bindings];
            } elseif ($held === [] && str_starts_with($query->sql, 'select * from "forum_posts" where "forum_posts"."id" in')) {
                $readBefore = [...$readBefore, ...$query->bindings];
            }
        });

        $this->erase();

        $this->assertContains($mentioning->id()->value, $readBefore);
        $this->assertSame($isSpent, in_array($elsewhere->id()->value, $held, true));
        $this->assertSame(! $isSpent, in_array($named->id()->value, $readBefore, true));
        $this->assertSame(['Soy [dato retirado]', '@Anónimo', 'Nada'], array_map($this->textOf(...), [$named, $mentioning, $edited]));
        $this->assertSame(["> Traed dados\nVale"], DB::table('forum_post_revisions')->pluck('plain_text')->all());
    }

    public function test_one_that_cannot_be_told_does_not_leave_the_rest_untold(): void
    {
        $posts = array_map(fn (int $n): Post => $this->replyBy($this->ana, "Soy Ana Pérez {$n}"), range(1, 3));
        $first = $posts[0]->id()->value;
        PostModel::saved(static function (PostModel $post) use ($first): void {
            if ($post->id === $first) {
                throw new RuntimeException('Soy Ana Pérez');
            }
        });
        $this->listenToPosts();
        $log = Log::spy();

        $this->app->make(PersonalDataReaderInterface::class)->eraseFor($this->subject());

        $this->assertCount(count($posts) - 1, $this->told);
        $log->shouldHaveReceived('warning')->once()->with('[Forum] Nobody could be told of some rows written together.', ['model' => PostModel::class, 'rows' => 1, 'exception' => RuntimeException::class]);
    }

    public function test_a_hidden_post_shown_again_meanwhile_keeps_its_words_without_her_name(): void
    {
        $post = $this->replyBy($this->ana, 'Soy Ana Pérez');
        $this->app->make(ForumModeration::class)->hidePost($this->anAccount(CategoryAccessPolicy::MODERATE_FORUM), $post->id(), 'Spam');
        $this->meanwhile = static fn () => DB::table('forum_posts')->where('id', $post->id()->value)->update(['status' => 'visible']);

        $this->erase();

        $this->assertNull($this->meanwhile);
        $this->assertSame('Soy [dato retirado]', $this->textOf($post));
        $this->assertStringNotContainsString('Ana P', (string) DB::table('forum_posts')->where('id', $post->id()->value)->value('body'));
    }

    public function test_more_posts_do_not_take_more_queries(): void
    {
        DB::listen(function (): void {
            $this->queries++;
        });
        $made = [];
        foreach ([2, 12] as $times) {
            DB::beginTransaction();
            $moderator = $this->anAccount(CategoryAccessPolicy::MODERATE_FORUM);
            foreach (range(1, $times) as $time) {
                $hers = $this->replyBy($this->ana, "Soy Ana Pérez {$time}");
                $this->replyBy($this->luis, mentions: [$this->ana]);
                $this->replyBy($this->luis, 'Vale', quoting: $hers);
                $this->app->make(ForumModeration::class)->hidePost($moderator, $this->replyBy($this->ana, 'Se oculta')->id(), 'Spam');
                $this->app->make(ForumWriter::class)->deletePostByAuthor($this->replyBy($this->ana, 'Se borra')->id(), CarbonImmutable::now());
                $this->replyBy($this->ana, 'Espera', needsApproval: true);
                $this->aDiscussion($this->category, authorId: $this->ana->id, title: "Mesa de Ana Pérez {$time}");
            }
            $before = $this->queries;
            $this->erase();
            $made[] = $this->queries - $before;
            $this->assertSame(0, DB::table('forum_posts')->where('plain_text', 'like', '%Ana P%')->count());
            DB::rollBack();
        }

        $this->assertSame($made[0], $made[1]);
    }

    public function test_whoever_listens_is_told_of_each_post_once_it_commits_and_never_of_a_preview(): void
    {
        $named = $this->replyBy($this->ana, 'Soy Ana Pérez');
        $pending = $this->replyBy($this->ana, 'Espera', needsApproval: true);
        $deleted = $this->replyBy($this->ana, 'Se borra');
        $this->app->make(ForumWriter::class)->deletePostByAuthor($deleted->id(), CarbonImmutable::now());
        $this->listenToPosts();
        $reader = $this->app->make(PersonalDataReaderInterface::class);

        $reader->previewErasure($this->subject());
        $this->assertSame([], $this->told);

        $reader->eraseFor($this->subject());
        $this->assertEqualsCanonicalizing([$named->id()->value, $pending->id()->value, $deleted->id()->value], array_keys($this->told));
        $this->assertSame([['saved', ['body', 'plain_text']]], $this->toldOf($named));
        $this->assertSame([['deleted', false]], $this->toldOf($pending));
        $this->assertCount(1, $this->toldOf($deleted));
        $this->assertContains('content_purged_at', (array) $this->toldOf($deleted)[0][1]);
    }

    private function listenToPosts(): void
    {
        PostModel::saved(function (PostModel $post): void {
            $this->told[$post->id][] = ['saved', array_keys($post->getChanges())];
        });
        PostModel::deleted(function (PostModel $post): void {
            $this->told[$post->id][] = ['deleted', $post->exists];
        });
    }

    private function erase(): void
    {
        DB::transaction(fn () => $this->app->make(PostsPersonalDataSource::class)->eraseFor($this->subject()));
    }

    private function subject(): PersonalDataSubject
    {
        return PersonalDataSubject::forAccount(strtolower((string) $this->ana->id));
    }

    /**
     * @return list<array{string, mixed}>
     */
    private function toldOf(Post $post): array
    {
        return $this->told[$post->id()->value] ?? [];
    }

    private function textOf(Post $post): string
    {
        return (string) DB::table('forum_posts')->where('id', $post->id()->value)->value('plain_text');
    }

    /**
     * @param  list<UserModel>  $mentions
     */
    private function replyBy(UserModel $author, string $text = '', array $mentions = [], ?Post $quoting = null, bool $needsApproval = false): Post
    {
        $inline = $text === '' ? [] : [['type' => 'text', 'text' => $text]];
        foreach ($mentions as $user) {
            $inline[] = ['type' => 'mention', 'attrs' => ['id' => strtolower((string) $user->id)]];
            $text .= '@'.$user->display_name;
        }
        $quote = $quoting instanceof Post ? [['type' => 'postQuote', 'attrs' => ['postId' => $quoting->id()->value], 'content' => $quoting->body()->document['content']]] : [];
        $body = new PostBody(['type' => 'doc', 'content' => [...$quote, ['type' => 'paragraph', 'content' => $inline]]], ($quoting instanceof Post ? "> {$quoting->body()->plainText}\n" : '').$text);

        return $this->app->make(ForumWriter::class)->reply($this->discussion->id(), PostId::generate(), strtolower((string) $author->id), $body, CarbonImmutable::now(), $needsApproval);
    }
}
