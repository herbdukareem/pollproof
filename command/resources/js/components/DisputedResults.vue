<script setup>
import { computed, reactive, ref, watch } from 'vue';
import LoadState from './LoadState.vue';
import Badge from './Badge.vue';
import Icon from './Icon.vue';
import PhotoViewer from './PhotoViewer.vue';
import RaceTag from './RaceTag.vue';
import { api } from '../lib/api';
import { useResource } from '../lib/useResource';
import { dateTime, num } from '../lib/format';
import { viewKey, viewRace, withRace } from '../lib/races';

/**
 * Units filed by two people. The first filing counts and the second is held out of every total.
 * A verifier reads both beside the photographed form, then keeps the standing one, uses the held
 * one, or types what the form says. Decide from the photograph, not from who sent it.
 */
const emit = defineEmits(['decided']);

const list = useResource(async () => api.get('results-disputes', await withRace(() => viewRace.value)), { refreshMs: 20000, watch: viewKey });
const items = computed(() => list.data.value?.data ?? []);
const pickedId = ref(null);
const picked = computed(() => items.value.find((d) => d.held.id === pickedId.value) ?? items.value[0] ?? null);

// The photographs that can settle it: each filing's own EC8A photo, and the unit's sheet photos.
const sheets = ref([]);
watch(() => picked.value?.held.polling_unit.id, async (unitId) => {
    sheets.value = [];
    if (!unitId) return;
    try { sheets.value = (await api.get(`units/${unitId}/sheets`)).data.filter((s) => s.election?.id === picked.value.held.election.id); } catch { sheets.value = []; }
}, { immediate: true });
const photos = computed(() => {
    const d = picked.value;
    if (!d) return [];
    return [
        ...(d.standing?.has_photo ? [{ key: 's', label: 'Standing filing', src: api.url(`results/${d.standing.id}/photo`) }] : []),
        ...(d.held.has_photo ? [{ key: 'h', label: 'Held filing', src: api.url(`results/${d.held.id}/photo`) }] : []),
        ...sheets.value.map((s, i) => ({ key: `sh${s.id}`, label: s.retake_of_id ? `Sheet photo ${i + 1} (retake)` : `Sheet photo ${i + 1}`, src: s.url })),
    ];
});
const photoKey = ref(null);
watch(photos, (p) => { if (!p.some((x) => x.key === photoKey.value)) photoKey.value = p[0]?.key ?? null; });
const photo = computed(() => photos.value.find((p) => p.key === photoKey.value) ?? null);

const codes = computed(() => {
    const d = picked.value;
    if (!d) return [];
    return [...new Set([...Object.keys(d.standing?.votes ?? {}), ...Object.keys(d.held.votes ?? {})])];
});
const rows = computed(() => {
    const s = picked.value?.standing, h = picked.value?.held;
    if (!h) return [];
    return [
        { label: 'Registered (on the form)', s: s?.registered, h: h.registered },
        { label: 'Accredited', s: s?.accredited, h: h.accredited },
        ...codes.value.map((c) => ({ label: c, s: s?.votes?.[c] ?? 0, h: h.votes?.[c] ?? 0, party: true })),
        { label: 'Rejected', s: s?.rejected, h: h.rejected },
        { label: 'Total cast', s: s?.total_cast, h: h.total_cast, strong: true },
    ];
});
const who = (r) => r.filed_by ? `${r.filed_by.name}, on the agent's behalf` : (r.agent ? `${r.agent.name} (${r.agent.code})` : 'Unknown');
const FLAG_NAMES = { overvote: 'more votes than accredited', over_register: 'more accredited than registered', arithmetic: "totals don't add up", implausible: 'figure too large for the unit' };
const channel = (c) => ({ app: 'the app', sms: 'SMS', ussd: 'USSD', desk: 'phone call', decision: 'verifier' })[c] ?? c;

const reason = ref('');
const mode = ref('');
const form = reactive({ votes: {}, accredited: '', rejected: '', registered: '' });
const busy = ref(false);
const error = ref('');
const done = ref('');
watch(picked, () => { reason.value = ''; mode.value = ''; error.value = ''; });
function startEnter() {
    mode.value = 'enter';
    Object.assign(form, { votes: Object.fromEntries(codes.value.map((c) => [c, ''])), accredited: '', rejected: '', registered: '' });
}

