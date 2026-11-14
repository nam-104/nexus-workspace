<script setup lang="ts">
import { computed, useAttrs, type Component } from 'vue'
import BaseButton, { type ButtonSize, type ButtonVariant } from '@/components/ui/BaseButton.vue'
import BaseTooltip from '@/components/ui/BaseTooltip.vue'

// An icon-only button has no visible text: the accessible name is the aria-label attribute, and it is also the tooltip.
// It is required: the icon-button-label lint rule fails any use without it (vue-tsc does not map aria-* attributes to props).
defineOptions({ inheritAttrs: false })

withDefaults(
  defineProps<{
    icon: Component
    variant?: ButtonVariant
    size?: ButtonSize
    type?: 'button' | 'submit' | 'reset'
    loading?: boolean
    disabled?: boolean
  }>(),
  { variant: 'ghost', size: 'md', type: 'button', loading: false, disabled: false },
)

const label = computed(() => String(useAttrs()['aria-label'] ?? ''))
</script>

<template>
  <BaseTooltip :text="label">
    <BaseButton
      v-bind="$attrs"
      :variant="variant"
      :size="size"
      :type="type"
      :loading="loading"
      :disabled="disabled"
      icon-only
    >
      <component :is="icon" v-if="!loading" class="size-4" aria-hidden="true" />
    </BaseButton>
  </BaseTooltip>
</template>
