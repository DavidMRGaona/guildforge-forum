<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import type { JSONContent } from '@tiptap/core';
import { EyeOff, Lock, Pin } from '@lucide/vue';
import { FormCheckbox } from '@/components/form';
import { useAuth } from '@/composables/useAuth';
import AuthorFilterNotice from '../../components/forum/AuthorFilterNotice.vue';
import FollowSelect from '../../components/forum/FollowSelect.vue';
import MovedPostsNotice from '../../components/forum/MovedPostsNotice.vue';
import ForumBreadcrumbs from '../../components/forum/ForumBreadcrumbs.vue';
import MergedNotice from '../../components/live/MergedNotice.vue';
import NewPostsNotice from '../../components/live/NewPostsNotice.vue';
import TypingNotice from '../../components/live/TypingNotice.vue';
import PostItem from '../../components/forum/PostItem.vue';
import ReplyBox from '../../components/forum/ReplyBox.vue';
import DiscussionModeration from '../../components/moderation/DiscussionModeration.vue';
import SplitPosts from '../../components/moderation/SplitPosts.vue';
import { useNewPosts } from '../../composables/useNewPosts';
import { provideAuthorCards } from '../../composables/useAuthorCards';
import { provideMergedDiscussion } from '../../composables/useMergedDiscussion';
import { useReadTracker } from '../../composables/useReadTracker';
import { useSplitSelection } from '../../composables/useSplitSelection';
import { useTyping } from '../../composables/useTyping';
import { DISCUSSION_EVENTS, discussionChannel, useChannelFeed } from '../../live/channels';
import { liveNewPosts } from '../../live/transports';
import { sendJson } from '../../forum/api';
import type {
    ForumAuthorFilter,
    ForumConversation,
    ForumDiscussionModeration,
    ForumMovedPosts,
    ForumPagination,
    ForumPost,
    ForumReplySettings,
} from '../../types/forum';

const props = defineProps<{
    discussion: ForumConversation;
    posts: ForumPost[];
    /** Where posts of this page's numbers went, when moderation moved them away */
    moved?: ForumMovedPosts[];
    pagination: ForumPagination;
    /** Set when the page shows one person's messages only */
    filter?: ForumAuthorFilter | null;
    focusNumber: number | null;
    lastReadNumber: number | null;
    mentionNames: Record<string, string>;
    reply: ForumReplySettings;
    readUrl: string | null;
    moderation: ForumDiscussionModeration | null;
}>();

const { t } = useI18n();
const { user } = useAuth();

const list = ref<HTMLElement | null>(null);
const editor = ref<InstanceType<typeof ReplyBox> | null>(null);
const sending = ref(false);
const replyError = ref<string | null>(null);

const breadcrumbs = computed(() => [
    { name: t('forum.title'), url: '/foro' },
    ...(props.discussion.category.parent ? [props.discussion.category.parent] : []),
    { name: props.discussion.category.name, url: props.discussion.category.url },
]);

const isLastPage = computed(() => props.pagination.nextUrl === null);
// The end of the discussion is where what comes in goes: not on a page of one person's messages
const atTheEnd = computed(() => isLastPage.value && !props.filter);

const tracker = useReadTracker({
    readUrl: props.readUrl,
    lastReadNumber: props.lastReadNumber,
    container: list,
    // The address follows the post at the top of the screen, without a new history entry
    onTopPost: (url) => {
        if (!props.filter && window.location.pathname !== url) {
            window.history.replaceState(window.history.state, '', url);
        }
    },
    // A mark refused because the discussion was merged shows the way to where it went
    onMerged: (target) => live.markMerged(target),
});

// New posts after the last one, while the page is open: only where the end of the discussion
// is on the page (the last one), so what comes in goes right after what the reader has. They
// come through the discussion's real-time channel when there is one, by consultation otherwise
const channel = useChannelFeed(() => discussionChannel(props.discussion.id), DISCUSSION_EVENTS);
const live = useNewPosts({
    posts: () => props.posts,
    transport: liveNewPosts(props.discussion.id, channel),
    enabled: atTheEnd,
});
// Following, mentioning or moderating from this page also learns that it was merged
provideMergedDiscussion((target) => live.markMerged(target));

