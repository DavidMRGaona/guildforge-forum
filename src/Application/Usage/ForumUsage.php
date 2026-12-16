<?php

declare(strict_types=1);

namespace Modules\Forum\Application\Usage;

use App\Application\Analytics\Services\UsagePublisherInterface;
use Modules\Forum\Domain\Entities\Category;
use Modules\Forum\Domain\Enums\ReportReason;
use Modules\Forum\Domain\Repositories\CategoryRepositoryInterface;
use Modules\Forum\Domain\ValueObjects\CategoryId;
use Throwable;

/**
 * What the forum tells the site's usage analytics (core#943), one method per declared server
 * event. Called once the action is done; the publisher keeps each event until the outermost
 * transaction commits and never throws, and nothing here may stop an action either (a category
 * that cannot be read just leaves its event out). Only closed values and yes or no: never a
 * title, a text, a note, a slug or the id of anything.
 */
final readonly class ForumUsage
{
    public function __construct(
        private UsagePublisherInterface $usage,
        private CategoryRepositoryInterface $categories,
    ) {}

    public function threadCreated(Category $category, bool $asCharacter, bool $awaitingApproval): void
    {
        $this->usage->record('forum.thread.created', [
            'category' => ForumUsageCategory::of($category),
            'character' => $asCharacter,
            'awaiting_approval' => $awaitingApproval,
        ]);
    }

    public function postCreated(Category $category, bool $asCharacter): void
    {
        $this->usage->record('forum.post.created', [
            'category' => ForumUsageCategory::of($category),
            'character' => $asCharacter,
        ]);
    }

    public function reactionAdded(CategoryId $categoryId): void
    {
        $category = $this->categoryOf($categoryId);
        if ($category instanceof Category) {
            $this->usage->record('forum.reaction.added', ['category' => ForumUsageCategory::of($category)]);
        }
    }

    public function threadFollowed(): void
    {
        $this->usage->record('forum.thread.followed');
    }

    public function categoryFollowed(): void
    {
        $this->usage->record('forum.category.followed');
    }

    public function postReported(ReportReason $reason): void
    {
        $this->usage->record('forum.post.reported', ['reason' => $reason->value]);
    }

    private function categoryOf(CategoryId $id): ?Category
    {
        try {
            return $this->categories->find($id);
        } catch (Throwable) {
            return null;
        }
    }
}
