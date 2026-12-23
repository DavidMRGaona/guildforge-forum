<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\PersonalData;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Normalizer;
use RuntimeException;
use SensitiveParameter;

/**
 * The person an erasure is about, and how their name and address are found in what they wrote.
 *
 * Only what can be nobody else's words is looked for: their address, and their account's name or
 * public name when it has two words or more. Whole words, whatever their capitals and accents. A
 * public name is only taken as it is written, and so is an account's name used in public too:
 * «Sol» is a word like any other, and «El Lobo» two.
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
        // An account named as it is seen in public may be named with ordinary words
        $asWritten = $name !== null && $publicName !== null && $this->plain($this->tidy($name)) === $this->plain($this->tidy($publicName));
        foreach ([$name, $publicName] as $index => $candidate) {
            $exact = $asWritten || $index === 1;
            $words = preg_split('/\s+/u', trim((string) $candidate), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if ($words !== []) {
                $everyName[] = $this->plain(implode(' ', $words));
            }
            if (count($words) > 1) {
                $flags = $exact ? 'u' : 'iu';
                $asItIs = $this->wholeWords(array_map(static fn (string $word): string => preg_quote($word, '/'), $words), $flags);
                $anyAccent = $exact ? $asItIs : $this->wholeWords(array_map($this->anyAccent(...), $words), $flags);
                // Every accent of a name of some 200 letters does not fit in a pattern: then as it is written
                $patterns[] = @preg_match($anyAccent, '') === false ? $asItIs : $anyAccent;
                $fullNames[] = $this->plain(implode(' ', $words));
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
            foreach ($this->all($pattern, $text) as [$match, $offset]) {
                $found[] = [$offset, strlen($match)];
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
        return in_array($this->plain($this->tidy($name)), $evenOneWord ? $this->everyName : $this->fullNames, true);
    }

    /**
     * The web addresses that name the person, encoded or not.
     *
     * @return list<array{int, int}> offset and length in bytes
     */
    private function webAddressesIn(string $text): array
    {
        if ($this->patterns === []) {
            return [];
        }

        $found = [];
        foreach ($this->all(self::WEB_ADDRESS, $text) as [$address, $offset]) {
            $address = rtrim($address, '.,;:!?)]}\'');
            if ($this->isNamedInAddress($address)) {
                $found[] = [$offset, strlen($address)];
            }
        }

        return $found;
    }

    /**
     * Whether an address (a link's, an image's) names the person, encoded or not. In doubt it does:
     * one that cannot be read is worth less than what it may tell.
     */
    public function isNamedInAddress(string $address): bool
    {
        foreach ([$address, rawurldecode($address), urldecode($address)] as $read) {
            // Encoded by an old page: a lone %E9 is an «é»
            $read = mb_check_encoding($read, 'UTF-8') ? $read : mb_convert_encoding($read, 'UTF-8', 'ISO-8859-1');
            foreach ($this->patterns as $pattern) {
                if (preg_match($pattern, $read) !== 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Every match of a pattern, with where it starts. A search that cannot be made stops the
     * erasure, which is tried again: never taken for a text that names nobody.
     *
     * @return list<array{string, int}>
     */
    private function all(string $pattern, string $text): array
    {
        if (preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE) === false) {
            throw new RuntimeException('A text of the forum could not be searched for what names the person.');
        }

        return $matches[0];
    }

    private function tidy(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * @param  list<string>  $words  a pattern each
     */
    private function wholeWords(array $words, string $flags): string
    {
        return '/(?<![\p{L}\p{N}])'.implode('\s+', $words).'(?![\p{L}\p{N}\p{M}])/'.$flags;
    }

    /** A pattern for the word whatever accents it is written with, as one letter or with the mark apart */
    private function anyAccent(string $word): string
    {
        static $accented = null;
        if ($accented === null) {
            $accented = [];
            foreach ([...range(0xC0, 0x24F), ...range(0x1E00, 0x1EFF)] as $code) {
                $letter = mb_chr($code);
                $plain = $this->plain($letter);
                if (preg_match('/^[a-z]$/', $plain) === 1) {
                    $accented[$plain] = ($accented[$plain] ?? '').$letter;
                }
            }
        }

        $pattern = '';
        foreach (mb_str_split($this->plain($word)) as $letter) {
            $pattern .= isset($accented[$letter]) ? '['.$letter.$accented[$letter].']\p{M}*+' : preg_quote($letter, '/').'\p{M}*+';
        }

        return $pattern;
    }

    /** In lower case and without accents */
    private function plain(string $text): string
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
