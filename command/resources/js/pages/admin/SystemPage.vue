<script setup>
import { computed, ref } from 'vue';
import PageHeader from '../../components/PageHeader.vue';
import LoadState from '../../components/LoadState.vue';
import Badge from '../../components/Badge.vue';
import { api } from '../../lib/api';
import { useResource } from '../../lib/useResource';
import { dateTime, num } from '../../lib/format';

/**
 * Crashes reported by agents' phones, grouped by fault, most phones first. A phone sends its
 * report the next time it has signal, so an empty list on polling morning means nothing has
 * reached us yet, not that nothing happened.
 */
const list = useResource(() => api.get('crash-reports'), { refreshMs: 60000 });
const rows = computed(() => list.data.value?.data ?? []);
const open = ref(null);
</script>

<template>
    <PageHeader title="System status" subtitle="Crashes reported by agents' phones, grouped by fault. Phones send them when they next have signal." :updated-at="list.updatedAt.value" :loading="list.loading.value" @refresh="list.load" />
    <LoadState :loading="list.loading.value && !list.data.value" :error="list.error.value" :empty="!rows.length" empty-text="No crash has reached the server. Phones report one the next time they have signal.">
        <section class="card overflow-hidden">
            <table class="w-full text-sm">
                <thead><tr><th class="th">Fault</th><th class="th">Screen</th><th class="th">Build</th><th class="th text-right">Phones</th><th class="th text-right">Times</th><th class="th">Last seen</th></tr></thead>
                <tbody>
                    <template v-for="c in rows" :key="c.id">
                        <tr class="cursor-pointer hover:bg-[#f8f9fb]" @click="open = open === c.id ? null : c.id">
                            <td class="td max-w-[420px]"><span class="line-clamp-2 font-[600]">{{ c.error }}</span> <Badge v-if="c.offline" tone="neutral">Offline</Badge></td>
                            <td class="td">{{ c.screen ?? '–' }}</td>
                            <td class="td fig">{{ c.build ?? '–' }}</td>
                            <td class="td fig text-right font-[700]">{{ num(c.phones) }}</td>
                            <td class="td fig text-right">{{ num(c.count) }}</td>
                            <td class="td whitespace-nowrap">{{ dateTime(c.last_seen) }}</td>
                        </tr>
                        <tr v-if="open === c.id"><td colspan="6" class="td bg-[#f8f9fb]"><pre class="overflow-x-auto text-[12px] whitespace-pre-wrap">{{ c.stack || 'No stack trace sent.' }}</pre><p class="mt-2 text-[12.5px] text-ink-2">Send this to the Ashlab team rather than trying to read the stack trace.</p></td></tr>
                    </template>
                </tbody>
            </table>
        </section>
    </LoadState>
</template>
