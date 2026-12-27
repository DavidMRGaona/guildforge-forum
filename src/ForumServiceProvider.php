<?php

declare(strict_types=1);

namespace Modules\Forum;

use App\Application\Activity\Contracts\ActivitySourceInterface;
use App\Application\Analytics\DTOs\UsageEventDefinitionDTO;
use App\Application\Analytics\DTOs\UsageFilterDTO;
use App\Application\Analytics\DTOs\UsagePropertyDTO;
use App\Application\AnnouncedContent\Contracts\AnnouncedContentSourceInterface;
use App\Application\Bots\Contracts\BotInterface;
use App\Application\Knowledge\Contracts\KnowledgeCapabilityInterface;
use App\Application\Legal\Contracts\PrivacyPolicyPiecesInterface;
use App\Application\Mail\Contracts\MailSubjectTitleSourceInterface;
use App\Application\Mail\DTOs\MailCategoryDTO;
use App\Application\Media\Contracts\MediaUsageSourceInterface;
use App\Application\Modules\DTOs\ModuleRouteDTO;
use App\Application\Modules\DTOs\PagePrefixDTO;
use App\Application\Modules\DTOs\PermissionDTO;
use App\Application\Modules\DTOs\SlotRegistrationDTO;
use App\Application\PeriodTotals\Contracts\PeriodTotalsSourceInterface;
use App\Application\Profiles\Contracts\ProfileSectionInterface;
use App\Application\Profiles\Contracts\ProfileStatInterface;
use App\Application\Realtime\Contracts\RealtimeChannelInterface;
use App\Application\Search\Contracts\IndexedSearchSourceInterface;
use App\Application\Security\Services\ContentSecurityPolicySourcesInterface;
use App\Domain\Activity\Events\ActivityRecorded;
use App\Domain\Analytics\Enums\UsageEventSource;
use App\Domain\Modules\Events\ModuleEnabled;
use App\Domain\Modules\Events\ModuleUpdated;
use App\Domain\Publications\Events\PublicationChanged;
use App\Domain\Publications\Events\PublicationRemoved;
use App\Domain\Publications\Events\PublicationRosterChanged;
use App\Infrastructure\Media\Observers\RefreshMediaUsagesObserver;
use App\Modules\ModuleServiceProvider;
use Filament\Pages\Page;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Inertia;
use Modules\Forum\Application\Content\Contracts\MarkTypeInterface;
use Modules\Forum\Application\Content\Contracts\NodeTypeInterface;
use Modules\Forum\Application\Content\DocumentSchema;
use Modules\Forum\Application\Content\Nodes\ImageNode;
use Modules\Forum\Application\Contracts\AccountDirectoryInterface;
use Modules\Forum\Application\Contracts\AccountHoldsInterface;
use Modules\Forum\Application\Contracts\CharacterPortraitStorageInterface;
use Modules\Forum\Application\Contracts\DiscussionCarryOverInterface;
use Modules\Forum\Application\Contracts\DiscussionReadsInterface;
use Modules\Forum\Application\Contracts\FollowsInterface;
use Modules\Forum\Application\Contracts\ForumAccessInterface;
use Modules\Forum\Application\Contracts\ForumCountersInterface;
use Modules\Forum\Application\Contracts\ForumLiveSignalsInterface;
use Modules\Forum\Application\Contracts\ForumNoticesInterface;
use Modules\Forum\Application\Contracts\ForumSettingsInterface;
use Modules\Forum\Application\Contracts\ForumUrlsInterface;
use Modules\Forum\Application\Contracts\HostResolverInterface;
use Modules\Forum\Application\Contracts\MentionCandidatesInterface;
use Modules\Forum\Application\Contracts\ModerationToldInterface;
use Modules\Forum\Application\Contracts\OwnNamesInterface;
use Modules\Forum\Application\Contracts\PostImageStorageInterface;
use Modules\Forum\Application\Contracts\PostLikesInterface;
use Modules\Forum\Application\Contracts\PostLinksInterface;
use Modules\Forum\Application\Contracts\PostRateLimiterInterface;
use Modules\Forum\Application\Contracts\PublicationSyncQueueInterface;
use Modules\Forum\Application\Contracts\RemoteFetcherInterface;
use Modules\Forum\Application\Contracts\StoredForumAccessInterface;
use Modules\Forum\Application\Contracts\SystemAccountInterface;
use Modules\Forum\Application\Embeds\EmbedProviders;
use Modules\Forum\Application\Publications\PublicationAvailability;
use Modules\Forum\Application\Queries\ActivitySubjectsQueryInterface;
use Modules\Forum\Application\Queries\CategoryStatsQueryInterface;
use Modules\Forum\Application\Queries\DiscussionListQueryInterface;
use Modules\Forum\Application\Queries\ForumActivityQueryInterface;
use Modules\Forum\Application\Queries\ModerationQueueQueryInterface;
use Modules\Forum\Application\Queries\MovedPostsQueryInterface;
use Modules\Forum\Application\Queries\ProfileActivityQueryInterface;
use Modules\Forum\Application\Queries\SearchHitsQueryInterface;
use Modules\Forum\Application\Services\CategoryAccessPolicy;
use Modules\Forum\Application\Services\EmbedFrameOrigins;
use Modules\Forum\Application\Services\ForumSuspensions;
use Modules\Forum\Application\Services\ForumVisibility;
use Modules\Forum\Application\Services\HiddenRolls;
use Modules\Forum\Application\Services\ProfileActivity;
use Modules\Forum\Application\Usage\ForumUsageCategory;
use Modules\Forum\Console\Commands\CleanErasedAccountsCommand;
use Modules\Forum\Console\Commands\IndexPostReferencesCommand;
use Modules\Forum\Console\Commands\PruneModerationCommand;
use Modules\Forum\Console\Commands\PurgeDeletedPostsCommand;
use Modules\Forum\Console\Commands\SyncPublicationDiscussionsCommand;
use Modules\Forum\Domain\Dice\NumberGenerator;
use Modules\Forum\Domain\Enums\ReportReason;
use Modules\Forum\Domain\Events\ForumContentModerated;
use Modules\Forum\Domain\Events\ForumPostApproved;
use Modules\Forum\Domain\Events\ForumPostReported;
use Modules\Forum\Domain\Events\ForumUserSuspended;
use Modules\Forum\Domain\Events\ForumUserSuspensionLifted;
use Modules\Forum\Domain\Repositories\CategoryRepositoryInterface;
use Modules\Forum\Domain\Repositories\CharacterRepositoryInterface;
use Modules\Forum\Domain\Repositories\DiceRollRepositoryInterface;
use Modules\Forum\Domain\Repositories\DiscussionRepositoryInterface;
use Modules\Forum\Domain\Repositories\EmbedCardRepositoryInterface;
use Modules\Forum\Domain\Repositories\ExternalImageCopyRepositoryInterface;
use Modules\Forum\Domain\Repositories\MemberTitleRepositoryInterface;
use Modules\Forum\Domain\Repositories\ModerationLogRepositoryInterface;
use Modules\Forum\Domain\Repositories\PostReferenceRepositoryInterface;
use Modules\Forum\Domain\Repositories\PostRepositoryInterface;
use Modules\Forum\Domain\Repositories\PostRevisionRepositoryInterface;
use Modules\Forum\Domain\Repositories\RedirectRepositoryInterface;
use Modules\Forum\Domain\Repositories\ReportRepositoryInterface;
use Modules\Forum\Domain\Repositories\SubjectDiscussionRepositoryInterface;
use Modules\Forum\Domain\Repositories\SuspensionRepositoryInterface;
use Modules\Forum\Filament\Pages\ForumModerationPage;
use Modules\Forum\Filament\Pages\ForumSettingsPage;
use Modules\Forum\Filament\Widgets\ForumActivityWidget;
use Modules\Forum\Infrastructure\Activity\DiscussionActivitySource;
use Modules\Forum\Infrastructure\Activity\ForumActivityObserver;
use Modules\Forum\Infrastructure\Activity\PostActivitySource;
use Modules\Forum\Infrastructure\AnnouncedContent\DiscussionAnnouncedContentSource;
use Modules\Forum\Infrastructure\Bots\ForumPublisherBot;
use Modules\Forum\Infrastructure\Dice\RandomIntNumbers;
use Modules\Forum\Infrastructure\Fetching\DnsHostResolver;
use Modules\Forum\Infrastructure\Fetching\GuardedRemoteFetcher;
use Modules\Forum\Infrastructure\Knowledge\EmbedsEnabledCapability;
use Modules\Forum\Infrastructure\Knowledge\ForumVisibleCapability;
use Modules\Forum\Infrastructure\Knowledge\ModeratesCapability;
use Modules\Forum\Infrastructure\Knowledge\ModeratesForumCapability;
use Modules\Forum\Infrastructure\Knowledge\OffersCampaignsCapability;
use Modules\Forum\Infrastructure\Knowledge\OffersGameTablesCapability;
use Modules\Forum\Infrastructure\Knowledge\UsesCharactersCapability;
use Modules\Forum\Infrastructure\Legal\ForumPolicyPieces;
use Modules\Forum\Infrastructure\Listeners\ApplyForumAccessToMenuLink;
use Modules\Forum\Infrastructure\Listeners\NotifyAuthorsOfModeration;
use Modules\Forum\Infrastructure\Listeners\NotifyModeratorsOfReport;
use Modules\Forum\Infrastructure\Listeners\NotifyPostAuthorOfApproval;
use Modules\Forum\Infrastructure\Listeners\NotifyUserOfLiftedSuspension;
use Modules\Forum\Infrastructure\Listeners\NotifyUserOfSuspension;
use Modules\Forum\Infrastructure\Listeners\QueuePublicationDiscussionSync;
use Modules\Forum\Infrastructure\Listeners\QueueSpaceRosterSync;
use Modules\Forum\Infrastructure\Listeners\RememberWhoWasTold;
use Modules\Forum\Infrastructure\Listeners\SyncPublicationsOnModuleChange;
use Modules\Forum\Infrastructure\Mail\CategoryMailSubjectTitleSource;
use Modules\Forum\Infrastructure\Media\CharacterPortraitMediaSource;
use Modules\Forum\Infrastructure\Media\PostImageMediaSource;
use Modules\Forum\Infrastructure\Media\RefreshForumImagesOnActivity;
use Modules\Forum\Infrastructure\PeriodTotals\ForumPeriodTotalsSource;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\CategoryModel;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\CharacterModel;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\DiscussionModel;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\PostModel;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Repositories\EloquentCategoryRepository;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Repositories\EloquentCharacterRepository;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Repositories\EloquentDiceRollRepository;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Repositories\EloquentDiscussionRepository;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Repositories\EloquentEmbedCardRepository;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Repositories\EloquentExternalImageCopyRepository;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Repositories\EloquentMemberTitleRepository;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Repositories\EloquentModerationLogRepository;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Repositories\EloquentPostReferenceRepository;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Repositories\EloquentPostRepository;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Repositories\EloquentPostRevisionRepository;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Repositories\EloquentRedirectRepository;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Repositories\EloquentReportRepository;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Repositories\EloquentSubjectDiscussionRepository;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Repositories\EloquentSuspensionRepository;
use Modules\Forum\Infrastructure\PersonalData\AccountPersonalDataSource;
use Modules\Forum\Infrastructure\PersonalData\ActivityPersonalDataSource;
use Modules\Forum\Infrastructure\PersonalData\CharactersPersonalDataSource;
use Modules\Forum\Infrastructure\PersonalData\ModerationPersonalDataSource;
use Modules\Forum\Infrastructure\PersonalData\OwnNames;
use Modules\Forum\Infrastructure\PersonalData\PostsPersonalDataSource;
use Modules\Forum\Infrastructure\PersonalData\ReportsPersonalDataSource;
use Modules\Forum\Infrastructure\Profiles\LatestPostsProfileSection;
use Modules\Forum\Infrastructure\Profiles\PostsProfileStat;
use Modules\Forum\Infrastructure\Profiles\TopicsProfileStat;
use Modules\Forum\Infrastructure\Queries\EloquentActivitySubjectsQuery;
use Modules\Forum\Infrastructure\Queries\EloquentCategoryStatsQuery;
use Modules\Forum\Infrastructure\Queries\EloquentDiscussionListQuery;
use Modules\Forum\Infrastructure\Queries\EloquentForumActivityQuery;
use Modules\Forum\Infrastructure\Queries\EloquentModerationQueueQuery;
use Modules\Forum\Infrastructure\Queries\EloquentMovedPostsQuery;
use Modules\Forum\Infrastructure\Queries\EloquentProfileActivityQuery;
use Modules\Forum\Infrastructure\Queries\EloquentSearchHitsQuery;
use Modules\Forum\Infrastructure\Realtime\AccountRealtimeChannel;
use Modules\Forum\Infrastructure\Realtime\CategoryRealtimeChannel;
use Modules\Forum\Infrastructure\Realtime\DiscussionRealtimeChannel;
use Modules\Forum\Infrastructure\Realtime\RealtimeForumSignals;
use Modules\Forum\Infrastructure\Search\DiscussionSearchSource;
use Modules\Forum\Infrastructure\Search\ForumSearchObserver;
use Modules\Forum\Infrastructure\Search\PostSearchSource;
use Modules\Forum\Infrastructure\Services\CategoryForumAccess;
use Modules\Forum\Infrastructure\Services\CloudinaryCharacterPortraitStorage;
use Modules\Forum\Infrastructure\Services\CloudinaryPostImageStorage;
use Modules\Forum\Infrastructure\Services\DiscussionPostLinks;
use Modules\Forum\Infrastructure\Services\EloquentAccountDirectory;
use Modules\Forum\Infrastructure\Services\EloquentAccountHolds;
use Modules\Forum\Infrastructure\Services\EloquentDiscussionCarryOver;
use Modules\Forum\Infrastructure\Services\EloquentDiscussionReads;
use Modules\Forum\Infrastructure\Services\EloquentFollows;
use Modules\Forum\Infrastructure\Services\EloquentForumCounters;
use Modules\Forum\Infrastructure\Services\EloquentMentionCandidates;
use Modules\Forum\Infrastructure\Services\EloquentModerationTold;
use Modules\Forum\Infrastructure\Services\EloquentPostLikes;
use Modules\Forum\Infrastructure\Services\EloquentSystemAccount;
use Modules\Forum\Infrastructure\Services\ForumSettings;
use Modules\Forum\Infrastructure\Services\JobPublicationSyncQueue;
use Modules\Forum\Infrastructure\Services\QueuedForumNotices;
use Modules\Forum\Infrastructure\Services\RouteForumUrls;
use Modules\Forum\Infrastructure\Services\SettingsPostRateLimiter;
use Modules\Forum\Infrastructure\Services\SettingsStoredForumAccess;
use Modules\Forum\Notifications\ForumMailCategories;
use Modules\Forum\Policies\CategoryPolicy;
use Throwable;

