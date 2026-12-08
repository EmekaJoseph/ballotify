<template>
    <div>
        <div v-if="!state && !error" class="d-grid gap-3">
            <div class="skeleton" style="height: 90px"></div>
            <div class="skeleton" style="height: 220px"></div>
        </div>
        <div v-else-if="!state" class="card-b">
            <EmptyState icon="bi-wifi-off" title="Couldn’t load the election" :text="apiErrorMessage(error)">
                <button class="btn btn-soft" @click="load">Try again</button>
            </EmptyState>
        </div>

        <template v-else>
            <!-- Voting bar -->
            <div class="card-b meeting-bar mb-4">
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <span v-if="state.phase === 'open'" class="pill pill-active pill-live"><span class="dot"></span>Voting in progress</span>
                    <span v-else-if="state.phase === 'ended'" class="pill pill-completed"><i class="bi bi-check2-circle"></i> Voting ended</span>
                    <span v-else class="pill pill-upcoming"><i class="bi bi-clock"></i> Starts {{ formatDate(state.event.starts_at, true) }}</span>
                    <span class="small text-muted"><i class="bi bi-key"></i> {{ formatNumber(state.voters_total) }} member code{{ state.voters_total === 1 ? '' : 's' }}</span>
                    <span class="small text-muted"><i class="bi bi-check2-square"></i> {{ formatNumber(state.voted_total) }} have voted at least once</span>
                    <div v-if="canManage" class="form-check form-switch mb-0 ms-1 small" :title="state.event.floor_live_counts ? 'Everyone sees the votes as they come in' : 'Votes are shown once each vote closes'">
                        <input id="live-counts" class="form-check-input" type="checkbox" role="switch" :checked="state.event.floor_live_counts" :disabled="busy" @change="toggleLive($event)" />
                        <label class="form-check-label" for="live-counts">
                            <span v-if="doing === 'live'" class="spinner-border spinner-border-sm"></span> Live counts
                        </label>
                    </div>
                    <span v-else-if="state.event.floor_live_counts" class="pill pill-violet">Live counts on</span>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <button class="btn btn-ghost btn-sm" @click="copyText(memberUrl, 'Members’ link copied')"><i class="bi bi-link-45deg"></i> Members’ link</button>
                    <NuxtLink :to="`/floor-screen/${eventId}`" target="_blank" class="btn btn-ghost btn-sm"><i class="bi bi-display"></i> Projector</NuxtLink>
                    <NuxtLink :to="`/floor-report/${eventId}`" target="_blank" class="btn btn-ghost btn-sm"><i class="bi bi-file-earmark-text"></i> Report</NuxtLink>
                    <template v-if="canManage">
                        <button v-if="state.phase !== 'ended'" class="btn btn-soft btn-sm" :disabled="busy || !!current" :title="current ? 'Close the open vote first' : ''" @click="endMeeting">
                            <span v-if="doing === 'end'" class="spinner-border spinner-border-sm"></span><i v-else class="bi bi-stop-circle"></i> End voting
                        </button>
                        <button v-else class="btn btn-soft btn-sm" :disabled="busy" @click="run(() => floorApi.reopen(eventId), 'Voting reopened', 'reopen')">
                            <span v-if="doing === 'reopen'" class="spinner-border spinner-border-sm"></span><i v-else class="bi bi-arrow-counterclockwise"></i> Reopen voting
                        </button>
                    </template>
                </div>
            </div>

            <p v-if="!state.voters_total" class="alert alert-warning border-0 rounded-4 small d-flex gap-2 mb-4">
                <i class="bi bi-exclamation-triangle"></i>
                <span>No member codes yet. Add members on the <b>Voters</b> tab and give each one their code before voting starts.</span>
            </p>

            <div class="row g-4">
                <div class="col-xl-8 d-flex flex-column gap-3 min-w-0">
                    <!-- The vote in progress -->
                    <div v-if="current" class="card-b live-card">
                        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
                            <div class="min-w-0">
                                <span class="pill pill-active pill-live mb-2"><span class="dot"></span>Voting now</span>
                                <h2 class="h4 fw-800 mb-0 text-break">{{ current.title }}</h2>
                                <div class="small text-muted">{{ current.vice_title ? `2nd place becomes ${current.vice_title}` : 'No vice for this post' }}</div>
                            </div>
                            <div v-if="current.closes_at" class="countdown text-center">
                                <div class="small-caps">Time left</div>
                                <div class="fs-3 fw-800 mono text-ink">{{ formatClock(secondsUntil(current.closes_at)) }}</div>
                            </div>
                        </div>
                        <div v-if="state.event.floor_live_counts" class="d-grid gap-2 mb-3">
                            <div v-for="(n, i) in ranked(current)" :key="n.id" class="tally-row">
                                <span class="place">{{ i + 1 }}</span>
                                <div class="min-w-0 flex-grow-1">
                                    <div class="d-flex justify-content-between gap-2">
                                        <span class="fw-semibold text-ink text-break">{{ n.name }}</span>
                                        <span class="fw-bold text-ink text-nowrap">{{ n.votes ?? 0 }} <span class="text-muted fw-normal">({{ percent(n.votes ?? 0, current.ballots) }}%)</span></span>
                                    </div>
                                    <div class="bar slim mt-1"><span :style="{ width: percent(n.votes ?? 0, current.ballots) + '%' }"></span></div>
                                </div>
                            </div>
                        </div>
                        <ul v-else class="list-unstyled d-flex flex-wrap gap-2 mb-3">
                            <li v-for="n in current.nominees" :key="n.id" class="nominee-chip">{{ n.name }}</li>
                        </ul>
                        <div class="d-flex justify-content-between small mb-1">
                            <span class="text-muted">Voted</span>
                            <span class="fw-bold text-ink">{{ formatNumber(current.ballots) }} of {{ formatNumber(state.voters_total) }}</span>
                        </div>
                        <div class="bar mb-2"><span :style="{ width: percent(current.ballots, state.voters_total) + '%' }"></span></div>
                        <p v-if="state.event.floor_live_counts" class="small text-muted mb-3"><i class="bi bi-eye"></i> Live counts are on: members and the projector see these votes as they come in.</p>
                        <p v-else class="small text-muted mb-3"><i class="bi bi-eye-slash"></i> Nobody sees the counts until voting closes.</p>
                        <button v-if="canManage" class="btn btn-primary" :disabled="busy" @click="closeVote(current)">
                            <span v-if="doing === 'close'" class="spinner-border spinner-border-sm"></span><i v-else class="bi bi-stop-circle"></i> Close voting
                        </button>
                    </div>

                    <!-- Posts -->
                    <div v-for="r in orderedRounds" :key="r.id" class="card-b round" :class="`is-${r.status}`">
                        <div class="round-head">
                            <span class="round-no">{{ r.position }}</span>
                            <div class="min-w-0 flex-grow-1">
                                <div class="fw-800 text-ink text-break">{{ r.title }}</div>
                                <div class="small text-muted">
                                    <template v-if="r.follow_up_of">Follow-up vote for “{{ titleOf(r.follow_up_of) }}”. Use its result when you declare that post.</template>
                                    <template v-else>{{ r.vice_title ? `with ${r.vice_title}` : 'No vice' }}</template>
                                </div>
                            </div>
                            <span class="pill" :class="STATUS_PILL[r.status].cls">{{ STATUS_PILL[r.status].label }}</span>
                        </div>

                        <!-- Draft: nominees, then start -->
                        <div v-if="r.status === 'draft'" class="round-body">
                            <!-- Names members put forward from their phones -->
                            <div class="noms mb-3">
                                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                                    <div class="small">
                                        <span class="fw-bold text-ink"><i class="bi bi-megaphone"></i> Nominations from members</span>
                                        <span v-if="r.nominations_open" class="pill pill-active pill-live ms-1"><span class="dot"></span>Open</span>
                                    </div>
                                    <button v-if="canManage" class="btn btn-sm" :class="r.nominations_open ? 'btn-ghost' : 'btn-soft'"
                                        :disabled="busy || (!r.nominations_open && state.phase !== 'open')"
                                        @click="run(() => floorApi.setNominations(eventId, r.id, !r.nominations_open), r.nominations_open ? 'Nominations closed' : 'Nominations open: members can nominate on their phones', `noms-${r.id}`)">
                                        <span v-if="doing === `noms-${r.id}`" class="spinner-border spinner-border-sm"></span>
                                        {{ r.nominations_open ? 'Close nominations' : 'Open nominations' }}
                                    </button>
                                </div>
                                <p v-if="!r.nominations.length" class="small text-muted mt-2 mb-0">
                                    {{ r.nominations_open ? 'Waiting for names. Members see a nomination form on their phones.' : 'Optional: let members put names forward on their phones, then choose who goes on the ballot.' }}
                                </p>
                                <ul v-else class="list-unstyled d-grid gap-1 mt-2 mb-0">
                                    <li v-for="n in r.nominations" :key="n.name" class="nom-row">
                                        <span class="flex-grow-1 text-ink text-break">{{ n.name }}</span>
                                        <span class="small text-muted text-nowrap">{{ n.count }} nomination{{ n.count === 1 ? '' : 's' }}</span>
                                        <button v-if="canManage" class="btn btn-ghost btn-sm" :disabled="onBallot(r, n.name) || draftCount(r) >= 3" @click="addToBallot(r, n.name)">
                                            {{ onBallot(r, n.name) ? 'On ballot' : 'Add to ballot' }}
                                        </button>
                                    </li>
                                </ul>
                            </div>
                            <template v-if="canManage">
                                <label class="form-label small fw-bold">Nominees on the ballot <span class="text-muted fw-normal">(2 or 3: you decide)</span></label>
                                <div class="d-grid gap-2 mb-2">
                                    <input v-for="i in 3" :key="i" v-model="drafts[r.id]![i - 1]" type="text" class="form-control" maxlength="120"
                                        :placeholder="i === 3 ? 'Nominee 3 (optional)' : `Nominee ${i}`" :list="`names-${r.id}`" autocomplete="off" />
                                    <datalist :id="`names-${r.id}`"><option v-for="n in nameSuggestions" :key="n" :value="n" /></datalist>
                                </div>
                                <p v-for="w in electedWarnings(r)" :key="w" class="small text-warning-emphasis mb-1"><i class="bi bi-exclamation-triangle"></i> {{ w }}</p>
                                <div class="d-flex flex-wrap align-items-center gap-2 mt-3">
                                    <button class="btn btn-soft btn-sm" :disabled="busy || !draftChanged(r)" @click="saveNominees(r)">
                                        <span v-if="doing === `save-${r.id}`" class="spinner-border spinner-border-sm"></span><i v-else class="bi bi-check2"></i> Save nominees
                                    </button>
                                    <span class="flex-grow-1"></span>
                                    <AppSelect v-model="timers[r.id]" :options="TIMER_OPTIONS" size="sm" :block="false" aria-label="Countdown" />
                                    <button class="btn btn-primary btn-sm" :disabled="busy || !!current || state.phase !== 'open' || draftCount(r) < 2"
                                        :title="current ? 'Close the open vote first' : state.phase !== 'open' ? 'Voting isn’t open' : ''" @click="startVote(r)">
                                        <span v-if="doing === `start-${r.id}`" class="spinner-border spinner-border-sm"></span><i v-else class="bi bi-play-fill"></i> Start voting
                                    </button>
                                </div>
                                <div class="d-flex gap-3 mt-3 small">
                                    <button class="btn btn-link btn-sm p-0" @click="openPostDialog(r)"><i class="bi bi-pencil"></i> Rename</button>
                                    <button class="btn btn-link btn-sm p-0 text-danger" :disabled="busy" @click="removePost(r)"><span v-if="doing === `remove-${r.id}`" class="spinner-border spinner-border-sm"></span><i v-else class="bi bi-trash"></i> Remove</button>
                                </div>
                            </template>
                            <p v-else class="small text-muted mb-0">
                                {{ r.nominees.length ? r.nominees.map(n => n.name).join(', ') : 'No nominees yet.' }}
                            </p>
                        </div>

                        <!-- Voting: shown in the card above -->
                        <div v-else-if="r.status === 'voting'" class="round-body small text-muted">
                            {{ formatNumber(r.ballots) }} voted so far.
                        </div>

                        <!-- Closed / declared: the count, then the result -->
                        <div v-else class="round-body">
                            <div class="d-grid gap-2 mb-3">
                                <div v-for="(n, i) in ranked(r)" :key="n.id" class="tally-row">
                                    <span class="place">{{ i + 1 }}</span>
                                    <div class="min-w-0 flex-grow-1">
                                        <div class="d-flex justify-content-between gap-2">
                                            <span class="fw-semibold text-ink text-break">
                                                {{ n.name }}
                                                <span v-if="r.status === 'declared' && n.id === r.winner_nominee_id" class="pill pill-active ms-1">{{ r.title }}</span>
                                                <span v-if="r.status === 'declared' && n.id === r.vice_nominee_id" class="pill pill-violet ms-1">{{ r.vice_title }}</span>
                                            </span>
                                            <span class="fw-bold text-ink text-nowrap">{{ n.votes ?? 0 }} <span class="text-muted fw-normal">({{ percent(n.votes ?? 0, r.ballots) }}%)</span></span>
                                        </div>
                                        <div class="bar slim mt-1"><span :style="{ width: percent(n.votes ?? 0, r.ballots) + '%' }"></span></div>
                                    </div>
                                </div>
                            </div>
                            <p class="small text-muted mb-3">{{ formatNumber(r.ballots) }} ballot{{ r.ballots === 1 ? '' : 's' }} · closed {{ formatDate(r.voting_closed_at, true) }}</p>

                            <div v-if="tieNote(r)" class="alert alert-warning border-0 rounded-4 small d-flex gap-2 mb-3">
                                <i class="bi bi-exclamation-triangle"></i><span>{{ tieNote(r) }}</span>
                            </div>

                            <template v-if="canManage">
                                <div v-if="r.status === 'closed' || redeclaring === r.id" class="declare">
                                    <p v-if="r.status === 'closed'" class="small fw-bold text-ink mb-2">
                                        {{ r.ballots ? 'The result needs your decision.' : 'Nobody voted. Decide the result, or run a follow-up vote.' }}
                                    </p>
                                    <div class="row g-2">
                                        <div :class="r.vice_title ? 'col-sm-6' : 'col-12'">
                                            <label class="form-label small fw-bold">{{ r.title }}</label>
                                            <AppSelect v-model="picks[r.id]!.winner" :options="pickOptions(r)" :aria-label="r.title" />
                                        </div>
                                        <div v-if="r.vice_title" class="col-sm-6">
                                            <label class="form-label small fw-bold">{{ r.vice_title }}</label>
                                            <AppSelect v-model="picks[r.id]!.vice" :options="pickOptions(r)" :aria-label="r.vice_title" />
                                        </div>
                                    </div>
                                    <div class="d-flex flex-wrap gap-2 mt-3">
                                        <button class="btn btn-primary btn-sm" :disabled="busy || !declareOk(r)" @click="declareResult(r)">
                                            <span v-if="doing === `declare-${r.id}`" class="spinner-border spinner-border-sm"></span><i v-else class="bi bi-megaphone"></i> {{ r.status === 'declared' ? 'Save the new result' : 'Declare result' }}
                                        </button>
                                        <button v-if="redeclaring === r.id" class="btn btn-ghost btn-sm" @click="redeclaring = null">Cancel</button>
                                        <button class="btn btn-ghost btn-sm" :disabled="busy || state.phase === 'ended'" @click="openFollowUp(r)"><i class="bi bi-arrow-repeat"></i> Follow-up vote</button>
                                    </div>
                                    <p v-if="!declareOk(r)" class="small text-danger mt-2 mb-0">The post and the vice must be different people.</p>
                                </div>
                                <div v-else class="d-flex flex-wrap gap-2">
                                    <button class="btn btn-ghost btn-sm" @click="startRedeclare(r)"><i class="bi bi-pencil"></i> Change result</button>
                                    <button class="btn btn-ghost btn-sm" :disabled="busy || state.phase === 'ended'" @click="openFollowUp(r)"><i class="bi bi-arrow-repeat"></i> Follow-up vote</button>
                                </div>
                            </template>
                        </div>
                    </div>

                    <div v-if="!state.rounds.length" class="card-b">
                        <EmptyState icon="bi-list-ol" title="No posts yet"
                            text="Add the posts you’ll vote on, such as Chairman with Vice Chairman. You can add more while voting." />
                    </div>

                    <!-- Add a post -->
                    <form v-if="canManage && state.phase !== 'ended'" class="card-b pad add-post" @submit.prevent="addPost">
                        <h3 class="h6 fw-800 mb-3"><i class="bi bi-plus-circle"></i> Add a post</h3>
                        <div class="row g-2">
                            <div class="col-sm-6">
                                <label for="post-title" class="form-label small fw-bold">Post</label>
                                <input id="post-title" v-model="newPost.title" type="text" class="form-control" maxlength="120" placeholder="e.g. Chairman" />
                            </div>
                            <div class="col-sm-6">
                                <label for="post-vice" class="form-label small fw-bold">Vice <span class="text-muted fw-normal">(2nd place, optional)</span></label>
                                <input id="post-vice" v-model="newPost.vice" type="text" class="form-control" maxlength="120" placeholder="e.g. Vice Chairman. Empty = no vice" />
                            </div>
                        </div>
                        <button type="submit" class="btn btn-primary btn-sm mt-3" :disabled="busy || !newPost.title.trim()"><span v-if="doing === 'add'" class="spinner-border spinner-border-sm"></span><i v-else class="bi bi-plus-lg"></i> Add post</button>
                    </form>
                </div>

                <!-- Elected so far -->
                <div class="col-xl-4">
                    <div class="card-b pad elected">
                        <h3 class="h6 fw-800 mb-3"><i class="bi bi-award"></i> Elected so far</h3>
                        <p v-if="!electedRows.length" class="small text-muted mb-0">Results appear here as soon as each vote closes.</p>
                        <ul v-else class="list-unstyled d-grid gap-2 mb-0">
                            <li v-for="p in electedRows" :key="p.key" class="d-flex justify-content-between gap-2 small">
                                <span class="text-muted text-break">{{ p.post }}</span>
                                <span v-if="p.name" class="fw-bold text-ink text-end text-break">{{ p.name }}</span>
                                <span v-else class="text-warning-emphasis text-end fst-italic">No one elected</span>
                            </li>
                        </ul>
                    </div>
                    <div class="card-b pad mt-3 small text-muted">
                        <div class="fw-bold text-ink mb-2">How it works</div>
                        <ol class="ps-3 mb-0 d-grid gap-1">
                            <li>Add a post. Optionally open nominations so members can put names forward on their phones.</li>
                            <li>Put 2 or 3 nominees on the ballot: from the nominations, or typed as named at the meeting.</li>
                            <li>Start voting. Members’ phones show the ballot at once.</li>
                            <li>Close voting (or let the countdown end). The counts appear for everyone, and 1st takes the post, 2nd the vice.</li>
                            <li>A tie waits for your decision, or a follow-up vote. Use “Change result” for a refusal.</li>
                        </ol>
                    </div>
                </div>
            </div>
        </template>

        <!-- Rename a post -->
        <BaseModal :open="!!postDialog" title="Rename post" size="sm" @close="postDialog = null">
            <form id="post-form" class="d-grid gap-3" @submit.prevent="savePost">
                <div>
                    <label for="edit-title" class="form-label small fw-bold">Post</label>
                    <input id="edit-title" v-model="postEdit.title" type="text" class="form-control" maxlength="120" />
                </div>
                <div>
                    <label for="edit-vice" class="form-label small fw-bold">Vice <span class="text-muted fw-normal">(empty = no vice)</span></label>
                    <input id="edit-vice" v-model="postEdit.vice" type="text" class="form-control" maxlength="120" />
                </div>
            </form>
            <template #footer>
                <button class="btn btn-ghost" @click="postDialog = null">Cancel</button>
                <button type="submit" form="post-form" class="btn btn-primary" :disabled="busy || !postEdit.title.trim()"><span v-if="doing === 'rename'" class="spinner-border spinner-border-sm"></span> Save</button>
            </template>
        </BaseModal>

        <!-- Follow-up vote -->
        <BaseModal :open="!!followUpFor" title="Follow-up vote" :subtitle="followUpFor ? `Between nominees for “${followUpFor.title}”` : ''" size="sm" @close="followUpFor = null">
            <p class="small text-muted">Pick the 2 or 3 people to vote on again, for example those who tied. It becomes a new post on the list; start it when you’re ready.</p>
            <div class="d-grid gap-2">
                <label v-for="n in followUpFor ? ranked(followUpFor) : []" :key="n.id" class="check-row">
                    <input v-model="followUpIds" type="checkbox" class="form-check-input" :value="n.id" />
                    <span class="flex-grow-1">{{ n.name }}</span><span class="text-muted small">{{ n.votes ?? 0 }} votes</span>
                </label>
            </div>
            <template #footer>
                <button class="btn btn-ghost" @click="followUpFor = null">Cancel</button>
                <button class="btn btn-primary" :disabled="busy || followUpIds.length < 2 || followUpIds.length > 3" @click="createFollowUp"><span v-if="doing === 'followup'" class="spinner-border spinner-border-sm"></span> Set up follow-up vote</button>
            </template>
        </BaseModal>
    </div>
