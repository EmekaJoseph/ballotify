<template>
    <div>
        <!-- Loading -->
        <div v-if="!state && !error" class="card-b pad">
            <div class="skeleton mb-3" style="width: 30%"></div>
            <div class="skeleton mb-2" style="height: 30px; width: 70%"></div>
            <div class="skeleton" style="height: 54px"></div>
        </div>

        <!-- Not found / can't load -->
        <div v-else-if="!state" class="card-b text-center px-4 py-5">
            <div class="icon-tile lg mx-auto mb-3"><i class="bi" :class="notFound ? 'bi-shield-x' : 'bi-wifi-off'"></i></div>
            <h1 class="h4 fw-800 mb-2">{{ notFound ? 'Election not found' : 'Can’t load the election' }}</h1>
            <p class="text-muted mx-auto mb-3" style="max-width: 420px">{{ notFound ? 'Check the link with the organisers.' : 'Check your connection and try again.' }}</p>
            <button v-if="!notFound" class="btn btn-ghost" @click="load"><i class="bi bi-arrow-clockwise"></i> Try again</button>
        </div>

        <template v-else>
            <!-- Header -->
            <div class="intro card-b overflow-hidden mb-3">
                <div class="intro-band">
                    <img v-if="state.event.brand_logo_url" :src="state.event.brand_logo_url" alt="" class="brand-logo mb-3" />
                    <span v-if="state.phase === 'open'" class="pill pill-active pill-live"><span class="dot"></span>Voting in progress</span>
                    <span v-else-if="state.phase === 'ended'" class="pill pill-done"><i class="bi bi-check2-circle"></i> Voting ended</span>
                    <span v-else class="pill pill-done"><i class="bi bi-clock"></i> Not started</span>
                    <h1 class="h3 fw-800 text-white mt-3 mb-1 text-break">{{ state.event.name }}</h1>
                    <p v-if="state.event.description" class="intro-text mb-0" style="white-space: pre-line">{{ state.event.description }}</p>
                </div>
            </div>

            <!-- Not started -->
            <div v-if="state.phase === 'not_started'" class="card-b pad text-center">
                <p class="mb-0 text-muted">Voting opens at the meeting, from <b class="text-ink">{{ formatDate(state.event.starts_at, true) }}</b>. Keep this link.</p>
            </div>

            <!-- Enter code -->
            <form v-else-if="state.phase === 'open' && !code" class="card-b pad" novalidate @submit.prevent="checkCode()">
                <label for="code" class="h5 fw-800 d-block mb-1">Enter your voting code</label>
                <p class="text-muted small mb-3">From the organisers. You enter it once: every vote at this meeting then appears here.</p>
                <input id="code" v-model="codeInput" class="form-control code-input mono" :class="{ 'is-invalid': codeError }"
                    placeholder="XXXXXXXX" maxlength="64" autocomplete="one-time-code" autocapitalize="characters" spellcheck="false"
                    :disabled="checking" @input="codeError = ''" />
                <div v-if="codeError" class="field-error d-flex gap-1 align-items-start"><i class="bi bi-exclamation-circle"></i>{{ codeError }}</div>
                <button type="submit" class="btn btn-primary btn-lg w-100 mt-3" :disabled="checking || codeInput.trim().length < 4">
                    <span v-if="checking" class="spinner-border spinner-border-sm"></span> {{ checking ? 'Checking…' : 'Continue' }} <i v-if="!checking" class="bi bi-arrow-right"></i>
                </button>
                <p class="small text-muted text-center mt-3 mb-0"><i class="bi bi-incognito"></i> Your votes are secret: nobody can see who you voted for, not even the organisers.</p>
            </form>

            <template v-else-if="state.phase === 'open'">
                <!-- Who is voting -->
                <div class="voter-bar card-b mb-3">
                    <span class="icon-tile" style="width: 34px; height: 34px; font-size: 1rem"><i class="bi bi-person"></i></span>
                    <div class="min-w-0 flex-grow-1">
                        <div class="small text-muted lh-sm">Voting as</div>
                        <div class="fw-bold text-ink truncate">{{ voterName || 'Member' }} <span class="mono small text-muted">{{ masked }}</span></div>
                    </div>
                    <button class="btn btn-link btn-sm text-muted p-0 flex-shrink-0" @click="switchCode">Use a different code</button>
                </div>

                <!-- Nominations open -->
                <div v-for="p in nominatingNow" :key="`nom-${p.id}`" class="card-b nominate mb-3">
                    <template v-if="!nominatedIn(p.id)">
                        <div class="small-caps mb-1"><i class="bi bi-megaphone"></i> Nominations open</div>
                        <h2 class="h5 fw-800 mb-1 text-break">Nominate someone for {{ p.title }}</h2>
                        <p class="small text-muted mb-3">One name per member. The organisers choose who goes on the ballot.</p>
                        <form class="d-flex flex-column flex-sm-row gap-2" @submit.prevent="nominate(p.id)">
                            <input v-model="nomName[p.id]" type="text" class="form-control" maxlength="120" placeholder="Full name" :aria-label="`Nominee for ${p.title}`" />
                            <button type="submit" class="btn btn-primary flex-shrink-0" :disabled="nominating === p.id || (nomName[p.id] ?? '').trim().length < 2">
                                <span v-if="nominating === p.id" class="spinner-border spinner-border-sm"></span> Nominate
                            </button>
                        </form>
                        <div v-if="nomError[p.id]" class="small text-danger mt-2">{{ nomError[p.id] }}</div>
                    </template>
                    <div v-else class="small d-flex gap-2 align-items-center">
                        <i class="bi bi-check2-circle text-success"></i><span>Your nomination for <b>{{ p.title }}</b> is in. The organisers choose who goes on the ballot.</span>
                    </div>
                </div>

                <!-- The open vote -->
                <div v-if="round && !votedIn(round.id)" class="card-b ballot mb-3">
                    <div class="d-flex justify-content-between align-items-start gap-2 mb-1">
                        <div class="small-caps">Vote now</div>
                        <span v-if="round.closes_at" class="mono fw-800" :class="secondsLeft <= 30 ? 'text-danger' : 'text-ink'"><i class="bi bi-hourglass-split"></i> {{ formatClock(secondsLeft) }}</span>
                    </div>
                    <h2 class="h4 fw-800 mb-1 text-break">{{ round.title }}</h2>
                    <p class="small text-muted mb-3">
                        {{ round.vice_title ? `Choose one. The most votes becomes ${round.title}; second becomes ${round.vice_title}.` : 'Choose one.' }}
                    </p>
                    <div class="d-grid gap-2 mb-3" role="radiogroup" :aria-label="round.title">
                        <label v-for="n in shuffled" :key="n.id" class="choice" :class="{ on: choice === n.id }">
                            <input v-model="choice" type="radio" class="form-check-input" :name="`round-${round.id}`" :value="n.id" />
                            <span class="fw-semibold text-ink text-break">{{ n.name }}</span>
                        </label>
                    </div>
                    <div v-if="voteError" class="alert alert-danger border-0 rounded-4 small mb-3">{{ voteError }}</div>
                    <button class="btn btn-primary btn-lg w-100" :disabled="!choice || voting" @click="castVote">
                        <span v-if="voting" class="spinner-border spinner-border-sm"></span>
                        {{ voting ? 'Sending…' : choice ? `Vote for ${nameOf(choice)}` : 'Choose a nominee' }}
                    </button>
                </div>

                <!-- Live counts (when the organisers turned them on) -->
                <div v-if="round && liveCounts" class="card-b pad mb-3">
                    <div class="d-flex justify-content-between align-items-center gap-2 mb-2">
                        <div class="small-caps"><span class="live-dot"></span> Live count · {{ round.title }}</div>
                        <span class="small text-muted">{{ formatNumber(round.ballots ?? 0) }} voted</span>
                    </div>
                    <div class="d-grid gap-2">
                        <div v-for="n in liveRanked" :key="n.id">
                            <div class="d-flex justify-content-between gap-2 small">
                                <span class="fw-semibold text-ink text-break">{{ n.name }}</span>
                                <span class="fw-bold text-ink text-nowrap">{{ n.votes ?? 0 }}</span>
                            </div>
                            <div class="live-bar"><span :style="{ width: percent(n.votes ?? 0, round.ballots ?? 0) + '%' }"></span></div>
                        </div>
                    </div>
                    <p class="small text-muted mt-2 mb-0">Not final until voting closes.</p>
                </div>

                <!-- Voted / waiting -->
                <div v-else class="card-b pad text-center mb-3 waiting">
                    <template v-if="round">
                        <div class="icon-tile lg green mx-auto mb-3"><i class="bi bi-check2-circle"></i></div>
                        <h2 class="h5 fw-800 mb-1">Your vote for {{ round.title }} is counted</h2>
                        <p class="text-muted small mb-0">{{ liveCounts ? 'Live counts are below.' : 'The result shows here when voting closes.' }} Keep this page open.</p>
                    </template>
                    <template v-else>
                        <div class="spinner-grow text-brand mb-3" role="status" aria-hidden="true"></div>
                        <h2 class="h5 fw-800 mb-1">{{ nominatingNow.length ? 'Voting hasn’t started yet' : 'Waiting for the next vote' }}</h2>
                        <p class="text-muted small mb-0">Keep this page open. The ballot appears here by itself when the organisers start the next vote.</p>
                    </template>
                </div>
            </template>

            <!-- Ended -->
            <div v-else-if="state.phase === 'ended'" class="card-b pad text-center mb-3">
                <p class="mb-0 text-muted">Voting has ended. Thank you for voting. The results are below.</p>
            </div>

            <!-- Waiting for the result -->
            <div v-for="a in state.awaiting" :key="a.id" class="card-b pad mb-3 small d-flex gap-2 align-items-center">
                <i class="bi bi-hourglass-split text-warning"></i>
                <span>Voting for <b>{{ a.title }}</b> has closed. The organisers will announce the result shortly.</span>
            </div>

            <!-- Results so far -->
            <template v-if="state.declared.length">
                <h2 class="h6 fw-800 mt-4 mb-3">Results</h2>
                <div class="d-grid gap-3">
                    <div v-for="r in [...state.declared].reverse()" :key="r.id" class="card-b pad">
                        <div class="d-flex flex-wrap gap-2 mb-3">
                            <div class="elected-tile">
                                <div class="small-caps">{{ r.title }}</div>
                                <div class="fw-800 text-ink text-break">{{ r.winner || 'Not filled' }}</div>
                            </div>
                            <div v-if="r.vice_title" class="elected-tile">
                                <div class="small-caps">{{ r.vice_title }}</div>
                                <div class="fw-800 text-ink text-break">{{ r.vice || 'Not filled' }}</div>
                            </div>
                        </div>
                        <div class="d-grid gap-2">
                            <div v-for="n in r.nominees" :key="n.name">
                                <div class="d-flex justify-content-between small">
                                    <span class="text-ink text-break">{{ n.name }}</span>
                                    <span class="fw-bold text-ink text-nowrap">{{ n.votes }} vote{{ n.votes === 1 ? '' : 's' }}</span>
                                </div>
                                <div class="bar slim mt-1"><span :style="{ width: percent(n.votes, r.ballots) + '%' }"></span></div>
                            </div>
                        </div>
                        <div class="small text-muted mt-2">{{ r.ballots }} ballot{{ r.ballots === 1 ? '' : 's' }}</div>
                    </div>
                </div>
            </template>
        </template>
    </div>
