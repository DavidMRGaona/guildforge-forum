<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\Jobs;

use App\Application\Mail\Services\MailPreferenceServiceInterface;
use App\Domain\Mail\Enums\MailDelivery;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Notification;
use Modules\Forum\Application\Contracts\DiscussionReadsInterface;
use Modules\Forum\Application\Contracts\FollowsInterface;
use Modules\Forum\Application\Services\PostNoticePlanner;
use Modules\Forum\Domain\Entities\Discussion;
use Modules\Forum\Domain\Entities\Post;
use Modules\Forum\Domain\Enums\PostNoticeKind;
use Modules\Forum\Domain\Repositories\DiscussionRepositoryInterface;
use Modules\Forum\Domain\Repositories\PostRepositoryInterface;
use Modules\Forum\Domain\ValueObjects\DiscussionId;
use Modules\Forum\Domain\ValueObjects\PostId;
use Modules\Forum\Domain\ValueObjects\PostNumber;
use Modules\Forum\Notifications\ForumMailCategories;
use Modules\Forum\Notifications\ReplyPostedNotification;

/**
 * The daily digest has one line per discussion until the person reads it again, claimed by the first
 * reply (FollowsInterface::claimReplyMail()). When that post is withdrawn its line goes, and with the
 * claim kept nobody would hear of the replies it stood for, nor of any other until they read the
 * discussion. So the claim is let go of, and the next reply they have not read takes the line (forum#197).
 *
 * Only for who gets replies in the digest: a mail sent at once was read or not, but it did arrive, and
 * another would repeat it. After the commit and in the queue, never holding the discussion.
 */
final class ReopenDigestLinesJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public const int MAX_POSTS = 500;

    /** How many replies after the withdrawn one are looked at. Past them, the next one published takes the line */
    private const int LOOK_AHEAD = 100;

    public int $tries = 3;

    /**
     * @param  list<string>  $postIds
     */
    public function __construct(
        public readonly array $postIds,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 300];
    }

    public function handle(PostRepositoryInterface $posts, DiscussionRepositoryInterface $discussions, FollowsInterface $follows, DiscussionReadsInterface $reads, PostNoticePlanner $planner, MailPreferenceServiceInterface $preferences): void
    {
        $numbers = [];
        foreach ($posts->findMany(array_map(PostId::fromString(...), $this->postIds)) as $post) {
            if ($post->number() instanceof PostNumber) {
                $numbers[$post->discussionId()->value][] = $post->number()->value;
            }
        }

        foreach ($numbers as $discussionId => $withdrawn) {
            $discussion = $discussions->find(DiscussionId::fromString($discussionId));
            if (! $discussion instanceof Discussion) {
                continue;
            }

            $claims = $follows->replyMailsFor($discussion->id(), $withdrawn);
            $people = $claims === [] ? [] : UserModel::query()->whereKey(array_keys($claims))->get()
                ->filter(fn (UserModel $user): bool => $this->getsDigest($user, $preferences))
                ->all();
            if ($people === []) {
                continue;
            }

            $from = min(array_map(fn (UserModel $user): int => $claims[$this->idOf($user)], $people)) + 1;
            $next = $discussion->isHidden() ? [] : $this->repliesFrom($from, $discussion, $posts, $planner);
            foreach ($people as $user) {
                $id = $this->idOf($user);
                $follows->releaseReplyMail($id, $discussion->id(), $claims[$id]);

                $after = max($claims[$id], $reads->readThrough($id, $discussion->id(), $discussion->categoryId()));
                $reply = array_find($next, static fn (array $reply): bool => $reply['number'] > $after && isset($reply['told'][$id]));
                if ($reply !== null) {
                    // Only the mail, which the digest holds: the bell already said it
                    Notification::sendNow($user, new ReplyPostedNotification($reply['id']), ['mail']);
                }
            }
        }
    }

    /**
     * The replies readers see from a number on, and who heard of each as a follower (not as somebody it mentions).
     *
     * @return list<array{id: string, number: int, told: array<string, PostNoticeKind>}>
     */
    private function repliesFrom(int $number, Discussion $discussion, PostRepositoryInterface $posts, PostNoticePlanner $planner): array
    {
        return array_map(static fn (Post $post): array => [
            'id' => $post->id()->value,
            'number' => (int) $post->number()?->value,
            'told' => array_filter($planner->plan($post, $discussion), static fn (PostNoticeKind $kind): bool => $kind === PostNoticeKind::Reply),
        ], array_values(array_filter(
            $posts->numberedFrom($discussion->id(), new PostNumber($number), self::LOOK_AHEAD),
            static fn (Post $post): bool => $post->isVisible(),
        )));
    }

    private function getsDigest(UserModel $user, MailPreferenceServiceInterface $preferences): bool
    {
        foreach ($preferences->sectionsFor($user) as $section) {
            foreach ($section->categories as $category) {
                if ($category->key === ForumMailCategories::REPLIES) {
                    return $category->delivery === MailDelivery::Digest->value;
                }
            }
        }

        return false;
    }

    private function idOf(UserModel $user): string
    {
        return strtolower((string) $user->getKey());
    }
}
