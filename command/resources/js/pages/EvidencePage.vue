<script setup>
import { computed, ref } from 'vue';
import { useRoute } from 'vue-router';
import PageHeader from '../components/PageHeader.vue';
import LoadState from '../components/LoadState.vue';
import Badge from '../components/Badge.vue';
import Icon from '../components/Icon.vue';
import ResultFlags from '../components/ResultFlags.vue';
import { api } from '../lib/api';
import { useResource } from '../lib/useResource';
import { dateTime, num, signed, titleCase } from '../lib/format';
import RaceTag from '../components/RaceTag.vue';
import VideoPlayer from '../components/VideoPlayer.vue';
import { byId, loadRaces, oneRace, selectRace } from '../lib/races';

const route = useRoute();
// The pack is for one race at a time: the race in view if it is on this unit's ballot, else the
// unit's first race with a result. Tabs switch between the unit's races.
const raceId = ref(null);
const pack = useResource(async () => {
    await loadRaces();
    const want = raceId.value ?? oneRace.value?.id;
    let p = await api.get(`units/${route.params.id}/evidence`, want ? { election: want } : undefined);
    if (want && !p.races.some((r) => r.id === want)) p = await api.get(`units/${route.params.id}/evidence`);
    raceId.value = p.election?.id ?? null;
    return p;
});
function showRace(id) {
    raceId.value = id;
    selectRace(id);
    pack.load();
}
const d = computed(() => pack.data.value);
const channelName = (c) => ({ ussd: 'USSD', sms: 'SMS', app: 'the app' })[c] ?? c;
const current = computed(() => d.value?.results.find((r) => r.is_current) ?? null);
const parties = computed(() => Object.keys(current.value?.votes ?? {}));
const irevTone = { match: 'good', differs: 'bad', no_result: 'warn', not_on_irev: 'bad' };
const irevLabel = { match: 'Matches our result', differs: 'Differs from our result', no_result: 'We have no result to compare', not_on_irev: 'Not on IReV' };
const printPack = () => window.print();
// Photographs of each ballot's result sheet (sheet photos feature); the first of each is kept on a retake.
const sheets = useResource(() => api.get(`units/${route.params.id}/sheets`).then((r) => r.data));

