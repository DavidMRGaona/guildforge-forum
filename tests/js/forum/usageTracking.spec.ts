import { mount } from '@vue/test-utils';
import { router } from '@inertiajs/vue3';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { FormSelect } from '@/components/form';
import { trackFilter } from '@/utils/analytics';
import DiscussionFilters from '../../../resources/js/components/forum/DiscussionFilters.vue';
import ForumSearchForm from '../../../resources/js/components/forum/ForumSearchForm.vue';
import type { ForumListFilters } from '../../../resources/js/types/forum';

vi.mock('@/utils/analytics', () => ({ trackFilter: vi.fn(), trackUsage: vi.fn() }));

const FILTERS: ForumListFilters = {
    topic: null,
    unread: false,
    following: false,
    topics: [{ key: '0b1f2c3d-0000-4000-8000-000000000001', label: 'Pathfinder' }],
    canFilterUnread: true,
    baseUrl: '/foro/c/general',
};

describe('the forum reports what people filter and search by', () => {
    beforeEach(() => {
        vi.mocked(trackFilter).mockClear();
        vi.mocked(router.get).mockClear();
    });

    it('says which list was chosen, and none when going back to all', async () => {
        const wrapper = mount(DiscussionFilters, {
            props: { filters: { ...FILTERS, following: true } },
        });
        const buttons = wrapper.findAll('[role="group"] button');

        await buttons[1]?.trigger('click');
        await buttons[0]?.trigger('click');

        expect(trackFilter).toHaveBeenNthCalledWith(1, 'show', 'unread');
        expect(trackFilter).toHaveBeenNthCalledWith(2, 'show', null);
        expect(trackFilter).toHaveBeenCalledTimes(2);
    });

    it('does not count pressing the list already shown', async () => {
        const wrapper = mount(DiscussionFilters, { props: { filters: FILTERS } });

        await wrapper.findAll('[role="group"] button')[0]?.trigger('click');

        expect(trackFilter).not.toHaveBeenCalled();
    });

    it('says a topic was chosen and cleared', () => {
        const wrapper = mount(DiscussionFilters, { props: { filters: FILTERS } });
        const select = wrapper.getComponent(FormSelect);

        select.vm.$emit('update:modelValue', FILTERS.topics[0]?.key);
        expect(trackFilter).toHaveBeenLastCalledWith('topic', FILTERS.topics[0]?.key);
        expect(trackFilter).toHaveBeenCalledBefore(vi.mocked(router.get));
    });

    it('says a topic was cleared with null', () => {
        const key = FILTERS.topics[0]?.key ?? null;
        const wrapper = mount(DiscussionFilters, {
            props: { filters: { ...FILTERS, topic: key } },
        });

        wrapper.getComponent(FormSelect).vm.$emit('update:modelValue', null);

        expect(trackFilter).toHaveBeenCalledWith('topic', null);
    });

    it('says the text and the category of a search that changed', async () => {
        const wrapper = mount(ForumSearchForm, {
            props: { action: '/foro/buscar', categories: [{ slug: 'rol', name: 'Rol', depth: 0 }] },
        });
        await wrapper.get('input[name="q"]').setValue('dados');
        wrapper.getComponent(FormSelect).vm.$emit('update:modelValue', 'rol');
        await wrapper.get('form').trigger('submit');

        expect(trackFilter).toHaveBeenCalledWith('q', 'dados');
        expect(trackFilter).toHaveBeenCalledWith('category', 'rol');
    });

    it('does not count again what the search already had', async () => {
        const wrapper = mount(ForumSearchForm, {
            props: {
                action: '/foro/buscar',
                query: 'dados',
                category: 'rol',
                categories: [{ slug: 'rol', name: 'Rol', depth: 0 }],
            },
        });

        await wrapper.get('form').trigger('submit');

        expect(trackFilter).not.toHaveBeenCalled();
    });

    it('sends null for what the search cleared', async () => {
        const wrapper = mount(ForumSearchForm, {
            props: {
                action: '/foro/buscar',
                query: 'dados',
                category: 'rol',
                categories: [{ slug: 'rol', name: 'Rol', depth: 0 }],
            },
        });
        await wrapper.get('input[name="q"]').setValue('');
        wrapper.getComponent(FormSelect).vm.$emit('update:modelValue', null);
        await wrapper.get('form').trigger('submit');

        expect(trackFilter).toHaveBeenCalledWith('q', null);
        expect(trackFilter).toHaveBeenCalledWith('category', null);
    });

    it('says nothing about a search left empty', async () => {
        const wrapper = mount(ForumSearchForm, { props: { action: '/foro/buscar' } });

        await wrapper.get('form').trigger('submit');

        expect(trackFilter).not.toHaveBeenCalled();
    });
});
