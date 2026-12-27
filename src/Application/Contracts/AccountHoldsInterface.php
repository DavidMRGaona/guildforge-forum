<?php

declare(strict_types=1);

namespace Modules\Forum\Application\Contracts;

use Modules\Forum\Domain\ValueObjects\CategoryId;
use Modules\Forum\Domain\ValueObjects\DiscussionId;

/**
 * Keeps accounts from being erased while something that names them is written (forum#184).
 */
interface AccountHoldsInterface
{
    /**
     * Holds the accounts' rows until the transaction ends, so none of them is anonymized meanwhile,
     * and tells which ones already are. Called inside a transaction and before any lock of the
     * forum's own rows: an erasure holds the account first too, so neither waits for the other.
     *
     * @param  list<string|null>  $accountIds
     * @return list<string> the anonymized ones, in lower case
     */
    public function hold(array $accountIds): array;

    /**
     * Holds everybody with something that goes with the discussion when it is deleted, or moves with it when
     * it is merged: whoever follows it, read it, wrote in it, or liked or reported a post of it. An erasure
     * takes their rows away before it wants the discussion, and whoever deletes it does so the other way
     * round (forum#202). The same conditions as hold().
     */
    public function holdEverybodyIn(DiscussionId $discussionId): void;

    /**
     * The same for a category that is deleted: whoever follows it, read it or has a character of it.
     */
    public function holdEverybodyOf(CategoryId $categoryId): void;
}
