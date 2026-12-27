<?php

declare(strict_types=1);

namespace Modules\Forum\Application\Services;

use Modules\Forum\Application\Contracts\OwnNamesInterface;
use Modules\Forum\Application\DTOs\NoticeTitleDTO;
use Modules\Forum\Domain\Entities\Discussion;
use Modules\Forum\Domain\Repositories\DiscussionRepositoryInterface;
use Modules\Forum\Domain\ValueObjects\DiscussionId;

/**
 * The only way a notice reads the title it shows: every notice that shows one declares what this gives
 * (forum#231, forum#202).
 */
final readonly class NoticeTitles
{
    public function __construct(
        private DiscussionRepositoryInterface $discussions,
        private OwnNamesInterface $names,
    ) {}

    public function of(DiscussionId $id): ?NoticeTitleDTO
    {
        $names = $this->names->of($this->discussions->find($id)?->authorId());
        // Read again now that it is known who its author is
        $discussion = $this->discussions->find($id);

        return $discussion instanceof Discussion ? new NoticeTitleDTO($discussion, $names($discussion->title()->value)) : null;
    }
}
