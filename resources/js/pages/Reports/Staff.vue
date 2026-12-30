<script setup>
import { Deferred, Head } from '@inertiajs/vue3';
import PagePulse from '../../components/PagePulse.vue';
import ReportPeriodFilter from '../../components/ReportPeriodFilter.vue';
import ReportTable from '../../components/ReportTable.vue';
import AdminLayout from '../../layouts/AdminLayout.vue';

defineOptions({ layout: AdminLayout });

defineProps({
    filters: { type: Object, required: true },
    staff: { type: Object, default: null },
});
</script>

<template>
    <Head title="Staff report" />

    <Teleport defer to="#admin-header-actions">
        <ReportPeriodFilter action="/backoffice/reports/staff" export-url="/backoffice/reports/staff/export" :filters="filters" />
    </Teleport>

    <Deferred data="staff">
        <template #fallback>
            <PagePulse />
        </template>
    <div class="mx-auto flex w-full max-w-6xl flex-col gap-6">
        <ReportTable title="Sales by cashier" :columns="[{ key: 'name', label: 'Cashier' }, { key: 'number', label: 'Number' }, { key: 'receipts', label: 'Receipts' }, { key: 'sales', label: 'Sales' }, { key: 'refunds', label: 'Refunds' }, { key: 'refund_rate', label: 'Refund rate' }]" :rows="staff.cashiers" />
        <ReportTable title="Cash over and short" :columns="[{ key: 'branch', label: 'Branch' }, { key: 'closed_by', label: 'Closed by' }, { key: 'direction', label: 'Result' }, { key: 'variance', label: 'Variance' }]" :rows="staff.variances" empty="No shifts were closed in this period." />
    </div>
    </Deferred>
</template>
