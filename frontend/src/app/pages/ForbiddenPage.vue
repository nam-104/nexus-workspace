<script setup lang="ts">
import { computed } from 'vue'
import { ShieldAlert } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRoute } from 'vue-router'

// The person is still in their workspace but may not open this page (the route asks for a permission they lack).
// When the workspace itself was taken away they are sent to choose another one instead (see the workspaces page).
// ?reason=workspace: a link named a workspace they cannot enter (see enterNamedWorkspace in the router guard).
const { t } = useI18n()
const route = useRoute()
const ofWorkspace = computed(() => route.query.reason === 'workspace')

const link =
  'focus-ring inline-flex h-9 items-center justify-center rounded-md border px-4 text-base font-medium transition-colors'
</script>

<template>
  <div class="flex flex-col items-center gap-6 text-center">
    <div class="flex flex-col items-center gap-3">
      <ShieldAlert class="size-10 text-warning" aria-hidden="true" />
      <h1 class="text-title font-semibold text-content">{{ ofWorkspace ? t('forbiddenPage.workspaceTitle') : t('forbiddenPage.title') }}</h1>
      <p class="text-base text-content-muted">{{ ofWorkspace ? t('forbiddenPage.workspaceDescription') : t('forbiddenPage.description') }}</p>
    </div>
    <div class="flex w-full flex-col gap-2 sm:flex-row sm:justify-center">
      <RouterLink :to="{ name: 'home' }" :class="[link, 'border-transparent bg-primary text-primary-contrast hover:bg-[color-mix(in_srgb,var(--primary),black_10%)]']">{{ t('forbiddenPage.home') }}</RouterLink>
      <RouterLink :to="{ name: 'workspaces' }" :class="[link, 'border-line-strong bg-surface-raised text-content hover:bg-surface-muted']">{{ t('forbiddenPage.switch') }}</RouterLink>
    </div>
  </div>
</template>