</template>

<script setup lang="ts">
import { floorApi } from '~/api/endpoints/floor';
import { adminApi } from '~/api/endpoints/admin';
import type { FloorNominee, FloorRound, FloorRoundStatus, FloorState } from '~/types';

const props = defineProps<{ eventId: number; linkToken: string; canManage: boolean }>();
const emit = defineEmits<{ changed: [] }>();

const toast = useToast();
const { confirm } = useConfirm();
const { voteUrl: memberUrl } = useEventLinks(() => props.linkToken, () => 'floor');

const { state, error, load, secondsUntil } = useFloorLive<FloorState>({
    fetch: async () => (await floorApi.state(props.eventId)).data,
    eventId: () => props.eventId,
    organiser: true,
    pollMs: 4000,
    pollConnectedMs: 20000,
});

const STATUS_PILL: Record<FloorRoundStatus, { label: string; cls: string }> = {
    draft: { label: 'Not started', cls: 'pill-completed' },
    voting: { label: 'Voting now', cls: 'pill-active pill-live' },
    closed: { label: 'Needs your decision', cls: 'pill-upcoming' },
    declared: { label: 'Result in', cls: 'pill-brand' },
};
const TIMER_OPTIONS = [
    { value: 0, label: 'No countdown' },
    { value: 1, label: '1 minute' },
    { value: 2, label: '2 minutes' },
    { value: 3, label: '3 minutes' },
    { value: 5, label: '5 minutes' },
    { value: 10, label: '10 minutes' },
];

