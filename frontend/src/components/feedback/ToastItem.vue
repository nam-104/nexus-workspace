<script setup lang="ts">
import { onBeforeUnmount, onMounted } from 'vue'
import { CircleCheck, CircleX, Info, TriangleAlert, X } from 'lucide-vue-next'
import BaseIconButton from '@/components/ui/BaseIconButton.vue'
import type { ToastItem, ToastVariant } from '@/composables/useToast'

const props = defineProps<{ toast: ToastItem; dismissLabel: string }>()
const emit = defineEmits<{ dismiss: [id: number] }>()

// Colour is never the only signal: each kind has its own icon, and errors and warnings are announced at once (alert).
const styles: Record<ToastVariant, { classes: string; icon: typeof CircleCheck; role: 'status' | 'alert' }> = {
  success: { classes: 'bg-success-soft text-success-ink border-success', icon: CircleCheck, role: 'status' },
  info: { classes: 'bg-info-soft text-info-ink border-info', icon: Info, role: 'status' },
  warning: { classes: 'bg-warning-soft text-warning-ink border-warning', icon: TriangleAlert, role: 'alert' },
  error: { classes: 'bg-danger-soft text-danger-ink border-danger', icon: CircleX, role: 'alert' },
}

// The timer stops while the pointer or the keyboard focus is on the toast, then continues with the time that is left.
let timer: ReturnType<typeof setTimeout> | undefined
let remaining = props.toast.duration
let startedAt = 0

function start(): void {
  if (remaining <= 0 || timer !== undefined) return
  startedAt = Date.now()
  timer = setTimeout(() => emit('dismiss', props.toast.id), remaining)
}

function pause(): void {
  if (timer === undefined) return
  clearTimeout(timer)
  timer = undefined
  remaining -= Date.now() - startedAt
}

onMounted(start)
onBeforeUnmount(() => clearTimeout(timer))
</script>

<template>
  <!-- The handlers only pause the auto-close timer (pointer and keyboard focus alike); the toast itself is not a control. -->
  <!-- eslint-disable-next-line vuejs-accessibility/no-static-element-interactions -->
  <li
    class="pointer-events-auto flex items-start gap-3 rounded-lg border p-3 text-base shadow-lg"
    :class="styles[toast.variant].classes"
    :data-variant="toast.variant"
    @mouseenter="pause"
    @mouseleave="start"
    @focusin="pause"
    @focusout="start"
  >
    <component :is="styles[toast.variant].icon" class="mt-0.5 size-5 shrink-0" aria-hidden="true" />
    <!-- The announcement sits on the text, not on the <li>: a role on the <li> would stop it being a list item of the <ol>. -->
    <div :role="styles[toast.variant].role" class="flex min-w-0 flex-1 flex-col gap-0.5">
      <p v-if="toast.title" class="font-semibold">{{ toast.title }}</p>
      <p class="break-words">{{ toast.message }}</p>
    </div>
    <BaseIconButton :icon="X" :aria-label="dismissLabel" size="sm" @click="emit('dismiss', toast.id)" />
  </li>
</template>
