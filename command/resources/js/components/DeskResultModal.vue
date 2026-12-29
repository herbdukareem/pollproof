<script setup>
import { computed, reactive, ref, watch } from 'vue';
import Modal from './Modal.vue';
import SearchSelect from './SearchSelect.vue';
import { api } from '../lib/api';
import { num } from '../lib/format';
import { races } from '../lib/races';

/**
 * A result an agent reads out over the phone, typed in exactly as read. Pick the LGA, ward and
 * unit, then the race. Figures that don't add up are warned about and still saved: never talk an
 * agent into changing a figure to make a warning go away. The server only accepts units in the
 * LGAs on your desk, whatever this picker offers.
 */
const props = defineProps({ open: Boolean });
const emit = defineEmits(['close']);

const units = ref([]);
const hasResult = ref([]);
const loading = ref(false);
const pick = reactive({ lga: '', ward: '', unit: '', race: '' });
const form = reactive({ registered: '', accredited: '', votes: {}, rejected: '', total_valid: '', total_cast: '', note: '' });
const busy = ref(false);
const error = ref('');
const saved = ref(null);

watch(() => props.open, async (open) => {
    if (!open) return;
    saved.value = null;
    error.value = '';
    loading.value = true;
    try {
        const r = await api.get('desk-results/units');
        units.value = r.data;
        hasResult.value = r.has_result ?? [];
        const lgas = [...new Set(units.value.map((u) => u.lga_id))];
        if (lgas.length === 1) pick.lga = lgas[0];
    } catch (e) {
        error.value = e.firstError();
    } finally {
        loading.value = false;
    }
}, { immediate: true });

const lgaOptions = computed(() => [...new Map(units.value.map((u) => [u.lga_id, { value: u.lga_id, label: u.lga }])).values()]);
const wardOptions = computed(() => [...new Map(units.value.filter((u) => u.lga_id === pick.lga).map((u) => [u.ward_id, { value: u.ward_id, label: u.ward }])).values()]);
const unitOptions = computed(() => units.value.filter((u) => u.ward_id === pick.ward).map((u) => ({ value: u.id, label: `${u.code} ${u.name}${hasResult.value.includes(u.id) ? ' (has a result)' : ''}` })));
const unit = computed(() => units.value.find((u) => u.id === pick.unit) ?? null);
watch(() => pick.lga, () => { pick.ward = ''; pick.unit = ''; });
watch(() => pick.ward, () => { pick.unit = ''; });

// The races on today's ballot at this unit.
const unitRaces = computed(() => {
    const u = unit.value;
    if (!u) return [];
    return races.list.filter((r) => (!races.currentDate || r.election_date === races.currentDate)
        && ((!r.lga_ids?.length && !r.ward_ids?.length) || r.lga_ids?.includes(u.lga_id) || r.ward_ids?.includes(u.ward_id)));
});
watch(unitRaces, (list) => { if (!list.some((r) => r.code === pick.race)) pick.race = list[0]?.code ?? ''; });
const race = computed(() => unitRaces.value.find((r) => r.code === pick.race) ?? null);
watch(race, (r) => { form.votes = Object.fromEntries((r?.parties ?? []).map((p) => [p.code, ''])); });

const n = (v) => (v === '' || v == null ? 0 : Number(v));
const sumValid = computed(() => Object.values(form.votes).reduce((t, v) => t + n(v), 0));
const sumCast = computed(() => sumValid.value + n(form.rejected));
const warnings = computed(() => {
    const w = [];
    if (form.registered !== '' && n(form.accredited) > n(form.registered)) w.push('More accredited than registered.');
    if (form.accredited !== '' && sumCast.value > n(form.accredited)) w.push(`${num(sumCast.value - n(form.accredited))} more votes cast than accredited.`);
    if (form.total_valid !== '' && n(form.total_valid) !== sumValid.value) w.push(`Total valid on the form is ${num(n(form.total_valid))}; the parties add up to ${num(sumValid.value)}.`);
    if (form.total_cast !== '' && n(form.total_cast) !== sumCast.value) w.push(`Total cast on the form is ${num(n(form.total_cast))}; the figures add up to ${num(sumCast.value)}.`);
    return w;
});
const ready = computed(() => unit.value && race.value && form.accredited !== '' && form.rejected !== '');

