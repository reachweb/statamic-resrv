<template>
    <Stack
        :open="true"
        :title="isEditing ? __('Edit rate') : __('Add rate')"
        icon="money-cashier-price-tag"
        @closed="onClosed"
    >
        <template #header-actions>
            <Button :text="__('Save')" variant="primary" :disabled="form.processing" @click="save" />
        </template>
        <template #default>
            <Panel :heading="__('General')">
                <Card>
                    <div class="space-y-6">
                        <Field :label="__('Collection')" :instructions="__('The collection this rate applies to.')" :error="form.errors.collection">
                            <Select
                                v-model="form.collection"
                                :options="collectionOptions"
                                :clearable="false"
                                :disabled="isEditing"
                            />
                        </Field>
                        <Field :label="__('Apply to all entries in collection')">
                            <Switch v-model="form.apply_to_all" />
                        </Field>
                        <Field v-if="!form.apply_to_all" :label="__('Entries')" :instructions="__('Select the entries this rate should apply to.')" :error="form.errors.entries">
                            <EntriesStackPicker
                                v-if="entriesLoaded"
                                v-model="form.entries"
                                :options="collectionEntries"
                                option-label="title"
                                option-value="id"
                                :stack-title="__('Select entries')"
                            >
                                <template #actions>
                                    <Button size="xs" variant="ghost" :text="__('Select all')" @click="selectAllEntries" />
                                    <span class="text-xs text-gray-400">|</span>
                                    <Button size="xs" variant="ghost" :text="__('Remove all')" @click="removeAllEntries" />
                                </template>
                            </EntriesStackPicker>
                        </Field>
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-x-4 gap-y-6">
                            <Field :label="__('Title')" :error="form.errors.title">
                                <Input v-model="form.title" @input="slugify" />
                            </Field>
                            <Field :label="__('Slug')" :error="form.errors.slug">
                                <Input v-model="form.slug" @input="onSlugInput" />
                            </Field>
                        </div>
                        <Field :label="__('Description')" :error="form.errors.description">
                            <Textarea v-model="form.description" />
                        </Field>
                        <Field :label="__('Linked entry')" :instructions="__('An entry in any collection that this rate stands for, such as its page. Search results and reservations give you this entry on the visitor\'s site.')" :error="form.errors.linked_entry_id">
                            <Combobox
                                v-model="form.linked_entry_id"
                                :options="linkableEntries"
                                option-label="label"
                                option-value="id"
                                clearable
                                ignore-filter
                                :placeholder="__('Search entries')"
                                @search="searchLinkableEntries"
                            />
                        </Field>
                    </div>
                </Card>
            </Panel>

            <Panel v-if="sites.length" :heading="__('Translations')">
                <Card>
                    <div class="space-y-6">
                        <p class="text-sm text-gray-600 dark:text-gray-400">
                            {{ __('The title and description visitors see on each site. Leave a field empty to use the one above.') }}
                        </p>
                        <div v-for="site in sites" :key="site.handle" class="grid grid-cols-1 md:grid-cols-2 gap-x-4 gap-y-6">
                            <Field :label="__('Title') + ' (' + site.name + ')'" :error="form.errors['translations.' + site.handle + '.title'] || form.errors.translations">
                                <Input v-model="form.translations[site.handle].title" :placeholder="form.title" />
                            </Field>
                            <Field :label="__('Description') + ' (' + site.name + ')'" :error="form.errors['translations.' + site.handle + '.description']">
                                <Textarea v-model="form.translations[site.handle].description" :placeholder="form.description" />
                            </Field>
                        </div>
                    </div>
                </Card>
            </Panel>

            <Panel :heading="__('Pricing')">
                <Card>
                    <div class="space-y-6">
                        <Field :label="__('Pricing type')" :instructions="__('Independent rates have their own pricing. Relative rates derive pricing from a base rate.')" :error="form.errors.pricing_type">
                            <Select v-model="form.pricing_type" :options="pricingTypes" />
                        </Field>
                        <div v-if="form.pricing_type === 'relative'" class="grid grid-cols-1 md:grid-cols-3 gap-x-4 gap-y-6">
                            <Field :label="__('Modifier type')" :instructions="__('Percentage or fixed amount.')" :error="form.errors.modifier_type">
                                <Select v-model="form.modifier_type" :options="modifierTypes" />
                            </Field>
                            <Field :label="__('Modifier operation')" :instructions="__('Increase or decrease from base rate.')" :error="form.errors.modifier_operation">
                                <Select v-model="form.modifier_operation" :options="modifierOperations" />
                            </Field>
                            <Field :label="__('Modifier amount')" :instructions="__('Amount or percentage without the % character.')" :error="form.errors.modifier_amount">
                                <Input v-model="form.modifier_amount" :input-attrs="{ inputmode: 'decimal' }" />
                            </Field>
                        </div>
                    </div>
                </Card>
            </Panel>

            <Panel :heading="__('Availability')">
                <Card>
                    <div class="space-y-6">
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-x-4 gap-y-6">
                            <Field :label="__('Availability type')" :instructions="__('Independent rates have their own inventory. Shared rates share inventory with the base rate.')" :error="form.errors.availability_type">
                                <Select v-model="form.availability_type" :options="availabilityTypes" />
                            </Field>
                            <Field v-if="form.availability_type === 'shared'" :label="__('Max available')" :instructions="__('Maximum number of units available for this rate.')" :error="form.errors.max_available">
                                <Input v-model="form.max_available" type="number" />
                            </Field>
                            <Field :label="__('Booked units per add-on')" :instructions="__('How many booked units count as one unit when pricing extras and options for this rate, e.g. 2 for a single-occupancy cabin sold as 2 berths for 1 guest. Leave empty to price add-ons per booked unit.')" :error="form.errors.units_per_addon">
                                <Input v-model="form.units_per_addon" type="number" />
                            </Field>
                        </div>
                        <Field v-if="form.availability_type === 'shared' && form.pricing_type === 'independent'" :label="__('Require price override')" :instructions="__('When enabled, dates without an explicit price for this rate are unavailable. When disabled, the base rate\'s price is used as a fallback.')">
                            <Switch v-model="form.require_price_override" />
                        </Field>
                    </div>
                </Card>
            </Panel>

            <Panel v-if="needsBaseRate" :heading="__('Base rate')">
                <Card>
                    <div class="space-y-6">
                        <Alert variant="default">
                            <div>{{ baseRateExplanation }}</div>
                        </Alert>
                        <Field :label="__('Base rate')" :instructions="__('Only non-shared, non-relative rates in the same collection can be selected. A base rate can stay unpublished: it is not offered itself, but its stock still counts.')" :error="form.errors.base_rate_id">
                            <Select v-model="form.base_rate_id" :options="availableBaseRates" />
                        </Field>
                        <Field
                            v-if="form.availability_type === 'shared'"
                            :label="__('Also takes stock from')"
                            :instructions="__('Treat each base rate as a time block, such as morning, afternoon and evening. A booking takes one unit from the base rate and from each rate picked here, and a date is available only while all of them have stock. A full-day trip takes the morning and the afternoon; a morning trip takes only the morning.')"
                            :error="additionalBaseRatesError"
                        >
                            <Combobox
                                multiple
                                :close-on-select="false"
                                :placeholder="__('Select rates')"
                                v-model="form.additional_base_rate_ids"
                                :options="availableAdditionalBaseRates"
                            />
                        </Field>
                    </div>
                </Card>
            </Panel>

            <Panel :heading="__('Restrictions')">
                <Card>
                    <div class="space-y-6">
                        <Field :label="__('Date range')" :instructions="__('Rate is available within this date range.')" :errors="dateRangeErrors">
                            <DateRangePicker v-model="dateRange" granularity="day" />
                        </Field>
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-x-4 gap-y-6">
                            <Field :label="__('Min days before')" :instructions="__('Early-bird: bookable only at least this many days before the reservation starts (inclusive). The global minimum still applies. Leave empty for no restriction.')" :error="form.errors.min_days_before">
                                <Input v-model="form.min_days_before" type="number" />
                            </Field>
                            <Field :label="__('Max days before')" :instructions="__('Last-minute: bookable only at most this many days before the reservation starts (inclusive). Use 0 for same-day bookings only. Leave empty for no restriction.')" :error="form.errors.max_days_before">
                                <Input v-model="form.max_days_before" type="number" />
                            </Field>
                            <Field :label="__('Min stay')" :instructions="__('Minimum number of nights.')" :error="form.errors.min_stay">
                                <Input v-model="form.min_stay" type="number" />
                            </Field>
                            <Field :label="__('Max stay')" :instructions="__('Maximum number of nights.')" :error="form.errors.max_stay">
                                <Input v-model="form.max_stay" type="number" />
                            </Field>
                        </div>
                    </div>
                </Card>
            </Panel>

            <Panel :heading="__('Cancellation policy')">
                <Card>
                    <div class="space-y-6">
                        <Field :label="__('Cancellation policy')" :instructions="__('Leave empty to use the global free cancellation setting. Non-refundable rates always require full payment at checkout.')" :error="form.errors.cancellation_policy">
                            <Select
                                v-model="form.cancellation_policy"
                                :options="cancellationPolicies"
                                :placeholder="__('Use global default')"
                            />
                        </Field>
                        <Field v-if="form.cancellation_policy === 'free_cancellation'" :label="__('Free cancellation period')" :instructions="__('The number of days before the reservation start date that the customer can cancel for free.')" :error="form.errors.free_cancellation_period">
                            <Input v-model="form.free_cancellation_period" type="number" />
                        </Field>
                    </div>
                </Card>
            </Panel>

            <Panel :heading="__('Settings')">
                <Card>
                    <div class="space-y-6">
                        <Field :label="__('Published')">
                            <Switch v-model="form.published" />
                        </Field>
                    </div>
                </Card>
            </Panel>
        </template>
    </Stack>
