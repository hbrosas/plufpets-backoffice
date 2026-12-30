<script setup>
import { Deferred, Head } from '@inertiajs/vue3';
import CommissionList from '../../components/CommissionList.vue';
import PagePulse from '../../components/PagePulse.vue';
import ReportPeriodFilter from '../../components/ReportPeriodFilter.vue';
import AdminLayout from '../../layouts/AdminLayout.vue';

defineOptions({
    layout: AdminLayout,
});

defineProps({
    filters: {
        type: Object,
        required: true,
    },
    scope: {
        type: String,
        required: true,
    },
    report: {
        type: Object,
        default: null,
    },
});
</script>

<template>
    <Head title="Commissions" />

    <Teleport defer to="#admin-header-actions">
        <ReportPeriodFilter action="/backoffice/reports/commissions" export-url="/backoffice/reports/commissions/export" :filters="filters" />
    </Teleport>

    <Deferred data="report">
        <template #fallback>
            <PagePulse />
        </template>
        <div class="mx-auto flex w-full max-w-6xl flex-col gap-6">
            <CommissionList :report="report" :scope="scope" expandable />
        </div>
    </Deferred>
</template>
