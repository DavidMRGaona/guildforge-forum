<?php

declare(strict_types=1);

namespace Modules\Forum\Application\Contracts;

use Modules\Forum\Domain\Entities\ModerationLogEntry;

/**
 * Who was told of each moderation decision (forum#222).
 */
interface ModerationToldInterface
{
    /** The person was told of the decision, in the bell or by mail. Again changes nothing */
    public function remember(string $entryId, string $accountId): void;

    /**
     * Whoever last heard that what this entry shows again was hidden.
     *
     * @return list<string>
     */
    public function believeHidden(ModerationLogEntry $shown): array;
}
