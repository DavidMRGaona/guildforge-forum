<?php

declare(strict_types=1);

namespace Modules\Forum\Application\Services;

use Modules\Forum\Application\Contracts\OwnNamesInterface;
use Modules\Forum\Application\DTOs\NoticeTitleDTO;
use Modules\Forum\Application\DTOs\OwnNamesDTO;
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
        $discussion = $this->discussions->find($id);
        $names = $this->names->among([$discussion?->authorId()]);
        if ($names->erased !== []) {
            // It may have been read before the erasure ended, with the name still in it
            $discussion = $this->discussions->find($id);
        }

        return $discussion instanceof Discussion ? self::read($discussion, $names) : null;
    }

    /**
     * The same for a discussion already read, before asking what its author is called.
     */
    public static function read(Discussion $discussion, OwnNamesDTO $names): NoticeTitleDTO
    {
        return new NoticeTitleDTO($discussion, $names->isNamed($discussion->authorId(), $discussion->title()->value));
    }
}
