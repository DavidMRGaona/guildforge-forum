<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\Persistence\Eloquent\Repositories;

use Modules\Forum\Domain\Entities\ModerationLogEntry;
use Modules\Forum\Domain\Enums\ModerationAction;
use Modules\Forum\Domain\Repositories\ModerationLogRepositoryInterface;
use Modules\Forum\Domain\ValueObjects\DiscussionId;
use Modules\Forum\Domain\ValueObjects\PostId;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\ModerationLogModel;

final class EloquentModerationLogRepository implements ModerationLogRepositoryInterface
{
    public function record(ModerationLogEntry $entry): void
    {
        ModerationLogModel::query()->create([
            'id' => $entry->id,
            'action' => $entry->action->value,
            'moderator_id' => $entry->moderatorId,
            'subject_user_id' => $entry->subjectUserId,
            'category_id' => $entry->categoryId,
            'discussion_id' => $entry->discussionId,
            'post_id' => $entry->postId,
            'reason' => $entry->reason,
            'details' => $entry->details === [] ? null : $entry->details,
            'created_at' => $entry->at,
        ]);
    }

    public function find(string $id): ?ModerationLogEntry
    {
        return $this->entry(ModerationLogModel::query()->find($id));
    }

    public function last(DiscussionId|PostId $about, ModerationAction ...$actions): ?ModerationLogEntry
    {
        return $this->entry(ModerationLogModel::query()
            ->where($about instanceof PostId ? 'post_id' : 'discussion_id', $about->value)
            ->whereIn('action', array_column($actions, 'value'))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first());
    }

    public function forgetReasonsOf(PostId $postId): void
    {
        ModerationLogModel::query()->where('post_id', $postId->value)->whereNotNull('reason')->update(['reason' => null]);
    }

    private function entry(?ModerationLogModel $row): ?ModerationLogEntry
    {
        // An action of a version since removed is nothing this one can tell
        $action = $row instanceof ModerationLogModel ? ModerationAction::tryFrom($row->action) : null;

        return ! $row instanceof ModerationLogModel || ! $action instanceof ModerationAction ? null : new ModerationLogEntry(
            id: $row->id,
            action: $action,
            moderatorId: $row->moderator_id,
            subjectUserId: $row->subject_user_id,
            categoryId: $row->category_id,
            discussionId: $row->discussion_id,
            postId: $row->post_id,
            reason: $row->reason,
            details: $row->details ?? [],
            at: $row->created_at,
        );
    }
}