/** Which button is working (it shows a spinner); every other button waits. */
const doing = ref<string | null>(null);
const busy = computed(() => doing.value !== null);
const current = computed(() => state.value?.rounds.find(r => r.status === 'voting') ?? null);
/** Posts still to vote on first, then the rest in order. */
const orderedRounds = computed(() => state.value?.rounds ?? []);
const titleOf = (id: number) => state.value?.rounds.find(r => r.id === id)?.title ?? '';

// ---- Name suggestions: members, and everyone nominated so far (same spelling each time).
const memberNames = ref<string[]>([]);
onMounted(async () => {
    try {
        memberNames.value = (await adminApi.getVoters(props.eventId)).data.map(v => v.name ?? '').filter(Boolean);
    } catch { /* suggestions are optional */ }
});
const nameSuggestions = computed(() => {
    const seen = new Set<string>();
    const out: string[] = [];
    for (const n of [...(state.value?.rounds.flatMap(r => r.nominees.map(x => x.name)) ?? []), ...memberNames.value]) {
        const k = n.trim().toLowerCase();
        if (k && !seen.has(k)) { seen.add(k); out.push(n.trim()); }
    }
    return out.slice(0, 500);
});

// ---- Draft nominees, per post (kept while the state refreshes).
const drafts = reactive<Record<number, string[]>>({});
const timers = reactive<Record<number, number>>({});
const picks = reactive<Record<number, { winner: number | null; vice: number | null }>>({});
watch(state, (s) => {
    for (const r of s?.rounds ?? []) {
        if (!drafts[r.id] || (r.status !== 'draft')) {
            const names = r.nominees.map(n => n.name);
            drafts[r.id] = [names[0] ?? '', names[1] ?? '', names[2] ?? ''];
        }
        timers[r.id] ??= 0;
        if (!picks[r.id]) picks[r.id] = defaultPicks(r);
        else if (r.status === 'closed' && picks[r.id]!.winner === null && picks[r.id]!.vice === null) picks[r.id] = defaultPicks(r);
    }
}, { immediate: true });

