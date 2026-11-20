<script setup lang="ts">
import { computed } from 'vue'
import { LoaderCircle } from 'lucide-vue-next'

export type ButtonVariant = 'primary' | 'secondary' | 'danger' | 'ghost'
export type ButtonSize = 'sm' | 'md' | 'lg'

const props = withDefaults(
  defineProps<{
    variant?: ButtonVariant
    size?: ButtonSize
    type?: 'button' | 'submit' | 'reset'
    loading?: boolean
    disabled?: boolean
    iconOnly?: boolean
  }>(),
  { variant: 'primary', size: 'md', type: 'button', loading: false, disabled: false, iconOnly: false },
)

// A loading button is also inert, so a form cannot be submitted twice (a disabled native button fires no click).
const inert = computed(() => props.disabled || props.loading)

const variants: Record<ButtonVariant, string> = {
  primary: 'bg-primary text-primary-contrast border-transparent hover:bg-[color-mix(in_srgb,var(--primary),black_10%)]',
  secondary: 'bg-surface-raised text-content border-line-strong hover:bg-surface-muted',
  danger: 'bg-danger text-danger-contrast border-transparent hover:bg-danger/90',
  ghost: 'bg-transparent text-content border-transparent hover:bg-surface-muted',
}
const squares: Record<ButtonSize, string> = { sm: 'size-8', md: 'size-9', lg: 'size-11' }
const sizes: Record<ButtonSize, string> = {
  sm: 'h-8 px-3 text-sm gap-1.5',
  md: 'h-9 px-4 text-base gap-2',
  lg: 'h-11 px-5 text-lg gap-2',
}

</script>

<template>
  <button
    :type="type"
    :disabled="inert"
    :aria-busy="loading || undefined"
    class="focus-ring inline-flex items-center justify-center rounded-md border font-medium whitespace-nowrap transition-colors disabled:cursor-not-allowed disabled:border-line disabled:bg-surface-muted disabled:text-content-muted"
    :class="[variants[variant], iconOnly ? squares[size] : sizes[size]]"
  >
    <LoaderCircle v-if="loading" class="size-4 animate-spin" aria-hidden="true" />
    <slot />
  </button>
</template>
