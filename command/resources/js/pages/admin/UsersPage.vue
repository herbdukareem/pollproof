<script setup>
import { computed, reactive, ref } from 'vue';
import PageHeader from '../../components/PageHeader.vue';
import LoadState from '../../components/LoadState.vue';
import Badge from '../../components/Badge.vue';
import Icon from '../../components/Icon.vue';
import Pagination from '../../components/Pagination.vue';
import TableBusy from '../../components/TableBusy.vue';
import SortTh from '../../components/SortTh.vue';
import { sortRows, ts, useSortState } from '../../lib/useSort';
import ActionMenu from '../../components/ActionMenu.vue';
import Modal from '../../components/Modal.vue';
import { usePaged } from '../../lib/usePaged';
import { api } from '../../lib/api';
import { useResource } from '../../lib/useResource';
import { dateTime } from '../../lib/format';

// Latest first: the newest account at the top.
const sort = useSortState({
    latest: { label: 'newest', dir: 'desc', value: (u) => u.id },
    name: { label: 'User', dir: 'asc', value: (u) => u.name },
    role: { label: 'Role', dir: 'asc', value: (u) => u.role_label },
    status: { label: 'Status', dir: 'asc', value: (u) => (u.active ? (u.must_change_password ? 1 : 0) : 2) },
    twofa: { label: 'Two-step', dir: 'asc', value: (u) => (u.two_factor ? 1 : 0) },
    active: { label: 'Last active', dir: 'desc', value: (u) => ts(u.last_active_at) },
}, undefined, { onChange: () => users.load() });

const users = useResource(() => api.get('users', sort.params));
const d = computed(() => users.data.value);
const search = ref('');
const roleFilter = ref(new URLSearchParams(window.location.search).get('role') ?? '');
const statusFilter = ref('active');
const statusTests = { active: (u) => u.active, inactive: (u) => !u.active, no2fa: (u) => u.active && !u.two_factor, temp: (u) => u.active && u.must_change_password, '': () => true };
const matches = computed(() => (d.value?.data ?? []).filter((u) =>
    (!search.value || `${u.name} ${u.email} ${u.role_label}`.toLowerCase().includes(search.value.toLowerCase()))
    && (!roleFilter.value || u.role === roleFilter.value)
    && statusTests[statusFilter.value](u)));
const sorted = computed(() => sortRows(matches.value, sort));
const paged = usePaged(sorted, { perPage: 25, resetOn: () => [search.value, roleFilter.value, statusFilter.value, sort.key, sort.dir] });
const rows = paged.rows;
const confirm = ref(null);
const editing = reactive({ user: null, name: '' });
const menuFor = (u) => [
    { label: 'Edit name', icon: 'edit', run: () => Object.assign(editing, { user: u, name: u.name }) },
    ...(u.role === 'call_centre' ? [{ label: 'LGAs on this desk', icon: 'map', hint: u.desk_lga_ids?.length ? `${u.desk_lga_ids.length} now` : 'None yet: sees nothing', run: () => openDesk(u) }] : []),
    ...(u.active ? [{ label: 'Reset password', icon: 'key', hint: 'Gives a temporary password to pass on', run: () => (confirm.value = { kind: 'password', user: u }) }] : []),
    ...(u.active && u.two_factor ? [{ label: 'Reset two-step sign-in', icon: 'shield', hint: 'For a lost phone', run: () => (confirm.value = { kind: 'twofa', user: u }) }] : []),
    u.active
        ? { label: 'Deactivate', icon: 'power', danger: true, hint: 'Signs them out everywhere', run: () => (confirm.value = { kind: 'deactivate', user: u }) }
        : { label: 'Reactivate', icon: 'power', run: () => toggle(u) },
];
async function confirmed() {
    const { kind, user } = confirm.value;
    if (kind === 'password') await reset(user);
    else if (kind === 'twofa') await resetTwoFactor(user);
    else await toggle(user);
    if (!error.value) confirm.value = null;
}
const saveName = () => act(`n${editing.user.id}`, async () => {
    await api.patch(`users/${editing.user.id}`, { name: editing.name.trim() });
    editing.user = null;
});
const form = reactive({ open: false, name: '', email: '', role: 'situation_room' });
const secret = ref(null);
const busy = ref('');
const error = ref('');
const copied = ref(false);

// What each role can do; mirrors the API's route roles.
const perms = ['View tallies', 'Verify results', 'Enter data', 'Evidence and audit', 'See agent phones', 'Export payments', 'Manage users'];
const matrix = { dg: '1111111', situation_room: '1110100', verifier: '1100000', data_officer: '1010000', legal: '1001000', finance: '0000010', call_centre: '1010100', call_centre_supervisor: '1010100', display: '1000000' };

