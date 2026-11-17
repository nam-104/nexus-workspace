<script setup lang="ts">
import { Hexagon } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import ThemeToggle from '@/app/layouts/ThemeToggle.vue'

// The frame of the pages outside a workspace (sign in, forgot password, choose a workspace, 403, 404): a card in the
// middle of the screen, no sidebar.
const { t } = useI18n()
</script>

<template>
  <div class="relative flex min-h-screen flex-col items-center justify-center gap-6 bg-surface-muted p-4 text-content sm:p-6">
    <div class="absolute top-3 right-3 sm:top-4 sm:right-4">
      <ThemeToggle />
    </div>
    <div class="flex items-center gap-2 text-xl font-semibold">
      <Hexagon class="size-7 text-primary" aria-hidden="true" />
      {{ t('app.name') }}
    </div>
    <main id="main-content" class="w-full max-w-md rounded-xl border border-line bg-surface-raised p-6 shadow-md sm:p-8">
      <slot />
    </main>
  </div>
</template>
