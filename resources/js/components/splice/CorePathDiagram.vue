<script setup lang="ts">
import { endLabel } from '@/lib/cables';
import { coreInfo, coreStatuses, endTerminationLabel } from '@/lib/cores';
import type { CableType, CoreTrace } from '@/types';
import { computed } from 'vue';

type Segment = CoreTrace['segments'][number];

interface Row {
    a: Segment;
    trace: CoreTrace;
}

const props = defineProps<{
    rows: Row[];
    /** The cable the sheet is about; its segment is highlighted in each path. */
    cableId: number;
    cableName: (cable: { id: number; code: string | null; type: CableType }) => string;
}>();

const info = (s: Segment) => coreInfo(s.number, s.cable.tube_size);

/** Rows grouped per tube of the cable, in core order. */
const tubes = computed(() => {
    const map = new Map<number, { tube: number; color: ReturnType<typeof coreInfo>['tubeColor']; rows: Row[] }>();
    for (const row of props.rows) {
        const i = info(row.a);
        if (!map.has(i.tube)) map.set(i.tube, { tube: i.tube, color: i.tubeColor, rows: [] });
        map.get(i.tube)!.rows.push(row);
    }
    return [...map.values()];
});
const multiTube = computed(() => tubes.value.length > 1);

/** A core with nothing spliced or terminated: the path is just this cable from end to end. */
const isBare = (t: CoreTrace) => t.segments.length === 1 && !t.start_termination && !t.end_termination;

function endText(end: CoreTrace['start']): string {
    return end ? endLabel(end.kind, end.code) : 'Lepas';
}
</script>

<template>
    <div class="flex flex-col gap-4">
        <section v-for="tube in tubes" :key="tube.tube" class="break-inside-avoid overflow-hidden rounded-lg border bg-card print:rounded-none">
            <header
                v-if="multiTube"
                class="flex items-center gap-2 border-b bg-muted/50 px-3 py-1.5 text-sm font-medium print:bg-gray-100"
                :style="{ borderLeft: `4px solid ${tube.color.hex}` }"
            >
                Tube {{ tube.tube }} · {{ tube.color.name }}
                <span class="ml-auto text-xs font-normal text-muted-foreground">{{ tube.rows.length }} core</span>
            </header>

            <ul class="divide-y">
                <li
                    v-for="row in tube.rows"
                    :key="`${row.a.core_id}:${row.trace.pieces.join(',')}`"
                    class="flex flex-col gap-2 px-3 py-2.5 sm:flex-row sm:items-center sm:gap-3"
                >
                    <!-- The core of this cable -->
                    <div class="flex w-40 shrink-0 items-center gap-2">
                        <span
                            class="core-dot size-5"
                            :class="info(row.a).striped && 'is-striped'"
                            :style="{ '--c': info(row.a).color.hex }"
                            :title="info(row.a).color.name"
                        />
                        <div class="min-w-0 leading-tight">
                            <div class="text-sm font-semibold tabular-nums">
                                Core {{ row.a.number }} <span class="font-normal text-muted-foreground">{{ info(row.a).color.name }}</span>
                            </div>
                            <span class="print-exact rounded px-1 py-px text-[10px] font-semibold" :class="coreStatuses[row.a.status].class">
                                {{ coreStatuses[row.a.status].label }}
                            </span>
                        </div>
                    </div>

                    <!-- Start · fiber · splice · fiber · … · end -->
                    <div class="flex min-w-0 flex-1 flex-wrap items-center gap-y-2" :class="isBare(row.trace) && 'opacity-60'">
                        <span class="node">
                            <span class="node-dot" />
                            <span>
                                {{ endText(row.trace.start) }}
                                <small v-if="row.trace.start_termination" class="block font-normal text-muted-foreground">
                                    {{ endTerminationLabel(row.trace.start_termination, row.trace.start) }}
                                </small>
                            </span>
                        </span>

                        <template v-for="(segment, s) in row.trace.segments" :key="segment.piece">
                            <span class="flex min-w-24 flex-1 flex-col items-center px-1">
                                <span
                                    class="max-w-full truncate text-[11px] leading-none"
                                    :class="segment.cable.id === cableId ? 'font-semibold' : 'text-muted-foreground'"
                                >
                                    {{ cableName(segment.cable) }} · #{{ segment.number }}
                                </span>
                                <span
                                    class="fiber-line mt-1 w-full"
                                    :class="[
                                        info(segment).striped && 'is-striped',
                                        segment.status === 'rusak' && 'is-broken',
                                        segment.cable.id !== cableId && 'is-dim',
                                    ]"
                                    :style="{ '--c': info(segment).color.hex }"
                                />
                            </span>
                            <span v-if="row.trace.joins[s]" class="node is-join" :title="row.trace.joins[s].notes ?? ''">
                                <span class="node-dot" />
                                {{ endLabel(row.trace.joins[s].kind, row.trace.joins[s].code ?? '?') }}
                            </span>
                        </template>

                        <span class="node">
                            <span class="node-dot" />
                            <span>
                                {{ endText(row.trace.end) }}
                                <small v-if="row.trace.end_termination" class="block font-normal text-muted-foreground">
                                    {{ endTerminationLabel(row.trace.end_termination, row.trace.end) }}
                                </small>
                            </span>
                        </span>
                    </div>

                    <div v-if="row.a.notes" class="text-xs text-muted-foreground sm:w-40 sm:shrink-0 sm:text-right">{{ row.a.notes }}</div>
                </li>
            </ul>
        </section>
    </div>
</template>

<style scoped>
.node {
    display: inline-flex;
    align-items: center;
    gap: 0.375rem;
    border: 1px solid var(--color-border);
    border-radius: 0.375rem;
    background: var(--color-background);
    padding: 0.125rem 0.5rem;
    font-size: 0.75rem;
    font-weight: 600;
    line-height: 1.2;
    white-space: nowrap;
}
.node-dot {
    width: 0.5rem;
    height: 0.5rem;
    flex-shrink: 0;
    border-radius: 9999px;
    background: var(--color-foreground);
}
.node.is-join {
    border-style: dashed;
}
.node.is-join .node-dot {
    border-radius: 1px;
    transform: rotate(45deg);
    background: transparent;
    box-shadow: inset 0 0 0 2px var(--color-foreground);
}
</style>
