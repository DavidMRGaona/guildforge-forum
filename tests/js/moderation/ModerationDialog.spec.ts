import { mount } from '@vue/test-utils';
import { beforeAll, describe, expect, it } from 'vitest';
import { nextTick } from 'vue';
import { FormCheckbox, FormSelect } from '@/components/form';
import ModerationDialog from '../../../resources/js/components/moderation/ModerationDialog.vue';

beforeAll(() => {
    // jsdom has no modal dialogs
    HTMLDialogElement.prototype.showModal = function showModal(this: HTMLDialogElement): void {
        this.open = true;
    };
    HTMLDialogElement.prototype.close = function close(this: HTMLDialogElement): void {
        this.open = false;
    };
});

async function opened(props: Record<string, unknown>): Promise<ReturnType<typeof mount>> {
    const wrapper = mount(ModerationDialog, {
        props: { modelValue: false, title: 'Borrar el tema', confirmLabel: 'Borrar', ...props },
        attachTo: document.body,
    });
    await wrapper.setProps({ modelValue: true });
    await nextTick();

    return wrapper;
}

function field(testId: string): HTMLInputElement {
    const element = document.body.querySelector<HTMLInputElement>(`[data-testid="${testId}"]`);
    if (element === null) {
        throw new Error(`No ${testId}`);
    }

    return element;
}