// Call-centre desks: the LGAs each covers, and handing them to the next person at a shift change.
const desk = reactive({ user: null, ids: [], handoverTo: '' });
const deskUsers = computed(() => (d.value?.data ?? []).filter((u) => u.role === 'call_centre'));
const holders = (lgaId) => deskUsers.value.filter((u) => u.id !== desk.user?.id && u.desk_lga_ids?.includes(lgaId)).map((u) => u.name);
const openDesk = (u) => Object.assign(desk, { user: u, ids: [...(u.desk_lga_ids ?? [])], handoverTo: '' });
const toggleLga = (id) => { desk.ids = desk.ids.includes(id) ? desk.ids.filter((x) => x !== id) : [...desk.ids, id]; };
const saveDesk = () => act(`l${desk.user.id}`, async () => { await api.put(`users/${desk.user.id}/lgas`, { lga_ids: desk.ids }); desk.user = null; });
const handOver = () => act(`l${desk.user.id}`, async () => { await api.post(`users/${desk.user.id}/handover`, { to_user_id: Number(desk.handoverTo) }); desk.user = null; });

async function act(key, fn) {
    busy.value = key;
    error.value = '';
    try {
        await fn();
        await users.load();
    } catch (e) {
        error.value = e.firstError();
    } finally {
        busy.value = '';
    }
}

const add = () => act('add', async () => {
    const res = await api.post('users', { name: form.name, email: form.email, role: form.role });
    secret.value = { who: form.name, email: form.email, password: res.temporary_password };
    Object.assign(form, { open: false, name: '', email: '' });
});
const setRole = (u, role) => act(`r${u.id}`, () => api.patch(`users/${u.id}`, { role }));
const resetTwoFactor = (u) => act(`t${u.id}`, () => api.post(`users/${u.id}/reset-two-factor`, {}));
const toggle = (u) => act(`a${u.id}`, () => api.patch(`users/${u.id}`, { active: !u.active }));
const reset = (u) => act(`p${u.id}`, async () => {
    const res = await api.post(`users/${u.id}/reset-password`, {});
    secret.value = { who: u.name, email: u.email, password: res.temporary_password };
});

async function copy() {
    try {
        await navigator.clipboard.writeText(secret.value.password);
        copied.value = true;
        setTimeout(() => (copied.value = false), 2000);
    } catch {
        copied.value = false;
    }
}
</script>

