<template>
    <div class="card-b overflow-hidden">
        <div class="list-tools">
            <div class="input-icon flex-grow-1">
                <i class="bi bi-search"></i>
                <input v-model="search" type="search" class="form-control" placeholder="Search event or organiser" @keydown.enter="load(1)" />
            </div>
        </div>
        <p class="small text-muted px-3 pt-2 mb-0">
            <i class="bi bi-info-circle"></i> Deleted events stay here for 30 days, then they’re removed for good with their voters and votes.
            Organisers can’t see this list: they ask you to restore one.
        </p>

        <div v-if="loading && !page" class="p-4 d-grid gap-2"><div v-for="i in 4" :key="i" class="skeleton" style="height: 38px"></div></div>
        <EmptyState v-else-if="page && !page.data.length" icon="bi-trash" title="The bin is empty" text="Events organisers delete appear here for 30 days." />

        <div v-else-if="page" class="table-responsive" :class="{ 'opacity-50': loading }">
            <table v-stack class="table-b">
                <thead><tr><th>Event</th><th>Organiser</th><th>Deleted</th><th>Turnout</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="ev in page.data" :key="ev.id">
                        <td class="stack-title">
                            <div class="fw-semibold text-ink text-break">
                                {{ ev.name }}
                                <span v-if="ev.mode === 'floor'" class="pill pill-violet ms-1">Floor election</span>
                            </div>
                            <div class="small text-muted">{{ formatWindow(ev.starts_at, ev.ends_at) }}</div>
                        </td>
                        <td>
                            <div class="text-ink text-break">{{ ev.user?.name ?? '—' }}</div>
                            <div class="small text-muted text-break">{{ ev.user?.email }}</div>
                        </td>
                        <td class="small">
                            <div class="text-ink">{{ formatDate(ev.deleted_at, true) }}</div>
                            <div :class="daysLeft(ev) <= 3 ? 'text-danger fw-semibold' : 'text-muted'">
                                {{ daysLeft(ev) <= 0 ? 'Removed tonight' : `Removed in ${daysLeft(ev)} day${daysLeft(ev) === 1 ? '' : 's'}` }}
                            </div>
                        </td>
                        <td class="text-nowrap small">{{ formatNumber(ev.voted_count) }} / {{ formatNumber(ev.voters_count) }}</td>
                        <td class="text-nowrap text-end">
                            <button class="btn btn-soft btn-sm" :disabled="acting !== null" @click="restore(ev)">
                                <span v-if="acting === ev.id" class="spinner-border spinner-border-sm"></span><i v-else class="bi bi-arrow-counterclockwise"></i> Restore
                            </button>
                            <button class="btn btn-ghost btn-sm text-danger ms-1" :disabled="acting !== null" aria-label="Remove for good" title="Remove for good" @click="purgeFor = ev">
                                <i class="bi bi-trash"></i>
                            </button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="page && page.last_page > 1" class="d-flex justify-content-between align-items-center px-3 py-2 border-top small">
            <span class="text-muted">Page {{ page.current_page }} of {{ page.last_page }} · {{ formatNumber(page.total) }} in all</span>
            <div class="d-flex gap-1">
                <button class="btn btn-ghost btn-sm" :disabled="page.current_page <= 1 || loading" @click="load(page.current_page - 1)">Previous</button>
                <button class="btn btn-ghost btn-sm" :disabled="page.current_page >= page.last_page || loading" @click="load(page.current_page + 1)">Next</button>
            </div>
        </div>

        <!-- Remove for good now: password, as it can't be undone -->
        <BaseModal :open="!!purgeFor" :title="`Remove “${purgeFor?.name ?? ''}” for good?`" size="sm" @close="closePurge">
            <p class="small text-muted">
                The event, its voters and votes are deleted now instead of after 30 days. <b class="text-ink">This can’t be undone.</b>
            </p>
            <form id="purge-form" novalidate @submit.prevent="purge">
                <label for="purge-pw" class="form-label">Enter your password to confirm</label>
                <PasswordInput id="purge-pw" v-model="password" autocomplete="current-password" />
                <div v-if="pwError" class="field-error mt-1">{{ pwError }}</div>
            </form>
            <template #footer>
                <button class="btn btn-ghost" :disabled="acting !== null" @click="closePurge">Cancel</button>
                <button type="submit" form="purge-form" class="btn btn-danger" :disabled="acting !== null || !password">
                    <span v-if="acting !== null" class="spinner-border spinner-border-sm"></span> Remove for good
                </button>
            </template>
        </BaseModal>
    </div>
</template>

<script setup lang="ts">
import { platformApi } from '~/api/endpoints/admin';
import type { DeletedEvent, Paginated } from '~/types';

const emit = defineEmits<{ changed: [] }>();
const toast = useToast();

const page = ref<Paginated<DeletedEvent> | null>(null);
const loading = ref(false);
const search = ref('');
const acting = ref<number | null>(null);

async function load(p = 1) {
    loading.value = true;
    try {
        page.value = (await platformApi.deletedEvents({ search: search.value || undefined, page: p })).data;
    } catch (e) {
        toast.error(apiErrorMessage(e));
    } finally {
        loading.value = false;
    }
}
onMounted(() => load(1));

const daysLeft = (ev: DeletedEvent) => Math.max(0, Math.ceil((new Date(ev.purge_at).getTime() - Date.now()) / 86_400_000));

async function restore(ev: DeletedEvent) {
    acting.value = ev.id;
    try {
        await platformApi.restoreEvent(ev.id);
        toast.success(`“${ev.name}” restored. ${ev.user?.name ?? 'The organiser'} can see it again.`);
        emit('changed');
        await load(page.value?.current_page ?? 1);
    } catch (e) {
        toast.error(apiErrorMessage(e));
    } finally {
        acting.value = null;
    }
}

const purgeFor = ref<DeletedEvent | null>(null);
const password = ref('');
const pwError = ref('');
function closePurge() {
    if (acting.value !== null) return;
    purgeFor.value = null;
    password.value = '';
    pwError.value = '';
}
async function purge() {
    const ev = purgeFor.value;
    if (!ev || !password.value) return;
    acting.value = ev.id;
    pwError.value = '';
    try {
        await platformApi.purgeEvent(ev.id, password.value);
        toast.success(`“${ev.name}” removed for good`);
        acting.value = null;
        closePurge();
        await load(page.value?.current_page ?? 1);
    } catch (e) {
        const err = apiFieldErrors(e).password;
        if (err) pwError.value = err;
        else toast.error(apiErrorMessage(e));
    } finally {
        acting.value = null;
    }
}
</script>