const cleanNames = (r: FloorRound) => (drafts[r.id] ?? []).map(n => n.trim().replace(/\s+/g, ' ')).filter(Boolean);
const draftCount = (r: FloorRound) => cleanNames(r).length;
const onBallot = (r: FloorRound, name: string) => cleanNames(r).some(n => n.toLowerCase() === name.trim().toLowerCase());
/** A nominated name into the first empty slot (saved with "Save nominees"). */
function addToBallot(r: FloorRound, name: string) {
    const slots = drafts[r.id] ?? ['', '', ''];
    const i = slots.findIndex(s => !s.trim());
    if (i === -1) return;
    slots[i] = name;
    drafts[r.id] = [...slots];
}
const draftChanged = (r: FloorRound) => cleanNames(r).join('\n') !== r.nominees.map(n => n.name).join('\n');

/** Names typed that were already elected at this meeting. */
function electedWarnings(r: FloorRound): string[] {
    const elected = state.value?.elected ?? [];
    return cleanNames(r).flatMap((n) => {
        const hit = elected.find(e => e.name.trim().toLowerCase() === n.toLowerCase() && e.round_id !== r.id);
        return hit ? [`${hit.name} was already elected ${hit.post}.`] : [];
    });
}

async function run(fn: () => Promise<{ data: FloorState }>, success: string | undefined, key: string): Promise<boolean> {
    doing.value = key;
    try {
        state.value = (await fn()).data;
        if (success) toast.success(success);
        emit('changed');
        return true;
    } catch (e) {
        toast.error(apiErrorMessage(e));
        return false;
    } finally {
        doing.value = null;
    }
}

