<script setup lang="ts">
export type BadgeVariant = 'neutral' | 'primary' | 'success' | 'warning' | 'danger' | 'info'

withDefaults(defineProps<{ variant?: BadgeVariant }>(), { variant: 'neutral' })

const variants: Record<BadgeVariant, string> = {
  neutral: 'bg-surface-muted text-content border-line-strong',
  primary: 'bg-info-soft text-info-ink border-primary',
  success: 'bg-success-soft text-success-ink border-success',
  warning: 'bg-warning-soft text-warning-ink border-warning',
  danger: 'bg-danger-soft text-danger-ink border-danger',
  info: 'bg-info-soft text-info-ink border-info',
}
</script>

<template>
  <span class="inline-flex items-center rounded-full border px-2 py-0.5 text-xs font-medium whitespace-nowrap" :class="variants[variant]">
    <slot />
  </span>
</template>