</template>

<script setup lang="ts">
import { floorPublicApi } from '~/api/endpoints/floor';
import type { FloorPublicState } from '~/types';

definePageMeta({ layout: 'ballot' });
useBallotModeFor('codes');

const route = useRoute();
const token = String(route.params.token ?? '');
// The code stays for this tab only (a shared phone: "Use a different code").
const STORE_KEY = `floor-code:${token}`;

const { state, error, load, secondsUntil } = useFloorLive<FloorPublicState>({
    fetch: async () => (await floorPublicApi.state(token)).data,
    eventId: (): number | undefined => (state.value as FloorPublicState | null)?.event.id,
    pollMs: 5000,
    pollConnectedMs: 30000,
    // Live counts during a vote: check every 5 seconds even when connected.
    fastWhen: (): boolean => !!(state.value as FloorPublicState | null)?.event.live_counts && !!(state.value as FloorPublicState | null)?.current_round,
});
const liveCounts = computed(() => !!state.value?.event.live_counts);
const liveRanked = computed(() => [...(state.value?.current_round?.nominees ?? [])].sort((a, b) => (b.votes ?? 0) - (a.votes ?? 0)));
const notFound = computed(() => apiStatus(error.value) === 404);
useHead({ title: computed(() => `Vote · ${state.value?.event.name ?? 'E-voting'}`) });