async function saveNominees(r: FloorRound, quiet = false, key = `save-${r.id}`): Promise<boolean> {
    const names = cleanNames(r);
    doing.value = key;
    try {
        try {
            state.value = (await floorApi.setNominees(props.eventId, r.id, names)).data;
        } catch (e) {
            const body = (e as { response?: { data?: { needs_confirmation?: boolean; message?: string } } }).response?.data;
            if (apiStatus(e) !== 422 || !body?.needs_confirmation) throw e;
            doing.value = null;
            const ok = await confirm({ title: 'Already elected', message: body.message ?? 'Nominate anyway?', confirmText: 'Nominate anyway' });
            if (!ok) return false;
            doing.value = key;
            state.value = (await floorApi.setNominees(props.eventId, r.id, names, true)).data;
        }
        if (!quiet) toast.success('Nominees saved');
        return true;
    } catch (e) {
        toast.error(apiErrorMessage(e));
        return false;
    } finally {
        doing.value = null;
    }
}

async function startVote(r: FloorRound) {
    // Unsaved names: save them first (with the "already elected" check).
    if (draftChanged(r) && !(await saveNominees(r, true, `start-${r.id}`))) return;
    const names = cleanNames(r);
    const minutes = timers[r.id] || null;
    const ok = await confirm({
        title: `Start voting for ${r.title}?`,
        message: `Nominees: ${names.join(', ')}. Members’ phones show the ballot straight away${minutes ? `, for ${minutes} minute${minutes === 1 ? '' : 's'}` : ''}. Nominees can’t be changed after this.`,
        confirmText: 'Start voting',
    });
    if (!ok) return;
    await run(() => floorApi.open(props.eventId, r.id, minutes), `Voting for ${r.title} is open`, `start-${r.id}`);
}

