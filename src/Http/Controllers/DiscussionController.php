<?php

declare(strict_types=1);

namespace Modules\Forum\Http\Controllers;

use App\Application\Seo\DTOs\SeoPageDTO;
use App\Application\Seo\Services\SeoMetadataFactoryInterface;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Forum\Application\Contracts\ForumUrlsInterface;
use Modules\Forum\Application\DTOs\CategoryAccessDTO;
use Modules\Forum\Application\DTOs\RedirectTargetDTO;
use Modules\Forum\Application\DTOs\StartDiscussionDTO;
use Modules\Forum\Application\Services\ConversationReader;
use Modules\Forum\Application\Services\DiscussionStarter;
use Modules\Forum\Application\Services\ForumBrowser;
use Modules\Forum\Application\Services\ForumModeration;
use Modules\Forum\Application\Services\ForumRedirects;
use Modules\Forum\Application\Services\MemberTitleService;
use Modules\Forum\Application\Services\PostRenderer;
use Modules\Forum\Application\Services\SuspensionService;
use Modules\Forum\Domain\Entities\Category;
use Modules\Forum\Domain\Entities\Discussion;
use Modules\Forum\Domain\Entities\ModerationLogEntry;
use Modules\Forum\Domain\Entities\Post;
use Modules\Forum\Domain\Exceptions\DiscussionNotFoundException;
use Modules\Forum\Domain\Exceptions\DiscussionNotStartedException;
use Modules\Forum\Domain\Exceptions\InvalidDiscussionException;
use Modules\Forum\Domain\Repositories\CategoryRepositoryInterface;
use Modules\Forum\Domain\Repositories\DiscussionRepositoryInterface;
use Modules\Forum\Domain\ValueObjects\AccountId;
use Modules\Forum\Domain\ValueObjects\CategoryId;
use Modules\Forum\Domain\ValueObjects\DiscussionSlug;
use Modules\Forum\Http\Presenters\AuthorBadgesPresenter;
use Modules\Forum\Http\Presenters\CharacterPresenter;
use Modules\Forum\Http\Presenters\EditorProps;
use Modules\Forum\Http\Presenters\EngagementPresenter;
use Modules\Forum\Http\Presenters\ForumPresenter;
use Modules\Forum\Http\Presenters\ModerationProps;
use Modules\Forum\Http\Presenters\PrivateMessageLinks;
use Modules\Forum\Http\Requests\StoreDiscussionRequest;

/**
 * Reading a discussion (/foro/t/<number>-<slug>[/<post number>]) and starting one. The
 * discussion is found by its number alone: any other slug, or a post number that is not where
 * the page lands, redirects to the right address.
 */
final class DiscussionController extends Controller
{
    use RespondsWithForumErrors;

    public function __construct(
        private readonly DiscussionRepositoryInterface $discussions,
        private readonly ConversationReader $reader,
        private readonly ForumBrowser $browser,
        private readonly DiscussionStarter $starter,
        private readonly ForumPresenter $presenter,
        private readonly EditorProps $editor,
        private readonly ForumUrlsInterface $urls,
        private readonly SeoMetadataFactoryInterface $seo,
        private readonly EngagementPresenter $engagement,
        private readonly ForumModeration $moderation,
        private readonly CategoryRepositoryInterface $categories,
        private readonly SuspensionService $suspensionService,
        private readonly MemberTitleService $titles,
        private readonly ModerationProps $moderationProps,
        private readonly PrivateMessageLinks $messageLinks,
        private readonly AuthorBadgesPresenter $authorBadges,
        private readonly CharacterPresenter $characters,
        private readonly ForumRedirects $redirects,
        private readonly PostRenderer $renderer,
    ) {}