final class ForumServiceProvider extends ModuleServiceProvider
{
    /** @var list<class-string<AccountPersonalDataSource>> */
    public const array PERSONAL_DATA_SOURCES = [
        PostsPersonalDataSource::class,
        CharactersPersonalDataSource::class,
        ActivityPersonalDataSource::class,
        ReportsPersonalDataSource::class,
        ModerationPersonalDataSource::class,
    ];

    /**
     * Permission names, stored by the loader as "forum:<name>".
     */
    private const array PERMISSIONS = ['forum.moderate', 'forum.preview', 'categories.manage', 'settings.manage', 'posts.upload_images', 'posts.external_images', 'characters.use'];

    /**
     * Container tags for the post document's extra node and mark types: a feature that adds a
     * node (dice rolls, asides) tags its class here and the schema takes it in.
     */
    public const string NODE_TYPES_TAG = 'forum.content.nodes';

    public const string MARK_TYPES_TAG = 'forum.content.marks';

    public const string IMAGE_UPLOADS_LIMITER = 'forum-images';

    /** Author cards opened per person (or network address) and minute (forum#134) */
    public const string AUTHOR_CARDS_LIMITER = 'forum-author-cards';

    public const int AUTHOR_CARDS_PER_MINUTE = 30;

    public function moduleName(): string
    {
        return 'forum';
    }