</template>

<script setup>
import { Alert, Button, Card, Combobox, DateRangePicker, Field, Input, Panel, Select, Stack, Switch, Textarea } from '@statamic/cms/ui';
import { useForm } from '@statamic/cms/inertia';
import { computed, onMounted, ref, watch } from 'vue';
import axios from 'axios';
import EntriesStackPicker from './EntriesStackPicker.vue';
import { useDateRangeModel } from '../composables/useDateRangeModel.js';
import { useSlugify } from '../composables/useSlugify.js';
import { useToast } from '../composables/useToast.js';

const props = defineProps({
    data: { type: Object, required: true },
    allRates: { type: Array, default: () => [] },
    collections: { type: Array, default: () => [] },
    selectedCollection: { type: String, default: null },
    // The sites other than the default: [{ handle, name }].
    sites: { type: Array, default: () => [] },
});

const emit = defineEmits(['closed', 'saved']);
const toast = useToast();
const { slugifyFrom, onSlugInput, reset: resetSlugify } = useSlugify();

const collectionEntries = ref([]);
const entriesLoaded = ref(false);
const linkableEntries = ref([]);
let linkableSearchTimer = null;
let linkableSequence = 0;

const form = useForm({
    collection: null,
    apply_to_all: true,
    entries: [],
    title: '',
    slug: '',
    description: '',
    translations: {},
    linked_entry_id: null,
    pricing_type: 'independent',
    base_rate_id: null,
    additional_base_rate_ids: [],
    modifier_type: null,
    modifier_operation: null,
    modifier_amount: null,
    availability_type: 'independent',
    require_price_override: false,
    max_available: null,
    units_per_addon: null,
    date_start: null,
    date_end: null,
    min_days_before: null,
    max_days_before: null,
    min_stay: null,
    max_stay: null,
    cancellation_policy: null,
    free_cancellation_period: null,
    published: true,
});

