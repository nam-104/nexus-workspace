<script setup lang="ts">
import ToastItemView from '@/components/feedback/ToastItem.vue'
import { useToast } from '@/composables/useToast'

// Mounted once in App.vue. Sits above dialogs and drawers (z-60 over their z-50), so a message raised from inside a
// dialog is not hidden behind it.
defineProps<{ label: string; dismissLabel: string }>()

const { toasts, dismiss } = useToast()
</script>

<template>
  <section :aria-label="label" class="pointer-events-none fixed inset-x-4 bottom-4 z-60 sm:left-auto sm:w-96">
    <ol class="flex flex-col gap-2">
      <ToastItemView v-for="toast in toasts" :key="toast.id" :toast="toast" :dismiss-label="dismissLabel" @dismiss="dismiss" />
    </ol>
  </section>
</template>
