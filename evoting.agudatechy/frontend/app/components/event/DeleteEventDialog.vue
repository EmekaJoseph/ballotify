<template>
    <BaseModal :open="open" :title="`Delete “${name}”?`" size="sm" @close="close">
        <div class="d-flex gap-3 align-items-start mb-3">
            <div class="icon-tile danger flex-shrink-0"><i class="bi bi-exclamation-triangle"></i></div>
            <p class="small text-muted mb-0">
                {{ message }} Its voting link stops working at once.
                <span class="d-block mt-2">Deleted by mistake? Contact support within <b class="text-ink">30 days</b> to get it back. After that it’s gone for good.</span>
            </p>
        </div>
        <form id="delete-event-form" novalidate @submit.prevent="remove">
            <label for="del-event-pw" class="form-label">Enter your password to confirm</label>
            <PasswordInput id="del-event-pw" v-model="password" autocomplete="current-password" :class="{ 'is-invalid': !!fieldError }" />
            <div v-if="fieldError" class="field-error mt-1">{{ fieldError }}</div>
        </form>
        <template #footer>
            <button class="btn btn-ghost" :disabled="deleting" @click="close">Cancel</button>
            <button type="submit" form="delete-event-form" class="btn btn-danger" :disabled="deleting || !password">
                <span v-if="deleting" class="spinner-border spinner-border-sm"></span><i v-else class="bi bi-trash"></i> Delete event
            </button>
        </template>
    </BaseModal>
</template>

<script setup lang="ts">
import { adminApi } from '~/api/endpoints/admin';

const props = defineProps<{ open: boolean; eventId: number; name: string; message: string }>();
const emit = defineEmits<{ close: []; deleted: [] }>();

const password = ref('');
const fieldError = ref('');
const deleting = ref(false);

// Never keep a typed password around between openings.
watch(() => props.open, () => { password.value = ''; fieldError.value = ''; });

function close() {
    if (!deleting.value) emit('close');
}

async function remove() {
    if (!password.value) return;
    deleting.value = true;
    fieldError.value = '';
    try {
        await adminApi.deleteEvent(props.eventId, password.value);
        password.value = '';
        emit('deleted');
    } catch (e) {
        const err = apiFieldErrors(e).password;
        if (err) fieldError.value = err;
        else useToast().error(apiErrorMessage(e), 'Event not deleted');
    } finally {
        deleting.value = false;
    }
}
</script>

<style scoped>
.icon-tile.danger { background: var(--danger-50); color: var(--danger); }
</style>