const dateRange = useDateRangeModel(
    () => form.date_start,
    () => form.date_end,
    (v) => (form.date_start = v),
    (v) => (form.date_end = v),
);

const pricingTypes = [
    { value: 'independent', label: 'Independent' },
    { value: 'relative', label: 'Relative' },
];
const modifierTypes = [
    { value: 'percent', label: 'Percent' },
    { value: 'fixed', label: 'Fixed' },
];
const modifierOperations = [
    { value: 'increase', label: 'Increase' },
    { value: 'decrease', label: 'Decrease' },
];
const availabilityTypes = [
    { value: 'independent', label: 'Independent' },
    { value: 'shared', label: 'Shared' },
];
const cancellationPolicies = [
    { value: 'free_cancellation', label: 'Free cancellation until X days before' },
    { value: 'non_refundable', label: 'Non-refundable' },
];

const collectionOptions = computed(() =>
    props.collections.map((c) => ({ value: c.handle, label: c.title })),
);

const isEditing = computed(() => 'id' in props.data && !!props.data.id);

const availableBaseRates = computed(() =>
    props.allRates
        .filter((rate) => rate.id !== props.data.id)
        .map((rate) => ({ value: rate.id, label: rate.title })),
);

// Plain rates only (the server enforces the same rule), never this rate or its main base rate.
const availableAdditionalBaseRates = computed(() =>
    props.allRates
        .filter((rate) => rate.id !== props.data.id && String(rate.id) !== String(form.base_rate_id))
        .filter((rate) => rate.availability_type !== 'shared' && rate.pricing_type !== 'relative')
        .map((rate) => ({ value: rate.id, label: rate.title })),
);

