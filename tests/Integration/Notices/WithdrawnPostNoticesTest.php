<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Integration\Notices;

use App\Application\Mail\Services\MailDigestServiceInterface;
use App\Application\Mail\Services\MailPreferenceServiceInterface;
use App\Application\SiteNotifications\Services\NoticesNamingPeopleInterface;
use App\Domain\Mail\Enums\MailDelivery;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Domain\PersonalData\ValueObjects\PersonReference;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Modules\Forum\Application\Contracts\DiscussionReadsInterface;
use Modules\Forum\Application\Contracts\FollowsInterface;
use Modules\Forum\Application\Contracts\ForumNoticesInterface;
use Modules\Forum\Application\DTOs\PostNoticeDTO;
use Modules\Forum\Application\Services\DeletedPostPurger;
use Modules\Forum\Application\Services\ForumModeration;
use Modules\Forum\Application\Services\ForumWriter;
use Modules\Forum\Application\Services\PostLikeService;
use Modules\Forum\Domain\Entities\Category;
use Modules\Forum\Domain\Entities\Discussion;
use Modules\Forum\Domain\Entities\Post;
use Modules\Forum\Domain\Enums\CategoryFollowOrigin;
use Modules\Forum\Domain\Enums\FollowLevel;
use Modules\Forum\Domain\ValueObjects\CategoryAudience;
use Modules\Forum\Domain\ValueObjects\CharacterId;
use Modules\Forum\Domain\ValueObjects\PostBody;
use Modules\Forum\Domain\ValueObjects\PostId;
use Modules\Forum\Infrastructure\Jobs\ReopenDigestLinesJob;
use Modules\Forum\Infrastructure\PersonalData\PostsPersonalDataSource;
use Modules\Forum\Notifications\ForumMailCategories;
use Modules\Forum\Notifications\ReplyPostedNotification;
use Modules\Forum\Tests\Support\BuildsCharacters;
use Modules\Forum\Tests\Support\BuildsForumContent;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\SiteNotifications\AssertsNamedPeople;
use Tests\Support\Time\UsesUtcStorage;

/**
 * A notice shows an excerpt of its post, so it goes when readers no longer see the post (forum#197):
 * from the bell, alone or in a group, and from the lines waiting for the daily digest. What moderation
 * tells the author about it stays. Delivered for real through the queue (sync in tests).
 */
final class WithdrawnPostNoticesTest extends ModuleTestCase
{
    use AssertsNamedPeople;
    use BuildsCharacters;
    use BuildsForumContent;
    use UsesUtcStorage;

    protected ?string $moduleName = 'forum';

    protected bool $autoEnableModule = true;

    private Category $category;

    private UserModel $author;

    private UserModel $follower;

    private UserModel $moderator;

    private Discussion $discussion;

    private Post $opening;

    /** @var list<string> posts of the reply mails sent at once */
    private array $mailedReplies = [];

