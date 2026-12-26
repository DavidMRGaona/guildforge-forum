<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Feature\AnnouncedContent;

use App\Application\AnnouncedContent\Contracts\AnnouncedContentSourceInterface;
use App\Application\AnnouncedContent\Enums\AnnouncedContentStatus;
use App\Application\Publications\Services\PublicationSourceRegistryInterface;
use App\Domain\Forum\Events\ForumDiscussionStarted;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Facades\Event;
use Modules\Forum\Application\Contracts\ForumUrlsInterface;
use Modules\Forum\Application\Publications\PublicationAvailability;
use Modules\Forum\Application\Services\DiscussionAnnouncer;
use Modules\Forum\Application\Services\ForumModeration;
use Modules\Forum\Domain\Entities\Category;
use Modules\Forum\Domain\Repositories\CategoryRepositoryInterface;
use Modules\Forum\Domain\Repositories\DiscussionRepositoryInterface;
use Modules\Forum\Domain\ValueObjects\CategoryAudience;
use Modules\Forum\Domain\ValueObjects\CategoryId;
use Modules\Forum\Domain\ValueObjects\CategorySlug;
use Modules\Forum\Domain\ValueObjects\CategorySubject;
use Modules\Forum\Domain\ValueObjects\DiscussionId;
use Modules\Forum\Infrastructure\AnnouncedContent\DiscussionAnnouncedContentSource;
use Modules\Forum\Tests\Support\BuildsForumContent;
use RuntimeException;
use Tests\Support\AnnouncedContent\AnnouncedContentSourceTestCase;

/**
 * An announced discussion goes out only while anyone can read it, its first post included (core#1169).
 */
final class DiscussionAnnouncedContentSourceTest extends AnnouncedContentSourceTestCase
{
    use BuildsForumContent;

    protected ?string $moduleName = 'forum';

    private Category $general;

    protected function setUp(): void
    {
        parent::setUp();

        $this->general = $this->aCategoryFor(CategoryAudience::everyone(), 'general');
        $this->announceIn($this->general);
    }

    public function test_the_event_says_who_answers_for_the_discussion(): void
    {
        Event::fake([ForumDiscussionStarted::class]);
        [$discussion, $first] = $this->aDiscussion($this->general);

        $this->app->make(DiscussionAnnouncer::class)->announce($discussion, $this->general, $first->body(), []);

        Event::assertDispatched(
            ForumDiscussionStarted::class,
            fn (ForumDiscussionStarted $event): bool => $event->discussionId === $discussion->id()->value
                && $event->sourceType === $this->announcedContentSource()->type(),
        );
    }

    public function test_a_deleted_discussion_no_longer_goes_out(): void
    {
        $id = $this->createAnnounceableContent();
        $url = $this->announcedContentUrl($id);

        $this->app->make(DiscussionRepositoryInterface::class)->delete(new DiscussionId($id));

        $this->assertSame(AnnouncedContentStatus::Withdrawn, $this->announcedContentStatus($id, $url));
    }

    /** Its text goes in the announcement, though the discussion is still there */
    public function test_a_discussion_whose_first_post_was_hidden_no_longer_goes_out(): void
    {
        [$discussion, $first] = $this->aDiscussion($this->general);
        $this->aReply($discussion, '2026-11-10 19:00:00');

        $this->moderation()->hidePost($this->aModerator(), $first->id(), 'Spam');

        $this->assertSame(AnnouncedContentStatus::Withdrawn, $this->announcedContentStatus($discussion->id()->value));
    }

    /** Emptied by moderation, usually because of the personal data it held */
    public function test_a_discussion_whose_first_post_was_emptied_no_longer_goes_out(): void
    {
        [$discussion, $first] = $this->aDiscussion($this->general);

        $this->moderation()->emptyPost($this->aModerator(), $first->id(), 'Spam');

        $this->assertSame(AnnouncedContentStatus::Withdrawn, $this->announcedContentStatus($discussion->id()->value));
    }

