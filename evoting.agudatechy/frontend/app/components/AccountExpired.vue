<template>
    <!-- The account's validity period has run out: the dashboard is locked until the admin renews it. -->
    <div class="card-b expired text-center">
        <div class="icon-tile lg mx-auto mb-3"><i class="bi bi-lock"></i></div>
        <h2 class="h5 fw-800 mb-2">Your account has expired</h2>
        <p class="text-muted mb-3 mx-auto" style="max-width: 480px">
            The validity period of your account ended on <b class="text-ink">{{ formatDate(auth.user?.access_expires_at, true) }}</b>.
            Your dashboard is locked until Agudatechy renews it.
            Your events are not affected: voting that is open carries on, and results stay as they are.
        </p>
        <div class="d-flex flex-wrap justify-content-center gap-2">
            <a v-if="support.whatsapp" :href="support.whatsappHref('Renew my account')" target="_blank" rel="noopener" class="btn btn-primary">
                <i class="bi bi-whatsapp"></i> Renew my account
            </a>
            <a v-else-if="support.email" :href="`mailto:${support.email}?subject=${encodeURIComponent('Renew my account')}`" class="btn btn-primary">
                <i class="bi bi-envelope"></i> Renew my account
            </a>
            <button type="button" class="btn btn-ghost" :disabled="checking" @click="check">
                <span v-if="checking" class="spinner-border spinner-border-sm"></span><i v-else class="bi bi-arrow-clockwise"></i> Check again
            </button>
        </div>
    </div>
</template>

<script setup lang="ts">
import { useAuthStore } from '~/stores/auth';

const auth = useAuthStore();
const support = useSupport();
const toast = useToast();
const checking = ref(false);

/** Ask the server again: the admin may have renewed it since the page opened. */
async function check() {
    checking.value = true;
    try {
        await auth.fetchUser();
        if (auth.user && !auth.user.access_expired) toast.success('Your account has been renewed. Welcome back.');
        else toast.info('Not renewed yet.');
    } finally {
        checking.value = false;
    }
}
</script>

<style scoped>
.expired { padding: 2.5rem 1.5rem; }
</style>
