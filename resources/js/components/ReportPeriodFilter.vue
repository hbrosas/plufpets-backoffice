<script setup>
import { useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';

const props = defineProps({
    action: {
        type: String,
        required: true,
    },
    exportUrl: {
        type: String,
        default: '',
    },
    filters: {
        type: Object,
        required: true,
    },
    branches: {
        type: Array,
        default: null,
    },
});

const form = useForm({
    preset: props.filters.preset,
    from: props.filters.from,
    to: props.filters.to,
    branch_id: props.filters.branch_id ?? '',
});

const error = computed(() => form.errors.preset || form.errors.from || form.errors.to || form.errors.branch_id || '');

const exportHref = computed(() => {
    const params = new URLSearchParams();
    params.set('preset', props.filters.preset ?? 'month');

    if (props.filters.from) {
        params.set('from', props.filters.from);
    }

    if (props.filters.to) {
        params.set('to', props.filters.to);
    }

    if (props.branches && props.filters.branch_id) {
        params.set('branch_id', String(props.filters.branch_id));
    }

    return `${props.exportUrl}?${params.toString()}`;
});

watch(
    () => props.filters,
    (value) => {
        form.preset = value.preset;
        form.from = value.from;
        form.to = value.to;
        form.branch_id = value.branch_id ?? '';
    },
);

function apply() {
    form
        .transform((data) => ({
            preset: data.preset,
            from: data.preset === 'custom' ? data.from : null,
            to: data.preset === 'custom' ? data.to : null,
            ...(props.branches === null ? {} : { branch_id: data.branch_id === '' ? null : data.branch_id }),
        }))
        .get(props.action, {
            preserveState: true,
            replace: true,
        });
}
</script>

<template>
    <form class="flex w-full max-w-full flex-wrap items-center gap-2 lg:w-auto lg:justify-end" @submit.prevent="apply">
        <label class="sr-only" for="report-preset">Period</label>
        <select
            id="report-preset"
            v-model="form.preset"
            class="h-10 max-w-full rounded-xl border border-mist bg-white pr-10 pl-3 text-sm outline-none transition focus:border-pine dark:border-white/15 dark:bg-ink"
        >
            <option value="day">Today</option>
            <option value="week">This week</option>
            <option value="month">This month</option>
            <option value="year">This year</option>
            <option value="custom">Custom</option>
        </select>
        <label v-if="branches" class="sr-only" for="report-branch">Branch</label>
        <select
            v-if="branches"
            id="report-branch"
            v-model="form.branch_id"
            class="h-10 w-full max-w-full rounded-xl border border-mist bg-white pr-10 pl-3 text-sm outline-none transition focus:border-pine sm:w-auto sm:max-w-48 dark:border-white/15 dark:bg-ink"
        >
            <option value="">All branches</option>
            <option v-for="branch in branches" :key="branch.id" :value="branch.id">
                {{ branch.name }}
            </option>
        </select>
        <label v-if="form.preset === 'custom'" class="sr-only" for="report-from">From</label>
        <input
            v-if="form.preset === 'custom'"
            id="report-from"
            v-model="form.from"
            class="h-10 max-w-full rounded-xl border border-mist bg-white px-3 text-sm outline-none transition focus:border-pine dark:border-white/15 dark:bg-ink"
            type="date"
        />
        <label v-if="form.preset === 'custom'" class="sr-only" for="report-to">To</label>
        <input
            v-if="form.preset === 'custom'"
            id="report-to"
            v-model="form.to"
            class="h-10 max-w-full rounded-xl border border-mist bg-white px-3 text-sm outline-none transition focus:border-pine dark:border-white/15 dark:bg-ink"
            type="date"
        />
        <button class="h-10 rounded-xl bg-pine px-4 text-sm font-medium text-foam" type="submit">
            Apply
        </button>
        <a
            v-if="exportUrl"
            class="inline-flex h-10 items-center rounded-xl border border-mist bg-white px-4 text-sm font-medium dark:border-white/15 dark:bg-ink"
            :href="exportHref"
        >
            Export
        </a>
        <p v-if="error" class="basis-full text-right text-sm text-danger">{{ error }}</p>
    </form>
</template>
