<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\Jobs;

use App\Application\Mail\Services\MailDigestServiceInterface;
use App\Application\Mail\Services\MailPreferenceServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Mail\Enums\MailDelivery;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Carbon\CarbonImmutable;
use Closure;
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
 *
 * Only for who gets replies in the digest, and only while the line had not gone out yet: a mail that did
 * arrive, at once or in a digest, is not repeated. After the commit and in the queue, never holding the discussion.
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
            if ($post->number() instanceof PostNumber && $post->publishedAt() >= $lastDigest) {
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
                $after = max($claims[$id], $reads->readThrough($id, $discussion->id(), $discussion->categoryId()));
                $unread = array_filter($next, static fn (array $reply): bool => $reply['number'] > $after && isset($reply['told'][$id]));
                $release = static fn () => $follows->releaseReplyMail($id, $discussion->id(), $claims[$id]);

                if (! array_any($unread, fn (array $reply): bool => $this->give($reply, $user, $release, $accounts))) {
                    $release();
                }
            }
        }
    }

    /**
     * The claim let go of and the line stored together, or neither: tried again, the person is still found.
     *
     * @param  array{id: string, authorId: string|null, number: int, told: array<string, PostNoticeKind>}  $reply
     * @param  Closure(): void  $release
     * @return bool false for a reply of an erased account, whose line the core would not keep
     */
    private function give(array $reply, UserModel $user, Closure $release, AccountHoldsInterface $accounts): bool
    {
        return DB::transaction(static function () use ($reply, $user, $release, $accounts): bool {
            // Accounts before anything else, as every writer does
            if ($accounts->hold([$reply['authorId']]) !== []) {
                return false;
            }

            $release();
            // Only the mail, which the digest holds: the bell already said it
            Notification::sendNow($user, new ReplyPostedNotification($reply['id']), ['mail']);

            return true;
        });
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
