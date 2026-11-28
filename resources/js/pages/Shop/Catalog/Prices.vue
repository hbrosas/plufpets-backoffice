<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { formatPeso } from '../../../formatPeso';
import AdminLayout from '../../../layouts/AdminLayout.vue';

defineOptions({
    layout: AdminLayout,
});

const props = defineProps({
    variants: {
        type: Array,
        required: true,
    },
    truncated: {
        type: Boolean,
        required: true,
    },
    filters: {
        type: Object,
        required: true,
    },
    categories: {
        type: Array,
        required: true,
    },
    canManageInitialCost: {
        type: Boolean,
        required: true,
    },
});

const mode = ref('set');
const amount = ref('');
const filters = useForm({
    search: props.filters.search,
    category: props.filters.category,
});
const form = useForm({
    lines: priceLines(props.variants),
});

const modeLabel = computed(() => (mode.value.endsWith('percent') ? 'Percent' : 'Amount'));
const columnCount = computed(() => (props.canManageInitialCost ? 8 : 7));

watch(() => props.variants, (variants) => {
    form.lines = priceLines(variants);
    form.clearErrors();
});

function priceLines(variants) {
    return variants.map((variant) => {
        const line = {
            id: variant.id,
            price: variant.price,
        };

        if (props.canManageInitialCost) {
            line.initial_cost = variant.initial_cost ?? '';
        }

        return line;
    });
}

function applyFilters() {
    filters.get('/backoffice/shop/catalog/prices', {
        preserveState: true,
        replace: true,
    });
}

function cents(price) {
    if (price === '' || price === null || price === undefined) {
        return null;
    }

    const value = Number(price);

    if (!Number.isFinite(value)) {
        return null;
    }

    return Math.round(value * 100);
}

function roundPrice(value) {
    return (Math.round((value + Number.EPSILON) * 100) / 100).toFixed(2);
}

function applyToList() {
    const value = Number(amount.value);

    if (!Number.isFinite(value) || value < 0) {
        return;
    }

    form.lines.forEach((line, index) => {
        const current = props.variants[index].price;
        const base = current === '' ? null : Number(current);

        if (mode.value === 'set') {
            line.price = roundPrice(Math.min(value, 999999.99));

            return;
        }

        if (base === null) {
            return;
        }

        if (mode.value === 'add') {
            line.price = roundPrice(Math.min(base + value, 999999.99));
        }

        if (mode.value === 'subtract') {
            line.price = roundPrice(Math.max(base - value, 0));
        }

        if (mode.value === 'add_percent') {
            line.price = roundPrice(Math.min(base * (1 + value / 100), 999999.99));
        }

        if (mode.value === 'subtract_percent') {
            line.price = roundPrice(Math.max(base * (1 - value / 100), 0));
        }
    });
}

function submit() {
    const lines = form.lines.flatMap((line, index) => {
        const current = props.variants[index];
        const priceChanged = cents(line.price) !== cents(current.price);
        const costChanged = props.canManageInitialCost && cents(line.initial_cost) !== cents(current.initial_cost);

        if (!priceChanged && !costChanged) {
            return [];
        }

        const payload = {
            id: line.id,
            price: line.price,
        };

        if (props.canManageInitialCost) {
            payload.initial_cost = line.initial_cost;
        }

        return [payload];
    });

    if (lines.length === 0) {
        form.setError('lines', 'Change at least one price.');

        return;
    }

    form.transform(() => ({ lines })).put('/backoffice/shop/catalog/prices', {
        preserveScroll: true,
    });
}

function markupFor(index) {
    const variant = props.variants[index];
    const line = form.lines[index];

    if (!variant || !line) {
        return '—';
    }

    const retail = cents(line.price);
    let cost = variant.purchase_price === '' ? null : Number(variant.purchase_price);

    if (variant.uses_initial_cost && props.canManageInitialCost) {
        cost = line.initial_cost === '' || line.initial_cost === null ? null : Number(line.initial_cost);
    }

    if (retail === null || cost === null || !Number.isFinite(cost) || cost <= 0) {
        return '—';
    }

    const percent = Math.round(((((retail / 100) - cost) / cost) * 100) * 10) / 10;

    return `${String(percent).replace(/\.0$/, '')}%`;
}
</script>

