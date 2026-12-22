<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\PersonalData;

use Illuminate\Contracts\Auth\Authenticatable;
use Modules\Forum\Application\Contracts\AccountDirectoryInterface;
use Modules\Forum\Application\Contracts\ForumAccessInterface;
use Modules\Forum\Application\Services\CategoryAccessPolicy;
use Modules\Forum\Domain\Repositories\CategoryRepositoryInterface;
use Modules\Forum\Domain\Repositories\DiscussionRepositoryInterface;
use Modules\Forum\Domain\ValueObjects\CategoryId;
use Modules\Forum\Domain\ValueObjects\DiscussionId;

/**
 * Names the discussions and categories somebody followed, read or liked something in, for their
 * copy. Titles are only told of what they may still read: a campaign they left, or a discussion
 * hidden since, goes by its number alone.
 */
final readonly class PlaceNames
{
    private const int CHUNK = 500;

    public function __construct(
        private DiscussionRepositoryInterface $discussions,
        private CategoryRepositoryInterface $categories,
        private ForumAccessInterface $access,
        private CategoryAccessPolicy $policy,
        private AccountDirectoryInterface $accounts,
    ) {}

    /**
     * @param  list<string>  $ids
     * @return array<string, array{number: int|null, title: string|null}> by id
     */
    public function discussions(string $userId, array $ids): array
    {
        $reader = $this->reader($userId);
        $found = [];
        foreach (array_chunk(array_values(array_unique($ids)), self::CHUNK) as $chunk) {
            foreach ($this->discussions->findMany(array_map(DiscussionId::fromString(...), $chunk)) as $id => $discussion) {
                $found[strtolower($id)] = [
                    'number' => $discussion->number(),
                    'title' => $this->access->canRead($reader, $discussion) ? $discussion->title()->value : null,
                ];
            }
        }

        return $found;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string|null> by id
     */
    public function categories(string $userId, array $ids): array
    {
        $reader = $this->reader($userId);
        $found = [];
        foreach ($this->categories->findMany(array_map(CategoryId::fromString(...), array_values(array_unique($ids)))) as $category) {
            $found[strtolower($category->id()->value)] = $this->policy->canView($reader, $category) ? $category->name() : null;
        }

        return $found;
    }

    /**
     * @param  array{number: int|null, title: string|null}|null  $place
     */
    public static function label(?array $place): string
    {
        $number = $place['number'] ?? null;
        $title = $place['title'] ?? null;

        return match (true) {
            $number === null => __('forum::personal_data.places.unknown_discussion'),
            $title === null => __('forum::personal_data.places.discussion_number', ['number' => $number]),
            default => __('forum::personal_data.places.discussion', ['number' => $number, 'title' => $title]),
        };
    }

    /** A deactivated account reads what anybody reads */
    private function reader(string $userId): ?Authenticatable
    {
        return $this->accounts->active($userId);
    }
}
