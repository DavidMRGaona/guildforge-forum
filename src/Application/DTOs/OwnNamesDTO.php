<?php

declare(strict_types=1);

namespace Modules\Forum\Application\DTOs;

use Closure;
use SensitiveParameter;

/**
 * What some accounts are called, only to tell whether a text names one of them.
 */
final readonly class OwnNamesDTO
{
    /**
     * @param  list<string>  $erased  those already erased, in lower case: nothing tells what they were called
     * @param  array<string, Closure(string $text, ?string $character): bool>  $named  by account id, in lower case
     */
    public function __construct(
        public array $erased,
        #[SensitiveParameter] private array $named,
    ) {}

    /**
     * Whether a text, or the name of a character of theirs, names the account. Nobody without an account, nor
     * one erased or not asked for.
     */
    public function isNamed(?string $accountId, string $text, ?string $character = null): bool
    {
        $named = $this->named[strtolower((string) $accountId)] ?? null;

        return $named instanceof Closure && $named($text, $character);
    }
}
