<script setup>
import { Head } from '@inertiajs/vue3';
import AdminLayout from '../../layouts/AdminLayout.vue';

defineOptions({
    layout: AdminLayout,
});

defineProps({
    adjustment: {
        type: Object,
        required: true,
    },
});

function changeLabel(change) {
    if (change > 0) {
        return `+${change}`;
    }

    return String(change);
}
</script>

<template>
    <Head title="Stock Adjustment" />

    <div class="mx-auto flex w-full max-w-6xl flex-col gap-6">
        <section class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4" aria-label="Adjustment summary">
            <article class="flex flex-col gap-1 rounded-2xl border border-mist bg-white p-5 dark:border-white/10 dark:bg-white/5">
                <p class="text-sm text-ink/60 dark:text-foam/60">When</p>
                <p class="font-medium">{{ adjustment.when }}</p>
            </article>
            <article class="flex flex-col gap-1 rounded-2xl border border-mist bg-white p-5 dark:border-white/10 dark:bg-white/5">
                <p class="text-sm text-ink/60 dark:text-foam/60">Branch</p>
                <p class="font-medium">{{ adjustment.branch }}</p>
            </article>
            <article class="flex flex-col gap-1 rounded-2xl border border-mist bg-white p-5 dark:border-white/10 dark:bg-white/5">
                <p class="text-sm text-ink/60 dark:text-foam/60">Scope</p>
                <p class="font-medium">{{ adjustment.scope }}</p>
            </article>
            <article class="flex flex-col gap-1 rounded-2xl border border-mist bg-white p-5 dark:border-white/10 dark:bg-white/5">
                <p class="text-sm text-ink/60 dark:text-foam/60">Recorded by</p>
                <p class="font-medium">{{ adjustment.recorded_by }}</p>
                <p class="text-sm text-ink/60 dark:text-foam/60">
                    {{ adjustment.sale }}<span v-if="adjustment.sale_number"> · {{ adjustment.sale_number }}</span>
                </p>
            </article>
        </section>

        <div class="overflow-x-auto rounded-2xl border border-mist bg-white dark:border-white/10 dark:bg-white/5">
            <table class="w-full min-w-[48rem] text-left text-sm">
                <thead class="text-ink/50 dark:text-foam/50">
                    <tr class="border-b border-mist dark:border-white/10">
                        <th class="px-4 py-3 font-medium">Product</th>
                        <th class="px-4 py-3 font-medium">Variant</th>
                        <th class="px-4 py-3 font-medium">SKU</th>
                        <th class="px-4 py-3 text-right font-medium">Previous</th>
                        <th class="px-4 py-3 text-right font-medium">Counted</th>
                        <th class="px-4 py-3 text-right font-medium">Change</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="adjustment.lines.length === 0">
                        <td class="px-4 py-10 text-ink/60 dark:text-foam/60" colspan="6">No products were changed.</td>
                    </tr>
                    <tr
                        v-for="(line, index) in adjustment.lines"
                        :key="index"
                        class="border-b border-mist last:border-b-0 dark:border-white/10"
                    >
                        <td class="px-4 py-3 font-medium">{{ line.product }}</td>
                        <td class="px-4 py-3">{{ line.variant || '—' }}</td>
                        <td class="px-4 py-3">{{ line.sku || '—' }}</td>
                        <td class="px-4 py-3 text-right">{{ line.previous }}</td>
                        <td class="px-4 py-3 text-right">{{ line.quantity }}</td>
                        <td class="px-4 py-3 text-right">{{ changeLabel(line.change) }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
