<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { FormCheckbox, FormSelect } from '@/components/form';
import BaseButton from '@/components/ui/BaseButton.vue';
import { categoryTreeOptions } from '../../forum/categoryOptions';
import type { ForumMoveTarget, ForumPeopleToTell } from '../../types/forum';

export interface ModerationDialogFields {
    reason: string;
    title: string;
    category: string;
}

/**
 * What a moderation action asks before it runs: a reason (optional and kept in the log, or needed
 * when whoever wrote what goes will read it, with the usual ones to choose from), a new title, a category to move to, and for what cannot be undone a box to tick. Nothing is sent
 * until the form is valid.
 */
const props = withDefaults(
    defineProps<{
        modelValue: boolean;
        title: string;
        message?: string;
        confirmLabel: string;
        danger?: boolean;
        askReason?: boolean;
        /** Who will read the reason, which is then needed; null when it only stays in the log */
        reasonReaders?: 'post' | 'discussion' | 'emptied' | null;
        /** Who hears of it when a whole discussion goes, as the server counts them; null until it answers */
        peopleToTell?: ForumPeopleToTell | null;
        reasonMax?: number;
        askTitle?: boolean;
        /** The title field's label (a new title by default) */
        titleLabel?: string | null;
        initialTitle?: string;
        titleMin?: number;
        titleMax?: number;
        /** Why the title written cannot stay: it is emptied, and asked for again */
        titleError?: string | null;
        moveTargets?: ForumMoveTarget[];
        /** The category field's label («Mover a» by default) and the one it starts on */
        categoryLabel?: string | null;
        initialCategory?: string;
        confirmation?: string | null;
        busy?: boolean;
        error?: string | null;
    }>(),
    {
        message: '',
        danger: false,
        askReason: false,
        reasonReaders: null,
        peopleToTell: null,
        reasonMax: 500,
        askTitle: false,
        titleLabel: null,
        initialTitle: '',
        titleMin: 3,
        titleMax: 120,
        titleError: null,
        moveTargets: () => [],
        categoryLabel: null,
        initialCategory: '',
        confirmation: null,
        busy: false,
        error: null,
    }
);

const emit = defineEmits<{
    'update:modelValue': [value: boolean];
    confirm: [fields: ModerationDialogFields];
}>();

const usualReasonKeys = ['disrespect', 'spam', 'off_topic', 'personal_data', 'duplicate'] as const;

const { t } = useI18n();
const dialog = ref<HTMLDialogElement | null>(null);
const reason = ref('');
const usualReason = ref('');
const newTitle = ref('');
const titleField = ref<HTMLInputElement | null>(null);
const category = ref('');
const confirmed = ref(false);
const uid = Math.random().toString(36).slice(2, 10);

const asksMove = computed(() => props.moveTargets.length > 0);
const categoryOptions = computed(() => categoryTreeOptions(props.moveTargets));

const asksReason = computed(() => props.askReason || props.reasonReaders !== null);
const usualReasons = computed(() =>
    usualReasonKeys.map((key) => t(`forum.moderation.usualReasons.${key}`))
);
const usualReasonOptions = computed(() =>
    usualReasons.value.map((text) => ({ value: text, label: text }))
);

/** Who reads the reason: nobody when whoever started the discussion is not told */
const reasonHelp = computed(() => {
    if (props.reasonReaders === null) {
        return t('forum.moderation.fields.reasonHelp');
    }
    const readers =
        props.reasonReaders === 'discussion' && props.peopleToTell?.starter === false
            ? 'nobody'
            : props.reasonReaders;

    return t(`forum.moderation.fields.reasonReaders.${readers}`);
});

/** Typing stops at the limit, but a usual reason put before one's own words may go past it */
const reasonTooLong = computed(() => reason.value.length > props.reasonMax);
const reasonDescribedBy = computed(() =>
    [
        `moderation-reason-help-${uid}`,
        props.reasonReaders === 'discussion' ? `moderation-reason-title-${uid}` : null,
        props.reasonReaders === 'discussion' ? `moderation-reason-people-${uid}` : null,
        reasonTooLong.value ? `moderation-reason-error-${uid}` : null,
    ]
        .filter((id) => id !== null)
        .join(' ')
);

