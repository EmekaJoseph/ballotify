<template>
    <div class="screen">
        <div v-if="!state" class="center">
            <div v-if="error" class="text-center">
                <p class="fs-4">{{ apiStatus(error) === 404 ? 'Election not found.' : 'Can’t load the election.' }}</p>
                <button class="btn btn-light" @click="load">Try again</button>
            </div>
            <div v-else class="spinner-border text-light" role="status"></div>
        </div>

        <template v-else>
            <header class="top">
                <div class="d-flex align-items-center gap-3 min-w-0">
                    <img v-if="state.event.brand_logo_url" :src="state.event.brand_logo_url" alt="" class="logo" />
                    <div class="fw-800 truncate event-name">{{ state.event.name }}</div>
                </div>
                <div class="d-flex align-items-center gap-3">
                    <button class="btn btn-sm btn-outline-light" :title="full ? 'Leave full screen' : 'Full screen'" @click="toggleFull">
                        <i class="bi" :class="full ? 'bi-fullscreen-exit' : 'bi-arrows-fullscreen'"></i>
                    </button>
                </div>
            </header>

            <main class="stage">
                <!-- Voting now -->
                <template v-if="live">
                    <div class="label"><span class="dot"></span> Voting now</div>
                    <h1 class="post">{{ live.title }}</h1>
                    <p v-if="live.vice_title" class="sub">2nd place becomes {{ live.vice_title }}</p>
                    <div v-if="state.event.floor_live_counts" class="tally my-4">
                        <div v-for="n in [...live.nominees].sort((a, b) => (b.votes ?? 0) - (a.votes ?? 0))" :key="n.id" class="row-t">
                            <span class="n">{{ n.name }}</span>
                            <span class="bar-t"><span :style="{ width: percent(n.votes ?? 0, live.ballots) + '%' }"></span></span>
                            <span class="v">{{ n.votes ?? 0 }}</span>
                        </div>
                    </div>
                    <div v-else class="names">
                        <div v-for="n in live.nominees" :key="n.id" class="name">{{ n.name }}</div>
                    </div>
                    <div class="meter">
                        <div class="count"><b>{{ formatNumber(live.ballots) }}</b> of {{ formatNumber(state.voters_total) }} have voted</div>
                        <div class="track"><span :style="{ width: percent(live.ballots, state.voters_total) + '%' }"></span></div>
                    </div>
                    <div v-if="live.closes_at" class="clock">{{ formatClock(secondsUntil(live.closes_at)) }}</div>
                </template>

                <!-- The latest result -->
                <template v-else-if="latest">
                    <div class="label muted">{{ latest.status === 'declared' ? 'Result' : 'Voting closed: the organisers will decide the result' }}</div>
                    <h1 class="post">{{ latest.title }}</h1>
                    <div v-if="latest.status === 'declared'" class="winners">
                        <div class="winner">
                            <div class="role">{{ latest.title }}</div>
                            <div class="who">{{ nameOf(latest, latest.winner_nominee_id) || 'Not filled' }}</div>
                        </div>
                        <div v-if="latest.vice_title" class="winner vice">
                            <div class="role">{{ latest.vice_title }}</div>
                            <div class="who">{{ nameOf(latest, latest.vice_nominee_id) || 'Not filled' }}</div>
                        </div>
                    </div>
                    <div class="tally">
                        <div v-for="n in ranked(latest)" :key="n.id" class="row-t">
                            <span class="n">{{ n.name }}</span>
                            <span class="bar-t"><span :style="{ width: percent(n.votes ?? 0, latest.ballots) + '%' }"></span></span>
                            <span class="v">{{ n.votes ?? 0 }}</span>
                        </div>
                    </div>
                </template>

                <template v-else>
                    <h1 class="post">{{ state.phase === 'ended' ? 'Voting has ended' : 'Waiting for the first vote' }}</h1>
                </template>
            </main>

            <footer class="bottom">
                <div class="join">
                    <img v-if="qr" :src="qr" alt="" class="qr" />
                    <div>
                        <div class="small-caps-l">Vote on your phone</div>
                        <div class="url">{{ shortUrl }}</div>
                        <div class="hint">Enter your code once and keep the page open.</div>
                    </div>
                </div>
                <div v-if="state.elected.length" class="elected">
                    <div class="small-caps-l mb-1">Elected</div>
                    <div v-for="p in state.elected.slice(-6)" :key="p.post + p.name" class="e"><span>{{ p.post }}</span><b>{{ p.name }}</b></div>
                </div>
            </footer>
        </template>
    </div>
</template>

<script setup lang="ts">
import QRCode from 'qrcode';
import { floorApi } from '~/api/endpoints/floor';
import type { FloorRound, FloorState } from '~/types';

// Opened by the organiser on the projector laptop (signed in): shows counts only once voting closes.
definePageMeta({ layout: false, middleware: ['auth'] });

const route = useRoute();
const eventId = Number(route.params.id);

const { state, error, load, secondsUntil } = useFloorLive<FloorState>({
    fetch: async () => (await floorApi.state(eventId)).data,
    eventId: () => eventId,
    organiser: true,
    pollMs: 3000,
    pollConnectedMs: 15000,
});
useHead({ title: computed(() => `${state.value?.event.name ?? 'Floor election'} · Screen`) });

const live = computed(() => state.value?.rounds.find(r => r.status === 'voting') ?? null);
/** The most recently closed or declared post. */
const latest = computed(() => {
    const done = (state.value?.rounds ?? []).filter(r => r.status === 'closed' || r.status === 'declared');
    return done.sort((a, b) => new Date(b.declared_at ?? b.voting_closed_at ?? 0).getTime() - new Date(a.declared_at ?? a.voting_closed_at ?? 0).getTime())[0] ?? null;
});
const ranked = (r: FloorRound) => [...r.nominees].sort((a, b) => (b.votes ?? 0) - (a.votes ?? 0));
const nameOf = (r: FloorRound, id: number | null) => r.nominees.find(n => n.id === id)?.name ?? '';

