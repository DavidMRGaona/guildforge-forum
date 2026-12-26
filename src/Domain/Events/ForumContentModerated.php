<?php

declare(strict_types=1);

namespace Modules\Forum\Domain\Events;

/**
 * Moderation hid, deleted or rejected something, or shows again what it hid (after the commit), so the
 * notices can tell whoever wrote it. Ids alone: what was decided and why is read from the moderation log.
 */
final readonly class ForumContentModerated
{
    /**
     * @param  string  $entryId  the entry of the moderation log
     * @param  list<string>  $authorIds  each account to tell, once, however much of what they wrote it is about; nobody when something shows again, told to whoever knew it was hidden
     */
    public function __construct(
        public string $entryId,
        public array $authorIds,
    ) {}
}