// The authors' cards, kept while the page shows this discussion (their counts are of this one)
const authorCards = provideAuthorCards();
watch(
    () => props.discussion.id,
    () => authorCards.clear()
);
const allMentionNames = computed(() => ({ ...props.mentionNames, ...live.mentionNames.value }));

// «Typing…» among the readers of the last page, named only from what the page shows
const typing = useTyping({
    channel,
    selfId: () => user.value?.id ?? null,
    names: () => {
        const names: Record<string, string> = { ...allMentionNames.value };
        for (const post of live.posts.value) {
            if (post.authorId !== null && post.authorName !== null) {
                names[post.authorId.toLowerCase()] = post.authorName;
            }
        }

        return names;
    },
});

// Posts in their order, each run of moved ones in its place (posts awaiting approval last)
type Entry =
    | { key: string; post: ForumPost; moved?: never }
    | { key: string; moved: ForumMovedPosts; post?: never };
const entries = computed<Entry[]>(() => {
    const placed = [
        ...live.posts.value.map((post) => ({
            at: post.number ?? Number.MAX_SAFE_INTEGER,
            entry: { key: post.id, post },
        })),
        ...(props.moved ?? []).map((moved) => ({
            at: moved.fromNumber,
            entry: { key: `moved-${moved.fromNumber}`, moved },
        })),
    ];

    return placed.sort((a, b) => a.at - b.at).map(({ entry }) => entry);
});

// Choosing posts to split off, kept across the discussion's pages in this tab
const selection = useSplitSelection(props.discussion.id);
const choosing = computed(
    () => selection.active.value && (props.moderation?.splitUrl ?? null) !== null
);
const choosable = (post: ForumPost): boolean => post.number !== null && post.number > 1;

// The tracker watches the posts that arrive too, and counts them read only once they were seen
watch(
    () => live.posts.value.length,
    () => {
        // Whoever was typing just posted
        typing.clear(live.posts.value.at(-1)?.authorId ?? null);
        void nextTick(() => tracker.refresh());
    }
);

onMounted(() => {
    if (props.focusNumber === null) {
        return;
    }

    void nextTick(() => {
        const target = document.getElementById(`post-${props.focusNumber}`);
        target?.scrollIntoView({ block: 'start' });
        target?.focus({ preventScroll: true });
    });
});

function onQuote(source: { postId: string; text: string }): void {
    editor.value?.quote(source);
    editor.value?.focus();
}

function refresh(): void {
    router.reload({
        only: ['posts', 'mentionNames'],
        // What the page holds is now the server's: what came in afterwards is asked for again
        onSuccess: () => live.reset(),
    });
}

async function send(document: JSONContent, characterId: string | null): Promise<void> {
    sending.value = true;
    replyError.value = null;
    const answer = await sendJson<{ post: { number: number | null } }>(
        props.reply.postUrl,
        'POST',
        { document, character: characterId }
    );
    sending.value = false;

    if (answer.ok) {
        editor.value?.clear();
        const number = answer.data?.post.number ?? null;
        router.visit(
            number === null || number === 1
                ? props.discussion.url
                : `${props.discussion.url}/${number}`
        );

        return;
    }

    // The discussion was merged into another while this page stayed open
    if (answer.status === 410 && answer.mergedInto) {
        live.markMerged(answer.mergedInto);
        replyError.value = t('forum.live.mergedReply', { title: answer.mergedInto.title });

        return;
    }

    replyError.value =
        answer.status === 419 || answer.status === 401
            ? t('forum.editor.errors.session')
            : (answer.message ?? t('forum.posts.errors.save'));
}
</script>