const { voteUrl } = useEventLinks(() => state.value?.event.link_token, () => 'floor');
const shortUrl = computed(() => voteUrl.value.replace(/^https?:\/\//, ''));
const qr = ref('');
watchEffect(async () => {
    if (voteUrl.value) qr.value = await QRCode.toDataURL(voteUrl.value, { width: 360, margin: 1, color: { dark: '#0a1222', light: '#ffffff' } });
});

const full = ref(false);
function toggleFull() {
    if (document.fullscreenElement) document.exitFullscreen();
    else document.documentElement.requestFullscreen?.();
}
function onFull() { full.value = !!document.fullscreenElement; }
onMounted(() => document.addEventListener('fullscreenchange', onFull));
onBeforeUnmount(() => document.removeEventListener('fullscreenchange', onFull));
</script>

<style scoped>
.screen { min-height: 100vh; background: var(--night, #0a1222); color: #fff; display: flex; flex-direction: column; }
.center { flex: 1; display: grid; place-items: center; }
.top { display: flex; justify-content: space-between; align-items: center; gap: 1rem; padding: 1.2rem 2.5rem; border-bottom: 1px solid rgba(255, 255, 255, .1); }
.logo { height: 48px; max-width: 160px; object-fit: contain; background: rgba(255, 255, 255, .92); border-radius: 8px; padding: 4px 8px; }
.event-name { font-size: 1.4rem; }
.stage { flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: center; text-align: center; padding: 2rem 2.5rem; }
.label { display: inline-flex; align-items: center; gap: .6rem; font-size: 1.2rem; font-weight: 700; letter-spacing: .12em; text-transform: uppercase; color: #86efac; }
.label.muted { color: rgba(255, 255, 255, .6); }
.label .dot { width: 12px; height: 12px; border-radius: 50%; background: #4ade80; animation: pulse-dot 1.6s infinite; }
.post { font-size: clamp(2.5rem, 6vw, 5rem); font-weight: 800; margin: .6rem 0 .3rem; line-height: 1.05; }
.sub { font-size: 1.4rem; color: rgba(255, 255, 255, .65); margin-bottom: 0; }
.names { display: flex; flex-wrap: wrap; justify-content: center; gap: 1.2rem; margin: 2.5rem 0; }
.name { font-size: clamp(1.6rem, 3vw, 2.6rem); font-weight: 700; padding: 1rem 2rem; border-radius: 20px; background: rgba(255, 255, 255, .08); border: 1px solid rgba(255, 255, 255, .15); }
.meter { width: min(760px, 100%); }
.count { font-size: 1.6rem; margin-bottom: .6rem; color: rgba(255, 255, 255, .8); }
.count b { color: #fff; font-size: 2.2rem; }
.track, .bar-t { display: block; height: 16px; border-radius: 999px; background: rgba(255, 255, 255, .12); overflow: hidden; }
.track > span, .bar-t > span { display: block; height: 100%; background: var(--brand-500, #14b8a6); border-radius: 999px; transition: width .6s; }
.clock { margin-top: 1.6rem; font-size: clamp(2.5rem, 5vw, 4rem); font-weight: 800; font-variant-numeric: tabular-nums; }
.winners { display: flex; flex-wrap: wrap; justify-content: center; gap: 1.5rem; margin: 2rem 0; }
.winner { min-width: 280px; padding: 1.4rem 2rem; border-radius: 22px; background: rgba(20, 184, 166, .18); border: 1px solid rgba(20, 184, 166, .5); }
.winner.vice { background: rgba(255, 255, 255, .07); border-color: rgba(255, 255, 255, .2); }
.role { font-size: 1rem; letter-spacing: .1em; text-transform: uppercase; color: rgba(255, 255, 255, .65); }
.who { font-size: clamp(1.8rem, 3.5vw, 3rem); font-weight: 800; }
.tally { width: min(820px, 100%); display: grid; gap: 1rem; }
.row-t { display: grid; grid-template-columns: minmax(0, 1.2fr) 2fr auto; align-items: center; gap: 1rem; font-size: 1.5rem; text-align: left; }
.row-t .n { font-weight: 700; overflow-wrap: anywhere; }
.row-t .v { font-weight: 800; min-width: 3ch; text-align: right; }
.bottom { display: flex; justify-content: space-between; align-items: flex-end; gap: 2rem; padding: 1.2rem 2.5rem 1.6rem; border-top: 1px solid rgba(255, 255, 255, .1); }
.join { display: flex; align-items: center; gap: 1.2rem; }
.qr { width: 120px; height: 120px; border-radius: 12px; background: #fff; padding: 6px; }
.small-caps-l { font-size: .8rem; letter-spacing: .12em; text-transform: uppercase; color: rgba(255, 255, 255, .55); font-weight: 700; }
.url { font-size: 1.5rem; font-weight: 800; overflow-wrap: anywhere; }
.hint { color: rgba(255, 255, 255, .6); }
.elected { min-width: 260px; }
.elected .e { display: flex; justify-content: space-between; gap: 1rem; font-size: 1.05rem; padding: .15rem 0; }
.elected .e span { color: rgba(255, 255, 255, .6); }
@media (max-width: 767.98px) { .bottom { flex-direction: column; align-items: stretch; } .top, .stage, .bottom { padding-left: 1.2rem; padding-right: 1.2rem; } }
</style>
