<script setup>
import { Head, Link } from '@inertiajs/vue3';
import AdminLayout from '../../layouts/AdminLayout.vue';

defineOptions({
    layout: AdminLayout,
});

defineProps({
    adjustments: {
        type: Object,
        required: true,
    },
});
</script>

<template>
    <Head title="Stock Adjustments" />

    <Teleport defer to="#admin-header-actions">
        <Link
            class="inline-flex h-10 items-center rounded-xl bg-pine px-4 text-sm font-medium text-foam"
            href="/backoffice/inventory/adjustments/create"
        >
            New adjustment
        </Link>
    </Teleport>

    <div class="mx-auto flex w-full max-w-6xl flex-col gap-6">
        <section class="flex flex-col gap-4">
            <div class="overflow-x-auto rounded-2xl border border-mist bg-white dark:border-white/10 dark:bg-white/5">
                <table class="w-full min-w-[52rem] text-left text-sm">
                    <thead class="text-ink/50 dark:text-foam/50">
                        <tr class="border-b border-mist dark:border-white/10">
                            <th class="px-4 py-3 font-medium">When</th>
                            <th class="px-4 py-3 font-medium">Branch</th>
                            <th class="px-4 py-3 font-medium">Scope</th>
                            <th class="px-4 py-3 font-medium">Products</th>
                            <th class="px-4 py-3 font-medium">Recorded by</th>
                            <th class="px-4 py-3 font-medium">Sale</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="adjustments.data.length === 0">
                            <td class="px-4 py-10 text-ink/60 dark:text-foam/60" colspan="6">No stock adjustments yet.</td>
                        </tr>
                        <tr
                            v-for="row in adjustments.data"
                            :key="row.id"
                            class="border-b border-mist last:border-b-0 dark:border-white/10"
                        >
                            <td class="px-4 py-3 whitespace-nowrap">
                                <Link class="font-medium" :href="`/backoffice/inventory/adjustments/${row.id}`">{{ row.when }}</Link>
                            </td>
                            <td class="px-4 py-3">{{ row.branch }}</td>
                            <td class="px-4 py-3">{{ row.scope }}</td>
                            <td class="px-4 py-3">{{ row.lines }}</td>
                            <td class="px-4 py-3">{{ row.recorded_by }}</td>
                            <td class="px-4 py-3">{{ row.sale }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <nav v-if="adjustments.last_page > 1" class="flex gap-3" aria-label="Pagination">
                <Link
                    v-if="adjustments.prev_page_url"
                    class="text-sm font-medium text-pine dark:text-sand"
                    :href="adjustments.prev_page_url"
                    preserve-scroll
                >
                    Previous
                </Link>
                <Link
                    v-if="adjustments.next_page_url"
                    class="text-sm font-medium text-pine dark:text-sand"
                    :href="adjustments.next_page_url"
                    preserve-scroll
                >
                    Next
                </Link>
            </nav>
        </section>
    </div>
</template>
