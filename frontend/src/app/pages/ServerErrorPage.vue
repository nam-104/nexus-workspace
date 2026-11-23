<script setup lang="ts">
import { ServerCrash } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'

// The page could not be shown: the server failed, or the screen broke while it was drawn (see ErrorBoundary). Plain
// links and a reload, not router navigation: after a crash the state of the page cannot be trusted, a fresh load can.
const { t } = useI18n()

const reload = (): void => window.location.reload()

const button =
  'focus-ring inline-flex h-9 items-center justify-center rounded-md border px-4 text-base font-medium transition-colors'
</script>

<template>
  <div class="flex flex-col items-center gap-6 text-center">
    <div class="flex flex-col items-center gap-3">
      <ServerCrash class="size-10 text-danger" aria-hidden="true" />
      <h1 class="text-title font-semibold text-content">{{ t('serverErrorPage.title') }}</h1>
      <p class="text-base text-content-muted">{{ t('serverErrorPage.description') }}</p>
    </div>
    <div class="flex w-full flex-col gap-2 sm:flex-row sm:justify-center">
      <button type="button" :class="[button, 'border-transparent bg-primary text-primary-contrast hover:bg-[color-mix(in_srgb,var(--primary),black_10%)]']" @click="reload">
        {{ t('serverErrorPage.retry') }}
      </button>
      <a href="/" :class="[button, 'border-line-strong bg-surface-raised text-content hover:bg-surface-muted']">{{ t('serverErrorPage.home') }}</a>
    </div>
  </div>
</template>
