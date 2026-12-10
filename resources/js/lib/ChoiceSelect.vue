<script setup>
import { computed } from 'vue';
import { Select } from '@statamic/cms/ui';

/**
 * A Select that can hold an empty value.
 *
 * The underlying select reserves the empty string to mean "nothing chosen", so an option such as
 * "All languages" whose value is '' can be picked once and never again. The empty value travels as a
 * sentinel inside the select and as '' everywhere else.
 */
const EMPTY = '__empty__';

const props = defineProps({
    modelValue: { type: [String, Number, null], default: '' },
    options: { type: Array, default: () => [] },
});
const emit = defineEmits(['update:modelValue']);

const mapped = computed(() => props.options.map((option) => (option.value === '' ? { ...option, value: EMPTY } : option)));
const current = computed(() => (props.modelValue === '' || props.modelValue == null ? EMPTY : props.modelValue));

const update = (value) => emit('update:modelValue', value === EMPTY || value == null ? '' : value);
</script>

<template>
    <Select :model-value="current" :options="mapped" @update:model-value="update" />
</template>
