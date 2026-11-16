<script setup lang="ts">
import { LoaderCircle } from 'lucide-vue-next'

// Wraps a region and covers just that region while it loads (not the whole page). The content underneath is inert, so
// it cannot be clicked or tabbed into, and the label is announced.
defineProps<{ active: boolean; label: string }>()
</script>

<template>
  <div class="relative rounded-[inherit]" :aria-busy="active || undefined">
    <div :inert="active || undefined">
      <slot />
    </div>
    <div v-if="active" class="absolute inset-0 z-10 flex items-center justify-center rounded-[inherit] bg-surface/70" role="status">
      <LoaderCircle class="size-6 animate-spin text-primary" aria-hidden="true" />
      <span class="sr-only">{{ label }}</span>
    </div>
  </div>
</template>
