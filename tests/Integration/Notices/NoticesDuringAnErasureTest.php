<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Integration\Notices;

use App\Application\Mail\Services\MailPreferenceServiceInterface;
use App\Domain\Mail\Enums\MailDelivery;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Modules\Forum\Application\Contracts\FollowsInterface;
use Modules\Forum\Application\Services\CategoryAccessPolicy;
use Modules\Forum\Application\Services\ForumModeration;
use Modules\Forum\Application\Services\ForumWriter;
use Modules\Forum\Application\Services\ReportService;
use Modules\Forum\Domain\Entities\Discussion;
use Modules\Forum\Domain\Entities\Post;
use Modules\Forum\Domain\Enums\FollowLevel;
use Modules\Forum\Domain\Enums\ReportReason;
use Modules\Forum\Domain\ValueObjects\CategoryAudience;
use Modules\Forum\Domain\ValueObjects\CharacterId;
use Modules\Forum\Domain\ValueObjects\PostBody;
use Modules\Forum\Domain\ValueObjects\PostId;
use Modules\Forum\Notifications\ContentModeratedNotification;
use Modules\Forum\Notifications\ForumMailCategories;
use Modules\Forum\Notifications\PostReportedNotification;
use Modules\Forum\Notifications\ReplyPostedNotification;
use Modules\Forum\Tests\Support\BuildsCharacters;
use Modules\Forum\Tests\Support\BuildsForumContent;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Time\UsesUtcStorage;

/**
 * A notice delivered while somebody erases their account, whenever that ends: after each of the queries the
 * delivery makes, until the core holds the accounts the notice declares and asks whether they are erased. It
 * is never kept with their name (forum#202).
 */
final class NoticesDuringAnErasureTest extends ModuleTestCase
{
    use BuildsCharacters;
    use BuildsForumContent;
    use UsesUtcStorage;

    protected ?string $moduleName = 'forum';

    protected bool $autoEnableModule = true;

    private UserModel $ana;

    private UserModel $luis;

    private UserModel $follower;

    private UserModel $moderator;

    private Discussion $hers;

    /** @var list<string> queries of the delivery */
    private array $queries = [];