/** Every recorded event for the unit, in time order. */
const timeline = computed(() => {
    if (!d.value) return [];
    const ev = [];
    for (const c of d.value.check_ins) ev.push({ at: c.captured_at, text: `Agent checked in${c.channel === 'ussd' ? ' by USSD (no GPS)' : c.distance_m != null ? `, ${c.distance_m} m from the unit` : ''}`, kind: ['verified', 'approved'].includes(c.status) ? 'ok' : 'warn' });
    for (const i of d.value.incidents) ev.push({ at: i.occurred_at, text: `Incident: ${i.type === 'bvas_problem' ? 'BVAS problem' : titleCase(i.type)}`, kind: i.severity === 'high' ? 'bad' : 'warn' });
    d.value.results.forEach((r, k) => {
        ev.push({ at: r.captured_at, text: `${k ? 'Correction' : 'Result'} signed on the agent's phone`, kind: r.signature_valid ? 'ok' : 'info' });
        ev.push({ at: r.received_at, text: `Received by the command room${r.channel !== 'app' ? ' by ' + r.channel.toUpperCase() : ''}`, kind: 'info' });
        if (r.review.at) ev.push({ at: r.review.at, text: `Second check: ${titleCase(r.review.status)}`, kind: r.review.status === 'approved' ? 'ok' : 'warn' });
    });
    if (d.value.irev) ev.push({ at: d.value.irev.seen_at, text: `IReV: ${irevLabel[d.value.irev.comparison.status] ?? d.value.irev.comparison.status}`, kind: d.value.irev.comparison.status === 'match' ? 'ok' : 'bad' });
    for (const f of d.value.flags ?? []) {
        ev.push({ at: f.at, text: `Flagged by ${f.by?.name}: ${f.label.toLowerCase()}`, kind: 'bad' });
        if (f.cleared_at) ev.push({ at: f.cleared_at, text: `Flag cleared by ${f.cleared_by}`, kind: 'ok' });
    }
    for (const v of d.value.videos ?? []) ev.push({ at: v.captured_at, text: `Video recorded: ${v.kind_label.toLowerCase()}`, kind: 'info' });
    for (const c of d.value.collation) ev.push({ at: c.announced_at, text: `${titleCase(c.comparison.level)} sheet ${Object.keys(c.comparison.differences).length ? 'differs from our units' : 'matches our units'}`, kind: Object.keys(c.comparison.differences).length ? 'bad' : 'ok' });
    return ev.filter((e) => e.at).sort((a, b) => new Date(a.at) - new Date(b.at));
});
const dot = { ok: 'bg-good', bad: 'bg-action', warn: 'bg-[#d99a00]', info: 'bg-navy' };
const compareRows = computed(() => {
    const irev = d.value?.irev?.votes;
    if (!current.value || !irev) return [];
    const codes = [...new Set([...Object.keys(current.value.votes), ...Object.keys(irev)])].sort();
    return codes.map((code) => ({ label: `Party ${code}`, ours: current.value.votes[code] ?? 0, irev: irev[code] ?? 0 }));
});
const headline = computed(() => {
    if (!d.value) return null;
    if (current.value?.flags.includes('overvote')) return ['bad', 'Overvote'];
    if ((d.value.flags ?? []).some((f) => f.status === 'open')) return ['bad', 'Flagged by a reviewer'];
    if (d.value.irev?.comparison.status === 'differs') return ['bad', 'IReV differs'];
    if (d.value.irev?.comparison.status === 'not_on_irev') return ['warn', 'Not on IReV'];
    if (d.value.collation.some((c) => Object.keys(c.comparison.differences).length)) return ['bad', 'Collation differs'];
    return current.value ? ['good', 'No discrepancy found'] : ['neutral', 'No result'];
});
</script>

