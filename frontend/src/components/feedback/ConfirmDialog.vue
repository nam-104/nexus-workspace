<script setup lang="ts">
import { ref } from 'vue'
import { AlertDialogContent, AlertDialogDescription, AlertDialogOverlay, AlertDialogPortal, AlertDialogRoot, AlertDialogTitle } from 'reka-ui'
import BaseButton from '@/components/ui/BaseButton.vue'

// Replaces window.confirm(). It sits above every other dialog and drawer (z-70 over their z-50, and over the toasts' z-60): a
// question asked from inside a dialog (taking a person out of a team) would otherwise be covered by that dialog's own backdrop and
// could not be answered. An alert dialog: the safe answer (cancel) takes the focus, Escape cancels, and a click on
// the backdrop does not dismiss it, so an action is never confirmed or dropped by accident.
withDefaults(
  defineProps<{
    open: boolean
    title: string
    message?: string
    confirmLabel: string
    cancelLabel: string
    danger?: boolean
    loading?: boolean
  }>(),
  { danger: false, loading: false },
)

const emit = defineEmits<{ confirm: []; cancel: [] }>()

const cancelButton = ref<InstanceType<typeof BaseButton> | null>(null)

function focusCancel(event: Event): void {
  event.preventDefault()
  cancelButton.value?.$el.focus()
}
</script>

<template>
  <AlertDialogRoot :open="open" @update:open="(value) => !value && emit('cancel')">
    <AlertDialogPortal>
      <AlertDialogOverlay class="fixed inset-0 z-70 bg-overlay" />
      <AlertDialogContent
        class="fixed top-1/2 left-1/2 z-70 flex w-[calc(100%-2rem)] max-w-md -translate-x-1/2 -translate-y-1/2 flex-col gap-4 rounded-xl border border-line bg-surface-raised p-5 text-content shadow-lg"
        v-bind="message ? {} : { 'aria-describedby': undefined }"
        @open-auto-focus="focusCancel"
      >
        <div class="flex flex-col gap-2">
          <AlertDialogTitle class="text-xl font-semibold">{{ title }}</AlertDialogTitle>
          <AlertDialogDescription v-if="message" class="text-base text-content-muted">{{ message }}</AlertDialogDescription>
        </div>
        <div class="flex flex-wrap justify-end gap-2">
          <BaseButton ref="cancelButton" variant="secondary" :disabled="loading" @click="emit('cancel')">{{ cancelLabel }}</BaseButton>
          <BaseButton :variant="danger ? 'danger' : 'primary'" :loading="loading" @click="emit('confirm')">{{ confirmLabel }}</BaseButton>
        </div>
      </AlertDialogContent>
    </AlertDialogPortal>
  </AlertDialogRoot>
</template>
