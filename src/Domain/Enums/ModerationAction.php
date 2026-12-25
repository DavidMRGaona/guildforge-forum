<?php

declare(strict_types=1);

namespace Modules\Forum\Domain\Enums;

/**
 * What moderation did, as the moderation log keeps it. The values are stored: never rename one.
 * `private_message_hidden` and `private_reports_resolved` belonged to the forum's own private
 * messages, which moved to the core: never reuse them (the log reads unknown values as text).
 */
enum ModerationAction: string
{
    case DiscussionPinned = 'discussion_pinned';
    case DiscussionUnpinned = 'discussion_unpinned';
    case DiscussionClosed = 'discussion_closed';
    case DiscussionReopened = 'discussion_reopened';
    case DiscussionHidden = 'discussion_hidden';
    case DiscussionShown = 'discussion_shown';
    case DiscussionRenamed = 'discussion_renamed';
    case DiscussionMoved = 'discussion_moved';
    case DiscussionDeleted = 'discussion_deleted';
    case DiscussionSplit = 'discussion_split';
    case DiscussionMerged = 'discussion_merged';
    case PostHidden = 'post_hidden';
    case PostShown = 'post_shown';
    case PostEdited = 'post_edited';
    case PostApproved = 'post_approved';
    case PostRejected = 'post_rejected';
    case PostEmptied = 'post_emptied';
    case ReportResolved = 'report_resolved';
    case UserSuspended = 'user_suspended';
    case SuspensionLifted = 'suspension_lifted';
    case TitleChanged = 'title_changed';
    case CharacterEdited = 'character_edited';
    case CharacterRetired = 'character_retired';
    case CharacterRestored = 'character_restored';
    case CharacterDeleted = 'character_deleted';

    /**
     * Whether it takes away something somebody wrote: it needs a reason, which its author reads (forum#222).
     */
    public function takesAway(): bool
    {
        return in_array($this, [self::DiscussionHidden, self::DiscussionDeleted, self::PostHidden, self::PostRejected, self::PostEmptied], true);
    }

    /**
     * What it undoes, when that was something its author was told.
     */
    public function undoes(): ?self
    {
        return match ($this) {
            self::DiscussionShown => self::DiscussionHidden,
            self::PostShown => self::PostHidden,
            default => null,
        };
    }
}
