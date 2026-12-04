<template>
    <!-- Shown along the bottom whenever the device loses its connection; "Back online" briefly when it returns.
         While it shows, --offline-h lifts the ballot's submit bar, the help button and toasts above it. -->
    <Transition name="offline">
        <div v-if="state !== 'online'" ref="bar" class="offline-bar" :class="state" role="status" aria-live="polite">
            <span class="dot" aria-hidden="true"></span>
            <span>{{ state === 'offline' ? t('net.offline') : t('net.back') }}</span>
        </div>
    </Transition>
</template>

<script setup lang="ts">
const state = ref<'online' | 'offline' | 'back'>('online');
const bar = ref<HTMLElement | null>(null);
let hideTimer: ReturnType<typeof setTimeout> | undefined;

function setOffset() {
    const h = state.value === 'online' ? 0 : (bar.value?.offsetHeight ?? 0);
    document.documentElement.style.setProperty('--offline-h', `${h}px`);
}

function goOffline() {
    clearTimeout(hideTimer);
    state.value = 'offline';
}
function goOnline() {
    if (state.value !== 'offline') return;
    state.value = 'back';
    clearTimeout(hideTimer);
    hideTimer = setTimeout(() => { state.value = 'online'; }, 2500);
}

watch(state, () => nextTick(setOffset));

let ro: ResizeObserver | undefined;
watch(bar, (el) => {
    ro?.disconnect();
    if (el && typeof ResizeObserver !== 'undefined') {
        ro = new ResizeObserver(setOffset);
        ro.observe(el);
    }
});

onMounted(() => {
    window.addEventListener('offline', goOffline);
    window.addEventListener('online', goOnline);
    if (navigator.onLine === false) goOffline();
});
onBeforeUnmount(() => {
    window.removeEventListener('offline', goOffline);
    window.removeEventListener('online', goOnline);
    clearTimeout(hideTimer);
    ro?.disconnect();
    document.documentElement.style.removeProperty('--offline-h');
});
</script>

<style scoped>
.offline-bar {
    position: fixed; left: 0; right: 0; bottom: 0; z-index: 2100;
    display: flex; align-items: center; justify-content: center; gap: .6rem;
    padding: .6rem max(16px, env(safe-area-inset-right, 0px)) calc(.6rem + env(safe-area-inset-bottom, 0px)) max(16px, env(safe-area-inset-left, 0px));
    background: #1e293b; color: #f8fafc; font-size: .9rem; font-weight: 600; line-height: 1.35; text-align: center;
    pointer-events: none; /* never blocks a tap on anything underneath */
}
.offline-bar.back { background: #037a74; }
.dot { width: .55rem; height: .55rem; border-radius: 50%; flex-shrink: 0; background: #fbbf24; }
.back .dot { background: #a7f3d0; }
.offline-enter-active, .offline-leave-active { transition: transform .25s ease, opacity .25s ease; }
.offline-enter-from, .offline-leave-to { transform: translateY(100%); opacity: 0; }
@media (prefers-reduced-motion: reduce) { .offline-enter-active, .offline-leave-active { transition: none; } }
@media print { .offline-bar { display: none; } }
</style>