const round = computed(() => state.value?.current_round ?? null);
const secondsLeft = computed(() => secondsUntil(round.value?.closes_at));

// ---- The member's code
const code = ref('');
const codeInput = ref('');
const codeError = ref('');
const checking = ref(false);
const voterName = ref<string | null>(null);
const voted = ref<Set<number>>(new Set());
const masked = computed(() => (code.value.length > 4 ? '••••' + code.value.slice(-4) : code.value));
const votedIn = (id: number) => voted.value.has(id);
const nominated = ref<Set<number>>(new Set());
const nominatedIn = (id: number) => nominated.value.has(id);

async function checkCode(raw?: string) {
    const value = (raw ?? codeInput.value).trim().toUpperCase();
    if (value.length < 4) return;
    checking.value = true;
    codeError.value = '';
    try {
        const { data } = await retryWhenBusy(() => floorPublicApi.checkCode(token, value), () => { codeError.value = 'Busy, trying again…'; });
        codeError.value = '';
        code.value = value;
        voterName.value = data.name?.trim() || null;
        voted.value = new Set(data.voted_round_ids);
        nominated.value = new Set(data.nominated_round_ids ?? []);
        try { sessionStorage.setItem(STORE_KEY, value); } catch { /* private mode */ }
    } catch (e) {
        if (raw) { switchCode(); return; } // a saved code that no longer works
        const status = apiStatus(e);
        codeError.value = status === 422 ? 'That code isn’t right. Check it and try again.' : apiErrorMessage(e);
    } finally {
        checking.value = false;
    }
}