/** A usual reason fills the text, which can be changed. One already written is never lost. */
function chooseUsualReason(value: string | number | null): void {
    const chosen = value === null ? '' : String(value);
    usualReason.value = chosen;
    const written = reason.value.trim();
    if (chosen === '' || written.includes(chosen)) {
        return;
    }
    reason.value =
        written === '' || usualReasons.value.includes(written) ? chosen : `${chosen} ${written}`;
}

function chooseCategory(value: string | number | null): void {
    category.value = value === null ? '' : String(value);
}
const titleDescribedBy = computed(() =>
    props.titleError === null
        ? `moderation-title-help-${uid}`
        : `moderation-title-error-${uid} moderation-title-help-${uid}`
);
const titleLength = computed(() => newTitle.value.trim().replace(/\s+/g, ' ').length);

const valid = computed(
    () =>
        (!props.askTitle ||
            (titleLength.value >= props.titleMin && titleLength.value <= props.titleMax)) &&
        (!asksMove.value || category.value !== '') &&
        (props.confirmation === null || confirmed.value) &&
        (props.reasonReaders === null || reason.value.trim() !== '') &&
        !reasonTooLong.value
);

watch(
    () => props.modelValue,
    (isOpen) => {
        if (isOpen) {
            reason.value = '';
            usualReason.value = '';
            newTitle.value = props.initialTitle;
            category.value = props.initialCategory;
            confirmed.value = false;
            dialog.value?.showModal();
        } else {
            dialog.value?.close();
        }
    }
);

// Once the reason is there to be read out with the field
watch(
    () => props.titleError,
    (why) => {
        if (why !== null) {
            newTitle.value = '';
            titleField.value?.focus();
        }
    },
    { flush: 'post' }
);

function cancel(): void {
    emit('update:modelValue', false);
}

function submit(): void {
    if (!valid.value || props.busy) {
        return;
    }
    emit('confirm', {
        reason: reason.value.trim(),
        title: newTitle.value,
        category: category.value,
    });
}
</script>

