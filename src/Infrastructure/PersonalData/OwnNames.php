<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\PersonalData;

use Closure;
use Modules\Forum\Application\Contracts\OwnNamesInterface;

/**
 * The same search as the erasure's, so what it would take out is what is declared.
 */
final readonly class OwnNames implements OwnNamesInterface
{
    public function __construct(
        private ErasedPeople $people,
    ) {}

    public function of(?string $accountId): Closure
    {
        $person = $accountId === null ? null : $this->people->find($accountId);

        return static fn (string $text, ?string $character = null): bool => $person instanceof ErasedPerson && $person->isKnown()
            && ($person->namedIn($text) !== [] || ($character !== null && $person->isCalled($character)));
    }
}
