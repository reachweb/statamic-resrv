<template>
    <div class="@container">
        <p class="text-sm text-gray-600 dark:text-gray-400 mb-4">
            {{ __('Select when to show, hide or make this extra required. When adding multiple conditions for an operation, all of them have to apply.') }}
        </p>
        <div v-for="(condition, index) in conditionsForm" :key="condition._key" class="grid @2xl:grid-cols-[1fr_1fr_2fr_auto] gap-x-3 gap-y-6 items-end py-5 border-b border-gray-200 dark:border-gray-700/80 last:border-b-0">
            <Field :label="__('Operation')" :error="errors['conditions.' + index + '.operation']?.[0]">
                <Select v-model="conditionsForm[index].operation" :options="operationOptions" />
            </Field>
            <Field :label="__('Type')" :error="errors['conditions.' + index + '.type']?.[0]">
                <Select
                    v-model="conditionsForm[index].type"
                    :options="typeOptions"
                    @update:modelValue="clearValues(index)"
                />
            </Field>
            <div>
                <Field
                    v-if="typeIsDate(index)"
                    :label="__('Date range')"
                    :error="rowDateError(index)"
                >
                    <DateRangePicker
                        :model-value="rowDateRange(index)"
                        granularity="day"
                        @update:model-value="updateRowDateRange(index, $event)"
                    />
                </Field>
                <div v-if="typeIsTime(index)" class="grid grid-cols-2 gap-x-4 gap-y-6">
                    <Field :label="__('Time start')" :error="errors['conditions.' + index + '.time_start']?.[0]">
                        <time-fieldtype v-model:value="conditionsForm[index].time_start" />
                    </Field>
                    <Field :label="__('Time end')" :error="errors['conditions.' + index + '.time_end']?.[0]">
                        <time-fieldtype v-model:value="conditionsForm[index].time_end" />
                    </Field>
                </div>
                <div v-if="typeIsValue(index)" class="grid grid-cols-2 gap-x-4 gap-y-6">
                    <Field :label="__('Comparison')" :error="errors['conditions.' + index + '.comparison']?.[0]">
                        <Select v-model="conditionsForm[index].comparison" :options="comparisonOptions" />
                    </Field>
                    <Field :label="__('Value')" :error="errors['conditions.' + index + '.value']?.[0]">
                        <Input v-model="conditionsForm[index].value" />
                    </Field>
                </div>
                <Field v-if="typeIsExtra(index)" :label="__('Extra')" :error="errors['conditions.' + index + '.value']?.[0]">
                    <Select v-model="conditionsForm[index].value" :options="extrasWithoutCurrent" />
                </Field>
                <Field v-if="typeIsCategory(index)" :label="__('Category')" :error="errors['conditions.' + index + '.value']?.[0]">
                    <Select v-model="conditionsForm[index].value" :options="categoryOptions" />
                </Field>
                <Field
                    v-if="typeIsRate(index)"
                    :label="__('Rates')"
                    :instructions="__('Checked when the visitor books, so the extra can\'t be added on any other rate.')"
                    :error="errors['conditions.' + index + '.value']?.[0]"
                >
                    <Combobox
                        multiple
                        :close-on-select="false"
                        :placeholder="__('Select rates')"
                        v-model="conditionsForm[index].value"
                        :options="rateOptions"
                    />
                </Field>
            </div>
            <Button icon="trash" variant="ghost" :aria-label="__('Remove')" @click="remove(index)" />
        </div>
        <div class="pt-4">
            <Button :text="__('Add condition')" variant="default" icon="plus" @click="add" />
        </div>
    </div>
</template>

<script setup>
import { Button, Combobox, DateRangePicker, Field, Input, Select } from '@statamic/cms/ui';
import { computed, onMounted, ref, watch } from 'vue';
import axios from 'axios';
import { normalizeInputOptions } from '../composables/useInputOptions.js';
import { toCalendarDate, toIsoString } from '../composables/useDateRangeModel.js';

const props = defineProps({
    data: { type: [Array, Object], required: true },
    extras: { type: [Array, Object], required: true },
    errors: { type: Object, required: false, default: () => ({}) },
});

const emit = defineEmits(['updated']);

const conditionsForm = ref([]);
const rates = ref([]);

// Stable client-only key so v-for row identity survives mid-list removals
// (index keys would shift stateful child fieldtypes onto the wrong row).
let nextKey = 0;

const operationOptions = computed(() => normalizeInputOptions({
    required: __('Required'),
    show: __('Show when'),
    hidden: __('Hide when'),
}));

const typeOptions = computed(() => normalizeInputOptions({
    always: __('Always'),
    pickup_time: __('Pickup time between'),
    dropoff_time: __('Drop off time between'),
    reservation_duration: __('Reservation duration'),
    reservation_dates: __('Reservation dates included'),
    extra_selected: __('Extra is selected'),
    extra_not_selected: __('Extra is not selected'),
    extra_in_category_selected: __('Extra in category is selected'),
    no_extra_in_category_selected: __('No extra in category is selected'),
    rate: __('Rate is one of'),
}));

