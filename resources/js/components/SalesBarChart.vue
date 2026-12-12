<script setup>
import { computed, ref, watch } from 'vue';

const props = defineProps({
    chart: {
        type: Object,
        required: true,
    },
});

const metric = ref('sales');
const pinned = ref(null);
const hovered = ref(null);

const metrics = [
    { id: 'sales', label: 'Sales' },
    { id: 'receipts', label: 'Receipts' },
];

const max = computed(() => {
    const peak = Math.max(0, ...props.chart.points.map((point) => valueOf(point)));

    return peak > 0 ? peak : 1;
});

const currentIndex = computed(() => hovered.value ?? pinned.value);

const current = computed(() => (currentIndex.value === null ? null : props.chart.points[currentIndex.value]));

const readout = computed(() => {
    if (!current.value) {
        return 'Select a bar to see its sales.';
    }

    return `${current.value.name} · ${current.value.total} · ${receiptLabel(current.value.receipts)}`;
});

watch(
    () => props.chart.points.map((point) => `${point.name}:${point.amount}:${point.receipts}`).join('|'),
    () => {
        pinned.value = null;
        hovered.value = null;
    },
);

function valueOf(point) {
    return metric.value === 'receipts' ? point.receipts : Number(point.amount);
}

function barHeight(point) {
    const value = valueOf(point);

    if (value <= 0) {
        return '2px';
    }

    return `${Math.max(6, (value / max.value) * 100)}%`;
}

function showTick(index) {
    const count = props.chart.points.length;

    if (count <= 14) {
        return true;
    }

    const step = Math.ceil(count / 6);

    return index === 0 || index === count - 1 || index % step === 0 || index === currentIndex.value;
}

function receiptLabel(count) {
    return count === 1 ? '1 receipt' : `${count} receipts`;
}

function select(index) {
    pinned.value = pinned.value === index ? null : index;
}

function move(event) {
    const last = props.chart.points.length - 1;

    if (last < 0 || !['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) {
        return;
    }

    event.preventDefault();

    const from = pinned.value ?? hovered.value;
    let next = 0;

    if (event.key === 'Home') {
        next = 0;
    } else if (event.key === 'End') {
        next = last;
    } else if (from === null) {
        next = event.key === 'ArrowLeft' ? last : 0;
    } else if (event.key === 'ArrowRight') {
        next = Math.min(last, from + 1);
    } else {
        next = Math.max(0, from - 1);
    }

    pinned.value = next;
    event.currentTarget.querySelectorAll('button')[next]?.focus();
}
</script>

<template>
    <section class="flex flex-col gap-4 rounded-2xl border border-mist bg-white p-5 dark:border-white/10 dark:bg-white/5">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
            <div>
                <h2 class="text-lg font-medium">{{ chart.title }}</h2>
                <p class="mt-1 text-sm text-ink/70 dark:text-foam/70" aria-live="polite">{{ readout }}</p>
            </div>
            <div class="flex w-fit rounded-xl border border-mist p-1 dark:border-white/15" role="group" aria-label="Chart measure">
                <button
                    v-for="item in metrics"
                    :key="item.id"
                    class="h-8 rounded-lg px-3 text-sm font-medium"
                    :class="metric === item.id ? 'bg-pine text-foam' : 'text-ink/70 dark:text-foam/70'"
                    type="button"
                    :aria-pressed="metric === item.id"
                    @click="metric = item.id"
                >
                    {{ item.label }}
                </button>
            </div>
        </div>
        <div class="overflow-x-auto">
                <div :style="chart.points.length > 16 ? { width: `${chart.points.length * 3}rem` } : undefined">
                <div
                    class="flex h-44 min-w-full items-end gap-1"
                    role="listbox"
                    :aria-label="chart.title"
                    @keydown="move"
                >
                    <button
                        v-for="(point, index) in chart.points"
                        :key="`${point.name}-${index}`"
                        class="flex h-full min-w-6 flex-1 items-end rounded-md px-0.5 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-sand"
                        :class="pinned === index ? 'bg-sand/15' : 'hover:bg-mist/60 dark:hover:bg-white/5'"
                        type="button"
                        role="option"
                        :aria-selected="pinned === index"
                        :aria-label="`${point.name}, ${point.total}, ${receiptLabel(point.receipts)}`"
                        :tabindex="(pinned ?? 0) === index ? 0 : -1"
                        @click="select(index)"
                        @focus="hovered = index"
                        @blur="hovered = null"
                        @mouseenter="hovered = index"
                        @mouseleave="hovered = null"
                    >
                        <span
                            class="w-full rounded-t-md"
                            :class="pinned === index || hovered === index ? 'bg-sand' : valueOf(point) > 0 ? 'bg-pine' : 'bg-mist dark:bg-white/15'"
                            :style="{ height: barHeight(point) }"
                        />
                    </button>
                </div>
                <div class="mt-2 flex min-w-full gap-1" aria-hidden="true">
                    <span
                        v-for="(point, index) in chart.points"
                        :key="`label-${point.name}-${index}`"
                        class="h-8 min-w-6 flex-1 truncate text-center text-[10px] leading-4 text-ink/55 dark:text-foam/50"
                    >
                        {{ showTick(index) ? point.name : '' }}
                    </span>
                </div>
            </div>
        </div>
    </section>
</template>
