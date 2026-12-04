<template>
    <!-- Floating "Chat with support": dashboard, website and sign-in pages (not voting pages). Hidden when no number is set. -->
    <a v-if="support.whatsapp" :href="support.whatsappHref(context)" target="_blank" rel="noopener" class="support-fab"
        title="Chat with Agudatechy support on WhatsApp" aria-label="Chat with Agudatechy support on WhatsApp">
        <i class="bi bi-whatsapp"></i><span class="label">Help</span>
        <Transition name="hint"><span v-if="hint" class="hint" aria-hidden="true">Need help?</span></Transition>
    </a>
</template>

<script setup lang="ts">
defineProps<{ context?: string }>();
const support = useSupport();

// Phones show only the round icon, so a small "Need help?" bubble pops out beside it once per visit:
// a few seconds after the page loads, for about five seconds. Desktop already shows the word "Help".
const hint = ref(false);
const timers: ReturnType<typeof setTimeout>[] = [];
onMounted(() => {
    if (!window.matchMedia('(max-width: 575.98px)').matches) return;
    try { if (sessionStorage.getItem('support-hint-shown')) return; } catch { /* storage blocked: still show it */ }
    timers.push(setTimeout(() => {
        hint.value = true;
        try { sessionStorage.setItem('support-hint-shown', '1'); } catch { /* ignore */ }
        timers.push(setTimeout(() => { hint.value = false; }, 5000));
    }, 3000));
});
onBeforeUnmount(() => timers.forEach(clearTimeout));
</script>

<style scoped>
.support-fab {
    position: fixed; right: 1.1rem; bottom: calc(1.1rem + env(safe-area-inset-bottom) + var(--offline-h, 0px)); z-index: 1040;
    display: inline-flex; align-items: center; gap: .45rem; height: 48px; padding: 0 1.05rem 0 .95rem; border-radius: 999px;
    background: #25d366; color: #fff; font-weight: 800; text-decoration: none; font-size: .95rem;
    box-shadow: 0 10px 28px -8px rgba(37, 211, 102, .7), 0 2px 6px rgba(15, 23, 42, .15);
    transition: transform .15s ease, box-shadow .15s ease;
}
.support-fab .bi { font-size: 1.35rem; }
.support-fab:hover { color: #fff; transform: translateY(-2px); }
@media print { .support-fab { display: none; } }
.hint { display: none; }
@media (max-width: 575.98px) {
    .support-fab .label { display: none; }
    /* Raised clear of the phone browser's bottom bar and the edge of the screen. */
    .support-fab { width: 52px; padding: 0; justify-content: center; bottom: calc(4.5rem + env(safe-area-inset-bottom) + var(--offline-h, 0px)); }
    /* The bubble sits to the left of the icon; tapping it opens WhatsApp too. */
    .hint {
        display: block; position: absolute; right: calc(100% + 12px); top: 50%; transform: translateY(-50%);
        white-space: nowrap; background: #0f172a; color: #fff; font-size: .85rem; font-weight: 700;
        padding: .5rem .8rem; border-radius: 10px; box-shadow: 0 8px 22px -8px rgba(15, 23, 42, .45);
    }
    .hint::after {
        content: ""; position: absolute; left: 100%; top: 50%; transform: translateY(-50%);
        border: 6px solid transparent; border-left-color: #0f172a;
    }
    .hint-enter-active, .hint-leave-active { transition: opacity .25s ease, transform .25s ease; }
    .hint-enter-from, .hint-leave-to { opacity: 0; transform: translate(8px, -50%); }
}
@media (prefers-reduced-motion: reduce) { .hint-enter-active, .hint-leave-active { transition: none; } }
</style>
