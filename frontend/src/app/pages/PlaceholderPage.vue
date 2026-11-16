<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { useRoute } from 'vue-router'

// A stand-in for a page that comes later (sign in, workspace choice, 403): the route and its guard exist now so the
// rest of the application can rely on them, the real screens arrive with P1-14.
const { t } = useI18n()
const route = useRoute()
</script>

<template>
  <main class="mx-auto flex min-h-screen max-w-md flex-col items-center justify-center gap-2 bg-surface p-6 text-center text-content">
    <h1 v-if="route.meta.titleKey" class="text-title font-semibold">{{ t(route.meta.titleKey) }}</h1>
    <p class="text-base text-content-muted">{{ t('shell.comingSoon') }}</p>
  </main>
</template>
