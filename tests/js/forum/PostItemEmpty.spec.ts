import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import PostItem from '../../../resources/js/components/forum/PostItem.vue';
import type { ForumPost } from '../../../resources/js/types/forum';

const fetchMock = vi.fn();

beforeAll(() => {
    HTMLDialogElement.prototype.showModal = function showModal(this: HTMLDialogElement): void {
        this.open = true;
    };
    HTMLDialogElement.prototype.close = function close(this: HTMLDialogElement): void {
        this.open = false;
    };
});

beforeEach(() => {
    fetchMock.mockReset();
    fetchMock.mockResolvedValue(new Response('{"post":{}}', { status: 200 }));
    vi.stubGlobal('fetch', fetchMock);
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
        authorName: 'Anónimo',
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
        moderationUrl: '/foro/mensajes/post-1/moderacion',
        reportUrl: null,
        likes: { count: 0, liked: false, names: [], others: 0, canLike: false, url: null },
        character: null,
        characterId: null,
        ...overrides,
    };
}

function mounted(post: ForumPost, canEmpty = true): VueWrapper {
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
            canEmpty,
        },
    });
}

function offersToEmpty(wrapper: VueWrapper): boolean {
    return wrapper.find('[data-testid="moderation-empty"]').exists();
}

describe('emptying a post for good', () => {
    it('is offered only to whoever may, while there is something to empty', () => {
        expect(offersToEmpty(mounted(aPost()))).toBe(true);
        expect(offersToEmpty(mounted(aPost({ status: 'hidden' })))).toBe(true);
        expect(offersToEmpty(mounted(aPost(), false))).toBe(false);
        expect(offersToEmpty(mounted(aPost({ status: 'pending', number: null })))).toBe(false);
        expect(offersToEmpty(mounted(aPost({ status: 'deleted', html: null })))).toBe(false);
    });

    it('sends nothing until it has a reason for its author and its box is ticked', async () => {
        // Hidden, as it usually is by then: the replies readers see are not the ones that count
        const wrapper = mounted(aPost({ status: 'hidden', replyCount: 0, copyCount: 2 }));
        await wrapper.get('[data-testid="moderation-empty"]').trigger('click');

        const dialog = [...document.querySelectorAll('dialog')].find((one) => one.open);
        expect(dialog?.textContent).toContain('Vaciar el mensaje para siempre');
        expect(dialog?.textContent).toContain('Hay 2 mensajes que le responden o lo citan');
        expect(dialog?.textContent).toContain('sus imágenes dejan de verse en el foro');
        expect(dialog?.textContent).toContain('No repitas aquí los datos que estás quitando');

        const form = dialog?.querySelector('form');
        form?.dispatchEvent(new Event('submit', { cancelable: true }));
        await flushPromises();
        expect(fetchMock).not.toHaveBeenCalled();

        dialog?.querySelector<HTMLInputElement>('input[type="checkbox"]')?.click();
        await flushPromises();
        form?.dispatchEvent(new Event('submit', { cancelable: true }));
        await flushPromises();
        expect(fetchMock).not.toHaveBeenCalled();

        const reason = dialog?.querySelector<HTMLTextAreaElement>(
            '[data-testid="moderation-reason"]'
        );
        if (reason) {
            reason.value = 'Contiene datos personales de otra persona.';
            reason.dispatchEvent(new Event('input'));
        }
        await flushPromises();
        form?.dispatchEvent(new Event('submit', { cancelable: true }));
        await flushPromises();

        const [url, options] = fetchMock.mock.calls[0] as [string, RequestInit];
        expect(url).toBe('/foro/mensajes/post-1/moderacion');
        expect(JSON.parse(String(options.body))).toEqual({
            action: 'empty',
            confirmed: true,
            reason: 'Contiene datos personales de otra persona.',
        });
        expect(wrapper.emitted('changed')).toHaveLength(1);
    });
});
