<script setup lang="ts">
import type { Component } from 'vue'
import { Inbox } from 'lucide-vue-next'

// Shown instead of an empty table or list: what is missing and, in the action slot, what to do about it.
defineProps<{
  title: string
  description?: string
  icon?: Component
}>()
</script>

<template>
  <div class="flex flex-col items-center gap-3 px-4 py-10 text-center">
    <span class="flex size-12 items-center justify-center rounded-full bg-surface-muted text-content-muted">
      <component :is="icon ?? Inbox" class="size-6" aria-hidden="true" />
    </span>
    <div class="flex flex-col gap-1">
      <h3 class="text-lg font-semibold text-content">{{ title }}</h3>
      <p v-if="description" class="max-w-sm text-base text-content-muted">{{ description }}</p>
    </div>
    <div v-if="$slots.action" class="mt-1">
      <slot name="action" />
    </div>
  </div>
</template>
