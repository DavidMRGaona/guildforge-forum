<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Integration\Notices;

use App\Application\Mail\Services\MailPreferenceServiceInterface;
use App\Application\Services\UserServiceInterface;
use App\Application\SiteNotifications\DTOs\SiteNotificationDTO;
use App\Domain\Mail\Enums\MailDelivery;
use App\Domain\PersonalData\ValueObjects\PersonReference;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Modules\Forum\Application\Contracts\FollowsInterface;
use Modules\Forum\Application\DTOs\PostNoticeDTO;
use Modules\Forum\Application\Services\ForumWriter;
use Modules\Forum\Domain\Entities\Category;
use Modules\Forum\Domain\Entities\Discussion;
use Modules\Forum\Domain\Entities\Post;
use Modules\Forum\Domain\Enums\FollowLevel;
use Modules\Forum\Domain\Enums\PostNoticeKind;
use Modules\Forum\Domain\ValueObjects\CategoryAudience;
use Modules\Forum\Domain\ValueObjects\CharacterId;
use Modules\Forum\Domain\ValueObjects\PostBody;
use Modules\Forum\Domain\ValueObjects\PostId;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\PostModel;
use Modules\Forum\Notifications\DiscussionStartedNotification;
use Modules\Forum\Notifications\ForumMailCategories;
use Modules\Forum\Notifications\MentionedNotification;
use Modules\Forum\Notifications\PostApprovedNotification;
use Modules\Forum\Notifications\PostLikedNotification;
use Modules\Forum\Notifications\PostNotification;
use Modules\Forum\Notifications\ReplyPostedNotification;
use Modules\Forum\Tests\Support\BuildsCharacters;
use Modules\Forum\Tests\Support\BuildsForumContent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\SiteNotifications\AssertsNamedPeople;
use Tests\Support\Time\UsesUtcStorage;

/**
 * The excerpt of a notice names whoever the post mentions, so the notice says who they are and goes
 * with their data (forum#198). What an erased account wrote or is mentioned in is still told, by the
 * site's anonymous name and declaring nobody.
 */
final class PeopleNamedInNoticesTest extends ModuleTestCase
{
    use AssertsNamedPeople;
    use BuildsCharacters;
    use BuildsForumContent;
    use UsesUtcStorage;

    protected ?string $moduleName = 'forum';

    protected bool $autoEnableModule = true;

    private Category $category;

    private UserModel $author;

    private UserModel $mentioned;

    private UserModel $follower;

    private Discussion $discussion;

