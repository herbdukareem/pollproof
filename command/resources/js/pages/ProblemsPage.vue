<script setup>
import { computed, reactive, ref } from 'vue';
import PageHeader from '../components/PageHeader.vue';
import LoadState from '../components/LoadState.vue';
import Tabs from '../components/Tabs.vue';
import Modal from '../components/Modal.vue';
import { api } from '../lib/api';
import { useResource } from '../lib/useResource';
import { ago, dateTime } from '../lib/format';

/**
 * Every unit where an agent answered No to a polling-day step: no officials, missing materials,
 * a BVAS that won't work, counting not started. Ring the agent, then Mark handled and say how.
 * A later No at the same unit opens it again.
 */
const status = ref('open');
const step = ref('');
const list = useResource(() => api.get('unit-problems', { status: status.value, step: step.value }), { refreshMs: 20000 });
const d = computed(() => list.data.value);
const rows = computed(() => d.value?.data ?? []);
const tabs = computed(() => [
    { value: 'open', label: 'Needs a call', count: d.value?.counts.open, act: true },
    { value: 'handled', label: 'Handled', count: d.value?.counts.handled },
]);
const stepChips = computed(() => Object.entries(d.value?.counts.by_step ?? {}).map(([k, n]) => ({ key: k, label: d.value.labels[k] ?? k, n })));
const setStatus = (v) => { status.value = v; list.load(); };
const setStep = (k) => { step.value = step.value === k ? '' : k; list.load(); };

const handling = reactive({ row: null, note: '' });
const busy = ref(false);
const error = ref('');
async function markHandled() {
    busy.value = true;
    error.value = '';
    try {
        await api.post(`unit-problems/${handling.row.id}/handled`, { note: handling.note });
        handling.row = null;
        await list.load();
    } catch (e) {
        error.value = e.firstError();
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <PageHeader title="Problems on the ground" subtitle="Units where an agent answered No. Ring the agent, then mark it handled and say how." :updated-at="list.updatedAt.value" :loading="list.loading.value" @refresh="list.load" />
    <Tabs :model-value="status" label="Problems" :tabs="tabs" @update:model-value="setStatus" />
    <div v-if="status === 'open' && stepChips.length" class="mb-4 flex flex-wrap gap-2">
        <button v-for="c in stepChips" :key="c.key" type="button" class="seg-btn rounded-full border border-line px-3 py-1.5 text-[13px]" :class="step === c.key && 'seg-on'" @click="setStep(c.key)">{{ c.label }} <span class="tabular-nums text-action">{{ c.n }}</span></button>
    </div>
    <LoadState :loading="list.loading.value && !d" :error="list.error.value" :empty="!rows.length" :empty-text="status === 'open' ? 'No unit has a problem waiting. Every No so far has been handled.' : 'Nothing handled yet.'">
        <section class="card overflow-hidden">
            <ul>
                <li v-for="r in rows" :key="r.id" class="flex flex-wrap items-center gap-x-4 gap-y-2 border-t border-rule px-5 py-3.5 first:border-t-0">
                    <div class="min-w-[220px] flex-1">
                        <p class="text-[15px] font-[680] text-action">{{ r.problem }}</p>
                        <p class="text-[13.5px] text-ink"><span class="fig font-[650]">{{ r.unit.code }}</span> {{ r.unit.name }}, {{ r.unit.ward }}, {{ r.unit.lga }}</p>
                        <p v-if="r.note" class="mt-0.5 text-[13px] text-ink-2">“{{ r.note }}”</p>
                        <p v-if="r.handled_at" class="mt-0.5 text-[13px] text-good">Handled by {{ r.handled_by }}, {{ dateTime(r.handled_at) }}: {{ r.handled_note }}</p>
                    </div>
                    <div class="min-w-[180px] text-[13px]">
                        <template v-if="r.agent">
                            <p class="font-[620]">{{ r.agent.name }} <span class="text-ink-3">{{ r.agent.code }}</span></p>
                            <a v-if="r.agent.phone" :href="`tel:${r.agent.phone}`" class="link fig">{{ r.agent.phone }}</a>
                        </template>
                        <p v-else class="text-ink-3">No agent on file</p>
                    </div>
                    <div class="flex items-center gap-3">
                        <span class="text-[12.5px] whitespace-nowrap text-ink-2" :title="dateTime(r.opened_at)">{{ ago(r.opened_at) }}</span>
                        <button v-if="!r.handled_at" class="btn-navy h-9" @click="Object.assign(handling, { row: r, note: '' })">Mark handled</button>
                    </div>
                </li>
            </ul>
        </section>
    </LoadState>

    <Modal :open="!!handling.row" :title="handling.row ? `${handling.row.unit.code}: ${handling.row.problem}` : ''" subtitle="Write what you did and what the agent said, at the time." :busy="busy" @close="handling.row = null">
        <textarea v-model="handling.note" class="field min-h-[90px] py-2" placeholder="e.g. Rang the agent at 09:12. INEC sent a replacement BVAS; accreditation started 09:40." />
        <p v-if="error" role="alert" class="mt-3 rounded-lg bg-bad-bg px-3 py-2 text-sm text-bad">{{ error }}</p>
        <template #footer>
            <button class="btn-ghost" :disabled="busy" @click="handling.row = null">Cancel</button>
            <button class="btn-navy" :disabled="busy || !handling.note.trim()" @click="markHandled">Mark handled</button>
        </template>
    </Modal>
</template>