async function save() {
    busy.value = true;
    error.value = '';
    try {
        const r = await api.post('desk-results', {
            polling_unit_id: unit.value.id, election: race.value.code,
            votes: Object.fromEntries(Object.entries(form.votes).map(([k, v]) => [k, n(v)])),
            accredited: n(form.accredited), rejected: n(form.rejected),
            registered: form.registered === '' ? null : n(form.registered),
            written_total_valid: form.total_valid === '' ? null : n(form.total_valid),
            written_total_cast: form.total_cast === '' ? null : n(form.total_cast),
            note: form.note || null,
        });
        saved.value = r;
        hasResult.value = [...hasResult.value, unit.value.id];
        Object.assign(form, { registered: '', accredited: '', rejected: '', total_valid: '', total_cast: '', note: '', votes: Object.fromEntries(Object.keys(form.votes).map((k) => [k, ''])) });
        pick.unit = '';
    } catch (e) {
        error.value = e.firstError();
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <Modal :open="open" title="Take down a result by phone" subtitle="Type the figures exactly as the agent reads them off the EC8A, including a zero where a party polled none." width="max-w-2xl" :busy="busy" @close="emit('close')">
        <form id="desk-result" class="flex flex-col gap-4" @submit.prevent="save">
            <p v-if="saved" role="status" class="rounded-lg px-3 py-2 text-sm font-[600]" :class="saved.held ? 'bg-warn-bg text-warn' : 'bg-good-bg text-good'">{{ saved.message }}</p>
            <div class="grid gap-3 sm:grid-cols-3">
                <SearchSelect v-model="pick.lga" size="sm" all-label="LGA" noun="LGAs" aria-label="LGA" :options="lgaOptions" :disabled="loading" />
                <SearchSelect v-model="pick.ward" size="sm" all-label="Ward" noun="wards" aria-label="Ward" :options="wardOptions" :disabled="!pick.lga" />
                <SearchSelect v-model="pick.unit" size="sm" all-label="Polling unit" noun="units" aria-label="Polling unit" :options="unitOptions" :disabled="!pick.ward" />
            </div>
            <div v-if="unitRaces.length > 1" class="seg flex-wrap self-start">
                <button v-for="r in unitRaces" :key="r.code" type="button" class="seg-btn px-3 py-1.5" :class="pick.race === r.code && 'seg-on'" @click="pick.race = r.code">{{ r.name }}</button>
            </div>
            <p v-if="unit && hasResult.includes(unit.id)" class="rounded-lg bg-warn-bg px-3 py-2 text-[13px] text-warn">This unit already has a result counting. What you type will be held for a verifier to compare, not counted.</p>

            <fieldset v-if="race" class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                <legend class="sr-only">Figures from the EC8A</legend>
                <label class="text-[13px] font-[600]">Registered<input v-model="form.registered" type="number" min="0" class="field fig mt-1 h-9" /></label>
                <label class="text-[13px] font-[600]">Accredited<input v-model="form.accredited" type="number" min="0" class="field fig mt-1 h-9" required /></label>
                <label v-for="p in race.parties" :key="p.code" class="text-[13px] font-[600]">{{ p.code }}<input v-model="form.votes[p.code]" type="number" min="0" class="field fig mt-1 h-9" /></label>
                <label class="text-[13px] font-[600]">Rejected<input v-model="form.rejected" type="number" min="0" class="field fig mt-1 h-9" required /></label>
                <label class="text-[13px] font-[600]">Total valid, as written<input v-model="form.total_valid" type="number" min="0" class="field fig mt-1 h-9" /></label>
                <label class="text-[13px] font-[600]">Total cast, as written<input v-model="form.total_cast" type="number" min="0" class="field fig mt-1 h-9" /></label>
            </fieldset>
            <label v-if="race" class="text-[13px] font-[600]">Note <span class="font-[400] text-ink-2">(optional)</span><input v-model="form.note" class="field mt-1 h-9 font-[400]" maxlength="255" placeholder="e.g. No network at the unit; agent read it out at 18:40" /></label>
            <ul v-if="warnings.length" class="rounded-lg bg-warn-bg px-3 py-2 text-[13px] text-warn">
                <li v-for="w in warnings" :key="w">{{ w }}</li>
                <li class="mt-1 font-[600]">Check each figure with the agent. If the form says this, save it as it is.</li>
            </ul>
            <p v-if="error" role="alert" class="rounded-lg bg-bad-bg px-3 py-2 text-sm text-bad">{{ error }}</p>
        </form>
        <template #footer>
            <button class="btn-ghost" :disabled="busy" @click="emit('close')">Close</button>
            <button class="btn-primary" form="desk-result" :disabled="!ready || busy">{{ busy ? 'Saving…' : 'Save as read' }}</button>
        </template>
    </Modal>
</template>