<template>
    <Head title="Update prices" />

    <div class="mx-auto flex w-full max-w-6xl flex-col gap-6">
        <form class="flex flex-col gap-3 sm:flex-row sm:flex-wrap" @submit.prevent="applyFilters">
            <input
                v-model="filters.search"
                class="h-11 min-w-64 flex-1 rounded-xl border border-mist bg-white px-4 text-sm outline-none focus:border-pine dark:border-white/10 dark:bg-white/5"
                placeholder="Search by product, SKU, or barcode"
                type="text"
            />
            <select
                v-model="filters.category"
                class="h-11 rounded-xl border border-mist bg-white pr-11 pl-4 text-sm outline-none focus:border-pine sm:w-52 dark:border-white/10 dark:bg-white/5"
                aria-label="Category"
                @change="applyFilters"
            >
                <option value="">All categories</option>
                <option value="__none">No category</option>
                <option v-for="category in categories" :key="category" :value="category">{{ category }}</option>
            </select>
            <button class="h-11 rounded-xl border border-mist px-4 text-sm font-medium dark:border-white/15" type="submit">
                Search
            </button>
        </form>

        <form class="flex flex-col gap-3 rounded-2xl border border-mist bg-white p-4 sm:flex-row sm:flex-wrap sm:items-end dark:border-white/10 dark:bg-white/5" @submit.prevent="applyToList">
            <div class="flex flex-col gap-2">
                <label class="text-sm font-medium" for="price-mode">Update</label>
                <select
                    id="price-mode"
                    v-model="mode"
                    class="h-11 rounded-xl border border-mist bg-white pr-11 pl-4 text-sm outline-none focus:border-pine sm:w-52 dark:border-white/10 dark:bg-white/5"
                >
                    <option value="set">Set price</option>
                    <option value="add">Add amount</option>
                    <option value="subtract">Subtract amount</option>
                    <option value="add_percent">Add percent</option>
                    <option value="subtract_percent">Subtract percent</option>
                </select>
            </div>
            <div class="flex flex-col gap-2">
                <label class="text-sm font-medium" for="price-amount">{{ modeLabel }}</label>
                <input
                    id="price-amount"
                    v-model="amount"
                    class="h-11 w-40 rounded-xl border border-mist bg-white px-4 text-sm outline-none focus:border-pine dark:border-white/10 dark:bg-white/5"
                    min="0"
                    step="0.01"
                    type="number"
                />
            </div>
            <button class="h-11 rounded-xl border border-mist px-4 text-sm font-medium dark:border-white/15" type="submit">
                Apply to list
            </button>
            <p class="text-sm text-ink/60 sm:self-end dark:text-foam/60">
                This fills the prices below. Blank prices stay blank unless you set a price.
                <span v-if="canManageInitialCost"> Markup uses the initial cost until a purchase order or conversion replaces it.</span>
            </p>
        </form>

        <form class="flex flex-col gap-4" @submit.prevent="submit">
            <p v-if="truncated" class="text-sm text-ink/70 dark:text-foam/70">
                Showing the first 2000 products. Filter by category to update the rest.
            </p>
            <p v-if="form.errors.lines" class="text-sm text-danger">{{ form.errors.lines }}</p>

            <div class="overflow-x-auto rounded-2xl border border-mist bg-white dark:border-white/10 dark:bg-white/5">
                <table class="w-full min-w-[64rem] text-left text-sm">
                    <thead class="text-ink/50 dark:text-foam/50">
                        <tr class="border-b border-mist dark:border-white/10">
                            <th class="px-4 py-3 font-medium">Product</th>
                            <th class="px-4 py-3 font-medium">Variant</th>
                            <th class="px-4 py-3 font-medium">SKU</th>
                            <th class="px-4 py-3 font-medium">Category</th>
                            <th class="px-4 py-3 text-right font-medium">Current</th>
                            <th class="px-4 py-3 font-medium">New price</th>
                            <th v-if="canManageInitialCost" class="px-4 py-3 font-medium">Initial cost</th>
                            <th class="px-4 py-3 text-right font-medium">Markup</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="variants.length === 0">
                            <td class="px-4 py-10 text-ink/60 dark:text-foam/60" :colspan="columnCount">No products in this filter.</td>
                        </tr>
                        <tr
                            v-for="(variant, index) in variants"
                            :key="variant.id"
                            class="border-b border-mist last:border-b-0 dark:border-white/10"
                        >
                            <td class="px-4 py-3">
                                <p class="font-medium">{{ variant.product }}</p>
                                <p v-if="variant.has_branch_pricing" class="text-ink/55 dark:text-foam/50">Branch prices follow this price.</p>
                            </td>
                            <td class="px-4 py-3">{{ variant.variant || '—' }}</td>
                            <td class="px-4 py-3">{{ variant.sku || '—' }}</td>
                            <td class="px-4 py-3">{{ variant.category || '—' }}</td>
                            <td class="px-4 py-3 text-right">{{ variant.price === '' ? '—' : formatPeso(variant.price) }}</td>
                            <td class="px-4 py-3">
                                <input
                                    v-model="form.lines[index].price"
                                    class="h-10 w-32 rounded-xl border border-mist bg-white px-3 text-sm outline-none focus:border-pine dark:border-white/10 dark:bg-white/5"
                                    :aria-label="`Price for ${variant.product}`"
                                    min="0"
                                    step="0.01"
                                    type="number"
                                />
                            </td>
                            <td v-if="canManageInitialCost" class="px-4 py-3">
                                <input
                                    v-model="form.lines[index].initial_cost"
                                    class="h-10 w-32 rounded-xl border border-mist bg-white px-3 text-sm outline-none focus:border-pine dark:border-white/10 dark:bg-white/5"
                                    :aria-label="`Initial cost for ${variant.product}`"
                                    min="0"
                                    step="0.01"
                                    type="number"
                                />
                                <p v-if="variant.product_cost" class="mt-1 text-xs text-ink/55 dark:text-foam/50">
                                    {{ variant.product_cost }}
                                </p>
                            </td>
                            <td class="px-4 py-3 text-right tabular-nums">{{ markupFor(index) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="flex justify-end">
                <button
                    class="h-11 rounded-xl bg-pine px-4 text-sm font-medium text-foam disabled:opacity-70"
                    type="submit"
                    :disabled="form.processing || variants.length === 0"
                >
                    {{ form.processing ? 'Saving…' : 'Save prices' }}
                </button>
            </div>
        </form>
    </div>
</template>
