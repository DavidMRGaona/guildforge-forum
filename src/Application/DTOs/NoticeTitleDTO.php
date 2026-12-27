<?php

declare(strict_types=1);

namespace Modules\Forum\Application\DTOs;

use App\Domain\PersonalData\ValueObjects\PersonReference;
use Modules\Forum\Domain\Entities\Discussion;

/**
 * A discussion whose title is written in a notice, and whoever that title names: its own author.
 */
final readonly class NoticeTitleDTO
{
    public function __construct(
        public Discussion $discussion,
        public bool $namesAuthor,
    ) {}

    /**
     * What a notice that shows the title is found by when it has to be forgotten. The discussion, for when
     * somebody's name is taken out of its title; and its author when it names them now, for when it has
     * another title or is gone by then, and so that the core waits for an erasure under way.
     *
     * @return list<PersonReference>
     */
    public function namedPeople(): array
    {
        return [
            PersonReference::of(PostNoticeDTO::TITLE, $this->discussion->id()->value),
            ...($this->namesAuthor ? [PersonReference::account($this->discussion->authorId())] : []),
        ];
    }
}
