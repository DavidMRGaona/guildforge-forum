<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\AnnouncedContent;

use App\Application\AnnouncedContent\Contracts\AnnouncedContentSourceInterface;
use Illuminate\Support\Str;
use Modules\Forum\Application\Publications\PublicationAvailability;
use Modules\Forum\Application\Services\DiscussionAnnouncer;
use Modules\Forum\Domain\Entities\Category;
use Modules\Forum\Domain\Entities\Discussion;
use Modules\Forum\Domain\Repositories\CategoryRepositoryInterface;
use Modules\Forum\Domain\Repositories\DiscussionRepositoryInterface;
use Modules\Forum\Domain\Repositories\PostRepositoryInterface;
use Modules\Forum\Domain\ValueObjects\CategoryId;
use Modules\Forum\Domain\ValueObjects\DiscussionId;

/**
 * Whether an announced discussion can still be announced (core#1169): by the rule that announced it
 * (DiscussionAnnouncer), and while its first post can be read, since the announcement carries an
 * excerpt of it. Its address goes by its number, so it still leads there after a new title.
 */
final readonly class DiscussionAnnouncedContentSource implements AnnouncedContentSourceInterface
{
    public const string TYPE = DiscussionAnnouncer::SOURCE_TYPE;

    public function __construct(
        private DiscussionRepositoryInterface $discussions,
        private CategoryRepositoryInterface $categories,
        private PostRepositoryInterface $posts,
        private PublicationAvailability $availability,
        private DiscussionAnnouncer $announcer,
    ) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function isAnnounceable(string $id, string $url): bool
    {
        // PostgreSQL refuses anything else in the query
        $discussion = Str::isUuid($id) ? $this->discussions->find(new DiscussionId($id)) : null;
        $category = $discussion instanceof Discussion ? $this->categories->find($discussion->categoryId()) : null;

        if (! $discussion instanceof Discussion || ! $category instanceof Category) {
            return false;
        }

        $this->failIfUnreadable($category);

        return $this->announcer->mayAnnounce($discussion, $category) && $this->isFirstPostReadable($discussion->id());
    }

    /**
     * The access policy takes whatever it cannot read for a no, which here would drop the announcement
     * for good. What it asks for a guest is asked first, so a failure is thrown and tried again.
     */
    private function failIfUnreadable(Category $category): void
    {
        $parentId = $category->parentId();
        $parent = $parentId instanceof CategoryId ? $this->categories->find($parentId) : null;

        $this->availability->isAvailable($category, $parent, strict: true);
    }

    private function isFirstPostReadable(DiscussionId $id): bool
    {
        $first = $this->posts->withNumbers($id, [1])[0] ?? null;

        return $first?->isVisible() === true;
    }
}
