<template>
    <div>
        <template v-if="loading">
            <div class="skeleton mb-2" style="width: 120px"></div>
            <div class="skeleton mb-4" style="width: 50%; height: 32px"></div>
            <div class="skeleton" style="height: 200px"></div>
        </template>

        <div v-else-if="notFound" class="card-b">
            <EmptyState icon="bi-calendar-x" title="Event not found" text="It may have been deleted, or it belongs to another account.">
                <NuxtLink to="/dashboard/events" class="btn btn-primary">Back to events</NuxtLink>
            </EmptyState>
        </div>

        <div v-else-if="loadError" class="card-b">
            <EmptyState icon="bi-wifi-off" title="Couldn't load this event" :text="loadError">
                <button class="btn btn-soft" @click="load()">Try again</button>
            </EmptyState>
        </div>

        <template v-else-if="event">
            <PageHeader :title="event.name" back="/dashboard/events" back-label="Events">
                <template #meta>
                    <div class="d-flex flex-wrap align-items-center gap-2 mt-2">
                        <span class="pill pill-violet"><i class="bi bi-people"></i> Floor election</span>
                        <span v-if="event.my_role && event.my_role !== 'owner'" class="pill pill-completed"><i class="bi bi-people"></i> Shared with you · {{ roleLabel(event.my_role) }}</span>
                    </div>
                </template>
                <button class="btn btn-primary" @click="copyText(voteUrl, 'Members’ link copied')"><i class="bi bi-link-45deg"></i> Copy members’ link</button>
            </PageHeader>

            <div class="segmented mb-4 tabs" role="tablist">
                <button v-for="t in tabs" :key="t.key" type="button" role="tab" :aria-selected="tab === t.key" :class="{ active: tab === t.key }" @click="tab = t.key">
                    <i class="bi" :class="t.icon"></i><span>{{ t.label }}</span>
                </button>
            </div>

            <FloorControl v-if="tab === 'meeting'" :event-id="event.id" :link-token="event.link_token" :can-manage="can('manage')" @changed="load(true)" />
            <EventVoterManager v-else-if="tab === 'voters'" :event="event" @changed="load(true)" />
            <EventTeamPanel v-else-if="tab === 'team'" :event="event" @left="onLeft" />
            <EventActivityLog v-else-if="tab === 'activity'" :event-id="event.id" />

            <!-- Share -->
            <div v-else-if="tab === 'share'" class="row g-4">
                <div class="col-lg-7 d-flex flex-column gap-4 min-w-0">
                    <div class="card-b pad">
                        <div class="d-flex gap-3 align-items-start mb-3">
                            <div class="icon-tile"><i class="bi bi-phone"></i></div>
                            <div>
                                <h3 class="h6 fw-800 mb-1">Members’ voting link</h3>
                                <p class="small text-muted mb-0">Members open it once at the meeting and enter their code. Each new vote then appears on their phone by itself.</p>
                            </div>
                        </div>
                        <div class="link-box">
                            <span class="truncate mono small">{{ voteUrl }}</span>
                            <button class="btn btn-primary btn-sm flex-shrink-0" @click="copyText(voteUrl, 'Link copied')"><i class="bi bi-copy"></i> Copy</button>
                            <a :href="voteUrl" target="_blank" rel="noopener" class="btn btn-ghost btn-sm flex-shrink-0" aria-label="Open in new tab"><i class="bi bi-box-arrow-up-right"></i></a>
                        </div>
                    </div>
                    <div class="card-b pad">
                        <h3 class="h6 fw-800 mb-2">Message template</h3>
                        <p class="small text-muted mb-3">Paste into WhatsApp or an email. Add each member’s code where shown (the Voters tab can send personal codes for you).</p>
                        <pre class="message mb-3">{{ message }}</pre>
                        <button class="btn btn-soft btn-sm" @click="copyText(message, 'Message copied')"><i class="bi bi-copy"></i> Copy message</button>
                    </div>
                </div>
                <div class="col-lg-5">
                    <div class="card-b pad text-center">
                        <h3 class="h6 fw-800 mb-1">QR code</h3>
                        <p class="small text-muted mb-3">Show it on the projector or print it for the hall. Scanning it opens the voting page.</p>
                        <div class="qr-frame mx-auto mb-3">
                            <img v-if="qr" :src="qr" alt="QR code for the members’ voting link" width="240" height="240" />
                            <div v-else class="skeleton" style="width: 240px; height: 240px"></div>
                        </div>
                        <a v-if="qr" :href="qr" :download="`${slugify(event.name)}-qr.png`" class="btn btn-ghost btn-sm"><i class="bi bi-download"></i> Download PNG</a>
                    </div>
                </div>
            </div>

            <!-- Settings -->
            <div v-else-if="tab === 'settings' && can('manage')" class="row g-4">
                <div class="col-lg-7 d-flex flex-column gap-4">
                    <form class="card-b pad" @submit.prevent="saveGeneral">
                        <h3 class="h6 fw-800 mb-3">General</h3>
                        <label for="fe-name" class="form-label small fw-bold">Name</label>
                        <input id="fe-name" v-model="form.name" type="text" class="form-control mb-3" maxlength="255" required />
                        <label for="fe-desc" class="form-label small fw-bold">Description <span class="text-muted fw-normal">(optional, shown to members)</span></label>
                        <textarea id="fe-desc" v-model="form.description" class="form-control mb-3" rows="3" maxlength="5000"></textarea>
                        <button type="submit" class="btn btn-primary" :disabled="saving || !form.name.trim()">
                            <span v-if="saving" class="spinner-border spinner-border-sm"></span> Save changes
                        </button>
                    </form>
                    <EventLogoCard :event="event" @saved="load(true)" />
                </div>
                <div class="col-lg-5 d-flex flex-column gap-4">
                    <div class="card-b pad">
                        <h3 class="h6 fw-800 mb-2">Duplicate</h3>
                        <p class="small text-muted mb-3">Copies the list of posts into a new floor election, for your next meeting. Members, nominees and votes are not copied.</p>
                        <button class="btn btn-ghost w-100" :disabled="duplicating" @click="duplicate">
                            <span v-if="duplicating" class="spinner-border spinner-border-sm"></span><i v-else class="bi bi-copy"></i> Duplicate
                        </button>
                    </div>
                    <div v-if="can('own')" class="card-b pad danger-zone">
                        <h3 class="h6 fw-800 mb-2 text-danger">Delete event</h3>
                        <p class="small text-muted mb-3">Permanently removes the posts, results, member codes and activity log.</p>
                        <button class="btn btn-danger-soft w-100" @click="deleting = true"><i class="bi bi-trash"></i> Delete event</button>
                        <EventDeleteEventDialog v-if="event" :open="deleting" :event-id="event.id" :name="event.name"
                            message="The election, its posts, results, member codes and votes are removed from your account." @close="deleting = false" @deleted="onDeleted" />
                    </div>
                </div>
            </div>
        </template>
    </div>
