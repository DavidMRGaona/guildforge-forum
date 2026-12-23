<?php

declare(strict_types=1);

namespace Modules\Forum\Domain\Repositories;

use Modules\Forum\Domain\Entities\ModerationLogEntry;
use Modules\Forum\Domain\ValueObjects\PostId;

/**
 * The moderation log. Append only: what was done, when and by whom is never changed nor deleted.
 * Only words go, with the post they were about or with an erased account (forum#184).
 */
interface ModerationLogRepositoryInterface
{
    public function record(ModerationLogEntry $entry): void;

    /** Takes away the reasons written about the post */
    public function forgetReasonsOf(PostId $postId): void;
}
