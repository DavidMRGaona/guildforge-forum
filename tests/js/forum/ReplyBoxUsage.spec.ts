import { mount } from '@vue/test-utils';
import { defineComponent, h } from 'vue';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { trackUsage } from '@/utils/analytics';
import ReplyBox from '../../../resources/js/components/forum/ReplyBox.vue';
import type { ForumReplySettings } from '../../../resources/js/types/forum';
import { signIn } from '../support/page';

vi.mock('@/utils/analytics', () => ({ trackFilter: vi.fn(), trackUsage: vi.fn() }));

const quote = vi.fn();
// Only what the box asks of its editor
const EditorStub = defineComponent({
    name: 'PostEditor',
    setup(_props, { expose }): () => ReturnType<typeof h> {
        expose({ quote, focus: vi.fn() });

        return () => h('div');
    },
});

const reply = {
    canPost: true,
    postUrl: '/foro/temas/1/mensajes',
    mentionsUrl: null,
} as unknown as ForumReplySettings;

describe('ReplyBox usage', () => {
    beforeEach(() => {
        vi.mocked(trackUsage).mockClear();
        quote.mockReset();
    });

    it('counts a quotation once, with no properties', () => {
        signIn();
        const wrapper = mount(ReplyBox, {
            props: {
                reply,
                draftKey: 'draft',
                isClosed: false,
                label: 'Tu respuesta',
                submitLabel: 'Responder',
                sending: false,
                error: null,
                signInSuffix: 'para responder.',
            },
            global: { stubs: { PostEditor: EditorStub } },
        });

        (wrapper.vm as unknown as { quote: (s: { postId: string; text: string }) => void }).quote({
            postId: 'post-1',
            text: 'Hola',
        });

        expect(quote).toHaveBeenCalledWith({ postId: 'post-1', text: 'Hola' });
        expect(trackUsage).toHaveBeenCalledTimes(1);
        expect(trackUsage).toHaveBeenCalledWith('forum.reply.quoted');
    });
});