    /** After which of them her erasure ends */
    private ?int $endsAfter = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useUtcStorage();
        $this->travelTo(CarbonImmutable::parse('2026-12-01 18:00:00', 'UTC'));
        $category = $this->aCategoryFor(CategoryAudience::everyone(), 'general');
        // Without a public name, what she writes as a character declares nobody
        $this->ana = UserModel::factory()->create(['name' => 'Ana Pérez', 'display_name' => null]);
        $this->luis = UserModel::factory()->create(['name' => 'Luis Gómez', 'display_name' => 'Luis']);
        $this->follower = $this->anAccount();
        $this->moderator = $this->anAccount(CategoryAccessPolicy::MODERATE_FORUM);
        $this->app->make(MailPreferenceServiceInterface::class)->update($this->follower, [ForumMailCategories::REPLIES => MailDelivery::Digest]);
        [$this->hers] = $this->aDiscussion($category, authorId: $this->ana->id, title: 'Mesa de Ana Pérez');
        $this->app->make(FollowsInterface::class)->setDiscussionLevel(strtolower((string) $this->follower->id), $this->hers->id(), FollowLevel::Following, CarbonImmutable::now());
    }

    /**
     * @return iterable<string, array{Closure(self): array{UserModel, BaseNotification}, string}> who is told, what and where
     */
    public static function deliveries(): iterable
    {
        $reply = static fn (self $test): array => [$test->follower, new ReplyPostedNotification($test->replyBy($test->luis, 'Me apunto')->id()->value)];
        yield 'the title of her discussion, in the bell' => [$reply, 'site'];
        yield 'the title of her discussion, in the digest' => [$reply, 'mail'];

        $asNamesake = static function (self $test): array {
            DB::table('forum_discussions')->update(['title' => 'La mina']);

            return [$test->follower, new ReplyPostedNotification($test->replyBy($test->ana, 'Hola', $test->aCharacterOf($test->ana->id, 'Ana Pérez')->id())->id()->value)];
        };
        yield 'her character called as she is, in the bell' => [$asNamesake, 'site'];
        yield 'her character called as she is, in the digest' => [$asNamesake, 'mail'];

        yield 'what she says of herself as a character' => [static function (self $test): array {
            DB::table('forum_discussions')->update(['title' => 'La mina']);

            return [$test->follower, new ReplyPostedNotification($test->replyBy($test->ana, 'Soy Ana Pérez', $test->aCharacterOf($test->ana->id, 'Arwen')->id())->id()->value)];
        }, 'site'];

        // Whoever quotes her copies what she says, and nothing else ties the notice to her
        $quoted = static fn (int $deep): Closure => static function (self $test) use ($deep): array {
            DB::table('forum_discussions')->update(['title' => 'La mina']);
            $post = $test->replyBy($test->ana, 'Soy Ana Pérez');
            foreach (range(1, $deep) as $time) {
                $test->travel(1)->minutes();
                $post = $test->quoteBy($test->luis, $post);
            }

            return [$test->follower, new ReplyPostedNotification($post->id()->value)];
        };
        yield 'what she says of herself, quoted by another' => [$quoted(1), 'site'];
        yield 'what she says of herself, in a quotation of a quotation' => [$quoted(2), 'site'];

        yield 'what moderation decided about a post in her discussion' => [static function (self $test): array {
            $test->app->make(ForumModeration::class)->hidePost($test->moderator, $test->replyBy($test->luis, 'Spam')->id(), 'Es publicidad');

            return [$test->luis, new ContentModeratedNotification((string) DB::table('forum_moderation_log')->value('id'))];
        }, 'site'];

        yield 'a report in her discussion' => [static function (self $test): array {
            $post = $test->replyBy($test->luis, 'Spam');
            $test->app->make(ReportService::class)->report($test->follower, $post->id(), ReportReason::Spam, null);

            return [$test->moderator, new PostReportedNotification((string) DB::table('forum_reports')->value('id'), $post->id()->value)];
        }, 'site'];
    }

    /**
     * @param  Closure(self): array{UserModel, BaseNotification}  $prepare
     */
    #[DataProvider('deliveries')]
    public function test_her_name_is_not_kept_whenever_her_erasure_ends(Closure $prepare, string $channel): void
    {
        [$person, $notification] = $prepare($this);
        $this->forgetTold();
        DB::listen(function (QueryExecuted $query): void {
            $this->queries[] = $query->sql;
            if ($this->endsAfter === count($this->queries)) {
                $this->endsAfter = null;
                $this->endErasure();
            }
        });

        DB::beginTransaction();
        $made = $this->queriesOf(static fn () => Notification::sendNow($person, clone $notification, [$channel]));
        $this->assertSame(1, $this->naming(), 'It says her name while she is not erased');
        DB::rollBack();

        // The core asks about the accounts right before it stores anything: from then on it holds them
        $stores = array_key_first(array_filter($made, static fn (string $sql): bool => preg_match('/^insert into "(site_notifications|user_mail_digest_items)"/', $sql) === 1));
        $asks = array_key_last(array_filter(array_slice($made, 0, (int) $stores), static fn (string $sql): bool => str_contains($sql, 'from "users"')));
        $this->assertGreaterThan(3, $asks, 'The notice declares nobody, so the core asks about no account');
        for ($after = 1; $after <= $asks; $after++) {
            DB::beginTransaction();
            $this->endsAfter = $after;
            $this->queriesOf(static fn () => Notification::sendNow($person, clone $notification, [$channel]));
            $this->assertSame(0, $this->naming(), 'Kept when her erasure ends after: '.$made[$after - 1]);
            DB::rollBack();
        }
    }

    /**
     * @param  Closure(): mixed  $deliver
     * @return list<string>
     */
    private function queriesOf(Closure $deliver): array
    {
        $this->queries = [];
        $deliver();

        return $this->queries;
    }

    /** What her erasure leaves, all at once as others see it */
    private function endErasure(): void
    {
        DB::table('users')->where('id', $this->ana->id)->update(['name' => 'Anónimo', 'display_name' => null, 'anonymized_at' => now()]);
        DB::table('forum_discussions')->where('title', 'Mesa de Ana Pérez')->update(['title' => 'Mesa de [dato retirado]']);
        DB::table('forum_characters')->where('name', 'Ana Pérez')->update(['name' => 'Personaje sin nombre']);
        foreach (DB::table('forum_posts')->where('plain_text', 'like', '%Ana Pérez%')->get(['id', 'body', 'plain_text']) as $post) {
            DB::table('forum_posts')->where('id', $post->id)->update([
                'plain_text' => str_replace('Ana Pérez', '[dato retirado]', $post->plain_text),
                'body' => str_replace(['Ana Pérez', trim((string) json_encode('Ana Pérez'), '"')], '[dato retirado]', $post->body),
            ]);
        }
    }

    private function naming(): int
    {
        return DB::table('site_notifications')->where('title', 'like', '%Ana Pérez%')->orWhere('body', 'like', '%Ana Pérez%')->count()
            + DB::table('user_mail_digest_items')->where('line', 'like', '%Ana Pérez%')->count();
    }

    private function forgetTold(): void
    {
        DB::table('site_notifications')->delete();
        DB::table('user_mail_digest_items')->delete();
        DB::table('forum_discussion_follows')->update(['mailed_through' => null]);
    }

    private function quoteBy(UserModel $author, Post $quoted): Post
    {
        $words = $quoted->body()->plainText;
        $body = new PostBody(['type' => 'doc', 'content' => [
            ['type' => 'postQuote', 'attrs' => ['postId' => $quoted->id()->value], 'content' => $quoted->body()->document['content']],
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Vale']]],
        ]], "> {$words}\nVale");

        return $this->app->make(ForumWriter::class)->reply($this->hers->id(), PostId::generate(), strtolower((string) $author->id), $body, CarbonImmutable::now(), needsApproval: false);
    }

    private function replyBy(UserModel $author, string $text, ?CharacterId $as = null): Post
    {
        return $this->app->make(ForumWriter::class)->reply($this->hers->id(), PostId::generate(), strtolower((string) $author->id), self::aBody($text), CarbonImmutable::now(), needsApproval: false, characterId: $as);
    }
}