    public function register(): void
    {
        parent::register();

        $this->app->bind(CategoryRepositoryInterface::class, EloquentCategoryRepository::class);
        $this->app->bind(DiscussionRepositoryInterface::class, EloquentDiscussionRepository::class);
        $this->app->bind(PostRepositoryInterface::class, EloquentPostRepository::class);
        $this->app->bind(PostRevisionRepositoryInterface::class, EloquentPostRevisionRepository::class);
        $this->app->bind(MemberTitleRepositoryInterface::class, EloquentMemberTitleRepository::class);
        $this->app->bind(DiceRollRepositoryInterface::class, EloquentDiceRollRepository::class);
        $this->app->bind(CharacterRepositoryInterface::class, EloquentCharacterRepository::class);
        $this->app->bind(CharacterPortraitStorageInterface::class, CloudinaryCharacterPortraitStorage::class);
        $this->app->bind(NumberGenerator::class, RandomIntNumbers::class);
        $this->app->bind(ForumCountersInterface::class, EloquentForumCounters::class);
        $this->app->bind(SubjectDiscussionRepositoryInterface::class, EloquentSubjectDiscussionRepository::class);
        $this->app->bind(ModerationToldInterface::class, EloquentModerationTold::class);
        $this->app->bind(ModerationLogRepositoryInterface::class, EloquentModerationLogRepository::class);
        $this->app->bind(ReportRepositoryInterface::class, EloquentReportRepository::class);
        $this->app->bind(SuspensionRepositoryInterface::class, EloquentSuspensionRepository::class);
        $this->app->bind(RedirectRepositoryInterface::class, EloquentRedirectRepository::class);
        $this->app->bind(DiscussionCarryOverInterface::class, EloquentDiscussionCarryOver::class);
        $this->app->bind(MovedPostsQueryInterface::class, EloquentMovedPostsQuery::class);
        $this->app->bind(SystemAccountInterface::class, EloquentSystemAccount::class);
        $this->app->bind(PublicationSyncQueueInterface::class, JobPublicationSyncQueue::class);
        $this->app->bind(ForumSettingsInterface::class, ForumSettings::class);
        // Roles and rosters are read once per request (or queue job)
        $this->app->scoped(CategoryAccessPolicy::class);
        $this->app->scoped(PublicationAvailability::class);
        // Suspensions are read once per person and request (or queue job)
        $this->app->scoped(ForumSuspensions::class);
        // Remembers where each roll's post is for the request (its answers follow the access rules)
        $this->app->scoped(HiddenRolls::class);
        $this->app->bind(AccountDirectoryInterface::class, EloquentAccountDirectory::class);
        $this->app->bind(AccountHoldsInterface::class, EloquentAccountHolds::class);
        $this->app->bind(OwnNamesInterface::class, OwnNames::class);
        $this->app->bind(MentionCandidatesInterface::class, EloquentMentionCandidates::class);
        $this->app->bind(PostImageStorageInterface::class, CloudinaryPostImageStorage::class);
        $this->app->bind(ExternalImageCopyRepositoryInterface::class, EloquentExternalImageCopyRepository::class);
        $this->app->bind(EmbedCardRepositoryInterface::class, EloquentEmbedCardRepository::class);
        $this->app->singleton(EmbedProviders::class, static fn (): EmbedProviders => EmbedProviders::builtIn());
        $this->app->bind(HostResolverInterface::class, DnsHostResolver::class);
        $this->app->bind(RemoteFetcherInterface::class, static fn (Application $app): GuardedRemoteFetcher => new GuardedRemoteFetcher($app->make(HostResolverInterface::class)));
        $this->app->bind(PostRateLimiterInterface::class, SettingsPostRateLimiter::class);
        $this->app->bind(PostLinksInterface::class, DiscussionPostLinks::class);
        $this->app->bind(PostReferenceRepositoryInterface::class, EloquentPostReferenceRepository::class);
        $this->app->bind(ForumUrlsInterface::class, RouteForumUrls::class);
        $this->app->bind(DiscussionReadsInterface::class, EloquentDiscussionReads::class);
        $this->app->bind(PostLikesInterface::class, EloquentPostLikes::class);
        $this->app->bind(FollowsInterface::class, EloquentFollows::class);
        $this->app->bind(ForumNoticesInterface::class, QueuedForumNotices::class);
        $this->app->bind(ForumLiveSignalsInterface::class, RealtimeForumSignals::class);
        $this->app->bind(DiscussionListQueryInterface::class, EloquentDiscussionListQuery::class);
        $this->app->bind(ForumActivityQueryInterface::class, EloquentForumActivityQuery::class);
        $this->app->bind(CategoryStatsQueryInterface::class, EloquentCategoryStatsQuery::class);
        $this->app->bind(ModerationQueueQueryInterface::class, EloquentModerationQueueQuery::class);
        $this->app->bind(SearchHitsQueryInterface::class, EloquentSearchHitsQuery::class);
        $this->app->bind(ProfileActivityQueryInterface::class, EloquentProfileActivityQuery::class);
        // What counts as activity for the core's contract (forum#151)
        $this->app->bind(ActivitySubjectsQueryInterface::class, EloquentActivitySubjectsQuery::class);
        $this->app->bind(StoredForumAccessInterface::class, SettingsStoredForumAccess::class);
        // What a profile shows of the forum: each owner and viewer worked out once per request (or queue job)
        $this->app->scoped(ProfileActivity::class);
        // The category rules, per request like the policy they read
        $this->app->scoped(ForumAccessInterface::class, CategoryForumAccess::class);
        // Remembers which portraits it refreshed, per request or job (forum#155)
        $this->app->scoped(RefreshForumImagesOnActivity::class);

        // Built each time: the images a post may hold come from the settings
        $this->app->bind(DocumentSchema::class, static function (Application $app): DocumentSchema {
            /** @var iterable<NodeTypeInterface> $nodes */
            $nodes = $app->tagged(self::NODE_TYPES_TAG);
            /** @var iterable<MarkTypeInterface> $marks */
            $marks = $app->tagged(self::MARK_TYPES_TAG);

            return new DocumentSchema(
                [...DocumentSchema::coreNodes($app->make(ForumSettingsInterface::class)->imagesPerPost()), ...$nodes],
                [...DocumentSchema::coreMarks(), ...$marks],
            );
        });
    }