    private bool $failsToClaim = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useUtcStorage();
        // Far from the hour the digest goes out
        $this->travelTo(CarbonImmutable::parse('2026-12-01 18:00:00', 'UTC'));
        $this->category = $this->aCategoryFor(CategoryAudience::everyone(), 'general');
        $this->author = UserModel::factory()->create(['name' => 'Ana Pérez', 'display_name' => 'Ana']);
        $this->follower = $this->anAccount();
        $this->moderator = $this->anAccount('forum:forum.moderate');
        $this->app->make(FollowsInterface::class)->followCategory($this->id($this->follower), $this->category->id(), CategoryFollowOrigin::Person, CarbonImmutable::now());
        $this->app->make(MailPreferenceServiceInterface::class)->update($this->follower, [
            ForumMailCategories::REPLIES => MailDelivery::Digest,
            ForumMailCategories::DISCUSSIONS => MailDelivery::Digest,
        ]);
        [$this->discussion, $this->opening] = $this->aDiscussion($this->category, authorId: $this->id($this->author), title: 'La tumba');
        $this->app->make(FollowsInterface::class)->setDiscussionLevel($this->id($this->follower), $this->discussion->id(), FollowLevel::Following, CarbonImmutable::now());
    }

    /**
     * Every way a post of its own is taken from its readers.
     *
     * @return iterable<string, array{Closure(self, Post): mixed}>
     */
    public static function withdrawals(): iterable
    {
        yield 'hidden by moderation' => [static fn (self $test, Post $post): mixed => $test->moderation()->hidePost($test->moderator, $post->id(), 'Spam')];
        yield 'deleted by its author' => [static fn (self $test, Post $post): mixed => $test->writer()->deletePostByAuthor($post->id(), CarbonImmutable::now())];
        yield 'emptied for good' => [static fn (self $test, Post $post): mixed => $test->moderation()->emptyPost($test->moderator, $post->id(), 'Datos personales')];
        yield 'saved as hidden' => [static function (self $test, Post $post): void {
            $post->hide('Spam');
            $test->writer()->savePost($post);
        }];
    }

    /**
     * @param  Closure(self, Post): mixed  $withdraw
     */
    #[DataProvider('withdrawals')]
    public function test_its_notices_and_digest_lines_go_with_a_post(Closure $withdraw): void
    {
        $mentioned = $this->anAccount();
        $liker = $this->anAccount();
        $reply = $this->replyBy($this->author, 'Palabras que se retiran', mentions: [$mentioned]);
        $this->app->make(PostLikeService::class)->like($liker, $reply->id());
        $this->assertSame([1, 1], $this->toldOf($reply, $this->follower));
        $this->assertSame([1, 0], $this->toldOf($reply, $mentioned));
        $this->assertSame([1, 0], $this->toldOf($reply, $this->author));

        $withdraw($this, $reply);

        $this->assertNoNoticeNames($this->excerptOf($reply));
        $this->assertSame(0, DB::table('site_notifications')->where('body', 'like', '%Palabras%')->count());
        // What was told about another post stays
        $this->assertSame([1, 1], $this->toldOf($this->opening, $this->follower));
    }

    /**
     * @param  Closure(self, Post): mixed  $withdraw
     */
    #[DataProvider('withdrawals')]
    public function test_a_group_goes_whole_and_the_digest_tells_the_next_reply_instead(Closure $withdraw): void
    {
        $reply = $this->replyBy($this->author, 'Se retira');
        $other = $this->replyBy($this->moderator, 'Se queda');
        $this->assertSame(2, (int) DB::table('site_notifications')->where('category', ForumMailCategories::REPLIES)->where('user_id', $this->id($this->follower))->value('count'));
        // One line for the discussion until it is read: the first reply's stands for both
        $this->assertSame(1, $this->toldOf($reply, $this->follower)[1]);
        $this->assertSame(0, $this->toldOf($other, $this->follower)[1]);

        $withdraw($this, $reply);

        $this->assertSame(0, $this->bellOf($this->follower, ForumMailCategories::REPLIES));
        $this->assertSame([0, 0], $this->toldOf($reply, $this->follower));
        $this->assertSame([0, 1], $this->toldOf($other, $this->follower));
        // Still one line for the discussion
        $last = $this->replyBy($this->author, 'Una más');
        $this->assertSame(0, $this->toldOf($last, $this->follower)[1]);
    }

    public function test_the_digest_tells_the_next_reply_after_the_only_one_is_withdrawn(): void
    {
        $this->moderation()->hidePost($this->moderator, $this->replyBy($this->author, 'Se retira')->id(), 'Spam');

        $next = $this->replyBy($this->author, 'La siguiente');

        $this->assertSame([1, 1], $this->toldOf($next, $this->follower));
    }

    public function test_the_digest_tells_again_once_a_hidden_discussion_shows(): void
    {
        $reply = $this->replyBy($this->author, 'Hola');
        $this->moderation()->hide($this->moderator, $this->discussion->id(), 'Spam');
        $this->assertSame([0, 0], $this->toldOf($reply, $this->follower));
        $this->moderation()->show($this->moderator, $this->discussion->id());

        $next = $this->replyBy($this->author, 'La siguiente');

        $this->assertSame(1, $this->toldOf($next, $this->follower)[1]);
    }

    public function test_the_digest_never_tells_a_reply_already_read_nor_one_told_as_a_mention(): void
    {
        $reply = $this->replyBy($this->author, 'Se retira');
        $read = $this->replyBy($this->moderator, 'Leída');
        $this->followerReads($read);
        $mention = $this->replyBy($this->moderator, 'Mira', mentions: [$this->follower]);

        $this->moderation()->hidePost($this->moderator, $reply->id(), 'Spam');

        $this->assertSame(0, $this->toldOf($read, $this->follower)[1]);
        $this->assertSame(0, $this->toldOf($mention, $this->follower)[1]);
    }

    public function test_the_digest_tells_nothing_again_once_it_went_out(): void
    {
        $reply = $this->replyBy($this->author, 'Se retira');
        $other = $this->replyBy($this->moderator, 'Se queda');
        $this->travelTo(CarbonImmutable::parse('2026-12-02 12:00:00', 'UTC'));
        $this->app->make(MailDigestServiceInterface::class)->dispatchDue();
        $this->assertSame(0, DB::table('user_mail_digest_items')->count());

        $this->moderation()->hidePost($this->moderator, $reply->id(), 'Spam');

        $this->assertSame([0, 0], $this->toldOf($other, $this->follower));
    }

    public function test_an_erasure_does_not_tell_old_replies_as_new(): void
    {
        $this->replyBy($this->author, 'Soy Ana Pérez');
        $other = $this->replyBy($this->moderator, 'Se queda');
        DB::table('user_mail_digest_items')->delete();
        $this->travelTo(CarbonImmutable::parse('2027-06-01 12:00:00', 'UTC'));

        DB::transaction(fn () => $this->app->make(PostsPersonalDataSource::class)->eraseFor(PersonalDataSubject::forAccount($this->id($this->author))));

        $this->assertSame(1, DB::table('forum_posts')->where('plain_text', 'Soy [dato retirado]')->count());
        $this->assertSame(0, $this->toldOf($other, $this->follower)[1]);
    }

    public function test_a_line_withdrawn_before_the_digest_goes_out_is_given_even_when_the_queue_runs_after(): void
    {
        $reply = $this->replyBy($this->author, 'Se retira');
        $other = $this->replyBy($this->moderator, 'Se queda');
        $job = $this->withdrawnWithTheQueueStopped($reply);
        $this->travelTo(CarbonImmutable::parse('2026-12-02 12:00:00', 'UTC'));

        $this->app->call($job->handle(...));

        $this->assertSame(1, $this->toldOf($other, $this->follower)[1]);
    }

    public function test_the_digest_tells_the_reply_of_an_erased_account_without_its_name(): void
    {
        $gone = $this->anAccount();
        $reply = $this->replyBy($this->author, 'Se retira');
        $ofGone = $this->replyBy($gone, 'De quien ya no está');
        $other = $this->replyBy($this->moderator, 'Se queda');
        DB::table('users')->where('id', $gone->id)->update(['name' => 'Anónimo', 'display_name' => null, 'anonymized_at' => now()]);

        $this->moderation()->hidePost($this->moderator, $reply->id(), 'Spam');

        $this->assertSame(1, $this->toldOf($ofGone, $this->follower)[1]);
        $this->assertSame(0, $this->toldOf($other, $this->follower)[1]);
        $this->assertSame('Anónimo ha respondido en "La tumba"', DB::table('user_mail_digest_items')->where('category', ForumMailCategories::REPLIES)->value('line'));
    }

    public function test_the_line_is_given_when_it_is_tried_again_after_a_failure(): void
    {
        $reply = $this->replyBy($this->author, 'Se retira');
        $other = $this->replyBy($this->moderator, 'Se queda');
        $job = $this->withdrawnWithTheQueueStopped($reply);
        $this->failsToClaim = true;
        DB::listen(function (QueryExecuted $query): void {
            // The claim of the next reply, once the withdrawn one's is let go of
            if ($this->failsToClaim && str_contains($query->sql, '"mailed_through" is null')) {
                throw new RuntimeException('No line');
            }
        });

        try {
            $this->app->call($job->handle(...));
            $this->fail('It did not fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('No line', $exception->getMessage());
        }
        $this->failsToClaim = false;
        $this->app->call($job->handle(...));

        $this->assertSame(1, $this->toldOf($other, $this->follower)[1]);
    }

    /**
     * The post is still seen, as when what goes is a title or the name of its author: it takes its line again.
     */
    public function test_nobody_has_the_line_twice_when_it_is_tried_again_for_somebody_else(): void
    {
        $second = $this->anAccount();
        $this->app->make(MailPreferenceServiceInterface::class)->update($second, [ForumMailCategories::REPLIES => MailDelivery::Digest]);
        $this->app->make(FollowsInterface::class)->setDiscussionLevel($this->id($second), $this->discussion->id(), FollowLevel::Following, CarbonImmutable::now());
        $reply = $this->replyBy($this->author, 'Se queda');
        $this->travel(1)->minutes();
        [$job] = $this->forgottenWithTheQueueStopped($reply);
        $this->travel(1)->minutes();
        $claims = 0;
        DB::listen(static function (QueryExecuted $query) use (&$claims): void {
            if (str_contains($query->sql, '"mailed_through" is null') && ++$claims === 2) {
                throw new RuntimeException('No line');
            }
        });

        try {
            $this->app->call($job->handle(...));
            $this->fail('It did not fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('No line', $exception->getMessage());
        }
        $this->travel(1)->minutes();
        $this->app->call($job->handle(...));

        $this->assertSame([1, 1], [$this->toldOf($reply, $this->follower)[1], $this->toldOf($reply, $second)[1]]);
    }

    public function test_nobody_has_the_line_twice_when_it_goes_twice_before_it_is_written_again(): void
    {
        $reply = $this->replyBy($this->author, 'Se queda');
        $this->travel(1)->minutes();
        [$first] = $this->forgottenWithTheQueueStopped($reply);
        $this->travel(1)->minutes();
        [, $second] = $this->forgottenWithTheQueueStopped($reply);
        $this->travel(1)->minutes();

        $this->app->call($first->handle(...));
        $this->assertSame(1, $this->toldOf($reply, $this->follower)[1]);
        $this->app->call($second->handle(...));

        $this->assertSame(1, $this->toldOf($reply, $this->follower)[1]);
    }

    public function test_who_got_the_reply_at_once_has_no_line_of_it_after_choosing_the_digest(): void
    {
        $preferences = $this->app->make(MailPreferenceServiceInterface::class);
        $preferences->update($this->follower, [ForumMailCategories::REPLIES => MailDelivery::Immediate]);
        $reply = $this->replyBy($this->author, 'Se queda');
        $preferences->update($this->follower, [ForumMailCategories::REPLIES => MailDelivery::Digest]);
        $this->travel(1)->minutes();

        $this->app->make(ForumNoticesInterface::class)->forgetPosts([$reply->id()]);

        $this->assertSame(0, $this->toldOf($reply, $this->follower)[1]);
    }

    public function test_who_gets_each_mail_at_once_gets_none_again_for_what_was_already_mailed(): void
    {
        $this->app->make(MailPreferenceServiceInterface::class)->update($this->follower, [ForumMailCategories::REPLIES => MailDelivery::Immediate]);
        Event::listen(NotificationSent::class, function (NotificationSent $event): void {
            if ($event->channel === 'mail' && $event->notification instanceof ReplyPostedNotification) {
                $this->mailedReplies[] = $event->notification->postId;
            }
        });
        $reply = $this->replyBy($this->author, 'Se retira');
        $this->replyBy($this->moderator, 'Se queda');

        $this->moderation()->hidePost($this->moderator, $reply->id(), 'Spam');
        $this->replyBy($this->author, 'La siguiente');

        $this->assertSame([$reply->id()->value], $this->mailedReplies);
    }

    public function test_the_notice_that_a_post_was_approved_goes_with_the_post(): void
    {
        $pending = $this->writer()->reply($this->discussion->id(), PostId::generate(), $this->id($this->author), self::aBody('Espera'), CarbonImmutable::now(), needsApproval: true);
        $this->moderation()->approve($this->moderator, $pending->id());
        $this->assertSame([1, 0], $this->toldOf($pending, $this->author));

        $this->moderation()->hidePost($this->moderator, $pending->id(), 'Spam');

        $this->assertSame([0, 0], $this->toldOf($pending, $this->author));
    }

    public function test_the_author_keeps_what_moderation_decided_about_the_post(): void
    {
        $reply = $this->replyBy($this->author, 'Hola');

        $this->moderation()->hidePost($this->moderator, $reply->id(), 'Spam');
        $this->moderation()->showPost($this->moderator, $reply->id());
        $this->moderation()->hidePost($this->moderator, $reply->id(), 'Otra vez');

        $this->assertSame(3, $this->bellOf($this->author, ForumMailCategories::SUSPENSIONS));
    }

    public function test_hiding_a_whole_discussion_forgets_what_was_told_about_each_of_its_posts(): void
    {
        $mentioned = $this->anAccount();
        $reply = $this->replyBy($this->author, 'Hola', mentions: [$mentioned]);
        [, $elsewhere] = $this->aDiscussion($this->category, authorId: $this->id($this->moderator), title: 'Otro tema');

        $this->moderation()->hide($this->moderator, $this->discussion->id(), 'Spam');

        $this->assertNoNoticeNames($this->excerptOf($this->opening));
        $this->assertNoNoticeNames($this->excerptOf($reply));
        $this->assertSame(1, $this->toldOf($elsewhere, $this->follower)[1]);
        $this->assertSame(1, $this->bellOf($this->author, ForumMailCategories::SUSPENSIONS));
    }

    public function test_a_discussion_saved_as_hidden_forgets_them_too(): void
    {
        $this->discussion->hide();

        $this->writer()->saveDiscussion($this->discussion);

        $this->assertNoNoticeNames($this->excerptOf($this->opening));
    }

    public function test_posts_joined_to_a_hidden_discussion_are_hidden_with_it(): void
    {
        [$hidden, $first] = $this->aDiscussion($this->category, authorId: $this->id($this->moderator), title: 'Otro tema');
        [$shown] = $this->aDiscussion($this->category, authorId: $this->id($this->moderator), title: 'Un tercero');
        $this->moderation()->hide($this->moderator, $hidden->id(), 'Spam');
        $this->assertSame([0, 0], $this->toldOf($first, $this->follower));

        // The bell gathered the three of them in one notice, which went with the first
        $this->moderation()->merge($this->moderator, $this->discussion->id(), $shown->id());
        $this->assertSame([0, 1], $this->toldOf($this->opening, $this->follower));

        $this->moderation()->merge($this->moderator, $shown->id(), $hidden->id());
        $this->assertNoNoticeNames($this->excerptOf($this->opening));
    }

    public function test_any_other_change_leaves_the_notices(): void
    {
        $reply = $this->replyBy($this->author, 'Hola');

        $this->moderation()->pin($this->moderator, $this->discussion->id());
        $this->moderation()->close($this->moderator, $this->discussion->id());

        $this->assertSame([1, 1], $this->toldOf($this->opening, $this->follower));
        $this->assertSame([1, 1], $this->toldOf($reply, $this->follower));
    }

    public function test_deleting_a_discussion_forgets_that_it_was_opened(): void
    {
        $this->writer()->deleteDiscussion($this->discussion->id());

        $this->assertNoNoticeNames($this->excerptOf($this->opening));
    }

    public function test_purging_a_deleted_post_forgets_what_was_stored_while_it_was_being_deleted(): void
    {
        $reply = $this->replyBy($this->author, 'Hola');
        $this->writer()->deletePostByAuthor($reply->id(), CarbonImmutable::now()->subDays(31));
        $this->keepNoticesNaming($this->excerptOf($reply));

        $this->assertSame(1, $this->app->make(DeletedPostPurger::class)->purge(CarbonImmutable::now()));

        $this->assertNoNoticeNames($this->excerptOf($reply));
    }

    public function test_a_post_is_not_hidden_when_its_notices_cannot_be_forgotten(): void
    {
        $reply = $this->replyBy($this->author, 'Hola');
        $this->app->instance(NoticesNamingPeopleInterface::class, new class implements NoticesNamingPeopleInterface
        {
            public function forget(array $people): void
            {
                throw new RuntimeException('No database');
            }
        });

        try {
            $this->writer()->deletePostByAuthor($reply->id(), CarbonImmutable::now());
            $this->fail('It was deleted.');
        } catch (RuntimeException $exception) {
            $this->assertSame('No database', $exception->getMessage());
        }

        $this->assertSame('visible', DB::table('forum_posts')->where('id', $reply->id()->value)->value('status'));
    }

    public function test_an_erasure_forgets_the_notices_of_the_posts_it_empties_or_writes_again(): void
    {
        $character = $this->aCharacterOf($this->id($this->author));
        // As a character, without a public name, the notice says no account
        $this->author->forceFill(['display_name' => null])->saveQuietly();
        $signed = $this->replyBy($this->author, 'Soy Ana Pérez', as: $character->id());
        $this->followerReads($signed);
        $plain = $this->replyBy($this->author, 'Nada personal', as: $character->id());
        $this->followerReads($plain);
        $deleted = $this->replyBy($this->author, 'Se borra', as: $character->id());
        $this->writer()->deletePostByAuthor($deleted->id(), CarbonImmutable::now());
        $this->keepNoticesNaming($this->excerptOf($deleted));
        $quote = ['type' => 'postQuote', 'attrs' => ['postId' => $signed->id()->value], 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Soy Ana Pérez']]]]];
        $this->followerReads($deleted);
        $quoting = $this->replyBy($this->moderator, 'Eso', extra: [$quote]);
        foreach ([$signed, $plain, $quoting] as $post) {
            $this->assertSame(1, $this->toldOf($post, $this->follower)[1]);
        }

        // Past the last digest, no line is written again
        $this->travel(5)->days();
        DB::transaction(fn () => $this->app->make(PostsPersonalDataSource::class)->eraseFor(PersonalDataSubject::forAccount($this->id($this->author))));

        $this->assertNoNoticeNames($this->excerptOf($signed));
        $this->assertNoNoticeNames($this->excerptOf($deleted));
        $this->assertNoNoticeNames($this->excerptOf($quoting));
        $this->assertSame(1, $this->toldOf($plain, $this->follower)[1]);
    }

    public function test_going_over_an_erased_account_again_leaves_the_notices_of_who_mentions_it(): void
    {
        $mentioning = $this->replyBy($this->moderator, 'Gracias', mentions: [$this->author]);
        $erase = fn (): mixed => DB::transaction(fn () => $this->app->make(PostsPersonalDataSource::class)->eraseFor(PersonalDataSubject::forAccount($this->id($this->author))));
        $erase();
        DB::table('users')->where('id', $this->author->id)->update(['name' => 'Anónimo', 'display_name' => null, 'anonymized_at' => now()]);
        $this->app->make(PostLikeService::class)->like($this->follower, $mentioning->id());
        $this->assertSame([1, 0], $this->toldOf($mentioning, $this->moderator));

        $erase();

        $this->assertSame([1, 0], $this->toldOf($mentioning, $this->moderator));
    }

    public function moderation(): ForumModeration
    {
        return $this->app->make(ForumModeration::class);
    }

    public function writer(): ForumWriter
    {
        return $this->app->make(ForumWriter::class);
    }

    private function excerptOf(Post $post): PersonReference
    {
        return PersonReference::of(PostNoticeDTO::EXCERPT, $post->id()->value);
    }

    private function withdrawnWithTheQueueStopped(Post $post): ReopenDigestLinesJob
    {
        Queue::fake([ReopenDigestLinesJob::class]);
        $this->writer()->deletePostByAuthor($post->id(), CarbonImmutable::now());

        return Queue::pushed(ReopenDigestLinesJob::class)->sole();
    }

    /**
     * @return list<ReopenDigestLinesJob> every one queued so far
     */
    private function forgottenWithTheQueueStopped(Post $post): array
    {
        if (! Queue::getFacadeRoot() instanceof QueueFake) {
            Queue::fake([ReopenDigestLinesJob::class]);
        }
        $this->app->make(ForumNoticesInterface::class)->forgetPosts([$post->id()]);

        return array_values(Queue::pushed(ReopenDigestLinesJob::class)->all());
    }

    /** Up to the post: the next reply has a line of its own in the digest */
    private function followerReads(Post $post): void
    {
        $this->app->make(DiscussionReadsInterface::class)->advance($this->id($this->follower), $this->discussion->id(), (int) $post->number()?->value, CarbonImmutable::now());
    }

    /**
     * @return array{int, int} Notices of the bell and lines of the digest somebody has about the post.
     */
    private function toldOf(Post $post, UserModel $user): array
    {
        $reference = $this->excerptOf($post)->value();

        return [
            DB::table('site_notifications')->where('user_id', $this->id($user))
                ->whereIn('id', DB::table('site_notification_people')->where('reference', $reference)->select('site_notification_id'))
                ->count(),
            DB::table('user_mail_digest_items')->where('user_id', $this->id($user))
                ->whereIn('id', DB::table('user_mail_digest_item_people')->where('reference', $reference)->select('user_mail_digest_item_id'))
                ->count(),
        ];
    }

    private function bellOf(UserModel $user, string $category): int
    {
        return DB::table('site_notifications')->where('user_id', $this->id($user))->where('category', $category)->count();
    }

    /**
     * @param  list<UserModel>  $mentions
     * @param  list<array<string, mixed>>  $extra
     */
    private function replyBy(UserModel $author, string $text, array $mentions = [], array $extra = [], ?CharacterId $as = null): Post
    {
        $inline = [['type' => 'text', 'text' => $text]];
        foreach ($mentions as $user) {
            $inline[] = ['type' => 'mention', 'attrs' => ['id' => $this->id($user)]];
        }
        $body = new PostBody(['type' => 'doc', 'content' => [...$extra, ['type' => 'paragraph', 'content' => $inline]]], $text);

        return $this->writer()->reply($this->discussion->id(), PostId::generate(), $this->id($author), $body, CarbonImmutable::now(), needsApproval: false, characterId: $as);
    }

    private function id(UserModel $user): string
    {
        return strtolower((string) $user->id);
    }
}