    public function test_a_hidden_reply_does_not_matter(): void
    {
        [$discussion] = $this->aDiscussion($this->general);
        $reply = $this->aReply($discussion, '2026-11-10 19:00:00');

        $this->moderation()->hidePost($this->aModerator(), $reply->id(), 'Spam');

        $this->assertSame(AnnouncedContentStatus::Announceable, $this->announcedContentStatus($discussion->id()->value));
    }

    public function test_a_discussion_moved_where_guests_cannot_read_no_longer_goes_out(): void
    {
        $private = $this->aCategoryFor(CategoryAudience::signedIn(), 'privada');
        $this->announceIn($this->general, $private);
        $id = $this->createAnnounceableContent();

        $this->moderation()->move($this->aModerator(), new DiscussionId($id), $private->id());

        $this->assertSame(AnnouncedContentStatus::Withdrawn, $this->announcedContentStatus($id));
    }

    public function test_a_category_that_is_no_longer_announced_keeps_its_discussions_in(): void
    {
        $id = $this->createAnnounceableContent();

        $this->announceIn();

        $this->assertSame(AnnouncedContentStatus::Withdrawn, $this->announcedContentStatus($id));
    }

    public function test_a_renamed_discussion_still_goes_out_with_the_address_it_had(): void
    {
        $id = $this->createAnnounceableContent();
        $announced = $this->announcedContentUrl($id);

        $this->moderation()->rename($this->aModerator(), new DiscussionId($id), 'Otro título');

        $this->assertNotSame($announced, $this->announcedContentUrl($id));
        $this->assertSame(AnnouncedContentStatus::Announceable, $this->announcedContentStatus($id, $announced));
    }

    public function test_a_closed_discussion_still_goes_out(): void
    {
        $id = $this->createAnnounceableContent();

        $this->moderation()->close($this->aModerator(), new DiscussionId($id));

        $this->assertSame(AnnouncedContentStatus::Announceable, $this->announcedContentStatus($id));
    }

    /** The access policy would say no, and the announcement would be lost for good */
    public function test_a_category_whose_source_cannot_be_read_is_a_failure_not_a_no(): void
    {
        $parent = new Category(
            CategoryId::generate(),
            'Campañas de ejemplo',
            new CategorySlug('campanas-de-ejemplo'),
            null,
            1,
            viewAudience: CategoryAudience::everyone(),
            subject: new CategorySubject('example-campaign', '7'),
        );
        $this->app->make(CategoryRepositoryInterface::class)->save($parent);
        $child = $this->aCategoryFor(CategoryAudience::everyone(), 'hija', parent: $parent);
        $this->announceIn($child);
        [$discussion] = $this->aDiscussion($child);
        $publications = $this->createStub(PublicationSourceRegistryInterface::class);
        $publications->method('source')->willThrowException(new RuntimeException('no database'));
        $this->app->bind(PublicationAvailability::class, static fn (): PublicationAvailability => new PublicationAvailability($publications));

        $this->assertSame(AnnouncedContentStatus::Failed, $this->announcedContentStatus($discussion->id()->value));
    }

    protected function announcedContentSource(): AnnouncedContentSourceInterface
    {
        return $this->app->make(DiscussionAnnouncedContentSource::class);
    }

    protected function createAnnounceableContent(): string
    {
        [$discussion] = $this->aDiscussion($this->general);

        return $discussion->id()->value;
    }

    protected function announcedContentUrl(string $id): string
    {
        return $this->app->make(ForumUrlsInterface::class)->discussion($this->app->make(DiscussionRepositoryInterface::class)->findOrFail(new DiscussionId($id)), absolute: true);
    }

    protected function withdrawAnnounceableContent(string $id): void
    {
        $this->moderation()->hide($this->aModerator(), new DiscussionId($id), 'Spam');
    }

    private function moderation(): ForumModeration
    {
        return $this->app->make(ForumModeration::class);
    }

    private function aModerator(): UserModel
    {
        return $this->anAccount('forum:forum.moderate');
    }

    private function announceIn(Category ...$categories): void
    {
        config(['modules.settings.forum.announced_categories' => array_map(static fn (Category $category): string => $category->id()->value, $categories)]);
    }
}
