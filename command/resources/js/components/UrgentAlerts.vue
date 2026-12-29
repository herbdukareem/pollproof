<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useRoute } from 'vue-router';
import Icon from './Icon.vue';
import { api } from '../lib/api';
import { time } from '../lib/format';

/**
 * Urgent alerts nobody has claimed yet (alert claims feature), as cards that sound until somebody
 * presses "I have this". One press settles it for everyone on that LGA. Browsers play nothing
 * until the page has been clicked once, so the card says so until it has.
 */
const route = useRoute();
// On Live alerts the list has its own "I have this" buttons, so only the sound and its note show there.
const onAlertsPage = computed(() => route.path === '/alerts');
const alerts = ref([]);
// Folded into a small bar so the page underneath can be read; the sound carries on until claimed.
const folded = ref(false);
const busy = ref(null);
const error = ref('');
const unclaimed = computed(() => alerts.value.filter((a) => !a.claimed_by && a.status !== 'resolved'));

async function load() {
    try {
        alerts.value = (await api.get('alerts', { status: 'open', severity: 'high', per_page: 10 })).data;
    } catch {
        /* keep the last list; the next poll tries again */
    }
}
async function claim(a) {
    busy.value = a.id;
    error.value = '';
    try {
        await api.post(`alerts/${a.id}/claim`);
    } catch (e) {
        error.value = e.firstError();
    } finally {
        busy.value = null;
        load();
    }
}

// A two-tone chime every 4 seconds while anything is unclaimed.
let audio = null;
const soundOn = ref(false);
function unlock() {
    try {
        audio ??= new (window.AudioContext || window.webkitAudioContext)();
        audio.resume().then(() => (soundOn.value = audio.state === 'running'));
    } catch { /* no audio on this device */ }
}
function chime() {
    if (!audio || audio.state !== 'running' || !unclaimed.value.length) return;
    [880, 660].forEach((hz, i) => {
        const o = audio.createOscillator();
        const g = audio.createGain();
        o.frequency.value = hz;
        g.gain.setValueAtTime(0.0001, audio.currentTime + i * 0.22);
        g.gain.exponentialRampToValueAtTime(0.25, audio.currentTime + i * 0.22 + 0.02);
        g.gain.exponentialRampToValueAtTime(0.0001, audio.currentTime + i * 0.22 + 0.2);
        o.connect(g).connect(audio.destination);
        o.start(audio.currentTime + i * 0.22);
        o.stop(audio.currentTime + i * 0.22 + 0.22);
    });
}
let poll;
let ring;
onMounted(() => {
    load();
    poll = setInterval(load, 15000);
    ring = setInterval(chime, 4000);
    window.addEventListener('pointerdown', unlock, { once: false });
});
onBeforeUnmount(() => {
    clearInterval(poll);
    clearInterval(ring);
    window.removeEventListener('pointerdown', unlock);
});
</script>

<template>
    <div v-if="unclaimed.length && (!onAlertsPage || !soundOn || error)" class="fixed top-20 right-4 z-[57] flex w-[min(380px,calc(100vw-2rem))] flex-col gap-2 print:hidden" role="alert" aria-live="assertive">
        <button v-if="!onAlertsPage && folded" type="button" class="flex items-center justify-between gap-2 rounded-[10px] border-2 border-action bg-white px-3 py-2 text-left text-[13px] font-[680] text-action shadow-md" @click="folded = false">
            <span><Icon name="alert" :size="15" class="mr-1 inline" />{{ unclaimed.length }} urgent alert{{ unclaimed.length === 1 ? '' : 's' }} unclaimed</span><span class="text-[12px] font-[600] text-ink-2">Show</span>
        </button>
        <button v-if="!onAlertsPage && !folded" type="button" class="self-end rounded-md bg-white/95 px-2 py-0.5 text-[12px] font-[620] text-ink-2 shadow-sm hover:text-ink" @click="folded = true">Fold away</button>
        <div v-for="a in onAlertsPage || folded ? [] : unclaimed.slice(0, 2)" :key="a.id" class="rounded-[10px] border-2 border-action bg-white p-3 shadow-[0_14px_34px_-10px_rgba(194,65,12,0.45)]">
            <div class="flex items-start gap-2.5">
                <Icon name="alert" :size="18" class="mt-0.5 shrink-0 text-action" />
                <div class="min-w-0 flex-1">
                    <RouterLink :to="a.link" class="block text-[14px] leading-snug font-[680] text-ink hover:underline">{{ a.title }}</RouterLink>
                    <p class="mt-0.5 line-clamp-2 text-[12.5px] text-ink-2">{{ a.detail }}</p>
                    <p class="mt-1 text-[12px] font-[620]" :class="a.escalated_at ? 'text-action' : 'text-ink-3'">{{ a.escalated_at ? 'ESCALATED: nobody has claimed it' : `Raised ${time(a.created_at)}` }}</p>
                </div>
            </div>
            <button class="btn-primary mt-2 h-9 w-full" :disabled="busy === a.id" @click="claim(a)">I have this</button>
        </div>
        <p v-if="!onAlertsPage && !folded && unclaimed.length > 2" class="rounded-lg bg-white px-3 py-2 text-center text-[12.5px] font-[620] text-action shadow-sm"><RouterLink to="/alerts?severity=high">{{ unclaimed.length - 2 }} more unclaimed</RouterLink></p>
        <p v-if="!soundOn" class="rounded-lg bg-ink px-3 py-2 text-center text-[12.5px] text-white">Click anywhere on the page so the alert sound can play.</p>
        <p v-if="error" class="rounded-lg bg-bad-bg px-3 py-2 text-[12.5px] text-bad">{{ error }}</p>
    </div>
</template>
