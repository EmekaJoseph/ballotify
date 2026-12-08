<template>
    <div>
        <PageHeader :title="step === 'template' ? 'Create an event' : step === 'floor' ? 'Floor election' : (chosen ? chosen.name : 'Blank event')"
            :subtitle="step === 'template' ? 'Start from a template or a blank ballot. You can change everything later.' : step === 'floor' ? 'Posts are voted on one at a time at the meeting, with nominees named on the spot.' : 'Set the basics. You’ll add candidates and voters next.'"
            back="/dashboard/events" back-label="Events" />

        <AwaitingApproval v-if="auth.user?.awaiting_approval" />

        <!-- Step 1: template -->
        <div v-else-if="step === 'template'" class="row g-3">
            <!-- A different kind of event: elected at the meeting, post by post -->
            <div class="col-12">
                <button type="button" class="tpl tpl-floor card-b" @click="step = 'floor'">
                    <span class="d-flex flex-wrap align-items-center gap-3">
                        <span class="icon-tile violet"><i class="bi bi-people"></i></span>
                        <span class="min-w-0 flex-grow-1">
                            <span class="fw-800 text-ink d-block">Floor election <span class="pill pill-violet ms-1">At the meeting</span></span>
                            <span class="small text-muted d-block">For groups that elect officers at the meeting itself: one post at a time, 2 or 3 nominees named from the floor, members vote on their phones. 1st takes the post, 2nd becomes the vice.</span>
                        </span>
                        <i class="bi bi-arrow-right text-muted"></i>
                    </span>
                </button>
            </div>
            <div class="col-sm-6 col-xl-4">
                <button type="button" class="tpl card-b h-100" @click="pick(null)">
                    <span class="icon-tile"><i class="bi bi-file-earmark-plus"></i></span>
                    <span class="fw-800 text-ink d-block mt-3">Blank event</span>
                    <span class="small text-muted d-block">Build your own ballot from scratch.</span>
                </button>
            </div>
            <template v-if="templates.length">
                <div v-for="t in templates" :key="t.key" class="col-sm-6 col-xl-4">
                    <button type="button" class="tpl card-b h-100" @click="pick(t)">
                        <span class="d-flex justify-content-between align-items-start">
                            <span class="icon-tile"><i class="bi" :class="t.icon"></i></span>
                        </span>
                        <span class="fw-800 text-ink d-block mt-3">{{ t.name }}</span>
                        <span class="small text-muted d-block mb-2">{{ t.summary }}</span>
                        <span class="small text-muted d-block cats">{{ t.categories.join(' · ') }}</span>
                    </button>
                </div>
            </template>
            <template v-else-if="loadingTemplates">
                <div v-for="i in 3" :key="i" class="col-sm-6 col-xl-4"><div class="skeleton" style="height: 170px"></div></div>
            </template>
        </div>

        <!-- Floor election: name, and the posts (optional) -->
        <div v-else-if="step === 'floor'" class="row g-4">
            <div class="col-lg-8">
                <form class="card-b pad" @submit.prevent="createFloor">
                    <label for="fl-name" class="form-label fw-bold">Name</label>
                    <input id="fl-name" v-model="floor.name" type="text" class="form-control mb-1" maxlength="255" placeholder="e.g. Annual General Meeting 2026" :class="{ 'is-invalid': fieldErrors.name }" />
                    <div v-if="fieldErrors.name" class="field-error mb-2">{{ fieldErrors.name }}</div>
                    <label for="fl-desc" class="form-label fw-bold mt-3">Description <span class="text-muted fw-normal small">(optional, shown to members)</span></label>
                    <textarea id="fl-desc" v-model="floor.description" class="form-control" rows="2" maxlength="5000"></textarea>

                    <label class="form-label fw-bold mt-4 mb-1">Posts <span class="text-muted fw-normal small">(optional: you can add them during the meeting)</span></label>
                    <p class="small text-muted mb-2">Leave the vice empty for a post with no vice.</p>
                    <div class="d-grid gap-2">
                        <div v-for="(p, i) in floor.posts" :key="i" class="d-flex gap-2">
                            <input v-model="p.title" type="text" class="form-control" maxlength="120" :placeholder="i === 0 ? 'Post, e.g. Chairman' : 'Post'" :aria-label="`Post ${i + 1}`" />
                            <input v-model="p.vice" type="text" class="form-control" maxlength="120" :placeholder="i === 0 ? 'Vice, e.g. Vice Chairman' : 'Vice (optional)'" :aria-label="`Vice for post ${i + 1}`" />
                            <button type="button" class="btn btn-ghost btn-icon flex-shrink-0" aria-label="Remove post" :disabled="floor.posts.length === 1" @click="floor.posts.splice(i, 1)"><i class="bi bi-x-lg"></i></button>
                        </div>
                    </div>
                    <button type="button" class="btn btn-link btn-sm px-0 mt-2" @click="floor.posts.push({ title: '', vice: '' })"><i class="bi bi-plus-lg"></i> Another post</button>

                    <div class="d-flex flex-wrap gap-2 mt-4">
                        <button type="button" class="btn btn-ghost" @click="step = 'template'"><i class="bi bi-arrow-left"></i> Back</button>
                        <button type="submit" class="btn btn-primary" :disabled="busy || !floor.name.trim()">
                            <span v-if="busy" class="spinner-border spinner-border-sm"></span> Create floor election
                        </button>
                    </div>
                </form>
            </div>
            <div class="col-lg-4">
                <div class="card-b pad">
                    <div class="small-caps mb-3">What happens next</div>
                    <ol class="list-unstyled d-grid gap-3 mb-0">
                        <li v-for="(s, i) in floorNext" :key="s" class="d-flex gap-3">
                            <span class="step-dot">{{ i + 1 }}</span><span class="text-muted">{{ s }}</span>
                        </li>
                    </ol>
                </div>
            </div>
        </div>

        <!-- Step 2: details -->
        <div v-else class="row g-4">
            <div class="col-lg-8">
                <div class="card-b pad">
                    <EventForm :key="chosen?.key ?? 'blank'" :busy="busy" :server-errors="fieldErrors" :defaults="chosen" submit-label="Create event" @submit="create">
                        <template #actions>
                            <button type="button" class="btn btn-ghost" @click="step = 'template'"><i class="bi bi-arrow-left"></i> Templates</button>
                        </template>
                    </EventForm>
                </div>
            </div>
            <div class="col-lg-4">
                <div v-if="chosen" class="card-b pad mb-4">
                    <div class="small-caps mb-2">Included in this template</div>
                    <ul class="list-unstyled d-grid gap-1 mb-0 small">
                        <li v-for="c in chosen.categories" :key="c" class="d-flex gap-2"><i class="bi bi-check2 text-brand"></i><span>{{ c }}</span></li>
                    </ul>
                </div>
                <div class="card-b pad">
                    <div class="small-caps mb-3">What happens next</div>
                    <ol class="list-unstyled d-grid gap-3 mb-0">
                        <li v-for="(s, i) in next" :key="s" class="d-flex gap-3">
                            <span class="step-dot">{{ i + 1 }}</span><span class="text-muted">{{ s }}</span>
                        </li>
                    </ol>
                </div>
            </div>
        </div>
    </div>