</template>

<script setup lang="ts">
import QRCode from 'qrcode';
import { adminApi } from '~/api/endpoints/admin';
import type { BallotEvent, EventAbility } from '~/types';

definePageMeta({ layout: 'dashboard', middleware: ['auth'] });

type TabKey = 'meeting' | 'voters' | 'share' | 'team' | 'activity' | 'settings';
const ALL_TABS: { key: TabKey; label: string; icon: string; needs?: EventAbility }[] = [
    { key: 'meeting', label: 'Voting', icon: 'bi-easel' },
    { key: 'voters', label: 'Members & codes', icon: 'bi-people', needs: 'voters' },
    { key: 'share', label: 'Share', icon: 'bi-send' },
    { key: 'team', label: 'Team', icon: 'bi-person-gear' },
    { key: 'activity', label: 'Activity', icon: 'bi-clock-history' },
    { key: 'settings', label: 'Settings', icon: 'bi-sliders', needs: 'manage' },
];

const route = useRoute();
const router = useRouter();
const toast = useToast();

const eventId = computed(() => String(route.params.id));
const event = ref<BallotEvent | null>(null);
const loading = ref(true);
const notFound = ref(false);
const loadError = ref('');

const can = (a: EventAbility) => event.value?.abilities?.includes(a) ?? true;
const tabs = computed(() => ALL_TABS.filter(t => !t.needs || can(t.needs)));
const initialTab = String(route.query.tab ?? 'meeting');
const tab = ref<TabKey>(initialTab === 'voters' ? 'voters' : ALL_TABS.some(t => t.key === initialTab) ? (initialTab as TabKey) : 'meeting');
watch(tab, (t) => router.replace({ query: { ...route.query, tab: t === 'meeting' ? undefined : t } }));
watch(tabs, (list) => { if (event.value && !list.some(t => t.key === tab.value)) tab.value = 'meeting'; });

