<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Integration\Usage;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Modules\Forum\Application\Contracts\ForumAccessInterface;
use Modules\Forum\Application\Contracts\ForumNoticesInterface;
use Modules\Forum\Application\DTOs\StartDiscussionDTO;
use Modules\Forum\Application\Services\DiscussionStarter;
use Modules\Forum\Application\Services\FollowService;
use Modules\Forum\Application\Services\PostingService;
use Modules\Forum\Application\Services\PostLikeService;
use Modules\Forum\Application\Services\ReportService;
use Modules\Forum\Domain\Entities\Category;
use Modules\Forum\Domain\Entities\Discussion;
use Modules\Forum\Domain\Entities\Post;
use Modules\Forum\Domain\Enums\FollowLevel;
use Modules\Forum\Domain\Enums\ReportReason;
use Modules\Forum\Domain\Exceptions\InvalidDiscussionException;
use Modules\Forum\Domain\Repositories\CategoryRepositoryInterface;
use Modules\Forum\Domain\ValueObjects\CategoryAudience;
use Modules\Forum\ForumServiceProvider;
use Modules\Forum\Tests\Support\BuildsCharacters;
use Modules\Forum\Tests\Support\BuildsForumContent;
use Modules\Forum\Tests\Support\FakeForumAccess;
use Modules\Forum\Tests\Support\RecordingForumNotices;
use Tests\Support\Analytics\FakeUsagePublisher;
use Tests\Support\Analytics\InteractsWithUsageEvents;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Time\UsesUtcStorage;

/**
 * What the forum says it did (core#943): declared, recorded where the action is done, and with
 * nothing but closed values and yes or no (never a category slug, a title, a text or an id).
 */
final class ForumUsageEventsTest extends ModuleTestCase
{
    use BuildsCharacters;
    use BuildsForumContent;
    use InteractsWithUsageEvents;
    use UsesUtcStorage;

    protected ?string $moduleName = 'forum';

    protected bool $autoEnableModule = true;

    private FakeForumAccess $access;

    private UserModel $author;

    private UserModel $reader;

    private Category $general;

    private Discussion $discussion;

    private Post $post;

    private FakeUsagePublisher $usage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useUtcStorage();
        $this->access = new FakeForumAccess;
        $this->app->instance(ForumAccessInterface::class, $this->access);
        $this->app->instance(ForumNoticesInterface::class, new RecordingForumNotices);

        $this->author = UserModel::factory()->create(['display_name' => 'Ana']);
        $this->reader = UserModel::factory()->create(['display_name' => 'Luis']);
        $this->access->letWrite($this->author, $this->reader);
        $this->general = $this->aCategoryFor(CategoryAudience::everyone(), 'general');
        [$this->discussion, $this->post] = $this->aDiscussion($this->general, authorId: strtolower($this->author->id));

