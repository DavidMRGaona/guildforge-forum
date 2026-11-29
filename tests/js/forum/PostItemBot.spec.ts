import { mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import PostItem from '../../../resources/js/components/forum/PostItem.vue';
import type { ForumPost } from '../../../resources/js/types/forum';

beforeAll(() => {
    HTMLDialogElement.prototype.showModal = function showModal(this: HTMLDialogElement): void {
        this.open = true;
    };
    HTMLDialogElement.prototype.close = function close(this: HTMLDialogElement): void {
        this.open = false;
    };
});

afterEach(() => {
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
});

function aPost(overrides: Partial<ForumPost> = {}): ForumPost {
    return {
        id: 'post-1',
        number: 2,
        authorId: 'author-1',
        authorName: 'Jane Doe',
        authorTitle: null,
        isStarter: false,
        status: 'visible',
        html: '<p>Hola</p>',
        placeholder: null,
        quoteText: 'Hola',
        publishedAt: '2026-11-12T10:00:00+01:00',
        publishedLabel: '12/11/2026 10:00',
        editedAt: null,
        editedLabel: null,
        url: '/foro/t/7-partida/2',
        canEdit: false,
        canDelete: false,
        document: null,
        updateUrl: null,
        deleteUrl: null,
        hiddenReason: null,
        moderationUrl: null,
        reportUrl: null,
        likes: { count: 0, liked: false, names: [], others: 0, canLike: false, url: null },
        character: null,
        characterId: null,
        ...overrides,
    };
}

function mounted(post: ForumPost, titleUrl: string | null = null): VueWrapper {
    return mount(PostItem, {
        attachTo: document.body,
        props: {
            post,
            focused: false,
            canQuote: true,
            editor: {
                uploadUrl: null,
                maxImages: 10,
                imageTypes: ['image/png'],
                externalImageUrl: null,
                externalImageHosts: [],
                embedUrl: null,
                embedServices: [],
            },
            mentionsUrl: null,
            mentionNames: {},
            titleUrl,
        },
    });
}

describe('a post written by a bot', () => {
    it('draws the «Bot» label next to the name, without a card', () => {
        const wrapper = mounted(
            aPost({ authorName: 'Asociación de ejemplo', authorIsBot: true, authorCardUrl: null })
        );

        const author = wrapper.get('[data-testid="post-author"]');
        expect(author.get('[data-testid="post-author-name"]').text()).toBe('Asociación de ejemplo');
        expect(author.get('[data-testid="post-author-bot"]').text()).toBe('Bot');
        expect(author.find('button').exists()).toBe(false);
    });

    it('draws no label for a person', () => {
        expect(mounted(aPost()).find('[data-testid="post-author-bot"]').exists()).toBe(false);
        expect(
            mounted(aPost({ authorIsBot: false }))
                .find('[data-testid="post-author-bot"]')
                .exists()
        ).toBe(false);
    });

    it('draws no label without a name to put it next to', () => {
        const wrapper = mounted(aPost({ authorName: null, authorIsBot: true }));

        expect(wrapper.find('[data-testid="post-author-bot"]').exists()).toBe(false);
    });
});