<template>
    <PageHeader back="/units" title="Evidence pack" :subtitle="d ? `${d.polling_unit.code}, ${d.polling_unit.name}, ${d.polling_unit.ward}, ${d.polling_unit.lga}` : 'Everything we hold for one polling unit, for a petition.'" :updated-at="pack.updatedAt.value" :loading="pack.loading.value" @refresh="pack.load">
        <template #actions>
            <Badge v-if="headline" :tone="headline[0]">{{ headline[1] }}</Badge>
            <button class="btn-primary print:hidden" @click="printPack"><Icon name="download" :size="16" /> Print or save as PDF</button>
        </template>
    </PageHeader>

    <div v-if="d && d.races.length > 1" class="seg mb-4 max-w-full overflow-x-auto print:hidden" role="tablist" aria-label="Race">
        <button v-for="r in d.races" :key="r.id" role="tab" :aria-selected="r.id === raceId" class="seg-btn flex items-center gap-2 whitespace-nowrap px-3 py-1.5" :class="r.id === raceId && 'seg-on'" @click="showRace(r.id)">
            <RaceTag v-if="byId(r.id)" :race="byId(r.id)" size="sm" />{{ r.name }}<span v-if="!r.has_results" class="text-[12px] opacity-70">no result</span>
        </button>
    </div>
    <p v-if="d?.election" class="mb-3 hidden text-sm font-[650] print:block">{{ d.election.name }}</p>

    <LoadState :loading="pack.loading.value" :error="pack.error.value" :empty="!d">
        <p class="mb-4 text-[12.5px] text-ink-2 tabular-nums">Generated {{ dateTime(d.generated_at) }}. Opening this pack is recorded in the audit log.</p>

        <section class="card mb-4 p-5">
            <h2 class="card-title-ruled">Signed result{{ d.results.length > 1 ? 's' : '' }}</h2>
            <p v-if="!d.results.length" class="text-sm text-ink-2">No result was received for this unit.</p>
            <div v-else class="grid gap-5 lg:grid-cols-[1fr_320px]">
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[520px] text-sm">
                        <thead><tr><th class="th">Version</th><th class="th">Received</th><th class="th text-right">Accredited</th><th class="th text-right" v-for="p in parties" :key="p">{{ p }}</th><th class="th">Signature</th></tr></thead>
                        <tbody>
                            <tr v-for="(r, i) in d.results" :key="r.id" :class="r.is_current ? '' : 'text-ink-2'">
                                <td class="td min-w-[190px]"><span class="mr-1.5 font-[650] whitespace-nowrap">Version {{ i + 1 }}</span><Badge v-if="r.is_current" tone="navy">Current</Badge><Badge v-else tone="neutral">Superseded</Badge><div class="text-[12.5px] text-ink-2">By {{ channelName(r.channel) }}, agent <span class="tabular-nums">{{ r.agent?.code }}</span></div><div v-if="r.correction_reason" class="text-[12.5px]">Correction: {{ r.correction_reason }}</div></td>
                                <td class="td whitespace-nowrap tabular-nums">{{ dateTime(r.received_at) }}<div class="text-[12.5px] text-ink-2">captured {{ dateTime(r.captured_at) }}</div></td>
                                <td class="td fig text-right">{{ num(r.accredited) }}</td>
                                <td class="td fig text-right font-[600]" v-for="p in parties" :key="p">{{ num(r.votes[p] ?? 0) }}</td>
                                <td class="td"><Badge :tone="r.signature_valid ? 'good' : r.channel !== 'app' ? 'neutral' : 'bad'">{{ r.signature_valid ? 'Valid' : r.channel !== 'app' ? `Unsigned (${channelName(r.channel)})` : 'Invalid' }}</Badge></td>
                            </tr>
                        </tbody>
                    </table>
                    <dl v-if="current" class="mt-4 grid gap-x-6 gap-y-1.5 text-[12.5px] sm:grid-cols-[130px_1fr]">
                        <dt class="text-ink-2">Payload hash</dt><dd class="font-mono break-all">{{ current.payload_hash ?? '–' }}</dd>
                        <dt class="text-ink-2">Photo SHA-256</dt><dd class="font-mono break-all">{{ current.photo_sha256 ?? '–' }}</dd>
                        <dt class="text-ink-2">GPS at capture</dt><dd>{{ current.latitude != null ? `${current.latitude}, ${current.longitude}` : '–' }} (unit at {{ d.polling_unit.latitude ?? '–' }}, {{ d.polling_unit.longitude ?? '–' }})</dd>
                        <dt class="text-ink-2">Review</dt><dd>{{ titleCase(current.review.status) }}{{ current.review.at ? `, ${dateTime(current.review.at)}` : '' }}{{ current.review.note ? `, ${current.review.note}` : '' }}</dd>
                        <dt v-if="current.flags.length" class="text-ink-2">Flags</dt><dd v-if="current.flags.length">{{ current.flags.map(titleCase).join(', ') }}</dd>
                    </dl>
                </div>
                <figure class="overflow-hidden rounded-lg border border-line bg-mist">
                    <img v-if="current?.has_photo" :src="api.url(`results/${current.id}/photo`)" :alt="`EC8A photo for ${d.polling_unit.code}`" class="w-full object-contain" />
                    <div v-else class="flex h-48 flex-col items-center justify-center gap-2 text-sm text-ink-2"><Icon name="image" :size="28" />No EC8A photo</div>
                    <figcaption class="border-t border-line bg-white px-3 py-2 text-[12.5px] text-ink-2">EC8A as photographed at the unit</figcaption>
                </figure>
            </div>
        </section>

        <section v-if="current" class="card mb-4 p-5">
            <ResultFlags :result-id="current.id" @changed="pack.load" />
        </section>

        <section v-if="sheets.data.value?.length" class="card mb-4 p-5">
            <h2 class="card-title-ruled">Sheet photos from this unit</h2>
            <p class="mb-3 text-[13px] text-ink-2">Evidence beside each result, never counted as one. When a sheet was photographed again, the first photo is kept.</p>
            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                <figure v-for="s in sheets.data.value" :key="s.id">
                    <a :href="s.url" target="_blank" rel="noopener" class="block overflow-hidden rounded-lg bg-[#e6e9ee]"><img :src="s.url" :alt="`${s.form} for ${s.election?.name}`" class="h-56 w-full object-contain" loading="lazy" /></a>
                    <figcaption class="mt-1.5 text-[13px] text-ink-2"><b class="font-[620] text-ink">{{ s.election?.name }}, {{ s.form }}</b><template v-if="s.retake_of_id"> (retake<template v-if="s.retake_reason">: {{ s.retake_reason }}</template>)</template>. Taken {{ dateTime(s.captured_at) }} by {{ s.by?.name }}.</figcaption>
                </figure>
            </div>
        </section>

        <!-- Videos recorded at the unit: every race's, since one announcement often covers several sheets. -->
        <section v-if="d.videos?.length" class="card mb-4 p-5 print:hidden">
            <h2 class="card-title-ruled">Videos from this unit</h2>
            <div class="grid gap-4 md:grid-cols-2">
                <figure v-for="v in d.videos" :key="v.id">
                    <VideoPlayer :video="v" />
                    <figcaption class="mt-1.5 text-[13px] text-ink-2"><b class="font-[620] text-ink">{{ v.kind_label }}</b><template v-if="v.election">, {{ v.election.name }}</template>. Recorded {{ dateTime(v.captured_at) }} by {{ v.by?.name }} ({{ v.by?.code }}).<template v-if="v.note"> “{{ v.note }}”</template></figcaption>
                </figure>
            </div>
        </section>
        <section v-if="d.videos?.length" class="mb-4 hidden print:block">
            <h2 class="text-base font-[700]">Videos from this unit</h2>
            <p v-for="v in d.videos" :key="v.id" class="text-sm">{{ v.kind_label }}, recorded {{ dateTime(v.captured_at) }} by {{ v.by?.name }} ({{ v.by?.code }}), video #{{ v.id }}.</p>
        </section>

        <div class="mb-4 grid items-start gap-4 lg:grid-cols-[1.2fr_1fr]">
            <section class="card overflow-hidden">
                <div class="px-5 pt-4 pb-3">
                    <h2 class="card-title">Our record against IReV</h2>
                    <p class="card-sub">{{ compareRows.length ? 'Our agent’s signed figures beside what IReV shows for this unit.' : 'Appears once both our signed result and an IReV entry are in.' }}</p>
                </div>
                <table v-if="compareRows.length" class="w-full text-sm">
                    <thead><tr><th class="th">Figure</th><th class="th text-right">Our agent</th><th class="th text-right">IReV</th><th class="th text-right">Difference</th></tr></thead>
                    <tbody>
                        <tr v-for="r in compareRows" :key="r.label" :class="r.irev !== r.ours ? 'bg-[#fff8f4]' : ''">
                            <td class="td font-[600]">{{ r.label }}</td>
                            <td class="td fig text-right">{{ num(r.ours) }}</td>
                            <td class="td fig text-right font-[600]" :class="r.irev !== r.ours ? 'text-action' : ''">{{ num(r.irev) }}</td>
                            <td class="td fig text-right font-[700]" :class="r.irev !== r.ours ? 'text-action' : 'text-ink-3'">{{ r.irev !== r.ours ? signed(r.irev - r.ours) : '0' }}</td>
                        </tr>
                    </tbody>
                </table>
            </section>
            <section class="card p-5">
                <h2 class="card-title-ruled">Timeline</h2>
                <p v-if="!timeline.length" class="text-sm text-ink-2">Nothing recorded yet.</p>
                <ol class="relative ml-1 border-l border-line">
                    <li v-for="(e, k) in timeline" :key="k" class="relative pb-3.5 pl-5 last:pb-0">
                        <span class="absolute top-1.5 -left-[4.5px] h-2 w-2 rounded-full" :class="dot[e.kind]"></span>
                        <span class="block text-[12.5px] text-ink-2 tabular-nums">{{ dateTime(e.at) }}</span>
                        <span class="text-sm" :class="e.kind === 'bad' ? 'font-[650] text-action' : ''">{{ e.text }}</span>
                    </li>
                </ol>
            </section>
        </div>

        <div class="grid items-start gap-4 lg:grid-cols-2">
            <section class="card p-5">
                <h2 class="card-title-ruled">IReV</h2>
                <p v-if="!d.irev" class="text-sm text-ink-2">Not yet checked against IReV.</p>
                <template v-else>
                    <Badge :tone="irevTone[d.irev.comparison.status]">{{ irevLabel[d.irev.comparison.status] }}</Badge>
                    <p class="mt-2 text-sm text-ink-2">Checked {{ dateTime(d.irev.seen_at) }}{{ d.irev.has_screenshot ? ', screenshot kept' : '' }}</p>
                    <p v-if="d.irev.comparison.status === 'differs'" class="mt-2 text-sm">IReV minus our result: <b v-for="(v, k) in d.irev.comparison.differences" :key="k" class="mr-2 font-[600] whitespace-nowrap text-action">{{ k }} <span class="fig font-[700]">{{ signed(v) }}</span></b></p>
                </template>
            </section>

            <section class="card p-5">
                <h2 class="card-title-ruled">Collation sheets covering this unit</h2>
                <p v-if="!d.collation.length" class="text-sm text-ink-2">No collation figures entered yet.</p>
                <ul>
                    <li v-for="c in d.collation" :key="c.id" class="border-t border-rule py-2 text-sm first:border-0">
                        <div class="flex justify-between gap-2"><b class="font-[620]">{{ c.comparison.scope }} <span class="font-[400] text-ink-2">{{ c.comparison.level }} sheet</span></b><span class="text-[12.5px] whitespace-nowrap text-ink-2 tabular-nums">{{ dateTime(c.announced_at) }}</span></div>
                        <div v-if="Object.keys(c.comparison.differences).length">Declared minus ours: <b v-for="(v, k) in c.comparison.differences" :key="k" class="mr-2 font-[600] whitespace-nowrap text-action">{{ k }} <span class="fig font-[700]">{{ signed(v) }}</span></b><span class="text-xs text-ink-2">({{ c.comparison.units_reported }} of {{ c.comparison.units_in_scope }} units in)</span></div>
                        <div v-else class="text-good">Matches our signed results.</div>
                    </li>
                </ul>
            </section>

            <section class="card p-5">
                <h2 class="card-title-ruled">Agent check-ins</h2>
                <p v-if="!d.check_ins.length" class="text-sm text-ink-2">No check-ins.</p>
                <ul>
                    <li v-for="c in d.check_ins" :key="c.id" class="flex justify-between gap-2 border-t border-rule py-2 text-sm first:border-0">
                        <span class="tabular-nums">{{ dateTime(c.captured_at) }}, {{ c.distance_m != null ? `${c.distance_m} m from the unit` : 'the unit has no GPS point' }}, accurate to {{ c.accuracy_m }} m</span>
                        <Badge :tone="c.status === 'verified' || c.status === 'approved' ? 'good' : c.status === 'rejected' ? 'bad' : c.status === 'replaced' ? 'neutral' : 'warn'">{{ c.status === 'replaced' ? 'Replaced by a later check-in' : titleCase(c.status) }}</Badge>
                    </li>
                </ul>
            </section>

            <section class="card p-5">
                <h2 class="card-title-ruled">Incidents</h2>
                <p v-if="!d.incidents.length" class="text-sm text-ink-2">None reported.</p>
                <ul>
                    <li v-for="i in d.incidents" :key="i.id" class="border-t border-rule py-2 text-sm first:border-0">
                        <div class="flex justify-between gap-2"><b class="font-[620]">{{ i.type === 'bvas_problem' ? 'BVAS problem' : titleCase(i.type) }}</b><span class="text-[12.5px] whitespace-nowrap text-ink-2 tabular-nums">{{ dateTime(i.occurred_at) }}</span></div>
                        <p class="text-ink-2">{{ i.description }}</p>
                    </li>
                </ul>
            </section>
        </div>
    </LoadState>
</template>