<template>
    <PageHeader title="Users and roles" :subtitle="d ? `${d.data.filter((u) => u.active).length} command-room users, ${d.data.filter((u) => u.active && u.two_factor).length} with two-step sign-in. Field staff are managed in the roster and supervisor screens.` : ''" :updated-at="users.updatedAt.value" :loading="users.loading.value" @refresh="users.load">
        <template #actions>
            <button class="btn-primary" @click="form.open = !form.open"><Icon name="plus" :size="16" /> Add user</button>
        </template>
    </PageHeader>

    <p v-if="error" role="alert" class="mb-4 rounded-lg bg-bad-bg px-4 py-3 text-sm text-bad">{{ error }}</p>

    <section v-if="secret" class="card mb-4 border-navy p-5" aria-live="polite">
        <h2 class="card-title">Temporary password for {{ secret.who }}</h2>
        <p class="mt-1 text-sm text-ink-2">Give it to them in person or by phone. It is shown only once, and they must choose their own password when they first sign in with {{ secret.email }}.</p>
        <div class="mt-3 flex flex-wrap items-center gap-3">
            <code class="rounded-lg bg-mist px-4 py-2 font-mono text-[18px] font-[600] tracking-wide">{{ secret.password }}</code>
            <button class="btn-outline" @click="copy">{{ copied ? 'Copied' : 'Copy' }}</button>
            <button class="btn-navy" @click="secret = null">Done</button>
        </div>
    </section>

    <form v-if="form.open" class="card mb-4 grid gap-3 p-5 md:grid-cols-[1fr_1fr_220px_auto]" @submit.prevent="add">
        <div><label class="label" for="u-name">Name</label><input id="u-name" v-model="form.name" class="field" required /></div>
        <div><label class="label" for="u-email">Email</label><input id="u-email" v-model="form.email" type="email" class="field" required /></div>
        <div>
            <label class="label" for="u-role">Role</label>
            <select id="u-role" v-model="form.role" class="field"><option v-for="r in d?.roles ?? []" :key="r.value" :value="r.value">{{ r.label }}</option></select>
        </div>
        <div class="flex items-end"><button class="btn-navy h-10 w-full" :disabled="busy === 'add'">Add user</button></div>
    </form>

    <LoadState :loading="users.loading.value && !d" :error="users.error.value" :empty="!d">
        <section class="card mb-4 overflow-hidden">
            <div class="px-5 pt-4 pb-3">
                <h2 class="card-title">What each role can do</h2>
                <p class="card-sub">Agent phone numbers and payment lists are limited to the roles that need them.</p>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[760px] text-sm">
                    <thead><tr><th class="th">Role</th><th v-for="p in perms" :key="p" class="th text-center">{{ p }}</th></tr></thead>
                    <tbody>
                        <tr v-for="r in d.roles" :key="r.value">
                            <td class="td"><span class="font-[620]">{{ r.label }}</span> <span class="text-[12.5px] text-ink-2 tabular-nums">{{ r.count }} {{ r.count === 1 ? 'user' : 'users' }}</span></td>
                            <td v-for="(p, i) in perms" :key="p" class="td text-center">
                                <span v-if="matrix[r.value][i] === '1'" class="inline-flex text-good"><Icon name="check" :size="16" /><span class="sr-only">Yes</span></span>
                                <span v-else class="text-ink-3" aria-label="No">–</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="card overflow-hidden">
            <div class="flex flex-wrap items-center gap-2 border-b border-rule px-4 py-3">
                <h2 class="card-title mr-auto pl-1">People</h2>
                <div class="relative w-full sm:w-[220px]">
                    <Icon name="search" :size="16" class="pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-ink-3" />
                    <input v-model="search" class="field h-9 w-full pl-9" placeholder="Name or email" aria-label="Search users" />
                </div>
                <select v-model="roleFilter" class="field h-9 w-auto" aria-label="Role">
                    <option value="">All roles</option>
                    <option v-for="r in d.roles" :key="r.value" :value="r.value">{{ r.label }} ({{ r.count }})</option>
                </select>
                <select v-model="statusFilter" class="field h-9 w-auto" aria-label="Status">
                    <option value="active">Active</option>
                    <option value="no2fa">Two-step not set up</option>
                    <option value="temp">Temporary password</option>
                    <option value="inactive">Deactivated</option>
                    <option value="">Everyone</option>
                </select>
            </div>
            <div class="relative overflow-x-auto">
                <TableBusy :busy="users.busy.value" />
                <table class="w-full min-w-[920px] text-sm">
                    <thead><tr><SortTh :sort="sort" k="name">User</SortTh><SortTh :sort="sort" k="role">Role</SortTh><SortTh :sort="sort" k="status">Status</SortTh><SortTh :sort="sort" k="twofa">Two-step</SortTh><SortTh :sort="sort" k="active">Last active</SortTh><th class="th text-right">Actions</th></tr></thead>
                    <tbody>
                        <tr v-for="u in rows" :key="u.id" :class="u.active ? '' : 'opacity-60'">
                            <td class="td">
                                <div class="flex items-center gap-3">
                                    <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-[#e6e9ef] text-[12px] font-[650] text-navy" aria-hidden="true">{{ u.name.split(/\s+/).map((w) => w[0]).slice(0, 2).join('').toUpperCase() }}</span>
                                    <span><span class="block font-[620]">{{ u.name }}<span v-if="u.is_me" class="font-[400] text-ink-2"> (you)</span></span><span class="text-[12.5px] text-ink-2">{{ u.email }}</span></span>
                                </div>
                            </td>
                            <td class="td">
                                <label class="sr-only" :for="`role-${u.id}`">Role for {{ u.name }}</label>
                                <select :id="`role-${u.id}`" class="field h-9 w-44 text-[13px]" :value="u.role" :disabled="u.is_me || !u.active || busy === `r${u.id}`" @change="setRole(u, $event.target.value)">
                                    <option v-for="r in d.roles" :key="r.value" :value="r.value">{{ r.label }}</option>
                                </select>
                            </td>
                            <td class="td">
                                <Badge v-if="!u.active" tone="neutral">Deactivated</Badge>
                                <Badge v-else-if="u.must_change_password" tone="warn">Temporary password</Badge>
                                <Badge v-else tone="good">Active</Badge>
                            </td>
                            <td class="td"><Badge :tone="u.two_factor ? 'good' : 'bad'">{{ u.two_factor ? 'On' : 'Not set up' }}</Badge></td>
                            <td class="td text-ink-2 tabular-nums">{{ u.last_active_at ? dateTime(u.last_active_at) : 'Never' }}</td>
                            <td class="td">
                                <div class="flex justify-end"><ActionMenu v-if="!u.is_me" :items="menuFor(u)" :label="`Actions for ${u.name}`" /></div>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <p v-if="!rows.length" class="px-4 py-10 text-center text-sm text-ink-2">No users match these filters.</p>
            </div>
            <Pagination :meta="paged.meta.value" :sort="sort" noun="users" @page="paged.setPage" @per-page="paged.setPerPage" />
        </section>
    </LoadState>

    <Modal :open="!!desk.user" :title="`LGAs on ${desk.user?.name}'s desk`" subtitle="With desks by LGA on, a call-centre desk sees only these LGAs' incidents, alerts and units." width="max-w-2xl" :busy="busy.startsWith('l')" @close="desk.user = null">
        <div class="grid max-h-[320px] grid-cols-2 gap-1 overflow-y-auto rounded-lg border border-line p-1.5 sm:grid-cols-3">
            <button v-for="l in d?.lgas ?? []" :key="l.id" type="button" class="flex flex-col rounded-md px-2 py-1.5 text-left text-[13.5px] transition-colors" :class="desk.ids.includes(l.id) ? 'bg-navy text-white' : 'text-ink hover:bg-mist'" :aria-pressed="desk.ids.includes(l.id)" @click="toggleLga(l.id)">
                <span class="truncate font-[600]">{{ l.name }}</span>
                <span v-if="holders(l.id).length" class="truncate text-[11.5px]" :class="desk.ids.includes(l.id) ? 'text-white/80' : 'text-ink-2'">Also: {{ holders(l.id).join(', ') }}</span>
            </button>
        </div>
        <p class="mt-2 text-[12.5px] text-ink-2">{{ desk.ids.length ? `${desk.ids.length} LGA${desk.ids.length === 1 ? '' : 's'}` : 'No LGA: this desk sees nothing.' }}</p>
        <div v-if="desk.user?.desk_lga_ids?.length" class="mt-4 flex flex-wrap items-end gap-2 border-t border-rule pt-4">
            <label class="min-w-[220px] flex-1 text-[13px] font-[600]">Shift handover: give all of them to
                <select v-model="desk.handoverTo" class="field mt-1 h-9 font-[400]">
                    <option value="">Choose who takes the seat</option>
                    <option v-for="u in deskUsers.filter((x) => x.id !== desk.user?.id && x.active)" :key="u.id" :value="u.id">{{ u.name }}</option>
                </select>
            </label>
            <button class="btn-outline h-9" :disabled="!desk.handoverTo || !!busy" @click="handOver">Hand over</button>
        </div>
        <p v-if="error" role="alert" class="mt-3 rounded-lg bg-bad-bg px-3 py-2 text-sm text-bad">{{ error }}</p>
        <template #footer>
            <button class="btn-ghost" :disabled="!!busy" @click="desk.user = null">Cancel</button>
            <button class="btn-navy" :disabled="!!busy" @click="saveDesk">Save LGAs</button>
        </template>
    </Modal>

    <Modal :open="!!editing.user" :title="`Edit ${editing.user?.name}`" :busy="busy.startsWith('n')" @close="editing.user = null">
        <form id="user-edit" @submit.prevent="saveName"><label class="flex flex-col gap-1.5 text-sm font-[600]">Full name <input v-model="editing.name" class="field" required maxlength="120" /></label></form>
        <p class="mt-3 text-xs text-ink-2">Change the role from the Role column. Email addresses can't be changed; add a new user instead.</p>
        <template #footer>
            <button class="btn-ghost" @click="editing.user = null">Cancel</button>
            <button class="btn-navy" form="user-edit" :disabled="busy.startsWith('n')">Save</button>
        </template>
    </Modal>

    <Modal :open="!!confirm" :title="confirm ? { password: `Reset ${confirm.user.name}'s password?`, twofa: `Reset two-step sign-in for ${confirm.user.name}?`, deactivate: `Deactivate ${confirm.user.name}?` }[confirm.kind] : ''" :busy="!!busy" @close="confirm = null">
        <p v-if="confirm?.kind === 'password'" class="text-sm text-ink-2">They are signed out and get a temporary password, shown to you once. They must change it at their next sign-in.</p>
        <p v-else-if="confirm?.kind === 'twofa'" class="text-sm text-ink-2">Use this when they lose their phone. They are signed out and set two-step sign-in up again next time.</p>
        <p v-else class="text-sm text-ink-2">They are signed out everywhere and can't sign in until reactivated. Their past actions stay in the audit log.</p>
        <template #footer>
            <button class="btn-ghost" @click="confirm = null">Cancel</button>
            <button :class="confirm?.kind === 'deactivate' ? 'btn-primary' : 'btn-navy'" :disabled="!!busy" @click="confirmed">{{ confirm?.kind === 'deactivate' ? 'Deactivate' : 'Reset' }}</button>
        </template>
    </Modal>
</template>