    public function show(Request $request, string $discussion, ?string $post = null): Response|RedirectResponse
    {
        $user = $request->user();
        $number = (int) Str::before($discussion, '-');
        $found = $this->discussions->findByNumber($number);

        // Moderation moved the post (split off) or the whole discussion (merged): its new place
        if (! $found instanceof Discussion || $post !== null) {
            $moved = $this->redirects->resolve($user, $number, $post === null ? null : (int) $post);
            if ($moved instanceof RedirectTargetDTO) {
                // A merged discussion's filter goes with it (the person's messages went there too)
                return redirect()->to($this->urls->discussion($moved->discussion, $moved->postNumber).($post === null ? $this->filterQuery($request, withPage: false) : ''), 301);
            }
        }
        abort_unless($found instanceof Discussion, 404);

        // A page whose numbers all moved away is asked for by its place
        $place = $post === null ? ForumPresenter::askedPage($request) : null;

        // One person's messages (?autor=): only for the discussion's own address, never for a post's.
        // Whatever it holds is asked as it is: what is not an account's id is just a person without messages
        $filtered = $post === null && $request->query->has(ForumPresenter::AUTHOR_QUERY);
        $author = $request->query(ForumPresenter::AUTHOR_QUERY);

        try {
            $page = $filtered
                ? $this->reader->openByAuthor($user, $found->id(), is_string($author) ? $author : '', $place ?? 1)
                : $this->reader->open($user, $found->id(), $post === null ? null : (int) $post, $place);
        } catch (DiscussionNotFoundException) {
            abort(404);
        }

        // One address per post: the right slug, and no "/1" (the first post opens the page)
        $asked = $post === null ? null : (int) $post;
        $landed = $asked === null ? null : $page->focusNumber;
        if ($discussion !== DiscussionSlug::segment((int) $found->number(), $found->title()->value) || ($asked !== null && ($landed !== $asked || $asked === 1))) {
            return redirect()->to($this->urls->discussion($found, $landed).($filtered ? $this->filterQuery($request, withPage: true) : ''), 301);
        }
        // A page asked for by its place that has posts after all goes by its usual address
        if (! $filtered && $place !== null && $page->anchorOf($page->pageStart) !== null) {
            return redirect()->to($this->presenter->pageUrl($page, $page->pageStart), 301);
        }

        $readable = $this->browser->readableCategories($user);
        $first = $page->posts[0] ?? null;
        // With the names of now, as the post itself shows them
        $opening = $first instanceof Post && $first->number()?->value === 1 && $first->isVisible() ? $this->renderer->textsNow([$first])[$first->id()->value] : null;
        $seo = $this->seo->forPage(new SeoPageDTO(
            title: $found->title()->value,
            description: $opening === null ? null : Str::limit($opening, 300),
            // A person's messages are a view of the discussion, not a page of their own
            noindex: ! $page->guestsRead || $filtered,
        ))->toArray();
        // Each page of posts is one address, whichever of its posts was asked for
        $seo['canonicalUrl'] = $filtered
            ? $this->urls->discussion($found, absolute: true)
            : $this->presenter->pageUrl($page, $page->pageStart, absolute: true);

        $conversation = $this->engagement->conversation($this->presenter->conversation($page, $readable), $page, $user);
        $conversation['posts'] = $this->messageLinks->withMessageLinks($this->moderationProps->withReportLinks($this->authorBadges->withBadges($conversation['posts'], $page->posts, $page->contents, $user), $user), $user);

        return Inertia::render('Forum/Discussion', [
            ...$conversation,
            'reply' => [
                'canPost' => $page->canPost,
                'postUrl' => route('forum.posts.store', ['discussion' => $found->id()->value]),
                'mentionsUrl' => $user === null ? null : route('forum.mentions.index', ['discussion' => $found->id()->value]),
                ...$this->editor->for($user),
                'suspension' => $this->moderationProps->suspensionNotice($user),
                // «Hablar como»: the characters the reader may write as here
                'characters' => $page->canPost ? $this->characters->picker($user, $page->category, $found->id()) : null,
            ],
            // A page of one person's messages leaves gaps: it never marks anything read
            'readUrl' => $user === null || $filtered ? null : route('forum.discussions.read', ['discussion' => $found->id()->value]),
            'moderation' => $page->canModerate && $user !== null ? $this->moderationMenu($user, $page->discussion) : null,
            'seo' => $seo,
        ]);
    }

    /**
     * The query a redirect keeps from a filtered address: only what the page understands, the
     * account id normalized and the page validated; anything else is dropped. Empty when there
     * is no valid author (the redirect then leads to the whole discussion).
     */
    private function filterQuery(Request $request, bool $withPage): string
    {
        $author = $request->query(ForumPresenter::AUTHOR_QUERY);
        $author = is_string($author) ? AccountId::normalize($author) : null;
        if ($author === null) {
            return '';
        }

        $page = ForumPresenter::askedPage($request);
        $query = [ForumPresenter::AUTHOR_QUERY => $author];
        if ($withPage && $page !== null) {
            $query[ForumPresenter::PAGE_QUERY] = $page;
        }

        return '?'.http_build_query($query);
    }

