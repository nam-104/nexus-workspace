<script setup lang="ts">
import { onBeforeUnmount } from 'vue'
import { useI18n } from 'vue-i18n'
import ConfirmDialog from '@/components/feedback/ConfirmDialog.vue'
import { cancelPendingConfirm, useConfirm } from '@/composables/useConfirm'

// Mounted once in App.vue: shows whatever useConfirm().confirm() is asking.
const { t } = useI18n()
const { pending, accept, cancel } = useConfirm()

// A question must not outlive its host: the caller's promise would never settle.
onBeforeUnmount(cancelPendingConfirm)
</script>

<template>
  <ConfirmDialog
    :open="pending !== null"
    :title="pending?.options.title ?? ''"
    :message="pending?.options.message"
    :confirm-label="pending?.options.confirmLabel ?? t('common.confirm')"
    :cancel-label="pending?.options.cancelLabel ?? t('common.cancel')"
    :danger="pending?.options.danger ?? false"
    @confirm="accept"
    @cancel="cancel"
  />
</template>