</template>

<script setup lang="ts">
import { useAuthStore } from '~/stores/auth';
import { adminApi, type EventPayload } from '~/api/endpoints/admin';
import { floorApi } from '~/api/endpoints/floor';
import type { EventTemplate } from '~/types';

definePageMeta({ layout: 'dashboard', middleware: ['auth'] });
useHead({ title: 'New event · E-voting' });

const route = useRoute();
const busy = ref(false);
const error = ref('');
useErrorAlert(error, 'Couldn’t create the event');
const auth = useAuthStore();
const fieldErrors = ref<Record<string, string>>({});
const templates = ref<EventTemplate[]>([]);
const loadingTemplates = ref(true);
const chosen = ref<EventTemplate | null>(null);
const step = ref<'template' | 'details' | 'floor'>(route.query.mode === 'floor' ? 'floor' : 'template');

const next = computed(() => ['Add candidates to each category, with photos if you like.', 'Add voters and send them their codes.', 'Share the voting link and watch the turnout.']);

function pick(t: EventTemplate | null) {
    chosen.value = t;
    step.value = 'details';
    window.scrollTo({ top: 0 });
}

onMounted(async () => {
    try {
        templates.value = (await adminApi.getTemplates()).data;
        // /dashboard/events/create?template=award_night skips straight to the form.
        const preset = templates.value.find(t => t.key === route.query.template);
        if (preset) pick(preset);
    } catch {
        // No templates: blank events still work.
    } finally {
        loadingTemplates.value = false;
    }
});

// ---- Floor election
const floor = reactive({ name: '', description: '', posts: [{ title: '', vice: '' }, { title: '', vice: '' }] });
const floorNext = [
    'Add your members and give each one their voting code.',
    'At the meeting, open the Voting tab and put the projector screen up.',
    'For each post: take nominations, start the vote, declare the result.',
];
async function createFloor() {
    busy.value = true;
    error.value = '';
    fieldErrors.value = {};
    try {
        const { data } = await adminApi.createEvent({ name: floor.name.trim(), description: floor.description.trim() || null, mode: 'floor' });
        for (const p of floor.posts.filter(p => p.title.trim())) {
            await floorApi.addRound(data.id, { title: p.title.trim(), vice_title: p.vice.trim() || null });
        }
        useToast().success('Floor election created. Add your members next.');
        await navigateTo(`/dashboard/floor/${data.id}?tab=voters`);
    } catch (e) {
        fieldErrors.value = apiFieldErrors(e);
        error.value = apiErrorMessage(e, 'Could not create the event.');
    } finally {
        busy.value = false;
    }
}

async function create(payload: EventPayload) {
    busy.value = true;
    error.value = '';
    try {
        const { data } = await adminApi.createEvent({ ...payload, template: chosen.value?.key ?? null });
        useToast().success(chosen.value ? 'Event created with its categories. Now add your candidates.' : 'Event created. Now build your ballot.');
        await navigateTo(`/dashboard/events/${data.id}?tab=ballot`);
    } catch (e) {
        fieldErrors.value = apiFieldErrors(e);
        error.value = apiErrorMessage(e, 'Could not create the event.');
    } finally {
        busy.value = false;
    }
}
</script>

<style scoped>
.step-dot {
    width: 26px; height: 26px; border-radius: 8px; flex-shrink: 0; display: inline-flex; align-items: center; justify-content: center;
    background: var(--brand-50); color: var(--brand-700); font-weight: 800; font-size: .8rem;
}
.tpl {
    width: 100%; text-align: left; padding: 1.4rem; display: block; cursor: pointer;
    transition: border-color .15s var(--ease), transform .15s var(--ease), box-shadow .15s var(--ease);
}
.tpl:hover { border-color: var(--brand-500); transform: translateY(-2px); box-shadow: var(--shadow-lg); }
.tpl:focus-visible { outline: 2px solid var(--brand-500); outline-offset: 2px; }
.tpl-floor { border-style: dashed; }
.cats { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
</style>
