<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\PersonalData;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use App\Domain\Privacy\ValueObjects\RetentionPeriod;
use DateTimeInterface;

/**
 * Until when each thing moderation did is kept (forum#219), told in the person's copy. With the site's
 * period switched off there is no day, and while it cannot be read it says that: never a day made up.
 */
final readonly class ModerationKept
{
    public const string SUSPENDED = 'suspended';

    public const string HIDDEN = 'hidden';

    private const string UNTIL = 'until';

    private const string NO_END = 'no_end';

    private const string UNKNOWN = 'unknown';

    public function __construct(
        private RetentionPolicyInterface $retention,
        private TimezoneServiceInterface $timezone,
    ) {}

    /** The period now: read once for each copy */
    public function period(): RetentionPeriod|string
    {
        try {
            return $this->retention->period(RetentionPeriodKey::InternalLogs) ?? self::NO_END;
        } catch (RetentionPolicyUnavailableException) {
            return self::UNKNOWN;
        }
    }

    /**
     * @param  self::SUSPENDED|self::HIDDEN|null  $while  why it stays whatever its age
     * @return array{kept: string, kept_until: string|null, text: string}
     */
    public function since(DateTimeInterface $since, RetentionPeriod|string $period, ?string $while = null): array
    {
        $kept = $period instanceof RetentionPeriod ? $while ?? self::UNTIL : $period;
        // While a suspension is in force nothing counts yet
        $day = $period instanceof RetentionPeriod && $while !== self::SUSPENDED ? $period->after($this->timezone->toDisplay($since)) : null;

        return [
            'kept' => $kept,
            'kept_until' => $day?->format('Y-m-d'),
            'text' => __('forum::personal_data.moderation.kept.'.$kept, [
                'day' => $day?->format('d/m/Y') ?? '',
                'period' => $this->length($period),
            ]),
        ];
    }

    /** How long reports are kept, said in general: a day for one of them would tell that it is settled */
    public function reports(): string
    {
        $period = $this->period();

        return __('forum::personal_data.reports.kept.'.($period instanceof RetentionPeriod ? self::UNTIL : $period), [
            'period' => $this->length($period),
        ]);
    }

    private function length(RetentionPeriod|string $period): string
    {
        return $period instanceof RetentionPeriod
            ? trans_choice('forum::personal_data.period.'.$period->unit->value, $period->amount, ['count' => $period->amount])
            : '';
    }
}
