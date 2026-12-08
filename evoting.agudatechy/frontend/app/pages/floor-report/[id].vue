<template>
    <div class="report-page">
        <div class="toolbar no-print">
            <NuxtLink :to="`/dashboard/floor/${eventId}`" class="tb-btn"><i class="bi bi-arrow-left"></i> Back to voting</NuxtLink>
            <div class="d-flex gap-2">
                <button class="tb-btn" :disabled="!state" @click="downloadCsv"><i class="bi bi-download"></i> CSV</button>
                <button class="tb-btn primary" :disabled="!state" @click="print"><i class="bi bi-printer"></i> Print / PDF</button>
            </div>
        </div>

        <div v-if="!state" class="sheet text-center text-muted">
            <p v-if="error">{{ apiErrorMessage(error) }}</p>
            <div v-else class="spinner-border" role="status"></div>
        </div>

        <article v-else class="sheet">
            <header class="d-flex justify-content-between align-items-start gap-3 mb-4">
                <div>
                    <div class="kicker">Floor election report</div>
                    <h1 class="h3 fw-800 mb-1">{{ state.event.name }}</h1>
                    <div class="text-muted small">
                        {{ state.phase === 'ended' ? `Voting ended ${formatDate(state.event.ends_at, true)}` : 'Voting in progress' }}
                        · {{ formatNumber(state.voters_total) }} member codes · printed {{ formatDate(new Date().toISOString(), true) }}
                    </div>
                </div>
                <img v-if="state.event.brand_logo_url" :src="state.event.brand_logo_url" alt="" class="logo" />
            </header>

            <h2 class="h6 fw-800 mb-2">Officers elected</h2>
            <table class="tbl mb-4">
                <thead><tr><th>Post</th><th>Elected</th></tr></thead>
                <tbody>
                    <tr v-for="p in state.elected" :key="p.post + p.name"><td>{{ p.post }}</td><td class="fw-bold">{{ p.name }}</td></tr>
                    <tr v-if="!state.elected.length"><td colspan="2" class="text-muted">No results declared.</td></tr>
                </tbody>
            </table>

            <h2 class="h6 fw-800 mb-2">Every vote</h2>
            <section v-for="r in state.rounds" :key="r.id" class="round">
                <div class="d-flex justify-content-between gap-3 flex-wrap">
                    <div class="fw-800">{{ r.position }}. {{ r.title }}<span v-if="r.vice_title" class="fw-normal text-muted"> with {{ r.vice_title }}</span></div>
                    <div class="small text-muted">{{ STATUS[r.status] }}</div>
                </div>
                <div v-if="r.follow_up_of" class="small text-muted">Follow-up vote for “{{ titleOf(r.follow_up_of) }}”</div>
                <table v-if="r.status !== 'draft'" class="tbl mt-2">
                    <thead><tr><th>Nominee</th><th class="num">Votes</th><th class="num">Share</th><th>Outcome</th></tr></thead>
                    <tbody>
                        <tr v-for="n in ranked(r)" :key="n.id">
                            <td>{{ n.name }}</td>
                            <td class="num">{{ n.votes ?? '—' }}</td>
                            <td class="num">{{ n.votes === null ? '—' : percent(n.votes, r.ballots) + '%' }}</td>
                            <td>{{ outcome(r, n.id) }}</td>
                        </tr>
                    </tbody>
                </table>
                <div v-if="r.status !== 'draft'" class="small text-muted mt-1">
                    {{ formatNumber(r.ballots) }} ballots · opened {{ formatDate(r.voting_opened_at, true) }}<template v-if="r.voting_closed_at"> · closed {{ formatDate(r.voting_closed_at, true) }}</template><template v-if="r.declared_at"> · declared {{ formatDate(r.declared_at, true) }}</template>
                </div>
                <div v-else class="small text-muted mt-1">Not voted on{{ r.nominees.length ? ` (nominees: ${r.nominees.map(n => n.name).join(', ')})` : '' }}.</div>
            </section>

            <p class="small text-muted mt-4 mb-0">
                Secret ballot: each code could vote once per post, and nothing records who voted for whom.
                Every step (nominees, opening, closing, declaring) is in the event’s activity log.
            </p>
        </article>
    </div>
