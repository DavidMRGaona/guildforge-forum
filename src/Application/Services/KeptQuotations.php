<?php

declare(strict_types=1);

namespace Modules\Forum\Application\Services;

/**
 * The quotations a post already had, for an edit of it (forum#201). The quoted post may be gone or out
 * of its author's sight by now: a quotation that says the same as one of these stays without checking
 * it again. Each one answers once, so an edit cannot repeat it, and any other words are a new quotation.
 */
final class KeptQuotations
{
    /** @param array<int, array{postId: string, text: string}> $quotations as PostRenderer::quotationsIn() gives them */
    public function __construct(private array $quotations) {}

    /**
     * Whether the post already said this, taking it off the ones left.
     */
    public function take(string $postId, string $text): bool
    {
        foreach ($this->quotations as $index => $kept) {
            if (strcasecmp($kept['postId'], $postId) === 0 && QuotedWords::areTheSame($kept['text'], $text)) {
                unset($this->quotations[$index]);

                return true;
            }
        }

        return false;
    }
}
