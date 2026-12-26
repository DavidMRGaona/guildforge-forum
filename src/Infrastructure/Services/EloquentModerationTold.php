<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\Services;

use App\Application\Services\TimezoneServiceInterface;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Forum\Application\Contracts\ModerationToldInterface;
use Modules\Forum\Domain\Entities\ModerationLogEntry;
use Modules\Forum\Domain\Enums\ModerationAction;

final readonly class EloquentModerationTold implements ModerationToldInterface
{
    private const string TABLE = 'forum_moderation_told';

    public function __construct(
        private TimezoneServiceInterface $timezone,
    ) {}

    public function remember(string $entryId, string $accountId): void
    {
        DB::table(self::TABLE)->insertOrIgnore([
            'entry_id' => $entryId,
            'user_id' => strtolower($accountId),
            'created_at' => $this->timezone->toStorage(CarbonImmutable::now()),
        ]);
    }

    public function believeHidden(ModerationLogEntry $shown): array
    {
        $hidden = $shown->action->undoes();
        $column = $hidden === ModerationAction::PostHidden ? 'post_id' : 'discussion_id';
        $about = $hidden === ModerationAction::PostHidden ? $shown->postId : $shown->discussionId;
        if (! $hidden instanceof ModerationAction || $about === null) {
            return [];
        }

        $last = DB::table(self::TABLE.' as told')
            ->join('forum_moderation_log as log', 'log.id', '=', 'told.entry_id')
            ->where('log.'.$column, $about)
            ->whereIn('log.action', [$hidden->value, $shown->action->value])
            ->orderBy('log.created_at')
            ->orderBy('log.id')
            // The last one of each person stays
            ->pluck('log.action', 'told.user_id')
            ->all();

        return array_map(static fn (int|string $id): string => strtolower((string) $id), array_keys($last, $hidden->value, true));
    }
}