        $this->usage = $this->fakeUsageEvents();
    }

    public function test_the_declarations_are_valid(): void
    {
        $this->assertUsageEventsAreValid(new ForumServiceProvider($this->app));
    }

    public function test_starting_a_thread_is_counted_with_its_category_and_nothing_else(): void
    {
        $this->starter()->start($this->reader, new StartDiscussionDTO($this->general->id()->value, 'Mesa de rol', self::aBody('Hola')->document));

        $this->usage->assertRecorded('forum.thread.created', ['category' => 'other', 'character' => false, 'awaiting_approval' => false]);
        // The first post of a thread is not a post of its own
        $this->usage->assertNotRecorded('forum.post.created');
        $this->usage->assertNothingUndeclared();
    }

    public function test_a_thread_in_a_private_category_never_names_it(): void
    {
        $private = $this->aCategoryFor(CategoryAudience::signedIn(), 'junta-directiva');

        $this->starter()->start($this->reader, new StartDiscussionDTO($private->id()->value, 'Cuentas', self::aBody('Hola')->document));

        $this->usage->assertRecorded('forum.thread.created', ['category' => 'private', 'character' => false, 'awaiting_approval' => false]);
    }

    public function test_a_thread_started_as_a_character_says_so(): void
    {
        $character = $this->aCharacterOf(strtolower($this->reader->id));

        $this->starter()->start($this->reader, new StartDiscussionDTO($this->general->id()->value, 'Entro en la taberna', self::aBody('Hola')->document, characterId: $character->id()->value));

        $this->usage->assertRecorded('forum.thread.created', ['category' => 'other', 'character' => true, 'awaiting_approval' => false]);
    }

    public function test_a_thread_waiting_for_approval_says_so(): void
    {
        $careful = $this->aCategoryFor(CategoryAudience::everyone(), 'con-cautela');
        $careful->requireApprovalFor(3);
        app(CategoryRepositoryInterface::class)->save($careful);

        $this->starter()->start($this->reader, new StartDiscussionDTO($careful->id()->value, 'Primera vez', self::aBody('Hola')->document));

        $this->usage->assertRecorded('forum.thread.created', ['category' => 'other', 'character' => false, 'awaiting_approval' => true]);
    }

    public function test_a_thread_that_was_refused_counts_nothing(): void
    {
        try {
            $this->starter()->start($this->reader, new StartDiscussionDTO($this->general->id()->value, 'x', self::aBody('Hola')->document));
        } catch (InvalidDiscussionException) {
            // A title too short
        }

        $this->usage->assertNothingRecorded();
    }

    public function test_a_reply_is_counted_with_its_category(): void
    {
        $this->posting()->reply($this->reader, $this->discussion->id(), self::aBody('Respondo')->document);

        $this->usage->assertRecorded('forum.post.created', ['category' => 'other', 'character' => false]);
        $this->usage->assertNotRecorded('forum.thread.created');
        $this->usage->assertNothingUndeclared();
    }

    public function test_a_reply_in_a_private_category_is_private(): void
    {
        $private = $this->aCategoryFor(CategoryAudience::signedIn(), 'junta');
        [$discussion] = $this->aDiscussion($private, authorId: strtolower($this->author->id));

        $this->posting()->reply($this->reader, $discussion->id(), self::aBody('Respondo')->document);

        $this->usage->assertRecorded('forum.post.created', ['category' => 'private', 'character' => false]);
    }

    public function test_a_reply_as_a_character_says_so(): void
    {
        $character = $this->aCharacterOf(strtolower($this->reader->id));

        $this->posting()->reply($this->reader, $this->discussion->id(), self::aBody('Respondo')->document, $character->id()->value);

        $this->usage->assertRecorded('forum.post.created', ['category' => 'other', 'character' => true]);
    }

    public function test_a_like_is_counted_once_and_a_repeated_one_is_not(): void
    {
        $this->likes()->like($this->reader, $this->post->id());
        $this->likes()->like($this->reader, $this->post->id());

        $this->usage->assertRecorded('forum.reaction.added', ['category' => 'other']);
        $this->usage->assertNothingUndeclared();
    }

    public function test_a_like_in_a_private_category_is_private(): void
    {
        $private = $this->aCategoryFor(CategoryAudience::signedIn(), 'junta');
        [, $post] = $this->aDiscussion($private, authorId: strtolower($this->author->id));

        $this->likes()->like($this->reader, $post->id());

        $this->usage->assertRecorded('forum.reaction.added', ['category' => 'private']);
    }

    public function test_following_a_thread_by_choice_is_counted_once(): void
    {
        $this->follows()->setLevel($this->reader, $this->discussion->id(), FollowLevel::Following);
        // Choosing what is already chosen, or something else, is not a new follow
        $this->follows()->setLevel($this->reader, $this->discussion->id(), FollowLevel::Following);
        $this->follows()->setLevel($this->reader, $this->discussion->id(), FollowLevel::Muted);
        $this->follows()->setLevel($this->reader, $this->discussion->id(), FollowLevel::Normal);

        $this->usage->assertRecorded('forum.thread.followed', []);
        $this->usage->assertNothingUndeclared();
    }

    public function test_following_after_posting_is_not_a_choice(): void
    {
        $this->follows()->followAfterPosting(strtolower($this->reader->id), $this->discussion->id());

        $this->usage->assertNotRecorded('forum.thread.followed');
    }

    public function test_replying_follows_the_thread_without_counting_a_follow(): void
    {
        $this->posting()->reply($this->reader, $this->discussion->id(), self::aBody('Respondo')->document);

        $this->usage->assertNotRecorded('forum.thread.followed');
    }

    public function test_following_a_category_is_counted_and_unfollowing_is_not(): void
    {
        $this->follows()->setCategoryFollow($this->reader, $this->general, true);
        $this->follows()->setCategoryFollow($this->reader, $this->general, true);
        $this->follows()->setCategoryFollow($this->reader, $this->general, false);

        $this->usage->assertRecorded('forum.category.followed', []);
    }

    public function test_a_report_is_counted_with_its_reason_and_never_its_note(): void
    {
        $this->reports()->report($this->reader, $this->post->id(), ReportReason::Offensive, 'Insulta a otra persona');

        $this->usage->assertRecorded('forum.post.reported', ['reason' => 'offensive']);
        $this->usage->assertNothingUndeclared();
    }

    public function test_a_report_that_was_already_open_is_not_counted_again(): void
    {
        $this->reports()->report($this->reader, $this->post->id(), ReportReason::Spam, null);
        $this->reports()->report($this->reader, $this->post->id(), ReportReason::Offensive, null);

        $this->usage->assertRecorded('forum.post.reported', ['reason' => 'spam']);
    }

    private function starter(): DiscussionStarter
    {
        return app(DiscussionStarter::class);
    }

    private function posting(): PostingService
    {
        return app(PostingService::class);
    }

    private function likes(): PostLikeService
    {
        return app(PostLikeService::class);
    }

    private function follows(): FollowService
    {
        return app(FollowService::class);
    }

    private function reports(): ReportService
    {
        return app(ReportService::class);
    }
}