const comparisonOptions = computed(() => normalizeInputOptions({
    '==': __('Equal to'),
    '!=': __('Not equal to'),
    '>': __('Greater than'),
    '<': __('Less than'),
    '>=': __('Greater or equal to'),
    '<=': __('Less or equal to'),
}));

const extrasWithoutCurrent = computed(() => {
    const list = Array.isArray(props.extras) ? props.extras : Object.values(props.extras);
    return list
        .filter((extra) => extra.id !== props.data.id)
        .map((extra) => ({ value: extra.id, label: extra.name }));
});

const categoryOptions = computed(() => {
    const list = Array.isArray(props.extras) ? props.extras : Object.values(props.extras);
    const seen = new Set();
    const out = [];
    for (const extra of list) {
        if (extra.category_id === null || extra.category_id === undefined) {
            continue;
        }
        if (seen.has(extra.category_id)) {
            continue;
        }
        seen.add(extra.category_id);
        out.push({
            // Use the foreign key (guaranteed non-null above) rather than extra.category.id, which
            // throws when the category relation is missing (not loaded / soft-deleted).
            value: parseInt(extra.category_id, 10),
            label: extra.category ? extra.category.name : 'Uncategorized',
        });
    }
    return out;
});

// Every rate, named with its collection when the site has rates in more than one.
const rateOptions = computed(() => {
    const severalCollections = new Set(rates.value.map((rate) => rate.collection)).size > 1;
    return rates.value.map((rate) => ({
        value: rate.id,
        label: severalCollections ? `${rate.title} (${rate.collection})` : rate.title,
    }));
});

// Fires on every edit and once on mount: the onMounted reassignment below is a
// tracked change, so the parent stays in sync without a separate mount-time emit.
watch(conditionsForm, (conditions) => {
    emit('updated', handleDates(conditions));
}, { deep: true });

onMounted(() => {
    if (props.data) {
        // Clone so add/remove/v-model edits don't mutate the parent extra's
        // conditions array in place before the user saves (or when they cancel).
        conditionsForm.value = Array.isArray(props.data) ? props.data.map((condition) => ({ ...condition, _key: nextKey++ })) : [];
    }
    axios.get(cp_url('resrv/rates/index')).then((response) => {
        rates.value = response.data;
    });
});

function add() {
    conditionsForm.value.push({
        _key: nextKey++,
        operation: '',
        type: '',
        comparison: '',
        value: '',
        date_start: '',
        date_end: '',
        time_start: '',
        time_end: '',
    });
}

function remove(index) {
    conditionsForm.value.splice(index, 1);
}

function typeIsDate(index) {
    return conditionsForm.value[index].type === 'reservation_dates';
}

function typeIsTime(index) {
    const t = conditionsForm.value[index].type;
    return t === 'pickup_time' || t === 'dropoff_time';
}

function typeIsValue(index) {
    return conditionsForm.value[index].type === 'reservation_duration';
}

function typeIsExtra(index) {
    const t = conditionsForm.value[index].type;
    return t === 'extra_selected' || t === 'extra_not_selected';
}

function typeIsCategory(index) {
    const t = conditionsForm.value[index].type;
    return t === 'extra_in_category_selected' || t === 'no_extra_in_category_selected';
}

function typeIsRate(index) {
    return conditionsForm.value[index].type === 'rate';
}

function handleDates(conditions) {
    // Drop the client-only _key; the backend rejects unknown condition keys.
    return conditions.map(({ _key, ...condition }) => {
        if (condition.type === 'reservation_dates') {
            return {
                ...condition,
                date_start: condition.date_start || '',
                date_end: condition.date_end || '',
            };
        }
        return condition;
    });
}

function rowDateRange(index) {
    const row = conditionsForm.value[index];
    return {
        start: toCalendarDate(row.date_start),
        end: toCalendarDate(row.date_end),
    };
}

function updateRowDateRange(index, value) {
    const row = conditionsForm.value[index];
    row.date_start = toIsoString(value?.start) ?? '';
    row.date_end = toIsoString(value?.end) ?? '';
}

function rowDateError(index) {
    return (
        props.errors['conditions.' + index + '.date_start']?.[0] ||
        props.errors['conditions.' + index + '.date_end']?.[0] ||
        null
    );
}

function clearValues(index) {
    const row = conditionsForm.value[index];
    // A rate condition holds a list of rate ids.
    row.value = row.type === 'rate' ? [] : '';
    row.comparison = '';
    row.date_start = '';
    row.date_end = '';
    row.time_start = '';
    row.time_end = '';
}
</script>