function switchCode() {
    code.value = '';
    codeInput.value = '';
    voterName.value = null;
    voted.value = new Set();
    nominated.value = new Set();
    choice.value = null;
    try { sessionStorage.removeItem(STORE_KEY); } catch { /* ignore */ }
}

onMounted(() => {
    let saved = '';
    try { saved = sessionStorage.getItem(STORE_KEY) ?? ''; } catch { /* ignore */ }
    if (saved) { codeInput.value = saved; checkCode(saved); }
});

// ---- Nominations
const nominatingNow = computed(() => state.value?.nominating ?? []);
const nomName = reactive<Record<number, string>>({});
const nomError = reactive<Record<number, string>>({});
const nominating = ref<number | null>(null);
async function nominate(roundId: number) {
    const name = (nomName[roundId] ?? '').trim();
    if (name.length < 2) return;
    nominating.value = roundId;
    nomError[roundId] = '';
    try {
        await retryWhenBusy(() => floorPublicApi.nominate(token, { code: code.value, round_id: roundId, name }));
        nominated.value = new Set([...nominated.value, roundId]);
        nomName[roundId] = '';
    } catch (e) {
        const message = apiErrorMessage(e);
        if (apiStatus(e) === 409 && /already nominated/i.test(message)) nominated.value = new Set([...nominated.value, roundId]);
        else { nomError[roundId] = message; if (apiStatus(e) === 409) load(); }
    } finally {
        nominating.value = null;
    }
}