const { voteUrl } = useEventLinks(() => event.value?.link_token, () => 'floor');
useHead({ title: computed(() => (event.value ? `${event.value.name} · E-voting` : 'Floor election · E-voting')) });

async function load(silent = false) {
    if (!silent) loading.value = true;
    loadError.value = '';
    try {
        const { data } = await adminApi.getEvent(eventId.value);
        // A normal election has its own page.
        if (data.mode !== 'floor') {
            await navigateTo(`/dashboard/events/${data.id}`, { replace: true });
            return;
        }
        event.value = data;
        notFound.value = false;
        if (!silent || !form.name) resetForm();
    } catch (e) {
        if (apiStatus(e) === 404) notFound.value = true;
        else if (!silent) loadError.value = apiErrorMessage(e);
    } finally {
        loading.value = false;
    }
}
onMounted(load);
watch(eventId, () => load());

// ---- Share
const qr = ref('');
watchEffect(async () => {
    if (!voteUrl.value || tab.value !== 'share') return;
    qr.value = await QRCode.toDataURL(voteUrl.value, { width: 480, margin: 1, color: { dark: '#0a1222', light: '#ffffff' } });
});
const message = computed(() => [
    `You're invited to vote at "${event.value?.name ?? ''}".`,
    '',
    `1. At the meeting, open: ${voteUrl.value}`,
    '2. Enter your code: [YOUR CODE]',
    '3. Keep the page open: each vote appears on your phone when it starts.',
    '',
    'Use the same code for every vote, and please keep it private.',
].join('\n'));

// ---- Settings
const form = reactive({ name: '', description: '' });
function resetForm() {
    form.name = event.value?.name ?? '';
    form.description = event.value?.description ?? '';
}
const saving = ref(false);
async function saveGeneral() {
    saving.value = true;
    try {
        await adminApi.updateEvent(eventId.value, { name: form.name.trim(), description: form.description.trim() || null });
        toast.success('Settings saved');
        await load(true);
        resetForm();
    } catch (e) {
        toast.error(apiErrorMessage(e));
    } finally {
        saving.value = false;
    }
}

const duplicating = ref(false);
async function duplicate() {
    duplicating.value = true;
    try {
        const { data } = await adminApi.duplicateEvent(eventId.value);
        toast.success(`Created “${data.name}”.`);
        await navigateTo(`/dashboard/floor/${data.id}`);
    } catch (e) {
        toast.error(apiErrorMessage(e));
    } finally {
        duplicating.value = false;
    }
}

// Deleting asks for the owner's password (EventDeleteEventDialog).
const deleting = ref(false);
async function onDeleted() {
    deleting.value = false;
    toast.success('Event deleted');
    await navigateTo('/dashboard/events');
}

async function onLeft() {
    toast.success('You left the event');
    await navigateTo('/dashboard/events');
}
</script>

<style scoped>
.tabs { max-width: 100%; overflow-x: auto; scrollbar-width: none; }
.tabs::-webkit-scrollbar { display: none; }
.tabs button { flex-shrink: 0; }
.link-box { display: flex; align-items: center; gap: .5rem; padding: .5rem .5rem .5rem .85rem; border: 1px solid var(--line); border-radius: 12px; background: var(--surface-2); }
.link-box > span { flex: 1; min-width: 0; color: var(--ink-2); }
.message { white-space: pre-wrap; overflow-wrap: anywhere; font-family: inherit; font-size: .9rem; background: var(--surface-2); border: 1px solid var(--line); border-radius: 12px; padding: 1rem; color: var(--ink-2); }
.qr-frame { width: 256px; max-width: 100%; padding: 8px; border: 1px solid var(--line); border-radius: 16px; background: #fff; }
.qr-frame img { width: 100%; height: auto; display: block; }
.danger-zone { border-color: var(--danger-line); }
</style>
