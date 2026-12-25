<?php

declare(strict_types=1);

namespace Modules\Forum\Domain\Repositories;

use Modules\Forum\Domain\Entities\ModerationLogEntry;
use Modules\Forum\Domain\Enums\ModerationAction;
use Modules\Forum\Domain\ValueObjects\DiscussionId;
use Modules\Forum\Domain\ValueObjects\PostId;

/**
 * The moderation log. Append only: what was done, when and by whom is never changed nor deleted.
 * Only words go, with the post they were about or with an erased account (forum#184).
 */
interface ModerationLogRepositoryInterface
{
    public function record(ModerationLogEntry $entry): void;

    public function find(string $id): ?ModerationLogEntry;

    /**
     * The last entry with any of the actions about the post, or about the discussion itself when no post is given.
     */
    public function last(DiscussionId|PostId $about, ModerationAction ...$actions): ?ModerationLogEntry;

    /** Takes away the reasons written about the post */
    public function forgetReasonsOf(PostId $postId): void;
}
