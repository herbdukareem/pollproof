<script setup>
import Badge from './Badge.vue';
import Icon from './Icon.vue';
import { dateTime, time } from '../lib/format';

// compact: one line for the title and one for the detail (the overview); otherwise full text and who resolved it.
// canClaim: "I have this" (alert claims feature). A claimed alert shows who has it; an unclaimed urgent one past 5 minutes, ESCALATED.
defineProps({ alerts: { type: Array, default: () => [] }, canResolve: Boolean, canClaim: Boolean, busy: Number, compact: Boolean });
defineEmits(['resolve', 'claim']);
const tone = { high: 'bad', medium: 'warn', low: 'neutral' };
const bar = { high: 'bg-action', medium: 'bg-[#d99a00]', low: 'bg-ink-3' };
</script>

<template>
    <TransitionGroup tag="ul" name="alert" class="relative flex flex-col">
        <li v-for="a in alerts" :key="a.id" class="flex items-stretch gap-3 border-t border-rule py-3 first:border-t-0" :class="a.status === 'resolved' ? 'opacity-70' : ''">
            <span class="w-[3px] shrink-0 rounded-full" :class="bar[a.severity]"></span>
            <component :is="a.link ? 'RouterLink' : 'div'" :to="a.link" class="min-w-0 flex-1">
                <div class="flex items-center gap-2">
                    <Badge :tone="tone[a.severity]">{{ a.severity }}</Badge>
                    <Badge v-if="a.escalated_at && !a.claimed_by && a.status !== 'resolved'" tone="bad">Escalated</Badge>
                    <span class="min-w-0 text-[13.5px] leading-snug font-[620]" :class="compact ? 'truncate' : ''" :title="a.title">{{ a.title }}</span>
                    <span class="fig ml-auto shrink-0 pl-1 text-[12.5px] whitespace-nowrap text-ink-3">{{ time(a.updated_at) }}</span>
                </div>
                <p class="mt-0.5 text-[12.5px] leading-snug text-ink-2" :class="compact ? 'truncate' : ''" :title="compact ? a.detail : null">{{ a.detail }}</p>
                <p v-if="!compact" class="mt-1 text-[12px] text-ink-3">
                    {{ a.label }}, raised {{ dateTime(a.created_at) }}<template v-if="a.claimed_by">; {{ a.claimed_by }} has this since {{ time(a.claimed_at) }}</template><template v-if="a.status === 'resolved'">; resolved {{ dateTime(a.resolved_at) }}{{ a.resolved_by ? ' by ' + a.resolved_by : '' }}</template>
                </p>
                <p v-else-if="a.claimed_by && a.status !== 'resolved'" class="mt-0.5 truncate text-[12px] font-[600] text-good">{{ a.claimed_by }} has this</p>
            </component>
            <div v-if="a.status === 'resolved'" class="flex shrink-0 items-center"><Badge tone="good">Resolved</Badge></div>
            <div v-else-if="canClaim && !a.claimed_by" class="flex shrink-0 items-center">
                <button class="btn-navy h-9 whitespace-nowrap" :class="compact ? 'h-8 px-2.5 text-[12.5px]' : ''" :disabled="busy === a.id" @click="$emit('claim', a)">I have this</button>
            </div>
            <div v-else-if="canResolve" class="flex shrink-0 items-center">
                <button
                    :class="compact ? '' : 'sm:hidden'"
                    class="flex h-8 w-8 items-center justify-center rounded-md border border-line bg-white text-ink-2 transition-colors hover:border-good hover:bg-good-bg hover:text-good disabled:opacity-50"
                    :disabled="busy === a.id"
                    :title="'Mark resolved: ' + a.title"
                    :aria-label="'Mark resolved: ' + a.title"
                    @click="$emit('resolve', a)"
                ><Icon name="check" :size="16" :class="busy === a.id ? 'animate-pulse' : ''" /></button>
                <button v-if="!compact" class="btn-ghost h-9 max-sm:hidden" :disabled="busy === a.id" @click="$emit('resolve', a)"><Icon name="check" :size="15" /> Resolve</button>
            </div>
        </li>
    </TransitionGroup>
</template>