    /** Whether it was asked already which accounts are erased */
    private bool $asked = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useUtcStorage();
        $this->category = $this->aCategoryFor(CategoryAudience::everyone(), 'general');
        $this->author = UserModel::factory()->create(['name' => 'Cuenta Ana', 'display_name' => 'Ana']);
        $this->mentioned = UserModel::factory()->create(['name' => 'Cuenta Luis', 'display_name' => 'Luis']);
        $this->follower = $this->anAccount();
        [$this->discussion] = $this->aDiscussion($this->category, title: 'La tumba');
        $this->app->make(FollowsInterface::class)->setDiscussionLevel($this->id($this->follower), $this->discussion->id(), FollowLevel::Following, CarbonImmutable::now());
        $this->app->make(MailPreferenceServiceInterface::class)->update($this->follower, [ForumMailCategories::REPLIES => MailDelivery::Digest]);
    }

    /**
     * @return iterable<string, array{Closure(Post, self): PostNotification, bool}> the notice and whether its author is who caused it
     */
    public static function notices(): iterable
    {
        yield 'reply' => [static fn (Post $post): PostNotification => new ReplyPostedNotification($post->id()->value), true];
        yield 'new discussion' => [static fn (Post $post, self $test): PostNotification => new DiscussionStartedNotification($post->id()->value, $test->category->id()->value), true];
        yield 'mention' => [static fn (Post $post): PostNotification => new MentionedNotification($post->id()->value, PostNoticeKind::Mention), true];
        yield 'like' => [static fn (Post $post, self $test): PostNotification => new PostLikedNotification($post->id()->value, strtolower((string) $test->author->id)), true];
        yield 'approval' => [static fn (Post $post): PostNotification => new PostApprovedNotification($post->id()->value, openedDiscussion: false), false];
    }

    /**
     * @param  Closure(Post, self): PostNotification  $notice
     */
    #[DataProvider('notices')]
    public function test_every_notice_with_an_excerpt_declares_who_the_post_mentions(Closure $notice, bool $hasActor): void
    {
        $post = $this->reply('Hola', mentions: [$this->mentioned]);

        $told = $notice($post, $this)->toSiteNotification($this->follower);

        $this->assertInstanceOf(SiteNotificationDTO::class, $told);
        $this->assertSame('Hola @Luis', $told->body);
        $this->assertNoticeNames([
            PersonReference::of(PostNoticeDTO::EXCERPT, $post->id()->value),
            PersonReference::of(PostNoticeDTO::TITLE, $this->discussion->id()->value),
            PersonReference::account($this->id($this->mentioned)),
            ...($hasActor ? [PersonReference::account($this->id($this->author))] : []),
        ], $told);
    }

    public function test_the_notice_goes_with_the_data_of_whoever_it_mentions_and_the_digest_line_stays(): void
    {
        $this->reply('Hola', mentions: [$this->mentioned]);
        $this->assertSame([1, 1], $this->told());

        $this->app->make(UserServiceInterface::class)->anonymize((string) $this->mentioned->id);

        $this->assertNoNoticeNames(PersonReference::account($this->id($this->mentioned)));
        // The line only says who replied and where
        $this->assertSame([0, 1], $this->told());
    }

    public function test_a_deactivated_account_is_still_declared(): void
    {
        $post = $this->reply('Hola', mentions: [$this->mentioned]);
        $this->mentioned->delete();

        $told = (new ReplyPostedNotification($post->id()->value))->toSiteNotification($this->follower);

        $this->assertContainsEquals(PersonReference::account($this->id($this->mentioned)), $told->namedPeople ?? []);
    }

    public function test_the_excerpt_says_the_name_somebody_has_now(): void
    {
        $post = $this->reply('Hola', mentions: [$this->mentioned]);
        $this->mentioned->update(['display_name' => 'Lucho']);

        $this->assertSame('Hola @Lucho', (new ReplyPostedNotification($post->id()->value))->toSiteNotification($this->follower)?->body);
    }

    public function test_a_queued_notice_that_mentions_an_erased_account_arrives_without_its_name(): void
    {
        $post = $this->reply('Hola', mentions: [$this->mentioned]);
        $this->forgetTold();
        $this->markErased($this->mentioned);

        $this->follower->notify(new ReplyPostedNotification($post->id()->value));

        $this->assertSame([1, 1], $this->told());
        $this->assertSame('Hola @Anónimo', DB::table('site_notifications')->value('body'));
    }

    public function test_a_queued_notice_of_an_erased_author_arrives_without_their_name(): void
    {
        $post = $this->reply('Hola');
        $this->forgetTold();
        $this->markErased($this->author);

        $this->follower->notify(new ReplyPostedNotification($post->id()->value));

        $this->assertSame([1, 1], $this->told());
        $this->assertSame('Anónimo ha respondido en "La tumba"', DB::table('site_notifications')->value('title'));
        $this->assertSame('Anónimo ha respondido en "La tumba"', DB::table('user_mail_digest_items')->value('line'));
        $this->assertNull(DB::table('user_mail_digest_items')->value('actor_id'));
        $this->assertNoNoticeNames(PersonReference::account($this->id($this->author)));
    }

    public function test_an_erasure_that_ends_while_the_notice_is_read_leaves_nothing_of_what_was_read_before(): void
    {
        $post = $this->reply('Soy Ana Pérez');
        $this->forgetTold();
        $erased = false;
        PostModel::retrieved(function () use ($post, &$erased): void {
            if ($erased) {
                return;
            }
            $erased = true;
            $this->markErased($this->author);
            DB::table('forum_posts')->where('id', $post->id()->value)->update(['plain_text' => 'Soy [dato retirado]']);
        });

        $told = (new ReplyPostedNotification($post->id()->value))->toSiteNotification($this->follower);

        $this->assertTrue($erased);
        $this->assertSame('Soy [dato retirado]', $told?->body);
        $this->assertNull($told->actorId);
    }

    public function test_whoever_a_quotation_names_is_declared_and_the_notice_goes_with_their_data(): void
    {
        $quoted = $this->reply('Trae los dados', mentions: [$this->mentioned]);
        $this->forgetTold();

        $post = $this->reply('Vale', quoting: $quoted, words: 'Trae los dados @Luis');

        $told = (new ReplyPostedNotification($post->id()->value))->toSiteNotification($this->follower);
        $this->assertSame('> Trae los dados @Luis Vale', $told?->body);
        $this->assertContainsEquals(PersonReference::account($this->id($this->mentioned)), $told->namedPeople);
        $this->assertSame([1, 1], $this->told());
        $this->app->make(UserServiceInterface::class)->anonymize((string) $this->mentioned->id);
        $this->assertSame([0, 1], $this->told());
    }

    public function test_a_quotation_inside_the_quoted_post_counts_too(): void
    {
        $first = $this->reply('Trae los dados', mentions: [$this->mentioned]);
        $second = $this->reply('Vale', quoting: $first, words: 'Trae los dados @Luis');
        $post = $this->reply('Bien', quoting: $second, words: 'Trae los dados @Luis Vale');

        $told = (new ReplyPostedNotification($post->id()->value))->toSiteNotification($this->follower);

        $this->assertContainsEquals(PersonReference::account($this->id($this->mentioned)), $told->namedPeople ?? []);
    }

    public function test_the_excerpt_leaves_the_quotations_out_when_they_may_name_an_erased_account(): void
    {
        $quoted = $this->reply('Trae los dados', mentions: [$this->mentioned]);
        $post = $this->reply('Vale', mentions: [$this->author], quoting: $quoted, words: 'Trae los dados @Luis');
        $this->forgetTold();
        $this->markErased($this->mentioned);

        $this->follower->notify(new ReplyPostedNotification($post->id()->value));

        $this->assertSame([1, 1], $this->told());
        $this->assertSame('Vale @Ana', DB::table('site_notifications')->value('body'));
        $this->assertNoNoticeNames(PersonReference::account($this->id($this->mentioned)));
    }

    public function test_the_excerpt_leaves_the_quotations_out_when_the_quoted_post_says_nothing_any_more(): void
    {
        $quoted = $this->reply('Trae los dados', mentions: [$this->mentioned]);
        $post = $this->reply('Vale', quoting: $quoted, words: 'Trae los dados @Luis');
        $this->app->make(ForumWriter::class)->emptyPost($quoted->id(), CarbonImmutable::now());

        $told = (new ReplyPostedNotification($post->id()->value))->toSiteNotification($this->follower);

        $this->assertSame('Vale', $told?->body);
        $this->assertNoticeNames([PersonReference::of(PostNoticeDTO::EXCERPT, $post->id()->value), PersonReference::of(PostNoticeDTO::TITLE, $this->discussion->id()->value), PersonReference::account($this->id($this->author))], $told);
    }

    public function test_the_excerpt_leaves_the_quotations_out_when_the_quoted_post_was_edited_since(): void
    {
        $quoted = $this->reply('Trae los dados', mentions: [$this->mentioned]);
        $post = $this->reply('Vale', quoting: $quoted, words: 'Trae los dados @Luis');
        $this->app->make(ForumWriter::class)->editPost($quoted->id(), self::aBody('Nada'), $this->id($this->author), CarbonImmutable::now()->addMinute());

        $told = (new ReplyPostedNotification($post->id()->value))->toSiteNotification($this->follower);

        $this->assertSame('Vale', $told?->body);
    }

    public function test_a_post_quoted_twice_is_looked_at_as_it_was_each_time(): void
    {
        $first = $this->reply('Trae los dados', mentions: [$this->mentioned]);
        $second = $this->reply('Vale', quoting: $first, words: 'Trae los dados @Luis');
        $this->travel(1)->minutes();
        $this->app->make(ForumWriter::class)->editPost($first->id(), self::aBody('Nada'), $this->id($this->author), CarbonImmutable::now());
        $this->travel(1)->minutes();
        $quotes = array_map(static fn (Post $quoted, string $words): array => ['type' => 'postQuote', 'attrs' => ['postId' => $quoted->id()->value], 'content' => self::aBody($words)->document['content']], [$first, $second], ['Nada', 'Trae los dados @Luis Vale']);
        $body = new PostBody(['type' => 'doc', 'content' => [...$quotes, ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Bien']]]]], "> Nada\n> Trae los dados @Luis Vale\nBien");
        $post = $this->app->make(ForumWriter::class)->reply($this->discussion->id(), PostId::generate(), $this->id($this->author), $body, CarbonImmutable::now(), needsApproval: false);

        $this->assertSame('Bien', (new ReplyPostedNotification($post->id()->value))->toSiteNotification($this->follower)?->body);
    }

    public function test_a_mention_past_the_end_of_the_excerpt_is_declared(): void
    {
        $post = $this->reply(str_repeat('dados ', 50), mentions: [$this->mentioned]);

        $told = (new ReplyPostedNotification($post->id()->value))->toSiteNotification($this->follower);

        $this->assertStringNotContainsString('@Luis', (string) $told?->body);
        $this->assertContainsEquals(PersonReference::account($this->id($this->mentioned)), $told->namedPeople ?? []);
    }

    public function test_a_group_goes_whole_with_the_data_of_whoever_one_of_its_posts_mentions(): void
    {
        $this->reply('Hola', mentions: [$this->mentioned]);
        $this->reply('Otra cosa');
        $this->assertSame(2, (int) DB::table('site_notifications')->where('user_id', $this->id($this->follower))->value('count'));

        $this->app->make(UserServiceInterface::class)->anonymize((string) $this->mentioned->id);

        $this->assertSame(0, $this->told()[0]);
    }

    /**
     * The core keeps nothing that declares them (its share lock on the account decides it).
     */
    #[TestWith(['mentioned', 1])]
    #[TestWith(['author', 0])]
    public function test_somebody_erased_after_it_was_asked_is_still_declared(string $who, int $lines): void
    {
        $post = $this->reply('Hola', mentions: [$this->mentioned]);
        $this->forgetTold();
        DB::listen(function (QueryExecuted $query) use ($who): void {
            if (! $this->asked && str_contains($query->sql, '"pending_email", "anonymized_at" from "users"')) {
                $this->asked = true;
                $this->markErased($who === 'author' ? $this->author : $this->mentioned);
            }
        });

        // Each channel reads on its own, as each has a job of its own in the queue
        Notification::sendNow($this->follower, new ReplyPostedNotification($post->id()->value), ['site']);
        $this->assertAsked();
        $this->assertSame(0, $this->told()[0]);

        DB::table('users')->where('id', ($who === 'author' ? $this->author : $this->mentioned)->id)->update(['anonymized_at' => null]);
        $this->asked = false;
        Notification::sendNow($this->follower, new ReplyPostedNotification($post->id()->value), ['mail']);
        $this->assertAsked();
        // The line names who replied, never who the post mentions
        $this->assertSame($lines, $this->told()[1]);
    }

    public function test_a_character_is_not_declared(): void
    {
        $shared = $this->aSharedCharacterIn($this->category, 'Mercader');
        $post = $this->reply('Se vende todo', as: $shared->id());

        $told = (new ReplyPostedNotification($post->id()->value))->toSiteNotification($this->follower);

        $this->assertSame('Mercader ha respondido en "La tumba"', $told?->title);
        $this->assertNoticeNames([PersonReference::of(PostNoticeDTO::EXCERPT, $post->id()->value), PersonReference::of(PostNoticeDTO::TITLE, $this->discussion->id()->value)], $told);
    }

    private function assertAsked(): void
    {
        $this->assertTrue($this->asked, 'It was never asked which accounts are erased.');
    }

    private function markErased(UserModel $user): void
    {
        DB::table('users')->where('id', $user->id)->update(['name' => 'Anónimo', 'display_name' => null, 'anonymized_at' => now()]);
    }

    /**
     * What the follower has: notices of the bell and lines of the digest.
     *
     * @return array{int, int}
     */
    private function told(): array
    {
        return [
            DB::table('site_notifications')->where('user_id', $this->id($this->follower))->count(),
            DB::table('user_mail_digest_items')->where('user_id', $this->id($this->follower))->count(),
        ];
    }

    private function forgetTold(): void
    {
        DB::table('site_notifications')->delete();
        DB::table('user_mail_digest_items')->delete();
        DB::table('forum_discussion_follows')->update(['mailed_through' => null]);
    }

    /**
     * @param  list<UserModel>  $mentions
     * @param  string  $words  what it copies of the post it quotes, as the editor does: plain text
     */
    private function reply(string $text, array $mentions = [], ?CharacterId $as = null, ?Post $quoting = null, string $words = ''): Post
    {
        $inline = [['type' => 'text', 'text' => $mentions === [] ? $text : $text.' ']];
        foreach ($mentions as $user) {
            $inline[] = ['type' => 'mention', 'attrs' => ['id' => $this->id($user)]];
            $text .= ' @'.$user->display_name;
        }
        $quote = $quoting instanceof Post
            ? [['type' => 'postQuote', 'attrs' => ['postId' => $quoting->id()->value], 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $words]]]]]]
            : [];
        $body = new PostBody(['type' => 'doc', 'content' => [...$quote, ['type' => 'paragraph', 'content' => $inline]]], ($quote === [] ? '' : "> {$words}\n").$text);

        return $this->app->make(ForumWriter::class)->reply($this->discussion->id(), PostId::generate(), $this->id($this->author), $body, CarbonImmutable::now(), needsApproval: false, characterId: $as);
    }

    private function id(UserModel $user): string
    {
        return strtolower((string) $user->id);
    }
}