<template>
    <Teleport to="body">
        <dialog
            ref="dialog"
            class="fixed inset-0 m-auto max-h-[calc(100dvh-2rem)] w-[calc(100%-2rem)] max-w-md overflow-y-auto rounded-lg border-0 bg-transparent p-0 backdrop:bg-neutral-900/60"
            :aria-labelledby="`moderation-dialog-${uid}`"
            @cancel.prevent="cancel"
        >
            <form class="w-full rounded-lg bg-surface p-6 shadow-xl" @submit.prevent="submit">
                <h3
                    :id="`moderation-dialog-${uid}`"
                    class="text-lg font-semibold text-base-primary"
                >
                    {{ title }}
                </h3>
                <p v-if="message" class="mt-2 text-sm text-base-secondary">{{ message }}</p>

                <div v-if="askTitle" class="mt-4">
                    <label
                        :for="`moderation-title-${uid}`"
                        class="block text-sm font-medium text-base-primary"
                    >
                        {{ titleLabel ?? t('forum.moderation.fields.title') }}
                    </label>
                    <input
                        :id="`moderation-title-${uid}`"
                        ref="titleField"
                        v-model="newTitle"
                        type="text"
                        :maxlength="titleMax"
                        required
                        class="mt-1 block w-full rounded-md border border-default bg-surface px-3 py-2 text-base-primary"
                        :aria-describedby="titleDescribedBy"
                        :aria-invalid="titleError !== null"
                        data-testid="moderation-title"
                    />
                    <p
                        v-if="titleError"
                        :id="`moderation-title-error-${uid}`"
                        role="alert"
                        class="mt-1 text-sm text-[--theme(--color-red-600)] dark:text-[--theme(--color-red-400)]"
                        data-testid="moderation-title-error"
                    >
                        {{ titleError }}
                    </p>
                    <p :id="`moderation-title-help-${uid}`" class="mt-1 text-xs text-base-muted">
                        {{
                            t('forum.moderation.fields.titleHelp', { min: titleMin, max: titleMax })
                        }}
                    </p>
                </div>

                <div v-if="asksMove" class="mt-4">
                    <label
                        :for="`moderation-category-${uid}`"
                        class="block text-sm font-medium text-base-primary"
                    >
                        {{ categoryLabel ?? t('forum.moderation.fields.category') }}
                    </label>
                    <FormSelect
                        :id="`moderation-category-${uid}`"
                        class="mt-1"
                        :model-value="category"
                        :options="categoryOptions"
                        :placeholder="t('forum.moderation.fields.categoryPlaceholder')"
                        data-testid="moderation-category"
                        @update:model-value="chooseCategory"
                    />
                </div>

                <div v-if="reasonReaders" class="mt-4">
                    <label
                        :for="`moderation-usual-reason-${uid}`"
                        class="block text-sm font-medium text-base-primary"
                    >
                        {{ t('forum.moderation.fields.usualReason') }}
                    </label>
                    <FormSelect
                        :id="`moderation-usual-reason-${uid}`"
                        class="mt-1"
                        :model-value="usualReason"
                        :options="usualReasonOptions"
                        :placeholder="t('forum.moderation.fields.usualReasonPlaceholder')"
                        data-testid="moderation-usual-reason"
                        @update:model-value="chooseUsualReason"
                    />
                </div>

                <div v-if="asksReason" class="mt-4">
                    <label
                        :for="`moderation-reason-${uid}`"
                        class="block text-sm font-medium text-base-primary"
                    >
                        {{
                            t(
                                reasonReaders
                                    ? 'forum.moderation.fields.authorReason'
                                    : 'forum.moderation.fields.reason'
                            )
                        }}
                    </label>
                    <textarea
                        :id="`moderation-reason-${uid}`"
                        v-model="reason"
                        :rows="reasonReaders ? 3 : 2"
                        :required="reasonReaders !== null"
                        :maxlength="reasonMax"
                        class="mt-1 block w-full rounded-md border border-default bg-surface px-3 py-2 text-base-primary"
                        :aria-describedby="reasonDescribedBy"
                        :aria-invalid="reasonTooLong"
                        data-testid="moderation-reason"
                    />
                    <p
                        v-if="reasonTooLong"
                        :id="`moderation-reason-error-${uid}`"
                        role="alert"
                        class="mt-1 text-sm text-[--theme(--color-red-600)] dark:text-[--theme(--color-red-400)]"
                        data-testid="moderation-reason-error"
                    >
                        {{
                            t('forum.moderation.fields.reasonTooLong', {
                                count: reason.length,
                                max: reasonMax,
                            })
                        }}
                    </p>
                    <p :id="`moderation-reason-help-${uid}`" class="mt-1 text-xs text-base-muted">
                        {{ reasonHelp }}
                    </p>
                    <p
                        v-if="reasonReaders === 'discussion'"
                        :id="`moderation-reason-title-${uid}`"
                        class="mt-1 text-xs text-base-muted"
                    >
                        {{ t('forum.moderation.fields.titleWarning') }}
                    </p>
                    <!-- There from the start, so that it is read out, and nothing moves, once the number comes -->
                    <p
                        v-if="reasonReaders === 'discussion'"
                        :id="`moderation-reason-people-${uid}`"
                        role="status"
                        class="mt-2 min-h-10 text-sm text-base-primary"
                        data-testid="moderation-people-to-tell"
                    >
                        {{
                            peopleToTell === null
                                ? ''
                                : t(
                                      'forum.moderation.fields.peopleToTell',
                                      { count: peopleToTell.writers },
                                      peopleToTell.writers
                                  )
                        }}
                    </p>
                </div>

                <FormCheckbox
                    v-if="confirmation"
                    v-model="confirmed"
                    class="mt-2 w-full py-3"
                    data-testid="moderation-confirmation"
                >
                    <span class="text-base-primary">{{ confirmation }}</span>
                </FormCheckbox>

                <p v-if="error" role="alert" class="mt-3 text-sm text-red-600">{{ error }}</p>

                <div class="mt-6 flex flex-wrap justify-end gap-3">
                    <BaseButton variant="secondary" size="sm" type="button" @click="cancel">
                        {{ t('common.cancel') }}
                    </BaseButton>
                    <BaseButton
                        :variant="danger ? 'danger' : 'primary'"
                        size="sm"
                        type="submit"
                        :disabled="!valid || busy"
                        data-testid="moderation-submit"
                    >
                        {{ confirmLabel }}
                    </BaseButton>
                </div>
            </form>
        </dialog>
    </Teleport>
</template>
