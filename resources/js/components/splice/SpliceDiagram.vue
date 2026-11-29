<script setup lang="ts">
import { cableTypes, endLabel } from '@/lib/cables';
import { coreInfo, terminationLabel } from '@/lib/cores';
import type { CableType, CoreTrace, TraceTermination } from '@/types';
import { computed } from 'vue';

type Segment = CoreTrace['segments'][number];
type TraceEnd = CoreTrace['start'];

interface Row {
    splice_id: number | null;
    termination: TraceTermination | null;
    notes: string | null;
    a: Segment;
    b: Segment | null;
    trace: CoreTrace;
}

/** Where the fiber goes on one side of this location, once it leaves the cable shown here. */
interface Far {
    end: TraceEnd;
    termination: TraceTermination | null;
    /** Splice points between here and that end. */
    hops: number;
}

interface Line {
    key: string;
    left: Segment;
    right: Segment | null;
    termination: TraceTermination | null;
    leftFar: Far;
    rightFar: Far | null;
    notes: string | null;
    path: string;
}

const props = defineProps<{
    rows: Row[];
    cables: { id: number; code: string | null; type: CableType; cores: number; tube_size: number }[];
    cableName: (cable: { id: number; code: string | null; type: CableType }) => string;
}>();

const info = (s: Segment) => coreInfo(s.number, s.cable.tube_size);
const position = (s: Segment) => (s.cable.cores > s.cable.tube_size ? `T${info(s).tube}·${s.number}` : String(s.number));
const cableOrder = computed(() => new Map(props.cables.map((c, i) => [c.id, i])));

function farLabel(far: Far | null): string {
    if (!far) return '';
    const end = far.end ? endLabel(far.end.kind, far.end.code) : 'ujung lepas';
    return far.termination ? `${end} · ${terminationLabel(far.termination, false)}` : end;
}

function pathText(trace: CoreTrace): string {
    const parts: string[] = [trace.start ? endLabel(trace.start.kind, trace.start.code) : '—'];
    trace.segments.forEach((s, i) => {
        parts.push(`${props.cableName(s.cable)} #${s.number}`);
        const j = trace.joins[i];
        if (j) parts.push(endLabel(j.kind, j.code ?? '?'));
    });
    parts.push(trace.end ? endLabel(trace.end.kind, trace.end.code) : '—');
    return parts.join(' → ');
}

/** Turns each row into a left → right line, with the far ends on the matching side. */
function toLine(row: Row): Line {
    const t = row.trace;
    const startFar = (hops: number): Far => ({ end: t.start, termination: t.start_termination, hops });
    const endFar = (hops: number): Far => ({ end: t.end, termination: t.end_termination, hops });
    const base = { notes: row.notes, path: pathText(t) };

    if (row.termination) {
        // The termination here is one end of the trace; the core leaves towards the other end.
        const hereIsStart = t.start_termination?.termination_id === row.termination.termination_id;
        return {
            ...base,
            key: `t${row.termination.termination_id}`,
            left: row.a,
            right: null,
            termination: row.termination,
            leftFar: hereIsStart ? endFar(t.joins.length) : startFar(t.joins.length),
            rightFar: null,
        };
    }

    // joins[j] sits between segments[j] and segments[j + 1].
    const j = Math.max(
        0,
        t.joins.findIndex((join) => join.splice_id === row.splice_id),
    );
    const aFirst = t.segments[j]?.core_id === row.a.core_id;
    let left = row.a;
    let right = row.b!;
    let leftFar = aFirst ? startFar(j) : endFar(t.joins.length - j - 1);
    let rightFar = aFirst ? endFar(t.joins.length - j - 1) : startFar(j);

    // Same orientation for every splice between the same two cables: the cable listed first goes left.
    const lo = cableOrder.value.get(left.cable.id) ?? 0;
    const ro = cableOrder.value.get(right.cable.id) ?? 0;
    if (ro < lo || (ro === lo && right.number < left.number)) {
        [left, right] = [right, left];
        [leftFar, rightFar] = [rightFar, leftFar];
    }
    return { ...base, key: `s${row.splice_id}`, left, right, termination: null, leftFar, rightFar };
}

