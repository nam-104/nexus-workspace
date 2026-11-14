<script setup lang="ts">
// Decorative placeholder: the container that loads sets aria-busy, the skeleton itself is hidden from assistive tech.
withDefaults(
  defineProps<{
    shape?: 'text' | 'block' | 'circle'
    width?: string
    height?: string
  }>(),
  { shape: 'text' },
)
</script>

<template>
  <span
    class="block animate-pulse bg-surface-muted"
    :class="{ 'h-4 rounded-sm': shape === 'text', 'rounded-lg': shape === 'block', 'rounded-full': shape === 'circle' }"
    :style="{ width, height }"
    aria-hidden="true"
  />
</template>