async function closeVote(r: FloorRound) {
    const ok = await confirm({
        title: `Close voting for ${r.title}?`,
        message: 'No more votes are accepted. The counts are shown to everyone and the result is declared: 1st takes the post' + (r.vice_title ? ', 2nd the vice' : '') + '. A tie waits for your decision.',
        confirmText: 'Close voting',
    });
    if (!ok) return;
    const before = new Set((state.value?.rounds ?? []).filter(x => x.status === 'declared').map(x => x.id));
    if (await run(() => floorApi.close(props.eventId, r.id), undefined, 'close')) {
        const now = state.value?.rounds.find(x => x.id === r.id);
        if (now?.status === 'declared' && !before.has(r.id)) toast.success('Voting closed. Result declared.');
        else toast.success('Voting closed. The result needs your decision.');
    }
}

// ---- Counts, ties, declaring
const ranked = (r: FloorRound): FloorNominee[] => [...r.nominees].sort((a, b) => (b.votes ?? 0) - (a.votes ?? 0));

/** A tie that decides who gets the post (1st) or, with a vice, who is 2nd. */
function tieNote(r: FloorRound): string {
    const v = ranked(r).map(n => n.votes ?? 0);
    if (v.length >= 2 && v[0] === v[1] && (v[0] ?? 0) > 0) {
        const tied = ranked(r).filter(n => (n.votes ?? 0) === v[0]).map(n => n.name);
        return `${tied.join(' and ')} tied for 1st with ${v[0]} vote${v[0] === 1 ? '' : 's'}. Decide who takes ${r.title}, or run a follow-up vote between them.`;
    }
    if (r.vice_title && v.length >= 3 && v[1] === v[2] && (v[1] ?? 0) > 0) {
        const tied = ranked(r).slice(1).filter(n => (n.votes ?? 0) === v[1]).map(n => n.name);
        return `${tied.join(' and ')} tied for 2nd with ${v[1]} vote${v[1] === 1 ? '' : 's'}. Decide who becomes ${r.vice_title}, or run a follow-up vote between them.`;
    }
    return '';
}

