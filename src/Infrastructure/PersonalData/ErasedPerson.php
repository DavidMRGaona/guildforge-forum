<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\PersonalData;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use SensitiveParameter;

/**
 * The person an erasure is about, and how their name and address are found in what they wrote.
 *
 * Only what can be nobody else's words is looked for: their address, and their account's name or
 * public name when it has two words or more. A public name of one word («Sol») is a word like any
 * other, and a public name is only taken as it is written.
 */
final readonly class ErasedPerson
{
    /** @var list<string> */
    private array $patterns;

    /** @var list<string> */
    private array $fullNames;

    /** @var list<string> */
    private array $everyName;

    /**
     * @param  string  $anonymousName  what takes the place of the person's name
     * @param  string|null  $anonymizedAt  as stored; null while the account is still theirs
     * @param  list<string>  $emails
     */
    public function __construct(
        public string $userId,
        public string $anonymousName,
        public ?string $anonymizedAt,
        #[SensitiveParameter] array $emails,
        #[SensitiveParameter] ?string $name,
        #[SensitiveParameter] ?string $publicName,
    ) {
        $patterns = [];
        foreach ($emails as $email) {
            $email = trim($email);
            if ($email !== '') {
                $patterns[] = '/(?<![\p{L}\p{N}._%+-])'.preg_quote($email, '/').'(?![\p{L}\p{N}-])/iu';
            }
        }

        $fullNames = [];
        $everyName = [];
        foreach ([[$name, 'iu'], [$publicName, 'u']] as [$candidate, $flags]) {
            $words = preg_split('/\s+/u', trim((string) $candidate), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if ($words !== []) {
                $everyName[] = mb_strtolower(implode(' ', $words));
            }
            if (count($words) > 1) {
                $patterns[] = '/(?<![\p{L}\p{N}])'.implode('\s+', array_map(static fn (string $word): string => preg_quote($word, '/'), $words)).'(?![\p{L}\p{N}])/'.$flags;
                $fullNames[] = mb_strtolower(implode(' ', $words));
            }
        }

        $this->patterns = $patterns;
        $this->fullNames = $fullNames;
        $this->everyName = $everyName;
    }

    /** Whether there is anything to look for: nothing is left to tell once the account is anonymized */
    public function isKnown(): bool
    {
        return $this->patterns !== [];
    }

    /**
     * Where the text names the person.
     *
     * @return list<array{int, int}> offset and length in bytes, in order and apart from each other
     */
    public function namedIn(string $text): array
    {
        $found = [];
        foreach ($this->patterns as $pattern) {
            if (preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE) > 0) {
                foreach ($matches[0] as [$match, $offset]) {
                    $found[] = [$offset, strlen($match)];
                }
            }
        }
        sort($found);

        $apart = [];
        $end = -1;
        foreach ($found as [$offset, $length]) {
            if ($offset >= $end) {
                $apart[] = [$offset, $length];
                $end = $offset + $length;
            }
        }

        return $apart;
    }

    /**
     * The text without what names the person.
     */
    public function redact(string $text): string
    {
        foreach (array_reverse($this->namedIn($text)) as [$offset, $length]) {
            $text = substr_replace($text, self::placeholder(), $offset, $length);
        }

        return $text;
    }

    /**
     * Whether a name (a character's, the author of an embedded post) is the person's own.
     *
     * @param  bool  $evenOneWord  where a public name of one word can only be theirs
     */
    public function isCalled(string $name, bool $evenOneWord = false): bool
    {
        return in_array(mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name))), $evenOneWord ? $this->everyName : $this->fullNames, true);
    }

    public static function placeholder(): string
    {
        return __('forum::personal_data.removed');
    }

    /**
     * Leaves out what was written about the account once it was anonymized already: it says
     * nothing about the person, and moderation may still need it.
     *
     * @template TBuilder of Builder|EloquentBuilder<*>
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public function until(Builder|EloquentBuilder $query, string $column): Builder|EloquentBuilder
    {
        return $this->anonymizedAt === null ? $query : $query->where($column, '<=', $this->anonymizedAt);
    }
}
