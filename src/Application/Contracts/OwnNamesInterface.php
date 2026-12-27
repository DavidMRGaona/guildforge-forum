<?php

declare(strict_types=1);

namespace Modules\Forum\Application\Contracts;

use Closure;

/**
 * Whether somebody's own words name them, as an erasure of their account would find it (forum#202): the title
 * of a discussion they started, a character called as they are, what they wrote as one. A notice that shows
 * it declares their account, so the core takes it away with them, whatever the thing is called by then.
 */
interface OwnNamesInterface
{
    /**
     * Asked for before the words are read: should their erasure end in between, the words read afterwards
     * have nothing of theirs any more, and nobody is known by a name either.
     *
     * @return Closure(string $text, string|null $character=): bool nobody without an account, nor of one already erased
     */
    public function of(?string $accountId): Closure;
}