    /**
     * What the discussion's moderation menu offers this moderator.
     *
     * @return array<string, mixed>
     */
    private function moderationMenu(Authenticatable $moderator, Discussion $discussion): array
    {
        $targets = $this->moderation->moveTargets($moderator, $discussion);
        $restructures = $this->moderation->canRestructure($moderator, $discussion);
        $names = [];
        foreach ($this->categories->all() as $category) {
            $names[$category->id()->value] = $category->name();
        }

        return [
            'queueUrl' => route('forum.moderation.index'),
            'suspendUrl' => $this->suspensionService->canSuspend($moderator) ? route('forum.suspensions.store') : null,
            'canEmptyPosts' => $this->moderation->canEmptyPosts($moderator, $discussion),
            'titleUrl' => $this->titles->canChange($moderator) ? route('forum.titles.store') : null,
            'actionsUrl' => route('forum.moderation.discussions', ['discussion' => $discussion->id()->value]),
            'splitUrl' => $restructures ? route('forum.moderation.discussions.split', ['discussion' => $discussion->id()->value]) : null,
            'mergeUrl' => $restructures ? route('forum.moderation.discussions.merge', ['discussion' => $discussion->id()->value]) : null,
            'mergeTargetUrl' => $restructures ? route('forum.moderation.discussions.merge-target', ['discussion' => $discussion->id()->value]) : null,
            'splitCategories' => array_map(static fn (Category $category): array => [
                'id' => $category->id()->value,
                'name' => $category->name(),
                'parentName' => ($parentId = $category->parentId()) instanceof CategoryId ? ($names[$parentId->value] ?? null) : null,
            ], $restructures ? $this->moderation->splitCategories($moderator, $discussion) : []),
            'deleteUrl' => $this->moderation->canDelete($moderator, $discussion)
                ? route('forum.moderation.discussions.destroy', ['discussion' => $discussion->id()->value])
                : null,
            'moveTargets' => array_map(static fn (Category $category): array => [
                'id' => $category->id()->value,
                'name' => $category->name(),
                'parentName' => ($parentId = $category->parentId()) instanceof CategoryId ? ($names[$parentId->value] ?? null) : null,
            ], $targets),
            // Who hears of it when the discussion is hidden or deleted: asked for when the dialog opens
            'peopleToTellUrl' => route('forum.moderation.discussions.people', ['discussion' => $discussion->id()->value]),
            'limits' => [
                'titleMin' => DiscussionStarter::MIN_TITLE_LENGTH,
                'titleMax' => DiscussionStarter::MAX_TITLE_LENGTH,
                'reasonMax' => ModerationLogEntry::MAX_REASON_LENGTH,
                'hiddenReasonMax' => Post::MAX_HIDDEN_REASON_LENGTH,
                'splitMax' => ForumModeration::MAX_SPLIT,
            ],
        ];
    }

    public function create(Request $request): Response
    {
        $user = $request->user();
        $categories = $this->starter->categoriesFor($user);
        $readable = $this->browser->readableCategories($user);

        $wanted = $request->query('categoria');
        $selected = null;
        foreach ($categories as $access) {
            if ($access->category->slug()->value === $wanted) {
                $selected = $access->category->id()->value;
            }
        }

        return Inertia::render('Forum/Create', [
            'categories' => array_map(static fn (CategoryAccessDTO $access): array => [
                'id' => $access->category->id()->value,
                'name' => $access->category->name(),
                'parentName' => ($parentId = $access->category->parentId()) instanceof CategoryId ? ForumBrowser::categoryById($readable, $parentId->value)?->name() : null,
                'canModerate' => $access->canModerate,
            ], $categories),
            'topics' => $this->presenter->topics($this->starter->topicsFor($user)),
            'selectedCategoryId' => $selected,
            'storeUrl' => route('forum.discussions.store'),
            'cancelUrl' => $this->urls->index(),
            'editor' => $this->editor->for($user),
            'characters' => $this->characters->pickerForCategories($user, array_map(static fn (CategoryAccessDTO $access): Category => $access->category, $categories)),
            'suspension' => $this->moderationProps->suspensionNotice($user),
            'limits' => ['titleMin' => DiscussionStarter::MIN_TITLE_LENGTH, 'titleMax' => DiscussionStarter::MAX_TITLE_LENGTH, 'topicsMax' => DiscussionStarter::MAX_TOPICS],
            'seo' => $this->seo->forPage(new SeoPageDTO(title: __('forum::messages.pages.create_title'), noindex: true))->toArray(),
        ]);
    }

    public function store(StoreDiscussionRequest $request): JsonResponse
    {
        return $this->respond(function () use ($request): JsonResponse {
            $user = $request->user();
            abort_unless($user !== null, 401);

            try {
                $discussion = $this->starter->start($user, new StartDiscussionDTO(
                    categoryId: (string) $request->validated('category'),
                    title: (string) $request->validated('title'),
                    document: $this->documentFrom($request),
                    topicKeys: $request->topicKeys(),
                    pinned: $request->boolean('pinned'),
                    closed: $request->boolean('closed'),
                    characterId: $this->speakerFrom($request)[1],
                ));
            } catch (DiscussionNotStartedException $exception) {
                $message = __("forum::messages.discussions.errors.{$exception->reason}");

                return response()->json(['message' => $message, 'errors' => [$exception->field => [$message]]], 422);
            } catch (InvalidDiscussionException) {
                $message = __('forum::messages.discussions.errors.title', ['min' => DiscussionStarter::MIN_TITLE_LENGTH, 'max' => DiscussionStarter::MAX_TITLE_LENGTH]);

                return response()->json(['message' => $message, 'errors' => ['title' => [$message]]], 422);
            }

            return response()->json(['url' => $this->urls->discussion($discussion)], 201);
        });
    }
}
