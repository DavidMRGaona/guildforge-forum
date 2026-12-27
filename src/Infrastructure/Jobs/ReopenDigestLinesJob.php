<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\Jobs;

use App\Application\Mail\Services\MailDigestServiceInterface;
use App\Application\Mail\Services\MailPreferenceServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Mail\Enums\MailDelivery;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Modules\Forum\Application\Contracts\AccountHoldsInterface;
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
 * The same when the line went because of what it said, not of its post: that post has a new one.
 *
 * Only for who gets replies in the digest, and only while the line had not gone out yet: a mail that did
 * arrive, at once or in a digest, is not repeated. Nor is a line written again since: tried again, or with
 * two of these jobs for one post, each line is told from the forgotten one by when it was left (forum#202).
 * After the commit and in the queue, never holding the discussion.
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
        public readonly CarbonImmutable $withdrawnAt,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 300];
    }

    public function handle(PostRepositoryInterface $posts, DiscussionRepositoryInterface $discussions, FollowsInterface $follows, DiscussionReadsInterface $reads, PostNoticePlanner $planner, MailPreferenceServiceInterface $preferences, AccountHoldsInterface $accounts, MailDigestServiceInterface $digest, TimezoneServiceInterface $timezone): void
    {
        $lastDigest = $this->lastDigest($digest, $timezone);
        $numbers = [];
        foreach ($posts->findMany(array_map(PostId::fromString(...), $this->postIds)) as $post) {
            // Its line was left after it was published, by the time the queue took: the claim says when
            if ($post->number() instanceof PostNumber && $post->publishedAt() >= $lastDigest->modify('-1 day')) {
                $numbers[$post->discussionId()->value][] = $post->number()->value;
            }
        }

        foreach ($numbers as $discussionId => $withdrawn) {
            $discussion = $discussions->find(DiscussionId::fromString($discussionId));
            if (! $discussion instanceof Discussion) {
                continue;
            }

            $claims = $follows->digestLinesFor($discussion->id(), $withdrawn, $lastDigest, $this->withdrawnAt);
            $people = $claims === [] ? [] : UserModel::query()->whereKey(array_keys($claims))->get()
                ->filter(fn (UserModel $user): bool => $this->getsDigest($user, $preferences))
                ->all();
            if ($people === []) {
                continue;
            }

            // From the post itself: still seen (its author was erased, a title changed), it has a line again
            $from = min(array_map(fn (UserModel $user): int => $claims[$this->idOf($user)], $people));
            $next = $discussion->isHidden() ? [] : $this->repliesFrom($from, $discussion, $posts, $planner);
            foreach ($people as $user) {
                $id = $this->idOf($user);
                $after = max($claims[$id] - 1, $reads->readThrough($id, $discussion->id(), $discussion->categoryId()));
                $unread = array_find($next, static fn (array $reply): bool => $reply['number'] > $after && isset($reply['told'][$id]));

                // The claim let go of and the line stored together, or neither: tried again, the person is still found
                DB::transaction(function () use ($unread, $user, $id, $discussion, $claims, $follows, $accounts): void {
                    // Accounts before anything else, as every writer does. Erased meanwhile, the core would
                    // drop the line with the claim already spent
                    $accounts->hold([$unread['authorId'] ?? null]);
                    if ($follows->releaseDigestLine($id, $discussion->id(), $claims[$id], $this->withdrawnAt) && $unread !== null) {
                        // Only the mail, which the digest holds: the bell already said it
                        Notification::sendNow($user, new ReplyPostedNotification($unread['id']), ['mail']);
                    }
                });
            }
        }
    }

    /**
     * When the last digest went out before the posts were withdrawn. The line of an earlier post was in it
     * already, and there is nothing to give back: however old, the claim may still be that post's.
     */
    private function lastDigest(MailDigestServiceInterface $digest, TimezoneServiceInterface $timezone): DateTimeImmutable
    {
        $day = CarbonImmutable::instance($timezone->toDisplay($this->withdrawnAt));
        $today = $timezone->fromDisplayWallTime($day->format('Y-m-d').' '.$digest->time());

        return $today > $this->withdrawnAt
            ? $timezone->fromDisplayWallTime($day->subDay()->format('Y-m-d').' '.$digest->time())
            : $today;
    }

    /**
     * The replies readers see from a number on, and who heard of each as a follower (not as somebody it mentions).
     *
     * @return list<array{id: string, authorId: string|null, number: int, told: array<string, PostNoticeKind>}>
     */
    private function repliesFrom(int $number, Discussion $discussion, PostRepositoryInterface $posts, PostNoticePlanner $planner): array
    {
        return array_map(static fn (Post $post): array => [
            'id' => $post->id()->value,
            'authorId' => $post->authorId(),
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
