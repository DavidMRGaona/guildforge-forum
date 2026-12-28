<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\PersonalData;

/**
 * How much text one erasure may still keep prepared. The same one for every list it prepares, so what the first
 * takes is not there for the next, and memory has one limit whatever the lists (forum#240).
 */
final class PreparedRoom
{
    public function __construct(
        private int $bytesLeft,
    ) {}

    public function take(int $bytes): void
    {
        $this->bytesLeft -= $bytes;
    }

    public function isFull(): bool
    {
        return $this->bytesLeft <= 0;
    }
}
