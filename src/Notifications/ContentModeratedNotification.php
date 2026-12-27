<?php

declare(strict_types=1);

namespace Modules\Forum\Notifications;

use App\Application\Mail\Contracts\HasMailCategory;
use App\Application\SiteNotifications\Contracts\HasSiteNotification;
use App\Application\SiteNotifications\DTOs\SiteNotificationDTO;
use App\Domain\PersonalData\ValueObjects\PersonReference;
use App\Notifications\Support\LiteralMailLine;
use Closure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;
use LogicException;
use Modules\Forum\Application\DTOs\ModerationDecisionDTO;
use Modules\Forum\Application\Services\ForumVisibility;
use Modules\Forum\Application\Services\ModerationDecisions;

/**
 * «La moderación ha ocultado tu mensaje en "La tumba"», with the reason and how to ask for it to be looked at
 * again, or that it shows again (forum#222), on the site and by mail. Whoever only wrote in a discussion that
 * goes whole is told so, never the reason: it was written for whoever started it. Only the id of the entry of the
 * moderation log waits in the queue: everything is read when it is delivered, and nothing is said when it is
 * no longer true. Never who decided it, who reported it nor what the post said.
 */
final class ContentModeratedNotification extends Notification implements HasMailCategory, HasSiteNotification, ShouldQueue
{
    use Queueable;

    /** A title may take the whole line of the bell */
    private const int BELL_TITLE = 80;

    /** @var array<string, ModerationDecisionDTO|null> by person, read once per delivery */
    private array $decisions = [];

    public function __construct(
        public readonly string $entryId,
    ) {
        $this->afterCommit();
    }

    public function mailCategory(): string
    {
        return ForumMailCategories::SUSPENSIONS;
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail', HasSiteNotification::CHANNEL];
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        // Whoever may not see a forum in preview hears nothing from it
        return app(ForumVisibility::class)->isVisibleTo($notifiable) && $this->decision($notifiable) instanceof ModerationDecisionDTO;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $decision = $this->decision($notifiable);
        if (! $decision instanceof ModerationDecisionDTO) {
            throw new LogicException('A moderation notice with nothing to tell was about to be mailed: shouldSend() is asked first.');
        }

        $mail = (new MailMessage)
            ->subject($decision->sentence((string) $decision->discussion))
            ->greeting(__('forum::messages.notices.mail.greeting'))
            ->line(LiteralMailLine::of(static fn (Closure $literal): string => $decision->sentence($literal((string) $decision->discussion)).'.'));

        if ($decision->reason !== null) {
            $mail->line(LiteralMailLine::translated('forum::messages.notices.moderated.reason', ['reason' => $decision->reason]));
        }
        if (! $decision->isGivenBack) {
            $address = app(ModerationDecisions::class)->reviewAddress();
            $mail->line($address === null ? __($this->contactKey($decision)) : LiteralMailLine::translated($this->contactKey($decision).'_at', ['email' => $address]));
        }

        return $mail->action(__('forum::messages.notices.moderated.'.($decision->leadsToDiscussion ? 'open_discussion' : 'open_forum')), $decision->url);
    }

    public function toSiteNotification(object $notifiable): ?SiteNotificationDTO
    {
        $decision = $this->decision($notifiable);
        if (! $decision instanceof ModerationDecisionDTO) {
            return null;
        }

        return new SiteNotificationDTO(
            title: $decision->sentence(Str::limit((string) $decision->discussion, self::BELL_TITLE, '…')),
            url: $decision->path,
            body: $this->bellBody($decision),
            icon: $decision->isGivenBack ? 'circle-check' : 'ban',
            // It is about somebody (their title, or a reason): it goes with their account, with the post
            // once it is emptied for good, or with the title once a name is taken out of it (forum#231)
            namedPeople: [
                PersonReference::account($decision->aboutId),
                ...($decision->postId === null ? [] : [PersonReference::of(ModerationDecisionDTO::POST, $decision->postId)]),
                ...($decision->title?->namedPeople() ?? []),
            ],
        );
    }

    /**
     * The bell keeps fewer characters than a reason may have: the reason is cut (the mail has it whole),
     * never how to ask for the decision to be looked at again.
     */
    private function bellBody(ModerationDecisionDTO $decision): ?string
    {
        if ($decision->isGivenBack) {
            return null;
        }

        $address = app(ModerationDecisions::class)->reviewAddress();
        $contact = (string) ($address === null ? __($this->contactKey($decision)) : __($this->contactKey($decision).'_at', ['email' => $address]));
        if ($decision->reason === null) {
            return $contact;
        }

        $reason = static fn (string $text): string => __('forum::messages.notices.moderated.reason', ['reason' => $text]);
        $room = SiteNotificationDTO::BODY_MAX_LENGTH - mb_strlen($contact) - mb_strlen($reason('')) - 2;
        $text = Str::squish($decision->reason);
        // Another sentence follows it on the same line
        if (preg_match('/[.!?…]$/u', $text) !== 1) {
            $text .= '.';
        }

        return $reason(mb_strlen($text) > $room ? rtrim(mb_substr($text, 0, max(0, $room - 1))).'…' : $text).' '.$contact;
    }

    /**
     * How to ask for a review, or, for whoever only wrote in the discussion, that it is not about their post
     * and where to ask. With an address, the key ends in `_at`.
     */
    private function contactKey(ModerationDecisionDTO $decision): string
    {
        return 'forum::messages.notices.moderated.'.($decision->isOwn ? 'review' : 'whole_discussion');
    }

    /**
     * Read once per delivery: what shouldSend() said yes to is what goes out, even when it is undone in
     * between, never a mail with nothing in it. Nothing is read before it waits in the queue.
     */
    private function decision(object $notifiable): ?ModerationDecisionDTO
    {
        $key = spl_object_id($notifiable).':'.(method_exists($notifiable, 'getKey') ? (string) $notifiable->getKey() : '');
        if (! array_key_exists($key, $this->decisions)) {
            $this->decisions[$key] = app(ModerationDecisions::class)->for($notifiable, $this->entryId);
        }

        return $this->decisions[$key];
    }
}