/** Lines grouped per pair of cables (or cable → splitter/ports), like the trays of a closure. */
const groups = computed(() => {
    const map = new Map<string, { key: string; left: Segment['cable']; right: Segment['cable'] | null; termKind: string | null; lines: Line[] }>();
    for (const row of props.rows) {
        const line = toLine(row);
        const key = `${line.left.cable.id}|${line.right ? `c${line.right.cable.id}` : `t${line.termination?.kind}`}`;
        if (!map.has(key)) {
            map.set(key, { key, left: line.left.cable, right: line.right?.cable ?? null, termKind: line.termination?.kind ?? null, lines: [] });
        }
        map.get(key)!.lines.push(line);
    }
    for (const g of map.values()) g.lines.sort((x, y) => x.left.number - y.left.number);
    return [...map.values()];
});

function termTitle(kind: string | null, sample: Line): string {
    const where = sample.termination?.location;
    const ratio = where?.splitter_ratio ? ` ${where.splitter_ratio}` : '';
    return kind === 'input' ? `Splitter${ratio} · input` : 'Port output';
}

function fiberClass(s: Segment) {
    return [info(s).striped && 'is-striped', s.status === 'rusak' && 'is-broken'];
}
</script>

<template>
    <div class="flex flex-col gap-4">
        <section
            v-for="group in groups"
            :key="group.key"
            class="break-inside-avoid overflow-hidden rounded-lg border bg-card print:rounded-none print:border-gray-400"
        >
            <!-- Cable A ⟷ cable B (or the splitter/ports) -->
            <!-- Phones: the two sides stacked; from md and in print: left · count · right on one row. -->
            <header
                class="flex flex-col gap-1 border-b bg-muted/50 px-3 py-2 text-sm md:grid md:grid-cols-[1fr_auto_1fr] md:items-center md:gap-2 print:grid print:grid-cols-[1fr_auto_1fr] print:items-center print:gap-2 print:bg-gray-100"
            >
                <div class="flex min-w-0 items-center gap-2">
                    <span class="print-exact h-3 w-1.5 shrink-0 rounded-full" :style="{ background: cableTypes[group.left.type]?.color }" />
                    <b class="md:truncate">{{ cableName(group.left) }}</b>
                    <span class="shrink-0 text-xs text-muted-foreground">{{ group.left.cores }} core</span>
                </div>
                <span
                    class="order-last self-start rounded-full border bg-background px-2 py-0.5 text-xs font-medium text-muted-foreground tabular-nums md:order-none md:self-auto print:order-none print:self-auto"
                >
                    {{ group.lines.length }} {{ group.right ? 'sambungan' : 'core' }}
                </span>
                <div class="flex min-w-0 flex-row-reverse items-center justify-end gap-2 md:flex-row md:justify-end print:flex-row print:justify-end">
                    <template v-if="group.right">
                        <span class="shrink-0 text-xs text-muted-foreground">{{ group.right.cores }} core</span>
                        <b class="md:truncate">{{ cableName(group.right) }}</b>
                        <span class="print-exact h-3 w-1.5 shrink-0 rounded-full" :style="{ background: cableTypes[group.right.type]?.color }" />
                    </template>
                    <b v-else class="md:truncate">{{ termTitle(group.termKind, group.lines[0]) }}</b>
                    <span class="text-muted-foreground md:hidden print:hidden">⟷</span>
                </div>
            </header>

            <div class="splice-grid px-3 py-2">
                <template v-for="line in group.lines" :key="line.key">
                    <!-- Far end, left side -->
                    <div class="far truncate text-right text-xs text-muted-foreground" :title="line.path">
                        {{ farLabel(line.leftFar) }}
                        <span v-if="line.leftFar.hops" class="opacity-70">({{ line.leftFar.hops }} sambungan)</span>
                    </div>

                    <!-- Core of the left cable -->
                    <div class="flex items-center justify-end gap-1.5 text-sm whitespace-nowrap">
                        <span class="text-xs text-muted-foreground">{{ info(line.left).color.name }}</span>
                        <b class="tabular-nums">{{ position(line.left) }}</b>
                        <span
                            class="core-dot size-3.5"
                            :class="info(line.left).striped && 'is-striped'"
                            :style="{ '--c': info(line.left).color.hex }"
                        />
                    </div>
                    <span class="fiber-line" :class="fiberClass(line.left)" :style="{ '--c': info(line.left).color.hex }" />

                    <!-- The splice itself, or the splitter/port it ends on -->
                    <span
                        v-if="line.right"
                        class="mx-auto size-3 rounded-full border-2 border-foreground bg-background"
                        :title="line.notes ?? 'Sambungan'"
                    />
                    <span v-else class="mx-auto h-4 w-2.5 rounded-sm bg-foreground" :title="line.notes ?? ''" />

                    <template v-if="line.right">
                        <span class="fiber-line" :class="fiberClass(line.right)" :style="{ '--c': info(line.right).color.hex }" />
                        <div class="flex items-center gap-1.5 text-sm whitespace-nowrap">
                            <span
                                class="core-dot size-3.5"
                                :class="info(line.right).striped && 'is-striped'"
                                :style="{ '--c': info(line.right).color.hex }"
                            />
                            <b class="tabular-nums">{{ position(line.right) }}</b>
                            <span class="text-xs text-muted-foreground">{{ info(line.right).color.name }}</span>
                        </div>
                    </template>
                    <template v-else-if="line.termination">
                        <span class="block h-0.5 min-w-4 bg-foreground/60" />
                        <div class="text-sm font-semibold whitespace-nowrap">
                            {{ line.termination.kind === 'input' ? `Input ${line.termination.port}` : `Port ${line.termination.port}` }}
                        </div>
                    </template>

                    <!-- Far end, right side -->
                    <div class="far truncate text-xs text-muted-foreground" :title="line.path">
                        <template v-if="line.rightFar">
                            {{ farLabel(line.rightFar) }}
                            <span v-if="line.rightFar.hops" class="opacity-70">({{ line.rightFar.hops }} sambungan)</span>
                        </template>
                        <template v-else-if="line.termination?.customer">→ {{ line.termination.customer.name }}</template>
                        <template v-else-if="line.termination?.odp">→ {{ line.termination.odp.code }}</template>
                    </div>

                    <!-- Phones: the far ends under the splice instead of beside it. -->
                    <div class="far-mobile col-span-full -mt-1.5 mb-1 flex justify-between gap-3 text-[11px] leading-tight text-muted-foreground">
                        <span class="min-w-0">← {{ farLabel(line.leftFar) }}</span>
                        <span v-if="line.rightFar" class="min-w-0 text-right">{{ farLabel(line.rightFar) }} →</span>
                        <span v-else-if="line.termination?.customer || line.termination?.odp" class="min-w-0 text-right">
                            {{ line.termination.customer?.name ?? line.termination.odp?.code }} →
                        </span>
                    </div>

                    <div v-if="line.notes" class="col-span-full -mt-1 mb-1 text-center text-xs text-muted-foreground italic">
                        {{ line.notes }}
                    </div>
                </template>
            </div>
        </section>
    </div>
</template>

<style scoped>
.splice-grid {
    display: grid;
    /* core A · fiber · splice · fiber · core B; the far ends join from md up. */
    grid-template-columns: auto minmax(1.5rem, 1fr) 1rem minmax(1.5rem, 1fr) auto;
    align-items: center;
    column-gap: 0.375rem;
    row-gap: 0.5rem;
}
.splice-grid > .far {
    display: none;
}
@media (min-width: 768px) {
    .splice-grid {
        grid-template-columns: minmax(0, 1fr) auto minmax(2rem, 4rem) 1rem minmax(2rem, 4rem) auto minmax(0, 1fr);
    }
    .splice-grid > .far {
        display: block;
    }
    .splice-grid > .far-mobile {
        display: none;
    }
}
@media print {
    .splice-grid > .far-mobile {
        display: none;
    }
    .splice-grid {
        grid-template-columns: minmax(0, 1fr) auto 3rem 1rem 3rem auto minmax(0, 1fr);
        row-gap: 0.25rem;
    }
    .splice-grid > .far {
        display: block;
    }
}
</style>