</template>

<script setup lang="ts">
import { floorApi } from '~/api/endpoints/floor';
import type { FloorRound, FloorRoundStatus, FloorState } from '~/types';

definePageMeta({ layout: false, middleware: ['auth'] });

const route = useRoute();
const eventId = Number(route.params.id);
const state = ref<FloorState | null>(null);
const error = ref<unknown>(null);
useHead({ title: computed(() => `${state.value?.event.name ?? 'Floor election'} · Report`) });

onMounted(async () => {
    try { state.value = (await floorApi.state(eventId)).data; } catch (e) { error.value = e; }
});

const STATUS: Record<FloorRoundStatus, string> = { draft: 'Not voted on', voting: 'Voting in progress', closed: 'Closed, needs a decision', declared: 'Declared' };
const ranked = (r: FloorRound) => [...r.nominees].sort((a, b) => (b.votes ?? 0) - (a.votes ?? 0));
const titleOf = (id: number) => state.value?.rounds.find(r => r.id === id)?.title ?? '';
function outcome(r: FloorRound, id: number): string {
    if (r.status !== 'declared') return '';
    if (id === r.winner_nominee_id) return r.title;
    if (id === r.vice_nominee_id) return r.vice_title ?? '';
    return '';
}

function print() { window.print(); }

function downloadCsv() {
    const s = state.value;
    if (!s) return;
    const rows: (string | number)[][] = [['Round', 'Post', 'Vice post', 'Status', 'Nominee', 'Votes', 'Ballots', 'Outcome', 'Closed at']];
    for (const r of s.rounds) {
        for (const n of ranked(r)) {
            rows.push([r.position, r.title, r.vice_title ?? '', STATUS[r.status], n.name, n.votes ?? '', r.ballots, outcome(r, n.id), r.voting_closed_at ? formatDate(r.voting_closed_at, true) : '']);
        }
    }
    const csv = rows.map(row => row.map(v => `"${String(v).replace(/"/g, '""')}"`).join(',')).join('\r\n');
    const url = URL.createObjectURL(new Blob(['﻿' + csv], { type: 'text/csv;charset=utf-8' }));
    const a = document.createElement('a');
    a.href = url;
    a.download = `${slugify(s.event.name)}-floor-election.csv`;
    a.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
}
</script>

<style scoped>
.report-page { min-height: 100vh; background: var(--bg); padding: 1rem; }
.toolbar { max-width: 860px; margin: 0 auto 1rem; display: flex; justify-content: space-between; gap: .5rem; }
.tb-btn { display: inline-flex; align-items: center; gap: .4rem; padding: .5rem .9rem; border-radius: 10px; border: 1px solid var(--line); background: var(--surface); color: var(--ink); font-weight: 600; font-size: .9rem; }
.tb-btn.primary { background: var(--brand-600); border-color: var(--brand-600); color: #fff; }
.sheet { max-width: 860px; margin: 0 auto; background: #fff; border: 1px solid var(--line); border-radius: 16px; padding: 2.2rem; }
.kicker { font-size: .75rem; letter-spacing: .12em; text-transform: uppercase; color: var(--muted); font-weight: 700; }
.logo { max-height: 56px; max-width: 160px; object-fit: contain; }
.tbl { width: 100%; border-collapse: collapse; font-size: .9rem; }
.tbl th, .tbl td { padding: .45rem .6rem; border-bottom: 1px solid var(--line); text-align: left; }
.tbl th { font-size: .75rem; text-transform: uppercase; letter-spacing: .06em; color: var(--muted); }
.tbl .num { text-align: right; font-variant-numeric: tabular-nums; }
.round { padding: 1rem 0; border-top: 1px solid var(--line); break-inside: avoid; }
@media print {
    /* Same as the election report: the margin is padding on the sheet, repeated on every
       printed page, so it holds whatever "Margins" the print dialog is set to. */
    @page { size: A4; margin: 0; }
    .no-print { display: none !important; }
    .report-page { padding: 0; background: #fff; min-height: 0; }
    .sheet {
        border: 0; border-radius: 0; max-width: none; padding: 16mm 15mm;
        -webkit-box-decoration-break: clone; box-decoration-break: clone;
    }
}
</style>
