<script setup lang="ts">
import { useTimeoutFn } from '@vueuse/core';
import { computed, ref, type Component } from 'vue';

/**
 * A map toolbar button in an iOS-like style: icon only, the label slides out on hover (mouse) or for a moment
 * after a tap (touch screens have no hover), so the toolbar stays small over the map.
 */
const props = withDefaults(
    defineProps<{
        icon: Component;
        label: string;
        /** Longer explanation for the tooltip; the label itself is already shown on hover. */
        title?: string;
        /** `glass`: a standalone frosted pill. `segment`: a button inside a MapToolGroup. */
        variant?: 'glass' | 'segment';
        /** Selected segment (mode switch). */
        active?: boolean;
        /** Colour the icon with the primary colour (create buttons). */
        accent?: boolean;
        spin?: boolean;
        disabled?: boolean;
    }>(),
    { variant: 'glass', title: undefined },
);

const emit = defineEmits<{ click: [event: MouseEvent] }>();

const flashed = ref(false);
const { start: hideLater } = useTimeoutFn(() => (flashed.value = false), 1600, { immediate: false });

function onClick(event: MouseEvent) {
    flashed.value = true;
    hideLater();
    emit('click', event);
}

const shape = computed(() =>
    props.variant === 'glass'
        ? 'map-glass h-11 rounded-full px-3 @2xl/map:h-10 @2xl/map:px-[11px]'
        : [
              'h-full rounded-full px-2.5 @2xl/map:px-[9px]',
              props.active
                  ? 'bg-white text-foreground shadow-[0_1px_4px_rgba(0,0,0,0.16)] dark:bg-neutral-500'
                  : 'text-muted-foreground hover:text-foreground',
          ],
);
</script>

<template>
    <button
        type="button"
        class="group/tool flex shrink-0 items-center text-sm font-medium transition-[background-color,color,box-shadow,transform] duration-200 ease-out select-none active:scale-95 disabled:cursor-not-allowed disabled:opacity-45 disabled:active:scale-100"
        :class="shape"
        :aria-label="label"
        :aria-pressed="variant === 'segment' ? active : undefined"
        :title="title"
        :disabled="disabled"
        @click="onClick"
    >
        <component :is="icon" class="size-[18px] shrink-0" :class="[spin && 'animate-spin', accent && 'text-primary']" />
        <!-- 0fr → 1fr grid columns animate the label's real width, so it slides out instead of jumping. -->
        <span
            class="grid transition-[grid-template-columns,opacity] duration-300 ease-out"
            :class="
                flashed
                    ? 'grid-cols-[1fr] opacity-100'
                    : 'grid-cols-[0fr] opacity-0 group-hover/tool:grid-cols-[1fr] group-hover/tool:opacity-100 group-focus-visible/tool:grid-cols-[1fr] group-focus-visible/tool:opacity-100'
            "
        >
            <span class="overflow-hidden whitespace-nowrap"
                ><span class="pl-1.5">{{ label }}</span></span
            >
        </span>
        <slot />
    </button>
</template>