/** 1st → post, 2nd → vice, unless a tie makes it the organiser's call. */
function defaultPicks(r: FloorRound): { winner: number | null; vice: number | null } {
    if (r.status === 'declared') return { winner: r.winner_nominee_id, vice: r.vice_nominee_id };
    const list = ranked(r);
    const v = list.map(n => n.votes ?? 0);
    const firstTied = v.length >= 2 && v[0] === v[1];
    const secondTied = v.length >= 3 && v[1] === v[2];
    return {
        winner: !firstTied ? list[0]?.id ?? null : null,
        vice: r.vice_title && !firstTied && !secondTied ? list[1]?.id ?? null : null,
    };
}

const pickOptions = (r: FloorRound) => [
    { value: null, label: 'Nobody' },
    ...ranked(r).map(n => ({ value: n.id, label: `${n.name} (${n.votes ?? 0})` })),
];
const declareOk = (r: FloorRound) => {
    const p = picks[r.id];
    return !p || !p.winner || !p.vice || p.winner !== p.vice;
};

const redeclaring = ref<number | null>(null);

/** Every decided post and vice, "No one elected" where nobody holds it. Follow-up votes settle another post. */
const electedRows = computed(() => (state.value?.rounds ?? [])
    .filter(r => r.status === 'declared' && !r.follow_up_of)
    .flatMap((r) => {
        const name = (id: number | null) => r.nominees.find(n => n.id === id)?.name ?? null;
        const rows = [{ key: `${r.id}-p`, post: r.title, name: name(r.winner_nominee_id) }];
        if (r.vice_title) rows.push({ key: `${r.id}-v`, post: r.vice_title, name: name(r.vice_nominee_id) });
        return rows;
    }));
function startRedeclare(r: FloorRound) {
    picks[r.id] = { winner: r.winner_nominee_id, vice: r.vice_nominee_id };
    redeclaring.value = r.id;
}

async function declareResult(r: FloorRound) {
    const p = picks[r.id] ?? { winner: null, vice: null };
    const name = (id: number | null) => r.nominees.find(n => n.id === id)?.name ?? 'nobody';
    const empty = [!p.winner ? r.title : '', r.vice_title && !p.vice ? r.vice_title : ''].filter(Boolean);
    const ok = await confirm({
        title: r.status === 'declared' ? 'Change the declared result?' : 'Declare the result?',
        message: `${r.title}: ${name(p.winner)}${r.vice_title ? `. ${r.vice_title}: ${name(p.vice)}` : ''}. Members see it on their phones straight away.`
            + (empty.length ? ` Note: nobody will hold ${empty.join(' or ')}.` : ''),
        confirmText: r.status === 'declared' ? 'Change result' : 'Declare',
    });
    if (!ok) return;
    if (await run(() => floorApi.declare(props.eventId, r.id, { winner_nominee_id: p.winner, vice_nominee_id: r.vice_title ? p.vice : null }), r.status === 'declared' ? 'Result changed' : 'Result declared', `declare-${r.id}`)) {
        redeclaring.value = null;
    }
}

