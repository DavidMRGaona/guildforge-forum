<?php

declare(strict_types=1);

namespace Modules\Forum\Application\Contracts;

use Modules\Forum\Application\DTOs\OwnNamesDTO;

/**
 * Whether somebody's own words name them, as an erasure of their account would find it (forum#202): the title
 * of a discussion they started, a character called as they are, what they wrote as one or somebody quoted. A
 * notice that shows it declares their account, so the core takes it away with them, whatever the thing is
 * called by then.
 */
interface OwnNamesInterface
{
    /**
     * What accounts are called now, and which ones are erased, in one query. Asked for once their words were
     * read: when one is erased the words may be from before, and have to be read again.
     *
     * @param  list<string|null>  $accountIds
     */
    public function among(array $accountIds): OwnNamesDTO;
}
