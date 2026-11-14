<script setup lang="ts">
import { computed, ref, watch } from 'vue'

export type AvatarSize = 'sm' | 'md' | 'lg'

const props = withDefaults(
  defineProps<{
    name: string
    src?: string | null
    size?: AvatarSize
  }>(),
  { src: null, size: 'md' },
)

// A broken image falls back to the initials instead of showing a broken-image icon.
const failed = ref(false)
watch(() => props.src, () => (failed.value = false))

const initials = computed(() => {
  const words = props.name.trim().split(/\s+/).filter(Boolean)
  const first = words[0]?.[0] ?? ''
  const last = words.length > 1 ? (words[words.length - 1]?.[0] ?? '') : ''
  return (first + last).toLocaleUpperCase()
})

const sizes: Record<AvatarSize, string> = { sm: 'size-6 text-xs', md: 'size-8 text-sm', lg: 'size-10 text-base' }
</script>

<template>
  <span class="inline-flex shrink-0 items-center justify-center overflow-hidden rounded-full bg-info-soft font-medium text-info-ink" :class="sizes[size]">
    <img v-if="src && !failed" :src="src" :alt="name" class="size-full object-cover" @error="failed = true">
    <span v-else role="img" :aria-label="name">{{ initials }}</span>
  </span>
</template>