const additionalBaseRatesError = computed(() =>
    form.errors.additional_base_rate_ids
        ?? Object.entries(form.errors).find(([key]) => key.startsWith('additional_base_rate_ids.'))?.[1]
        ?? null,
);

const needsBaseRate = computed(() =>
    form.pricing_type === 'relative' || form.availability_type === 'shared',
);

const baseRateExplanation = computed(() => {
    const relative = form.pricing_type === 'relative';
    const shared = form.availability_type === 'shared';
    if (relative && shared) {
        return __('This rate derives its pricing from the selected base rate using the modifier configured in the Pricing section, and shares its inventory with the base rate.');
    }
    if (relative) {
        return __('This rate derives its pricing from the selected base rate using the modifier configured in the Pricing section. Inventory is managed independently.');
    }
    return __('This rate shares its inventory with the selected base rate, and with any other base rates picked below. Pricing is managed independently — set this rate\'s own prices in the Availability calendar.');
});

const dateRangeErrors = computed(() => {
    const out = [];
    if (form.errors.date_start) out.push(form.errors.date_start);
    if (form.errors.date_end) out.push(form.errors.date_end);
    return out.length ? out : null;
});

watch(() => props.data, hydrateForm, { deep: true });

watch(() => form.collection, (newVal) => {
    if (newVal) {
        entriesLoaded.value = false;
        getCollectionEntries(newVal);
    }
});

watch(needsBaseRate, (needed) => {
    if (!needed) {
        form.base_rate_id = null;
    }
});

watch(() => form.availability_type, (type) => {
    if (type !== 'shared') {
        form.additional_base_rate_ids = [];
    }
});

watch(() => form.apply_to_all, (newVal) => {
    if (newVal) {
        form.entries = [];
    }
});

watch(() => form.cancellation_policy, (newVal) => {
    if (newVal !== 'free_cancellation') {
        form.free_cancellation_period = null;
    }
});

