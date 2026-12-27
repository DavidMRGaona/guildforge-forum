<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\PersonalData;

use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\PostModel;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\PostRevisionModel;

/**
 * What a post, or an earlier version of one, says without what names the person, worked out from what it
 * said when it was read.
 */
final readonly class RewrittenText
{
    /**
     * @param  string  $readAs  the fingerprint of what it was worked out from
     * @param  string|null  $body  its document, as stored; null when it does not change
     * @param  string|null  $plainText  null when the row stays as it is
     */
    public function __construct(
        private string $readAs,
        public ?string $body,
        public ?string $plainText,
    ) {}

    /**
     * The same row, with what it will say.
     */
    public function saying(?string $body, string $plainText): self
    {
        return new self($this->readAs, $body, $plainText);
    }

    public function size(): int
    {
        return strlen($this->body ?? '') + strlen($this->plainText ?? '');
    }

    /** Whether it says something else than it did, or its names are other ones */
    public function isWritten(): bool
    {
        return $this->plainText !== null;
    }

    /**
     * Whether the row says now what it said then. Its plain text too: it changes on its own when a roll is
     * revealed, or when somebody else it mentions is erased.
     */
    public function isOf(PostModel|PostRevisionModel $row): bool
    {
        return $this->readAs === self::fingerprint($row);
    }

    public static function fingerprint(PostModel|PostRevisionModel $row): string
    {
        return hash('xxh128', json_encode([$row->getRawOriginal('body'), $row->getRawOriginal('plain_text')], JSON_THROW_ON_ERROR));
    }
}