describe('ModerationDialog', () => {
    it('waits for the box to be ticked before something irreversible', async () => {
        const wrapper = await opened({
            askReason: true,
            confirmation: 'Entiendo que no se puede deshacer',
            danger: true,
        });
        const submit = field('moderation-submit');

        expect(submit.disabled).toBe(true);

        field('moderation-reason').value = '  Spam  ';
        field('moderation-reason').dispatchEvent(new Event('input'));
        const box = field('moderation-confirmation');
        // The site's checkbox: the native input stays, hidden, inside its label
        expect(wrapper.findComponent(FormCheckbox).exists()).toBe(true);
        expect(box.querySelector('input')?.classList.contains('sr-only')).toBe(true);
        box.querySelector('input')?.click();
        await nextTick();
        expect(submit.disabled).toBe(false);

        submit.closest('form')?.dispatchEvent(new Event('submit'));
        await nextTick();

        expect(wrapper.emitted('confirm')).toEqual([[{ reason: 'Spam', title: '', category: '' }]]);
    });

    it('needs a reason when whoever wrote what goes will read it, and says who', async () => {
        const wrapper = await opened({ reasonReaders: 'discussion', reasonMax: 500 });
        const submit = field('moderation-submit');
        const reason = field('moderation-reason');

        expect(document.body.textContent).toContain('Lo leerá quien abrió el tema');
        expect(document.body.textContent).not.toContain('Motivo (opcional)');
        expect(submit.disabled).toBe(true);

        reason.value = '   ';
        reason.dispatchEvent(new Event('input'));
        await nextTick();
        expect(submit.disabled).toBe(true);

        const usual = wrapper.findComponent(FormSelect);
        usual.vm.$emit('update:modelValue', 'Es publicidad o spam.');
        await nextTick();
        expect(reason.value).toBe('Es publicidad o spam.');
        expect(submit.disabled).toBe(false);

        // Another usual one takes its place; words of one's own are never lost
        usual.vm.$emit('update:modelValue', 'Está repetido.');
        await nextTick();
        expect(reason.value).toBe('Está repetido.');
        reason.value = 'Mira el tema 12.';
        reason.dispatchEvent(new Event('input'));
        usual.vm.$emit('update:modelValue', 'Es publicidad o spam.');
        await nextTick();
        expect(reason.value).toBe('Es publicidad o spam. Mira el tema 12.');
    });

    it('says why it cannot go on when a usual reason makes the text too long', async () => {
        const wrapper = await opened({ reasonReaders: 'post', reasonMax: 30 });
        const reason = field('moderation-reason');
        reason.value = 'Mira el tema 12, por favor.';
        reason.dispatchEvent(new Event('input'));
        await nextTick();
        expect(document.body.querySelector('[data-testid="moderation-reason-error"]')).toBeNull();

        wrapper.findComponent(FormSelect).vm.$emit('update:modelValue', 'Está repetido.');
        await nextTick();

        const error = field('moderation-reason-error');
        expect(field('moderation-submit').disabled).toBe(true);
        expect(error.textContent).toContain('El motivo es demasiado largo: 42 de 30 caracteres.');
        expect(reason.getAttribute('aria-describedby')?.split(' ')).toContain(error.id);
        expect(reason.getAttribute('aria-invalid')).toBe('true');
    });

    it('says who reads the reason and how many others are told without it', async () => {
        const wrapper = await opened({
            reasonReaders: 'discussion',
            peopleToTell: { starter: true, writers: 3 },
        });
        const people = field('moderation-people-to-tell');

        expect(document.body.textContent).toContain('Lo leerá quien abrió el tema');
        expect(people.textContent).toContain('Se avisará, sin el motivo, a 3 personas más');
        expect(field('moderation-reason').getAttribute('aria-describedby')).toContain(people.id);
        expect(document.body.textContent).toContain(
            'Si el problema está en el título, cámbialo antes'
        );

        await wrapper.setProps({ peopleToTell: { starter: false, writers: 1 } });
        expect(document.body.textContent).toContain('no le llegará ningún aviso');
        expect(document.body.textContent).not.toContain('Lo leerá quien abrió el tema');
        expect(people.textContent).toContain('a 1 persona más que ha escrito');
        await wrapper.setProps({ peopleToTell: { starter: true, writers: 0 } });
        expect(people.textContent).toContain('No hay nadie más a quien avisar.');
        // Nothing is said while the number is on its way, or when it never comes
        await wrapper.setProps({ peopleToTell: null });
        expect(people.textContent?.trim()).toBe('');
        expect(document.body.textContent).toContain('Lo leerá quien abrió el tema');
        await wrapper.setProps({ reasonReaders: 'post', peopleToTell: null });
        expect(document.body.textContent).not.toContain('Si el problema está en el título');
    });

    it('asks for no usual reason when it only stays in the log', async () => {
        const wrapper = await opened({ askReason: true });

        expect(wrapper.findComponent(FormSelect).exists()).toBe(false);
        expect(field('moderation-submit').disabled).toBe(false);
    });

    it('asks for a title within bounds when renaming', async () => {
        const wrapper = await opened({
            askTitle: true,
            initialTitle: 'Mesa del viernes',
            titleMin: 3,
            titleMax: 120,
        });
        const title = field('moderation-title');

        expect(title.value).toBe('Mesa del viernes');
        title.value = 'ab';
        title.dispatchEvent(new Event('input'));
        await nextTick();
        expect(field('moderation-submit').disabled).toBe(true);

        title.value = 'Mesa del sábado';
        title.dispatchEvent(new Event('input'));
        await nextTick();
        field('moderation-submit').closest('form')?.dispatchEvent(new Event('submit'));
        await nextTick();

        expect(wrapper.emitted('confirm')?.[0]).toEqual([
            { reason: '', title: 'Mesa del sábado', category: '' },
        ]);
    });

    it('offers the categories a discussion may move to', async () => {
        const wrapper = await opened({
            moveTargets: [{ id: 'c-1', name: 'Dudas', parentName: 'General' }],
        });

        expect(document.body.querySelector('select')).toBeNull();
        const select = wrapper.getComponent(FormSelect);
        expect(select.props('placeholder')).toBe('Elige una categoría');
        // A subcategory goes under its category, which is not a target here (forum#108)
        expect(select.props('options')).toEqual([
            { value: 'parent:name:General', label: 'General', disabled: true },
            { value: 'c-1', label: 'Dudas', level: 1 },
        ]);
        expect(field('moderation-submit').disabled).toBe(true);

        select.vm.$emit('update:modelValue', 'c-1');
        await nextTick();
        expect(field('moderation-submit').disabled).toBe(false);
    });
});
