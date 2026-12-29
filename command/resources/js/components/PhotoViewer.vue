<script setup>
import { ref, watch } from 'vue';
import Icon from './Icon.vue';

/**
 * A photograph of a result form to read figures from: zoom with the buttons or the mouse wheel,
 * drag to move, turn a quarter at a time. `src` null shows `empty` instead.
 */
const props = defineProps({ src: { type: String, default: null }, alt: { type: String, default: '' }, empty: { type: String, default: 'No photo.' }, height: { type: String, default: '420px' } });

const zoom = ref(1);
const turn = ref(0);
const x = ref(0);
const y = ref(0);
let from = null;

const reset = () => { zoom.value = 1; turn.value = 0; x.value = 0; y.value = 0; };
watch(() => props.src, reset);
const zoomBy = (f) => { zoom.value = Math.min(6, Math.max(1, +(zoom.value * f).toFixed(2))); if (zoom.value === 1) { x.value = 0; y.value = 0; } };
const onWheel = (e) => zoomBy(e.deltaY < 0 ? 1.2 : 1 / 1.2);
const down = (e) => { if (zoom.value > 1) from = { px: e.clientX, py: e.clientY, x: x.value, y: y.value }; };
const move = (e) => { if (from) { x.value = from.x + (e.clientX - from.px); y.value = from.y + (e.clientY - from.py); } };
const up = () => { from = null; };
</script>

<template>
    <div class="relative overflow-hidden rounded-lg bg-[#e6e9ee]" :style="{ height }">
        <div v-if="!src" class="flex h-full flex-col items-center justify-center gap-2 p-6 text-center text-sm text-ink-2"><Icon name="image" :size="26" />{{ empty }}</div>
        <template v-else>
            <div
                class="flex h-full w-full touch-none items-center justify-center select-none"
                :class="zoom > 1 ? 'cursor-grab active:cursor-grabbing' : ''"
                @wheel.prevent="onWheel"
                @pointerdown="down"
                @pointermove="move"
                @pointerup="up"
                @pointerleave="up"
            >
                <img :src="src" :alt="alt" draggable="false" class="max-h-full max-w-full object-contain transition-transform duration-100" :style="{ transform: `translate(${x}px, ${y}px) rotate(${turn}deg) scale(${zoom})` }" />
            </div>
            <div class="absolute right-2 bottom-2 flex gap-1 rounded-lg bg-white/90 p-1 shadow-sm">
                <button type="button" class="btn-ghost h-8 w-8 !px-0" aria-label="Zoom in" @click="zoomBy(1.4)"><Icon name="plus" :size="15" /></button>
                <button type="button" class="btn-ghost h-8 w-8 !px-0 text-[18px] leading-none" aria-label="Zoom out" @click="zoomBy(1 / 1.4)">−</button>
                <button type="button" class="btn-ghost h-8 w-8 !px-0" aria-label="Turn a quarter" @click="turn = (turn + 90) % 360"><Icon name="refresh" :size="15" /></button>
                <button type="button" class="btn-ghost h-8 px-2 text-[12px]" aria-label="Reset the view" @click="reset">Fit</button>
            </div>
        </template>
    </div>
</template>
