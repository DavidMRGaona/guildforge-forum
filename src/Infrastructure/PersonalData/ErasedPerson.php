<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\PersonalData;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Normalizer;
use SensitiveParameter;

/**
 * The person an erasure is about, and how their name and address are found in what they wrote.
 *
 * Only what can be nobody else's words is looked for: their address, and their account's name or
 * public name when it has two words or more. Whole words, whatever their capitals and accents. A
 * public name is only taken as it is written: «Sol» is a word like any other, and «El Lobo» two.
 * A web address that holds any of it goes whole: half of one leads nowhere.
 */
final readonly class ErasedPerson
{
    private const string WEB_ADDRESS = '~(?<![\p{L}\p{N}])(?:https?://|www\.)[^\s<>"]+~iu';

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
                $patterns[] = '/(?<![\p{L}\p{N}._%+-])'.preg_quote($email, '/').'(?![\p{L}\p{N}-]|\.[\p{L}\p{N}])/iu';
            }
        }

        $fullNames = [];
        $everyName = [];
        foreach ([$name, $publicName] as $index => $candidate) {
            $words = preg_split('/\s+/u', trim((string) $candidate), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if ($words !== []) {
                $everyName[] = self::plain(implode(' ', $words));
            }
            if (count($words) > 1) {
                $written = array_map(static fn (string $word): string => $index === 0 ? self::anyAccent($word) : preg_quote($word, '/'), $words);
                $patterns[] = '/(?<![\p{L}\p{N}])'.implode('\s+', $written).'(?![\p{L}\p{N}\p{M}])/'.($index === 0 ? 'iu' : 'u');
                $fullNames[] = self::plain(implode(' ', $words));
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
        $found = $this->webAddressesIn($text);
        foreach ($this->patterns as $pattern) {
            if (preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE) > 0) {
                foreach ($matches[0] as [$match, $offset]) {
                    $found[] = [$offset, strlen($match)];
                }
            }
        }
        // The longest of the ones that start together
        usort($found, static fn (array $a, array $b): int => [$a[0], $b[1]] <=> [$b[0], $a[1]]);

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
        return in_array(self::plain(trim((string) preg_replace('/\s+/u', ' ', $name))), $evenOneWord ? $this->everyName : $this->fullNames, true);
    }

    /**
     * The web addresses that name the person, encoded or not.
     *
     * @return list<array{int, int}> offset and length in bytes
     */
    private function webAddressesIn(string $text): array
    {
        if ($this->patterns === [] || preg_match_all(self::WEB_ADDRESS, $text, $matches, PREG_OFFSET_CAPTURE) < 1) {
            return [];
        }

        $found = [];
        foreach ($matches[0] as [$address, $offset]) {
            $address = rtrim($address, '.,;:!?)]}\'');
            foreach ([$address, rawurldecode($address), urldecode($address)] as $read) {
                if (array_any($this->patterns, static fn (string $pattern): bool => preg_match($pattern, $read) === 1)) {
                    $found[] = [$offset, strlen($address)];

                    break;
                }
            }
        }

        return $found;
    }

    /** A pattern for the word whatever accents it is written with, as one letter or with the mark apart */
    private static function anyAccent(string $word): string
    {
        static $accented = null;
        if ($accented === null) {
            $accented = [];
            foreach ([...range(0xC0, 0x24F), ...range(0x1E00, 0x1EFF)] as $code) {
                $letter = mb_chr($code);
                $plain = self::plain($letter);
                if (preg_match('/^[a-z]$/', $plain) === 1) {
                    $accented[$plain] = ($accented[$plain] ?? '').$letter;
                }
            }
        }

        $pattern = '';
        foreach (mb_str_split(self::plain($word)) as $letter) {
            $pattern .= isset($accented[$letter]) ? '['.$letter.$accented[$letter].']\p{M}*+' : preg_quote($letter, '/').'\p{M}*+';
        }

        return $pattern;
    }

    /** In lower case and without accents */
    private static function plain(string $text): string
    {
        $apart = Normalizer::normalize($text, Normalizer::FORM_D);

        return mb_strtolower((string) preg_replace('/\p{M}+/u', '', is_string($apart) ? $apart : $text));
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
