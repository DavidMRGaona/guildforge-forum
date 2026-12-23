<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\PersonalData;

use Modules\Forum\Application\Content\DocumentSchema;
use Modules\Forum\Application\Content\Nodes\ImageNode;
use Modules\Forum\Application\Content\Nodes\PostQuoteNode;

/**
 * Takes what names a person out of a stored document (forum#184): in its text, also when the name
 * is split by formatting («Ana **Pérez**»), in the links that hold it and in the descriptions of
 * images and rolls. An image from an address that names them goes whole. Nothing else of the
 * document changes.
 */
final class NamesInDocuments
{
    /** The attributes somebody writes words in: an image's description, a roll and what it is for */
    private const array WRITTEN = ['alt' => 300, 'reason' => 200, 'expression' => 200];

    /**
     * @param  array<array-key, mixed>  $document
     * @return array<array-key, mixed>
     */
    public function redact(array $document, ErasedPerson $person): array
    {
        return $this->node($document, $person);
    }

    /**
     * The same, only inside the quotations of the person's posts: the rest is somebody else's.
     *
     * @param  array<array-key, mixed>  $document
     * @param  array<string, true>  $postIds  the person's posts, by id
     * @return array<array-key, mixed>
     */
    public function redactQuotesOf(array $document, ErasedPerson $person, array $postIds): array
    {
        if (($document['type'] ?? null) === (new PostQuoteNode)->name()) {
            $quoted = is_array($document['attrs'] ?? null) ? ($document['attrs']['postId'] ?? null) : null;
            if (is_string($quoted) && isset($postIds[strtolower($quoted)])) {
                return $this->node($document, $person);
            }
        }

        if (is_array($document['content'] ?? null)) {
            $document['content'] = array_map(
                fn (mixed $child): mixed => is_array($child) ? $this->redactQuotesOf($child, $person, $postIds) : $child,
                $document['content'],
            );
        }

        return $document;
    }

    /**
     * @param  array<array-key, mixed>  $node
     * @return array<array-key, mixed>
     */
    private function node(array $node, ErasedPerson $person): array
    {
        if (is_array($node['attrs'] ?? null)) {
            foreach (self::WRITTEN as $name => $max) {
                $written = $node['attrs'][$name] ?? null;
                if (is_string($written) && $person->namedIn($written) !== []) {
                    $node['attrs'][$name] = mb_substr($person->redact($written), 0, $max);
                }
            }
        }

        if (! is_array($node['content'] ?? null)) {
            return $node;
        }

        $content = [];
        $run = [];
        foreach ($node['content'] as $child) {
            if (is_array($child) && ($child['type'] ?? null) === DocumentSchema::TEXT && is_string($child['text'] ?? null)) {
                $run[] = $this->withoutNamingLinks($child, $person);

                continue;
            }

            array_push($content, ...$this->text($run, $person));
            $run = [];
            $content[] = match (true) {
                ! is_array($child) => $child,
                $this->isImageNaming($child, $person) => ['type' => 'paragraph', 'content' => [['type' => DocumentSchema::TEXT, 'text' => ErasedPerson::placeholder()]]],
                default => $this->node($child, $person),
            };
        }
        array_push($content, ...$this->text($run, $person));
        $node['content'] = $content;

        return $node;
    }

    /**
     * An image from another site keeps the address it came from, and readers see it.
     *
     * @param  array<array-key, mixed>  $node
     */
    private function isImageNaming(array $node, ErasedPerson $person): bool
    {
        $attributes = $node['attrs'] ?? null;

        return ($node['type'] ?? null) === (new ImageNode)->name() && is_array($attributes)
            && ($attributes['origin'] ?? null) === ImageNode::ORIGIN_EXTERNAL && is_string($attributes['src'] ?? null)
            && $person->isNamedInAddress($attributes['src']);
    }

    /**
     * Texts that follow one another, read as one.
     *
     * @param  list<array<array-key, mixed>>  $run
     * @return list<array<array-key, mixed>>
     */
    private function text(array $run, ErasedPerson $person): array
    {
        $texts = array_map(static fn (array $node): string => is_string($node['text'] ?? null) ? $node['text'] : '', $run);
        $named = $person->namedIn(implode('', $texts));
        if ($named === []) {
            return $run;
        }

        // From the last to the first, so the offsets before stay right
        foreach (array_reverse($named) as [$offset, $length]) {
            $start = 0;
            $lengths = array_map(strlen(...), $texts);
            foreach ($texts as $index => $text) {
                $from = max($offset, $start);
                $to = min($offset + $length, $start + $lengths[$index]);
                if ($from < $to) {
                    // The first piece says it was taken away; the rest just lose theirs
                    $texts[$index] = substr_replace($text, $from === $offset ? ErasedPerson::placeholder() : '', $from - $start, $to - $from);
                }
                $start += $lengths[$index];
            }
        }

        $kept = [];
        foreach ($run as $index => $node) {
            if ($texts[$index] !== '') {
                $kept[] = [...$node, 'text' => $texts[$index]];
            }
        }

        return $kept;
    }

    /**
     * A link to the person's address («mailto:…»), or that holds it or their name, goes; its text is
     * looked at like any other.
     *
     * @param  array<array-key, mixed>  $node
     * @return array<array-key, mixed>
     */
    private function withoutNamingLinks(array $node, ErasedPerson $person): array
    {
        if (! is_array($node['marks'] ?? null)) {
            return $node;
        }

        $marks = array_values(array_filter($node['marks'], static function (mixed $mark) use ($person): bool {
            $address = is_array($mark) && is_array($mark['attrs'] ?? null) ? ($mark['attrs']['href'] ?? null) : null;

            return ! is_string($address) || ! $person->isNamedInAddress($address);
        }));

        if (count($marks) === count($node['marks'])) {
            return $node;
        }

        unset($node['marks']);

        return $marks === [] ? $node : [...$node, 'marks' => $marks];
    }
}
