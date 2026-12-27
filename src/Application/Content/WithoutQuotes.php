<?php

declare(strict_types=1);

namespace Modules\Forum\Application\Content;

use Modules\Forum\Application\Content\Nodes\PostQuoteNode;

/**
 * A document without the posts it quotes: what its author wrote, never somebody else's words.
 */
final class WithoutQuotes
{
    /**
     * @param  array<array-key, mixed>  $node
     * @return array<array-key, mixed>
     */
    public static function of(array $node): array
    {
        if (! is_array($node['content'] ?? null)) {
            return $node;
        }

        $quote = (new PostQuoteNode)->name();
        $node['content'] = array_values(array_map(
            self::of(...),
            array_filter($node['content'], static fn (mixed $child): bool => is_array($child) && ($child['type'] ?? null) !== $quote),
        ));

        return $node;
    }
}
