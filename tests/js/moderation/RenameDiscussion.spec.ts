import { flushPromises, mount } from '@vue/test-utils';
import { router } from '@inertiajs/vue3';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import DiscussionModeration from '../../../resources/js/components/moderation/DiscussionModeration.vue';
import type {
    ForumConversation,
    ForumDiscussionModeration,
} from '../../../resources/js/types/forum';

const fetchMock = vi.fn();

const moderation: ForumDiscussionModeration = {
    queueUrl: '/foro/moderacion',
    suspendUrl: null,
    actionsUrl: '/foro/temas/d-1/moderacion',
    deleteUrl: null,
    moveTargets: [],
    splitUrl: null,
    mergeUrl: null,
    mergeTargetUrl: null,
    splitCategories: [],
    peopleToTellUrl: '/foro/temas/d-1/moderacion/avisados',
    limits: { titleMin: 3, titleMax: 120, reasonMax: 500, hiddenReasonMax: 300, splitMax: 500 },
};

const discussion: ForumConversation = {
    id: 'd-1',
    number: 1,
    title: 'Mesa de Ana',
    url: '/foro/t/1-mesa-de-ana',
    isClosed: false,
    isPinned: false,
    isHidden: false,
    isAwaitingApproval: false,
    topics: [],
    // Only what the menu reads
    category: { name: 'General', url: '/foro/c/general', parent: null } as never,
    follow: null,
};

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
    fetchMock.mockResolvedValue(
        new Response(JSON.stringify({ message: 'El título ha cambiado' }), { status: 409 })
    );
    vi.stubGlobal('fetch', fetchMock);
    vi.spyOn(router, 'visit').mockImplementation(() => undefined);
});

afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
    document.body.innerHTML = '';
});

describe('renaming a discussion', () => {
    it('sends the title the dialog opened with, whatever the page shows by then', async () => {
        const wrapper = mount(DiscussionModeration, {
            attachTo: document.body,
            props: { discussion, moderation },
        });
        await wrapper.get('[data-testid="moderation-rename"]').trigger('click');
        await flushPromises();
        const dialog = [...document.querySelectorAll('dialog')].find((one) => one.open);
        const title = dialog?.querySelector<HTMLInputElement>('input[type="text"]');
        expect(title?.value).toBe('Mesa de Ana');

        await wrapper.setProps({ discussion: { ...discussion, title: 'Mesa de [dato retirado]' } });
        dialog?.querySelector('form')?.dispatchEvent(new Event('submit', { cancelable: true }));
        await flushPromises();

        const [url, options] = fetchMock.mock.calls[0] as [string, RequestInit];
        expect(url).toBe('/foro/temas/d-1/moderacion');
        expect(JSON.parse(String(options.body))).toEqual({
            action: 'rename',
            title: 'Mesa de Ana',
            from: 'Mesa de Ana',
        });
        expect(dialog?.textContent).toContain('El título ha cambiado');
    });
});