<template>
    <div class="bg-surface shadow">
        <div class="mx-auto max-w-4xl px-4 py-6 sm:px-6 lg:px-8">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <ForumBreadcrumbs :items="breadcrumbs" />
                <div v-if="moderation" class="flex flex-wrap items-center gap-1">
                    <Link
                        :href="moderation.queueUrl"
                        class="inline-flex min-h-[44px] items-center rounded-md px-3 text-sm text-(--color-text-secondary) hover:bg-(--color-bg-muted) hover:text-(--color-text-primary)"
                        >{{ t('forum.moderation.queueLink') }}</Link
                    >
                    <DiscussionModeration
                        :discussion="discussion"
                        :moderation="moderation"
                        @split="selection.start()"
                    />
                </div>
            </div>
            <h1
                class="mt-2 text-2xl font-bold tracking-tight break-words text-base-primary sm:text-3xl"
            >
                {{ discussion.title }}
            </h1>
            <p
                v-if="discussion.isAwaitingApproval"
                class="mt-3 rounded-md border border-default bg-muted px-3 py-2 text-sm text-base-secondary"
                data-testid="discussion-awaiting-approval"
            >
                {{ t('forum.moderation.awaitingApproval') }}
            </p>
            <div
                v-if="
                    discussion.isPinned ||
                    discussion.isClosed ||
                    discussion.isHidden ||
                    discussion.topics.length > 0
                "
                class="mt-3 flex flex-wrap items-center gap-2 text-sm"
            >
                <span
                    v-if="discussion.isPinned"
                    class="inline-flex items-center gap-1 rounded-full bg-primary-light px-2 py-0.5 text-xs font-medium text-primary"
                >
                    <Pin class="h-3 w-3" aria-hidden="true" />
                    {{ t('forum.discussions.pinned') }}
                </span>
                <span
                    v-if="discussion.isClosed"
                    class="inline-flex items-center gap-1 rounded-full bg-muted px-2 py-0.5 text-xs font-medium text-base-secondary"
                >
                    <Lock class="h-3 w-3" aria-hidden="true" />
                    {{ t('forum.discussions.closed') }}
                </span>
                <span
                    v-if="discussion.isHidden"
                    class="inline-flex items-center gap-1 rounded-full bg-muted px-2 py-0.5 text-xs font-medium text-base-secondary"
                >
                    <EyeOff class="h-3 w-3" aria-hidden="true" />
                    {{ t('forum.discussions.hidden') }}
                </span>
                <span
                    v-for="topic in discussion.topics"
                    :key="topic.key"
                    class="rounded-full border border-default px-2 py-0.5 text-xs text-base-secondary"
                >
                    {{ topic.label }}
                </span>
            </div>
            <FollowSelect
                v-if="discussion.follow"
                class="mt-4"
                :follow="discussion.follow"
                :discussion-id="discussion.id"
            />
        </div>
    </div>

    <div
        class="mx-auto max-w-4xl space-y-6 px-4 py-6 sm:px-6 lg:px-8"
        :class="{ 'pb-40 sm:pb-28': choosing }"
    >
        <div
            v-if="choosing"
            class="rounded-lg border border-default bg-primary-light px-4 py-3 text-sm text-base-primary"
            data-testid="split-intro"
        >
            <p class="font-medium">{{ t('forum.moderation.discussion.splitChoosing') }}</p>
            <p class="mt-1 text-base-secondary">
                {{ t('forum.moderation.discussion.splitChoosingHelp') }}
            </p>
        </div>
        <AuthorFilterNotice v-if="filter" :filter="filter" />
        <nav
            v-if="pagination.pageCount > 1"
            :aria-label="t('forum.posts.pagesTop')"
            class="flex flex-wrap items-center justify-between gap-2 text-sm"
        >
            <div class="flex gap-2">
                <Link
                    v-if="pagination.firstUrl"
                    :href="pagination.firstUrl"
                    class="forum-page-link"
                    >{{ t('forum.posts.first') }}</Link
                >
                <Link
                    v-if="pagination.previousUrl"
                    :href="pagination.previousUrl"
                    class="forum-page-link"
                    rel="prev"
                    >{{ t('forum.posts.previous') }}</Link
                >
            </div>
            <span class="text-base-secondary">{{
                t('forum.posts.pageOf', { page: pagination.page, count: pagination.pageCount })
            }}</span>
            <div class="flex gap-2">
                <Link
                    v-if="pagination.nextUrl"
                    :href="pagination.nextUrl"
                    class="forum-page-link"
                    rel="next"
                    >{{ t('forum.posts.next') }}</Link
                >
                <Link
                    v-if="pagination.lastUrl"
                    :href="pagination.lastUrl"
                    class="forum-page-link"
                    >{{ t('forum.posts.last') }}</Link
                >
            </div>
        </nav>

        <div ref="list" class="space-y-4">
            <!-- One block of posts divided by lines (no menu may be clipped: no overflow-hidden) -->
            <div
                v-if="entries.length > 0"
                class="forum-post-list divide-y divide-[var(--color-border)] rounded-lg border border-default bg-surface"
            >
                <template v-for="entry in entries" :key="entry.key">
                    <MovedPostsNotice v-if="entry.moved" :moved="entry.moved" />
                    <div v-else-if="entry.post">
                        <FormCheckbox
                            v-if="choosing && choosable(entry.post)"
                            class="w-full border-b border-(--color-border) bg-(--color-bg-muted) px-4 py-3 hover:bg-(--color-bg-muted)"
                            :model-value="selection.has(entry.post.number ?? 0)"
                            data-testid="split-pick"
                            @update:model-value="selection.toggle(entry.post.number ?? 0)"
                        >
                            <span class="text-base-primary">{{
                                t('forum.moderation.discussion.splitPick', {
                                    number: entry.post.number,
                                })
                            }}</span>
                        </FormCheckbox>
                        <PostItem
                            :post="entry.post"
                            :focused="
                                entry.post.number !== null && entry.post.number === focusNumber
                            "
                            :can-quote="reply.canPost"
                            :editor="reply"
                            :characters="reply.characters ?? null"
                            :mentions-url="reply.mentionsUrl"
                            :mention-names="allMentionNames"
                            :hidden-reason-max="moderation?.limits.hiddenReasonMax"
                            :reason-max="moderation?.limits.reasonMax"
                            :suspend-url="moderation?.suspendUrl ?? null"
                            :title-url="moderation?.titleUrl ?? null"
                            :can-empty="moderation?.canEmptyPosts ?? false"
                            :viewer-id="user?.id ?? null"
                            @quote="onQuote"
                            @changed="refresh"
                        />
                    </div>
                </template>
            </div>
            <NewPostsNotice :posts="live.unseen.value" @acknowledge="live.acknowledge" />
            <TypingNotice v-if="atTheEnd" :people="typing.people.value" />
            <MergedNotice :target="live.mergedInto.value" />
        </div>

        <nav
            v-if="pagination.pageCount > 1"
            :aria-label="t('forum.posts.pagesBottom')"
            class="flex flex-wrap items-center justify-between gap-2 text-sm"
        >
            <Link
                v-if="pagination.previousUrl"
                :href="pagination.previousUrl"
                class="forum-page-link"
                rel="prev"
                >{{ t('forum.posts.previous') }}</Link
            >
            <span v-else />
            <span class="text-base-secondary">{{
                t('forum.posts.pageOf', { page: pagination.page, count: pagination.pageCount })
            }}</span>
            <Link
                v-if="pagination.nextUrl"
                :href="pagination.nextUrl"
                class="forum-page-link"
                rel="next"
                >{{ t('forum.posts.next') }}</Link
            >
            <span v-else />
        </nav>

        <section aria-labelledby="forum-reply" class="space-y-3">
            <h2 id="forum-reply" class="text-lg font-semibold text-base-primary">
                {{ t('forum.posts.reply') }}
            </h2>

            <ReplyBox
                ref="editor"
                :reply="reply"
                :draft-key="`forum-reply-${discussion.id}`"
                :is-closed="discussion.isClosed"
                :is-awaiting-approval="discussion.isAwaitingApproval"
                :label="t('forum.posts.replyLabel')"
                :submit-label="t('forum.posts.send')"
                :sign-in-suffix="t('forum.posts.signInToReply')"
                :sending="sending"
                :error="replyError"
                @submit="send"
                @typing="atTheEnd && typing.notify()"
            >
                <template v-if="!atTheEnd" #intro>
                    <p class="text-sm text-base-secondary">
                        {{ t('forum.posts.replyGoesLast') }}
                    </p>
                </template>
            </ReplyBox>
        </section>
    </div>

    <SplitPosts
        v-if="choosing && moderation"
        :moderation="moderation"
        :numbers="selection.numbers.value"
        @cancel="selection.cancel()"
        @done="selection.cancel()"
    />
</template>

<style scoped>
.forum-page-link {
    display: inline-flex;
    min-height: 44px;
    align-items: center;
    border-radius: 0.375rem;
    padding: 0 0.75rem;
    font-weight: 500;
    color: var(--color-primary-link);
}

.forum-page-link:hover {
    text-decoration: underline;
}
</style>