const followUpFor = ref<FloorRound | null>(null);
const followUpIds = ref<number[]>([]);
function openFollowUp(r: FloorRound) {
    // Pre-tick the tied people, if any.
    const list = ranked(r);
    const v = list.map(n => n.votes ?? 0);
    let tied: number[] = [];
    if (v.length >= 2 && v[0] === v[1]) tied = list.filter(n => (n.votes ?? 0) === v[0]).map(n => n.id);
    else if (v.length >= 3 && v[1] === v[2]) tied = list.slice(1).filter(n => (n.votes ?? 0) === v[1]).map(n => n.id);
    followUpIds.value = tied.slice(0, 3);
    followUpFor.value = r;
}
async function createFollowUp() {
    const r = followUpFor.value;
    if (!r) return;
    if (await run(() => floorApi.followUp(props.eventId, r.id, followUpIds.value), 'Follow-up vote added to the list. Start it when ready.', 'followup')) {
        followUpFor.value = null;
    }
}

// ---- Posts
const newPost = reactive({ title: '', vice: '' });
async function addPost() {
    if (await run(() => floorApi.addRound(props.eventId, { title: newPost.title.trim(), vice_title: newPost.vice.trim() || null }), 'Post added', 'add')) {
        newPost.title = '';
        newPost.vice = '';
    }
}

const postDialog = ref<FloorRound | null>(null);
const postEdit = reactive({ title: '', vice: '' });
function openPostDialog(r: FloorRound) {
    postEdit.title = r.title;
    postEdit.vice = r.vice_title ?? '';
    postDialog.value = r;
}
async function savePost() {
    const r = postDialog.value;
    if (!r) return;
    if (await run(() => floorApi.updateRound(props.eventId, r.id, { title: postEdit.title.trim(), vice_title: postEdit.vice.trim() || null }), 'Post renamed', 'rename')) {
        postDialog.value = null;
    }
}

async function removePost(r: FloorRound) {
    const ok = await confirm({ title: `Remove “${r.title}”?`, message: 'It hasn’t been voted on, so nothing else is lost.', confirmText: 'Remove', danger: true });
    if (ok) await run(() => floorApi.removeRound(props.eventId, r.id), 'Post removed', `remove-${r.id}`);
}

async function toggleLive(e: Event) {
    const box = e.target as HTMLInputElement;
    const on = !state.value?.event.floor_live_counts;
    if (on && current.value) {
        const ok = await confirm({
            title: 'Show live counts now?',
            message: `Everyone will see the votes for ${current.value.title} straight away, while voting is still open.`,
            confirmText: 'Show live counts',
        });
        if (!ok) { box.checked = !on; return; } // puts the switch back
    }
    const done = await run(() => floorApi.settings(props.eventId, on), on ? 'Live counts on: everyone sees the votes as they come in' : 'Live counts off: votes show once each vote closes', 'live');
    if (!done) box.checked = !on;
}

async function endMeeting() {
    const ok = await confirm({
        title: 'End voting?',
        message: 'No more votes can be taken. Members’ phones show the final results. You can reopen voting later from here.',
        confirmText: 'End voting',
        danger: true,
    });
    if (ok) await run(() => floorApi.end(props.eventId), 'Voting ended', 'end');
}

defineExpose({ load });
</script>

<style scoped>
.meeting-bar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .75rem; padding: .85rem 1rem; }
.live-card { padding: 1.4rem; border: 2px solid var(--success); }
.countdown { padding: .4rem 1rem; border-radius: 14px; background: var(--warning-50); }
.nominee-chip { padding: .45rem .9rem; border-radius: 999px; background: var(--surface-2); border: 1px solid var(--line); font-weight: 600; color: var(--ink); }
.round { overflow: hidden; }
.round.is-voting { border-color: var(--success); }
.round-head { display: flex; align-items: center; gap: .85rem; padding: 1rem 1.1rem; }
.round-body { padding: 0 1.1rem 1.1rem 1.1rem; }
.round-no { width: 32px; height: 32px; flex-shrink: 0; border-radius: 10px; display: grid; place-items: center; background: var(--brand-50); color: var(--brand-700); font-weight: 800; }
.tally-row { display: flex; align-items: center; gap: .75rem; }
.place { width: 26px; height: 26px; flex-shrink: 0; border-radius: 8px; display: grid; place-items: center; background: var(--surface-2); font-weight: 800; font-size: .85rem; }
.noms { padding: .8rem .9rem; border-radius: 14px; border: 1px dashed var(--line-strong, var(--line)); }
.nom-row { display: flex; align-items: center; gap: .6rem; padding: .3rem 0; border-bottom: 1px solid var(--line); }
.nom-row:last-child { border-bottom: 0; }
.declare { padding: .9rem; border-radius: 14px; background: var(--surface-2); }
.check-row { display: flex; align-items: center; gap: .6rem; padding: .6rem .75rem; border: 1px solid var(--line); border-radius: 12px; cursor: pointer; }
.elected { position: sticky; top: 1rem; }
</style>
