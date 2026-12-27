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
use Modules\Forum\Infrastructure\PersonalData\PostsPersonalDataSource;
use Modules\Forum\Tests\Support\BuildsForumContent;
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

    /** What happens right after the discussions are held, as if it had been committed while they were waited for */
    private ?Closure $meanwhile = null;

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
            // Without locks (SQLite) it is the same query
            if ($this->meanwhile instanceof Closure && preg_match('/^select "id" from "forum_discussions" where "forum_discussions"."id" in .* order by "id" asc( for update)?$/', $query->sql) === 1) {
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
        PostModel::saved(function (PostModel $post): void {
            $this->told[$post->id][] = ['saved', array_keys($post->getChanges())];
        });
        PostModel::deleted(function (PostModel $post): void {
            $this->told[$post->id][] = ['deleted', $post->exists];
        });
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