// ---- Voting
const choice = ref<number | null>(null);
const voting = ref(false);
const voteError = ref('');
watch(() => round.value?.id, () => { choice.value = null; voteError.value = ''; });

/** Nominees in a random order on each phone (fixed for the round), so being first gives no advantage. */
const shuffled = computed(() => {
    const list = [...(round.value?.nominees ?? [])];
    let seed = (round.value?.id ?? 1) * 9301 + (code.value.split('').reduce((a, c) => a + c.charCodeAt(0), 0));
    for (let i = list.length - 1; i > 0; i--) {
        seed = (seed * 9301 + 49297) % 233280;
        const j = Math.floor((seed / 233280) * (i + 1));
        [list[i], list[j]] = [list[j]!, list[i]!];
    }
    return list;
});
const nameOf = (id: number) => round.value?.nominees.find(n => n.id === id)?.name ?? '';

async function castVote() {
    const r = round.value;
    if (!r || !choice.value) return;
    voting.value = true;
    voteError.value = '';
    try {
        await retryWhenBusy(() => floorPublicApi.vote(token, { code: code.value, round_id: r.id, nominee_id: choice.value! }), () => { voteError.value = 'Busy, trying again…'; });
        voteError.value = '';
        voted.value = new Set([...voted.value, r.id]);
        window.scrollTo({ top: 0, behavior: 'smooth' });
    } catch (e) {
        const status = apiStatus(e);
        const message = apiErrorMessage(e);
        if (status === 409 && /already voted/i.test(message)) {
            voted.value = new Set([...voted.value, r.id]);
        } else if (status === 409 || status === 403) {
            voteError.value = message;
            load();
        } else if (status === 422 && /code/i.test(message)) {
            switchCode();
            codeError.value = 'Your code is no longer valid. Ask the organisers.';
        } else {
            voteError.value = message;
        }
    } finally {
        voting.value = false;
    }
}
</script>

<style scoped>
.voter-bar { display: flex; align-items: center; gap: .75rem; padding: .7rem 1rem; }
.brand-logo { display: block; max-height: 48px; max-width: 180px; object-fit: contain; border-radius: 8px; background: rgba(255, 255, 255, .92); padding: 4px 8px; }
.intro-band { padding: 1.5rem 1.5rem; background: var(--night); }
.intro-band .pill-active { background: rgba(74, 222, 128, .15); color: #86efac; }
.pill-done { background: rgba(255, 255, 255, .12); color: rgba(255, 255, 255, .85); }
.intro-text { color: rgba(255, 255, 255, .75); }
.code-input { font-size: clamp(1.4rem, 6vw, 1.9rem); font-weight: 700; text-align: center; letter-spacing: .25em; text-transform: uppercase; padding: 1rem; border-radius: 16px; border-width: 2px; }
.code-input::placeholder { letter-spacing: .25em; color: var(--line-strong); }
.nominate { padding: 1.2rem 1.3rem; border: 1.5px dashed var(--brand-500); }
.live-dot { display: inline-block; width: 8px; height: 8px; border-radius: 50%; background: var(--success); margin-right: .3rem; animation: pulse-dot 1.6s infinite; }
.live-bar { height: 8px; border-radius: 999px; background: var(--surface-2); overflow: hidden; margin-top: .25rem; }
.live-bar > span { display: block; height: 100%; background: var(--brand-500); border-radius: 999px; transition: width .6s; }
.ballot { padding: 1.4rem; border: 2px solid var(--brand-500); }
.choice { display: flex; align-items: center; gap: .8rem; padding: 1rem 1.1rem; border: 1.5px solid var(--line); border-radius: 14px; cursor: pointer; transition: border-color .15s, background-color .15s; }
.choice .form-check-input { width: 1.3rem; height: 1.3rem; margin: 0; flex-shrink: 0; }
.choice.on { border-color: var(--brand-500); background: var(--brand-50); }
.elected-tile { flex: 1 1 160px; padding: .75rem .9rem; border-radius: 14px; background: var(--brand-50); }
.waiting .spinner-grow { width: 2.2rem; height: 2.2rem; opacity: .5; }
</style>
