<script setup lang="ts">
import { CircleCheck, CircleX, Info, Minus, TriangleAlert } from 'lucide-vue-next'
import type { StatusVariant } from '@/types/status'

// Colour is never the only signal: every variant has its own icon next to the label.
defineProps<{ variant: StatusVariant; label: string }>()

const styles: Record<StatusVariant, { classes: string; icon: typeof CircleCheck }> = {
  success: { classes: 'bg-success-soft text-success-ink border-success', icon: CircleCheck },
  warning: { classes: 'bg-warning-soft text-warning-ink border-warning', icon: TriangleAlert },
  danger: { classes: 'bg-danger-soft text-danger-ink border-danger', icon: CircleX },
  info: { classes: 'bg-info-soft text-info-ink border-info', icon: Info },
  neutral: { classes: 'bg-surface-muted text-content border-line-strong', icon: Minus },
}
</script>

<template>
  <span class="inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-xs font-medium whitespace-nowrap" :class="styles[variant].classes">
    <component :is="styles[variant].icon" class="size-3.5 shrink-0" aria-hidden="true" />
    {{ label }}
  </span>
</template>
