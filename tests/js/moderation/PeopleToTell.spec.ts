import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import DiscussionModeration from '../../../resources/js/components/moderation/DiscussionModeration.vue';
import type {
    ForumConversation,
    ForumDiscussionModeration,
} from '../../../resources/js/types/forum';

/** How many people hear of it is asked for when the dialog opens, and never holds it up */

const PEOPLE_URL = '/foro/temas/d-1/moderacion/avisados';
const fetchMock = vi.fn();

const moderation: ForumDiscussionModeration = {
    queueUrl: '/foro/moderacion',
    suspendUrl: null,
    actionsUrl: '/foro/temas/d-1/moderacion',
    deleteUrl: '/foro/temas/d-1',
    moveTargets: [],
    splitUrl: null,
    mergeUrl: null,
    mergeTargetUrl: null,
    splitCategories: [],
    peopleToTellUrl: PEOPLE_URL,
    limits: { titleMin: 3, titleMax: 120, reasonMax: 500, hiddenReasonMax: 300, splitMax: 500 },
};

const discussion: ForumConversation = {
    id: 'd-1',
    number: 1,
    title: 'Mesa del viernes',
    url: '/foro/t/1-mesa-del-viernes',
    isClosed: false,
    isPinned: false,
    isHidden: false,
    isAwaitingApproval: false,
    topics: [],
    // Only what the menu reads
    category: { name: 'General', url: '/foro/c/general', parent: null } as never,
    follow: null,
};

function told(writers: number): Response {
    return new Response(JSON.stringify({ starter: true, writers }), { status: 200 });
}

function element<T extends HTMLElement>(testId: string): T {
    const found = document.body.querySelector<T>(`[data-testid="${testId}"]`);
    if (found === null) {
        throw new Error(`No ${testId}`);
    }

    return found;
}

function menu(): (action: string) => Promise<void> {
    const wrapper = mount(DiscussionModeration, {
        attachTo: document.body,
        props: { discussion, moderation },
    });

    return async (action) => {
        wrapper.findComponent({ name: 'ModerationMenu' }).vm.$emit('select', action);
        await flushPromises();
    };
}

beforeAll(() => {
    // jsdom has no modal dialogs
    HTMLDialogElement.prototype.showModal = function showModal(this: HTMLDialogElement): void {
        this.open = true;
    };
    HTMLDialogElement.prototype.close = function close(this: HTMLDialogElement): void {
        this.open = false;
    };
});

beforeEach(() => {
    fetchMock.mockReset();
    vi.stubGlobal('fetch', fetchMock);
});

afterEach(() => {
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
});

describe('who will be told', () => {
    it('is asked for when hiding or deleting opens, never before nor for anything else', async () => {
        fetchMock.mockImplementation(() => Promise.resolve(told(3)));
        const open = menu();
        await flushPromises();
        await open('rename');
        await open('close');
        expect(fetchMock).not.toHaveBeenCalled();

        await open('hide');
        await open('delete');

        expect(fetchMock.mock.calls.map(([url]) => url)).toEqual([PEOPLE_URL, PEOPLE_URL]);
        expect(element('moderation-people-to-tell').textContent).toContain('a 3 personas más');
    });

    it.each([
        ['the network fails', (): Promise<Response> => Promise.reject(new Error('offline'))],
        [
            'there are too many requests',
            (): Promise<Response> => Promise.resolve(new Response('', { status: 429 })),
        ],
    ])('leaves the dialog working without the number when %s', async (_, answer) => {
        fetchMock.mockImplementation(answer);
        await menu()('hide');

        expect(element('moderation-people-to-tell').textContent?.trim()).toBe('');
        expect(document.body.querySelector('dialog[open] [role="alert"]')).toBeNull();
        const reason = element<HTMLTextAreaElement>('moderation-reason');
        reason.value = 'Es publicidad o spam.';
        reason.dispatchEvent(new Event('input'));
        await flushPromises();
        expect(element<HTMLButtonElement>('moderation-submit').disabled).toBe(false);
    });

    it('never shows an answer to an earlier opening', async () => {
        let answerFirst: (response: Response) => void = () => undefined;
        fetchMock
            .mockImplementationOnce(() => new Promise((resolve) => (answerFirst = resolve)))
            .mockImplementationOnce(() => Promise.resolve(told(2)));
        const open = menu();
        await open('hide');
        await open('delete');

        answerFirst(told(9));
        await flushPromises();

        expect(element('moderation-people-to-tell').textContent).toContain('a 2 personas más');
    });
});