    public function boot(): void
    {
        parent::boot();

        // Image uploads per person and hour, from the settings
        RateLimiter::for(self::IMAGE_UPLOADS_LIMITER, static fn (Request $request): Limit => Limit::perHour(app(ForumSettingsInterface::class)->imageUploadsPerHour())
            ->by('forum-images:'.self::requesterKey($request)));
        // Each card reads a profile and counts messages: about as much as the core's own card
        RateLimiter::for(self::AUTHOR_CARDS_LIMITER, static fn (Request $request): Limit => Limit::perMinute(self::AUTHOR_CARDS_PER_MINUTE)
            ->by('forum-author-cards:'.self::requesterKey($request)));

        if ($this->app->runningInConsole()) {
            $this->commands([PurgeDeletedPostsCommand::class, CleanErasedAccountsCommand::class, PruneModerationCommand::class, SyncPublicationDiscussionsCommand::class, IndexPostReferencesCommand::class]);
        }

        // Game tables, campaigns and events get their discussion; each change is checked in the queue
        Event::listen(PublicationChanged::class, [QueuePublicationDiscussionSync::class, 'handle']);
        Event::listen(PublicationRemoved::class, [QueuePublicationDiscussionSync::class, 'handle']);
        // Joining a campaign follows its space (and tells so); leaving it ends that follow
        Event::listen(PublicationRosterChanged::class, [QueueSpaceRosterSync::class, 'handle']);
        // A module enabled or updated may bring the sources «Mesas» and «Campañas» need (forum#49)
        Event::listen(ModuleEnabled::class, [SyncPublicationsOnModuleChange::class, 'handle']);
        Event::listen(ModuleUpdated::class, [SyncPublicationsOnModuleChange::class, 'handle']);
        // Whether the site draws anything of the forum for this person (its slots and profile tabs)
        Inertia::share('forumVisible', static fn (): bool => app(ForumVisibility::class)->isVisibleTo(auth()->user()));

        // The menu link follows «Acceso al foro» from the moment the forum is enabled or updated
        Event::listen(ModuleEnabled::class, [ApplyForumAccessToMenuLink::class, 'handle']);
        Event::listen(ModuleUpdated::class, [ApplyForumAccessToMenuLink::class, 'handle']);

        // What moderation does is told to whom it concerns, after the commit
        Event::listen(ForumPostApproved::class, [NotifyPostAuthorOfApproval::class, 'handle']);
        Event::listen(ForumUserSuspended::class, [NotifyUserOfSuspension::class, 'handle']);
        Event::listen(ForumUserSuspensionLifted::class, [NotifyUserOfLiftedSuspension::class, 'handle']);
        Event::listen(NotificationSent::class, [RememberWhoWasTold::class, 'handle']);
        Event::listen(ForumContentModerated::class, [NotifyAuthorsOfModeration::class, 'handle']);
        Event::listen(ForumPostReported::class, [NotifyModeratorsOfReport::class, 'handle']);

        // Accounts need no listener. Anonymizing one is the core asking the personal data sources
        // (registerPersonalDataSources()), inside its own transaction. The forum stores nothing about
        // a deactivated or restored one: it asks the account every time (ForumSuspensions::isBarred).
        // Nor about a change of name or avatar: both are read from the account when painting. The one
        // copy of a name, the plain text of a post that mentions someone, says what was true when it
        // was written, like a quotation does, and only an erasure writes it again.

        // The pages may frame the players of the enabled services (core 3.57): the function runs
        // every time the header is built, so it follows the settings
        $this->callAfterResolving(ContentSecurityPolicySourcesInterface::class, function (ContentSecurityPolicySourcesInterface $sources): void {
            $sources->allowFrames(fn (): array => $this->app->make(EmbedFrameOrigins::class)->enabled());
        });

        // What authors deleted is emptied once its retention has passed
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('forum:purge-deleted-posts')->dailyAt('04:10')->withoutOverlapping(60);
            // What is left of accounts already anonymized (forum#184)
            $schedule->command('forum:clean-erased-accounts')->dailyAt('04:25')->withoutOverlapping(60);
            // What was published before the module was enabled, or a check that got lost
            $schedule->command('forum:sync-publications')->dailyAt('04:40')->withoutOverlapping(60);
            // What moderation did longer ago than the site keeps its internal logs (forum#219)
            $schedule->command('forum:prune-moderation')->dailyAt('04:55')->withoutOverlapping(60);
        });

        // The media library learns at once which images a post started or stopped using
        $observer = new RefreshMediaUsagesObserver(
            PostImageMediaSource::TYPE,
            static fn (Model $post): array => $post instanceof PostModel && self::touchesImages($post) ? [$post->id] : [],
        );
        PostModel::saved($observer->saved(...));
        PostModel::deleted($observer->deleted(...));
        // And which portrait a character took, dropped or left with it
        $portraits = new RefreshMediaUsagesObserver(
            CharacterPortraitMediaSource::TYPE,
            static fn (Model $character): array => $character instanceof CharacterModel
                && ($character->getOriginal('portrait_path') !== null || $character->getAttribute('portrait_path') !== null)
                ? [$character->id]
                : [],
        );
        CharacterModel::saved($portraits->saved(...));
        CharacterModel::deleted($portraits->deleted(...));
        // Whether the library may show them follows who reads each post (forum#155): what the forum
        // tells the activity contract about posts refreshes their images and their character's portrait
        Event::listen(ActivityRecorded::class, [RefreshForumImagesOnActivity::class, 'handle']);
        // The character a post stops speaking as, or leaves when it goes, may no longer be seen
        PostModel::saved(static function (PostModel $post): void {
            $previous = $post->getPrevious()['character_id'] ?? null;
            if ($post->wasChanged('character_id') && is_string($previous)) {
                self::refreshPortrait($previous);
            }
        });
        PostModel::deleted(static function (PostModel $post): void {
            if ($post->character_id !== null) {
                self::refreshPortrait($post->character_id);
            }
        });
        // Deleting a discussion takes its posts without their own events: their characters are read first
        DiscussionModel::deleting(static function (DiscussionModel $discussion): void {
            try {
                $characterIds = PostModel::query()->where('discussion_id', $discussion->id)->whereNotNull('character_id')->distinct()->pluck('character_id');
            } catch (Throwable $exception) {
                Log::warning('[Forum] Could not read the characters of a discussion being deleted.', ['exception' => $exception::class]);

                return;
            }

            foreach ($characterIds as $characterId) {
                self::refreshPortrait((string) $characterId);
            }
        });

        // The site search learns at once what was written, moved, hidden, approved or deleted
        ForumSearchObserver::register();
        // And so does the activity contract (forum#151)
        ForumActivityObserver::register();
    }

    /**
     * The bot the forum writes with when it speaks for the site.
     *
     * @return list<class-string<BotInterface>>
     */
    public function registerBots(): array
    {
        return [ForumPublisherBot::class];
    }

    /**
     * The real-time channels (core#493): a discussion's, a category's and each person's own, each
     * granted by the same access rules as the page it feeds.
     *
     * @return list<class-string<RealtimeChannelInterface>>
     */
    public function registerRealtimeChannels(): array
    {
        return [DiscussionRealtimeChannel::class, CategoryRealtimeChannel::class, AccountRealtimeChannel::class];
    }

    /**
     * Discussions (title and opening message) and replies, for the site search and the forum's own search.
     *
     * @return array<class-string<IndexedSearchSourceInterface>>
     */
    public function registerSearchSources(): array
    {
        return [DiscussionSearchSource::class, PostSearchSource::class];
    }

    /**
     * Whether what the module announces to the channels can still be announced when the message goes
     * out (core#1169): the discussions guests can read.
     *
     * @return list<class-string<AnnouncedContentSourceInterface>>
     */
    public function registerAnnouncedContentSources(): array
    {
        return [DiscussionAnnouncedContentSource::class];
    }

    /**
     * Posts and discussions for the core's activity contract (forum#151): who wrote what, in the
     * categories every signed-in member reads.
     *
     * @return list<class-string<ActivitySourceInterface>>
     */
    public function registerActivitySources(): array
    {
        return [PostActivitySource::class, DiscussionActivitySource::class];
    }

    /**
     * How much was written in the forum in a period, only as figures, for reports (core#1333).
     *
     * @return list<class-string<PeriodTotalsSourceInterface>>
     */
    public function registerPeriodTotalsSources(): array
    {
        return [ForumPeriodTotalsSource::class];
    }

    /**
     * What the categories somebody muted are called now (core#1229). An older core never asks for it.
     *
     * @return list<class-string<MailSubjectTitleSourceInterface>>
     */
    public function registerMailSubjectTitleSources(): array
    {
        return [CategoryMailSubjectTitleSource::class];
    }

    /**
     * The person's latest messages on their public profile (forum#135).
     *
     * @return list<class-string<ProfileSectionInterface>>
     */
    public function registerProfileSections(): array
    {
        return [LatestPostsProfileSection::class];
    }

    /**
     * How many messages and topics of the person the viewer may read, on their public profile (forum#135).
     *
     * @return list<class-string<ProfileStatInterface>>
     */
    public function registerProfileStats(): array
    {
        return [PostsProfileStat::class, TopicsProfileStat::class];
    }

    /**
     * Everything the forum keeps of a person (forum#184). The nightly cleaning goes over the same ones.
     *
     * @return list<class-string<AccountPersonalDataSource>>
     */
    public function registerPersonalDataSources(): array
    {
        return self::PERSONAL_DATA_SOURCES;
    }

    /**
     * What the privacy policy says about the module (core >= 3.128, core#1278).
     *
     * @return array<class-string<PrivacyPolicyPiecesInterface>>
     */
    public function registerPrivacyPolicyPieces(): array
    {
        return [ForumPolicyPieces::class];
    }

    /**
     * @return array<class-string<MediaUsageSourceInterface>>
     */
    public function registerMediaSources(): array
    {
        return [PostImageMediaSource::class, CharacterPortraitMediaSource::class];
    }

    /**
     * The questions the help guides ask (what the forum offers and to whom). Each reuses the rule
     * that decides the thing itself, and the ones about other modules go through
     * PublicationAvailability: no module is named, only the sources the core's registry offers.
     *
     * @return array<class-string<KnowledgeCapabilityInterface>>
     */
    public function registerKnowledgeCapabilities(): array
    {
        return [
            ForumVisibleCapability::class,
            ModeratesForumCapability::class,
            ModeratesCapability::class,
            UsesCharactersCapability::class,
            EmbedsEnabledCapability::class,
            OffersGameTablesCapability::class,
            OffersCampaignsCapability::class,
        ];
    }

    /**
     * The «Foro» section of the profile's notices: replies, new discussions, mentions and likes.
     *
     * @return list<MailCategoryDTO>
     */
    public function registerMailCategories(): array
    {
        return ForumMailCategories::all();
    }

    /**
     * - The «Foro» tab of the profile: following after posting, and what the person follows.
     *   The section loads GET /foro/preferencias itself.
     * - The «Personajes» tab of the profile: the person's characters (GET /foro/personajes).
     * - The conversation of a record (game table, campaign, event) in its page: the page hands
     *   `subjectType` and `subjectId` to the slot, and the component asks for the rest.
     *
     * @return array<SlotRegistrationDTO>
     */
    public function registerSlots(): array
    {
        return [
            new SlotRegistrationDTO(
                slot: 'profile-sections',
                component: 'components/profile/ForumPreferences.vue',
                module: $this->moduleName(),
                order: 40,
                props: [],
                // visibleKey is read from the slot's props, so it is listed too
                dataKeys: ['forumVisible'],
                profileTab: [
                    'tabId' => 'forum',
                    'icon' => 'cog',
                    'labelKey' => 'forum.preferences.tabLabel',
                    // Hidden while the forum is a preview the person may not see
                    'visibleKey' => 'forumVisible',
                ],
            ),
            new SlotRegistrationDTO(
                slot: 'profile-sections',
                component: 'components/profile/ForumCharacters.vue',
                module: $this->moduleName(),
                order: 41,
                props: [],
                // visibleKey is read from the slot's props, so it is listed too
                dataKeys: ['forumVisible'],
                profileTab: [
                    'tabId' => 'forum-characters',
                    'icon' => 'user',
                    'labelKey' => 'forum.characters.tabLabel',
                    // Hidden while the forum is a preview the person may not see
                    'visibleKey' => 'forumVisible',
                ],
            ),
            new SlotRegistrationDTO(
                slot: 'subject-discussion',
                component: 'components/subjects/SubjectConversation.vue',
                module: $this->moduleName(),
                order: 10,
            ),
            // Draws nothing: it marks the «Foro» menu link when followed discussions have news
            new SlotRegistrationDTO(
                slot: 'after-header',
                component: 'components/live/ForumMenuPulse.vue',
                module: $this->moduleName(),
                order: 90,
            ),
        ];
    }

    /**
     * Never granted to any role, nor suggested: each association gives them to the roles it
     * creates (a moderation team, whoever runs the forum). Admins hold them all.
     *
     * @return array<PermissionDTO>
     */
    public function registerPermissions(): array
    {
        return array_map(
            fn (string $name): PermissionDTO => new PermissionDTO(
                name: $name,
                label: __("forum::messages.permissions.{$name}"),
                group: __('forum::messages.title'),
                description: __("forum::messages.permissions.{$name}_description"),
                module: $this->moduleName(),
            ),
            self::PERMISSIONS,
        );
    }

    /**
     * @return array<class-string, class-string>
     */
    public function registerPolicies(): array
    {
        return [CategoryModel::class => CategoryPolicy::class];
    }

    /**
     * Module pages render as "Forum/<Page>" inside the core layout.
     *
     * @return array<PagePrefixDTO>
     */
    public function registerPagePrefixes(): array
    {
        return [
            new PagePrefixDTO(prefix: 'Forum', module: $this->moduleName(), usesCoreLayout: true),
        ];
    }

    /**
     * What the forum tells the usage analytics (core#943): closed values and yes or no, never a
     * title, a text, a note, a category's slug or any id. `category` is a system category's key,
     * `other` or `private` (ForumUsageCategory), since categories are the administrators' data.
     *
     * @return list<UsageEventDefinitionDTO>
     */
    public function registerUsageEvents(): array
    {
        $category = UsagePropertyDTO::choice(ForumUsageCategory::VALUES);

        return [
            new UsageEventDefinitionDTO('forum.thread.created', 'Hilo creado', [
                'category' => $category,
                'character' => UsagePropertyDTO::boolean(),
                'awaiting_approval' => UsagePropertyDTO::boolean(),
            ]),
            new UsageEventDefinitionDTO('forum.post.created', 'Mensaje publicado en un hilo (el primero de un hilo cuenta como hilo)', [
                'category' => $category,
                'character' => UsagePropertyDTO::boolean(),
            ]),
            new UsageEventDefinitionDTO('forum.reaction.added', 'Me gusta puesto a un mensaje', ['category' => $category]),
            new UsageEventDefinitionDTO('forum.thread.followed', 'Hilo seguido por decisión de la persona'),
            new UsageEventDefinitionDTO('forum.category.followed', 'Categoría seguida'),
            new UsageEventDefinitionDTO('forum.post.reported', 'Mensaje denunciado', ['reason' => UsagePropertyDTO::choice(ReportReason::class)]),
            new UsageEventDefinitionDTO('forum.reply.quoted', 'Cita insertada en una respuesta', [], UsageEventSource::Browser),
        ];
    }

    /**
     * The filters of the forum's lists and search that the browser reports (core#944). The topic
     * and the search's text and category (the search box is on the index, a category and the
     * search page) are open: the first holds ids, and a category's slug
     * would reveal the private ones.
     *
     * @return list<UsageFilterDTO>
     */
    public function registerUsageFilters(): array
    {
        return [
            UsageFilterDTO::closed('show', 'Forum/Index', ['unread', 'following']),
            UsageFilterDTO::open('topic', 'Forum/Index'),
            UsageFilterDTO::open('q', 'Forum/Index'),
            UsageFilterDTO::open('category', 'Forum/Index'),
            UsageFilterDTO::closed('show', 'Forum/Category', ['unread', 'following']),
            UsageFilterDTO::open('topic', 'Forum/Category'),
            UsageFilterDTO::open('q', 'Forum/Category'),
            UsageFilterDTO::open('category', 'Forum/Category'),
            UsageFilterDTO::open('q', 'Forum/Search'),
            UsageFilterDTO::open('category', 'Forum/Search'),
        ];
    }

    /**
     * The forum's front page, for the menu editor (Sitio web → Navegación). The link itself is
     * added once, when the module is first enabled (ForumMenuLinkSeeder).
     *
     * @return array<ModuleRouteDTO>
     */
    public function registerRoutes(): array
    {
        return [
            new ModuleRouteDTO(
                routeName: 'forum.index',
                label: __('forum::messages.title'),
                module: $this->moduleName(),
            ),
        ];
    }

    /**
     * @return array<class-string<Page>>
     */
    public function registerFilamentPages(): array
    {
        return [ForumSettingsPage::class, ForumModerationPage::class];
    }

    /**
     * @return array<class-string>
     */
    public function registerFilamentWidgets(): array
    {
        return [ForumActivityWidget::class];
    }

    /**
     * Never fails the write: the nightly media sync settles what a failure missed.
     */
    private static function refreshPortrait(string $characterId): void
    {
        try {
            resolve(RefreshForumImagesOnActivity::class)->character($characterId);
        } catch (Throwable $exception) {
            Log::warning('[Forum] Could not refresh the media library after a character changed.', ['exception' => $exception::class]);
        }
    }

    /**
     * Whether a saved or deleted post had or has images, so most posts queue no refresh.
     */
    private static function touchesImages(PostModel $post): bool
    {
        foreach ([$post->getOriginal('body'), $post->getAttribute('body')] as $body) {
            $json = json_encode($body, JSON_UNESCAPED_SLASHES);
            if (is_string($json) && (str_contains($json, ImageNode::FOLDER) || str_contains($json, ImageNode::EXTERNAL_FOLDER) || str_contains($json, '"embed"'))) {
                return true;
            }
        }

        return false;
    }

    private static function requesterKey(Request $request): string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_scalar($id) ? (string) $id : (string) $request->ip();
    }
}
