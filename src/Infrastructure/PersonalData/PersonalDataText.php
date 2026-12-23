<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\PersonalData;

use App\Application\Services\TimezoneServiceInterface;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * How the forum's sources write values: instants as ISO 8601 for the JSON file and in the display
 * zone for the readable page.
 */
final readonly class PersonalDataText
{
    public function __construct(
        private TimezoneServiceInterface $timezone,
    ) {}

    /**
     * An instant read without a model, as the storage zone keeps it.
     */
    public static function stored(mixed $value): ?CarbonImmutable
    {
        return is_string($value) && $value !== '' ? CarbonImmutable::parse($value) : null;
    }

    public function iso(?DateTimeInterface $instant): ?string
    {
        return $this->timezone->iso($instant);
    }

    public function when(?DateTimeInterface $instant): string
    {
        return $instant instanceof DateTimeInterface ? $this->timezone->format($instant) : $this->text(null);
    }

    public function text(?string $value): string
    {
        return $value === null || $value === '' ? __('forum::personal_data.values.none') : $value;
    }

    public function yesNo(bool $value): string
    {
        return __('forum::personal_data.values.'.($value ? 'yes' : 'no'));
    }

    /**
     * Adds a field to a list drawn as label => value, where two things may read the same.
     *
     * @param  array<string, string>  $fields
     */
    public static function add(array &$fields, string $label, string $value): void
    {
        $unique = $label;
        for ($copy = 2; array_key_exists($unique, $fields); $copy++) {
            $unique = "{$label} ({$copy})";
        }

        $fields[$unique] = $value;
    }
}