onMounted(hydrateForm);

function hydrateForm() {
    const d = props.data;
    form.collection = d.collection ?? null;
    form.apply_to_all = d.apply_to_all ?? true;
    form.title = d.title ?? '';
    form.slug = d.slug ?? '';
    form.description = d.description ?? '';
    form.translations = Object.fromEntries(props.sites.map((site) => [site.handle, {
        title: d.translations?.[site.handle]?.title ?? '',
        description: d.translations?.[site.handle]?.description ?? '',
    }]));
    form.linked_entry_id = d.linked_entry_id ?? null;
    loadLinkableEntries();
    form.pricing_type = d.pricing_type ?? 'independent';
    form.base_rate_id = d.base_rate_id ?? null;
    form.additional_base_rate_ids = (d.additional_base_rates ?? [])
        .map((rate) => rate.id)
        .filter((id) => String(id) !== String(form.base_rate_id));
    form.modifier_type = d.modifier_type ?? null;
    form.modifier_operation = d.modifier_operation ?? null;
    form.modifier_amount = d.modifier_amount ?? null;
    form.availability_type = d.availability_type ?? 'independent';
    form.require_price_override = d.require_price_override ?? false;
    form.max_available = d.max_available ?? null;
    form.units_per_addon = d.units_per_addon ?? null;
    form.date_start = d.date_start ?? null;
    form.date_end = d.date_end ?? null;
    form.min_days_before = d.min_days_before ?? null;
    form.max_days_before = d.max_days_before ?? null;
    form.min_stay = d.min_stay ?? null;
    form.max_stay = d.max_stay ?? null;
    form.cancellation_policy = d.cancellation_policy ?? null;
    form.free_cancellation_period = d.free_cancellation_period ?? null;
    form.published = d.published ?? true;

    if (Array.isArray(d.entries) && d.entries.length > 0) {
        form.entries = d.entries.map((e) => e.item_id || e.id);
    } else {
        form.entries = [];
    }

    resetSlugify(form.slug);
    form.clearErrors();
}

function onClosed() {
    form.clearErrors();
    emit('closed');
}

function slugify() {
    const next = slugifyFrom(form.title);
    if (next !== undefined) {
        form.slug = next;
    }
}

function getCollectionEntries(collection) {
    axios.get(cp_url('resrv/rates/entries/' + collection))
        .then((response) => {
            collectionEntries.value = response.data;
            entriesLoaded.value = true;
        })
        .catch(() => {
            toast.error(__('Cannot retrieve entries'));
        });
}

// Entries in every collection, matched on the server; the linked one is always among them.
function loadLinkableEntries(search = '') {
    const sequence = ++linkableSequence;
    axios.get(cp_url('resrv/rates/linkable-entries'), { params: { search, selected: form.linked_entry_id } })
        .then((response) => {
            if (sequence !== linkableSequence) return;
            linkableEntries.value = response.data.map((entry) => ({ ...entry, label: entry.title + ' (' + entry.collection + ')' }));
        })
        .catch(() => {
            toast.error(__('Cannot retrieve entries'));
        });
}

function searchLinkableEntries(search) {
    clearTimeout(linkableSearchTimer);
    linkableSearchTimer = setTimeout(() => loadLinkableEntries(search), 300);
}

function selectAllEntries() {
    form.entries = collectionEntries.value.map((e) => e.id);
}

function removeAllEntries() {
    form.entries = [];
}

function save() {
    const url = isEditing.value
        ? cp_url('resrv/rate/' + props.data.id)
        : cp_url('resrv/rate');
    const method = isEditing.value ? 'patch' : 'post';

    form[method](url, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            toast.success(__('Rate successfully saved'));
            emit('saved');
        },
        onError: (errors) => {
            if (!Object.keys(errors).length) {
                toast.error(__('Something went wrong. Please try again.'));
            }
        },
    });
}
</script>