async function decide(action) {
    busy.value = true;
    error.value = '';
    const d = picked.value;
    try {
        const body = { action, reason: reason.value };
        if (action === 'enter') {
            Object.assign(body, {
                votes: Object.fromEntries(Object.entries(form.votes).map(([k, v]) => [k, Number(v || 0)])),
                accredited: Number(form.accredited || 0), rejected: Number(form.rejected || 0),
                registered: form.registered === '' ? null : Number(form.registered),
            });
        }
        await api.post(`results/${d.held.id}/decide`, body);
        done.value = `${d.held.polling_unit.code}: ${({ keep: 'kept the standing result', use_held: 'the held filing now counts', enter: 'your figures from the form now count' })[action]}.`;
        pickedId.value = null;
        await list.load();
        emit('decided');
    } catch (e) {
        error.value = e.firstError();
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <p v-if="done" role="status" class="mb-4 rounded-lg bg-good-bg px-4 py-3 text-sm font-[600] text-good">{{ done }}</p>
    <LoadState :loading="list.loading.value && !list.data.value" :error="list.error.value" :empty="!items.length" empty-text="No unit is waiting on a decision. Every unit has one filing counting.">
        <div class="grid items-start gap-4 lg:grid-cols-[300px_1fr]">
            <section class="card overflow-hidden" aria-label="Units filed twice">
                <header class="card-head"><h2 class="card-title">Filed twice</h2><span class="text-[12.5px] text-ink-2">Oldest first</span></header>
                <ul>
                    <li v-for="d in items" :key="d.held.id" class="border-b border-rule last:border-0">
                        <button class="relative block w-full px-5 py-3 text-left transition-colors" :class="picked?.held.id === d.held.id ? 'bg-[#f3f5f8]' : 'hover:bg-[#f8f9fb]'" @click="pickedId = d.held.id">
                            <span v-if="picked?.held.id === d.held.id" class="absolute inset-y-0 left-0 w-[3px] bg-navy"></span>
                            <span class="flex items-center gap-2"><RaceTag :race="d.held.election" size="sm" /><b class="fig text-[15px] font-[650]">{{ d.held.polling_unit.code }}</b></span>
                            <span class="block truncate text-[13px] text-ink-2">{{ d.held.polling_unit.ward }}, {{ d.held.polling_unit.lga }}</span>
                            <span class="mt-1 block text-[12.5px] text-ink-2">Held since {{ dateTime(d.held.received_at) }}</span>
                        </button>
                    </li>
                </ul>
            </section>

            <section v-if="picked" class="card">
                <header class="border-b border-rule px-5 pt-4 pb-3.5">
                    <h2 class="text-[20px] leading-tight font-[700]"><span class="fig">{{ picked.held.polling_unit.code }}</span> {{ picked.held.polling_unit.name }}</h2>
                    <p class="mt-0.5 text-[13px] text-ink-2">{{ picked.held.election.name }}. The standing filing counts; the held one is out of every total until you decide.</p>
                </header>

                <div class="grid gap-5 p-5 xl:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
                    <div>
                        <div v-if="photos.length > 1" class="seg mb-2 flex-wrap">
                            <button v-for="p in photos" :key="p.key" type="button" class="seg-btn px-3 py-1.5 text-[12.5px]" :class="photoKey === p.key && 'seg-on'" @click="photoKey = p.key">{{ p.label }}</button>
                        </div>
                        <PhotoViewer :src="photo?.src ?? null" :alt="`${photo?.label ?? ''} for ${picked.held.polling_unit.code}`" empty="No photograph of this form yet. Ring the agent before you decide." />
                        <p class="mt-2 text-[12.5px] text-ink-2">Scroll or use + to zoom, drag to move, turn it if it was taken sideways.</p>
                    </div>
                    <div>
                        <table class="w-full text-[14px]">
                            <thead><tr><th class="th"></th><th class="th text-right">Standing</th><th class="th text-right">Held</th></tr></thead>
                            <tbody>
                                <tr v-for="r in rows" :key="r.label" :class="r.s !== r.h ? 'bg-[#fff8f4]' : ''">
                                    <td class="td" :class="r.party ? 'font-[620]' : 'text-ink-2'">{{ r.label }}</td>
                                    <td class="td fig text-right" :class="[r.strong ? 'font-[700]' : '', r.s !== r.h ? 'text-action' : '']">{{ num(r.s) }}</td>
                                    <td class="td fig text-right" :class="[r.strong ? 'font-[700]' : '', r.s !== r.h ? 'text-action' : '']">{{ num(r.h) }}</td>
                                </tr>
                            </tbody>
                        </table>
                        <dl class="mt-3 grid grid-cols-[72px_1fr] gap-y-1 text-[13px]">
                            <dt class="text-ink-2">Standing</dt><dd>{{ picked.standing ? `${who(picked.standing)}, by ${channel(picked.standing.channel)}, ${dateTime(picked.standing.received_at)}` : 'None counting now' }}</dd>
                            <dt class="text-ink-2">Held</dt><dd>{{ who(picked.held) }}, by {{ channel(picked.held.channel) }}, {{ dateTime(picked.held.received_at) }}</dd>
                        </dl>
                        <div class="mt-2 flex flex-wrap gap-1.5">
                            <Badge v-for="f in picked.held.flags" :key="f" tone="warn">Held filing: {{ FLAG_NAMES[f] ?? f }}</Badge>
                        </div>
                    </div>
                </div>

                <div class="border-t border-rule px-5 py-4">
                    <label class="label" for="dispute-reason">Why <span class="font-[400] text-ink-2">(kept with your decision)</span></label>
                    <input id="dispute-reason" v-model="reason" class="field" placeholder="e.g. The photograph shows APC 150, which matches the held filing." />

                    <div v-if="mode === 'enter'" class="mt-4 rounded-lg border border-line p-4">
                        <p class="mb-3 text-[13px] text-ink-2">Type exactly what the form in the photograph says, including a zero where a party polled none.</p>
                        <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                            <label class="text-[13px] font-[600]">Registered<input v-model="form.registered" type="number" min="0" class="field fig mt-1 h-9" /></label>
                            <label class="text-[13px] font-[600]">Accredited<input v-model="form.accredited" type="number" min="0" class="field fig mt-1 h-9" required /></label>
                            <label v-for="c in codes" :key="c" class="text-[13px] font-[600]">{{ c }}<input v-model="form.votes[c]" type="number" min="0" class="field fig mt-1 h-9" /></label>
                            <label class="text-[13px] font-[600]">Rejected<input v-model="form.rejected" type="number" min="0" class="field fig mt-1 h-9" /></label>
                        </div>
                    </div>

                    <p v-if="error" role="alert" class="mt-3 rounded-lg bg-bad-bg px-3 py-2 text-sm text-bad">{{ error }}</p>
                    <div class="mt-4 flex flex-wrap gap-2">
                        <template v-if="mode !== 'enter'">
                            <button class="btn-navy h-10" :disabled="busy || !reason || !picked.standing" @click="decide('keep')"><Icon name="check" :size="16" /> Keep the standing one</button>
                            <button class="btn-outline h-10" :disabled="busy || !reason" @click="decide('use_held')">Use the held one instead</button>
                            <button class="btn-ghost h-10" :disabled="busy" @click="startEnter">Neither: enter what the form says</button>
                        </template>
                        <template v-else>
                            <button class="btn-navy h-10" :disabled="busy || !reason || form.accredited === ''" @click="decide('enter')">Save these figures</button>
                            <button class="btn-ghost h-10" :disabled="busy" @click="mode = ''">Cancel</button>
                        </template>
                    </div>
                    <p class="mt-3 text-[12.5px] text-ink-2">Both filings stay on record with your name and reason. If there is no readable photograph, ring the agent before you decide.</p>
                </div>
            </section>
        </div>
    </LoadState>
</template>
