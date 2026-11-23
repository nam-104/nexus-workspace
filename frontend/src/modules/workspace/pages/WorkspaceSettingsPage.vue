<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import PageHeader from '@/app/layouts/PageHeader.vue'
import BaseStatus from '@/components/data-display/BaseStatus.vue'
import { useTenant } from '@/composables/useTenant'
import { statusVariant } from '@/types/status'

// The profile of the workspace the person is in, read only. It shows what the workspace list already carries (the API
// has no endpoint for one workspace yet); changing it comes with the permission workspace.update, in a later step.
const { t, te } = useI18n()
const tenant = useTenant()

const workspace = computed(() => tenant.current)
const statusLabel = (code: string): string => (te(`status.${code}`) ? t(`status.${code}`) : code)
</script>

<template>
  <PageHeader :description="t('workspaceSettings.subtitle')" />

  <section v-if="workspace" :aria-label="t('workspaceSettings.profile')" class="max-w-2xl rounded-lg border border-line bg-surface-raised p-4 sm:p-6">
    <dl class="grid gap-x-6 gap-y-4 sm:grid-cols-[10rem_1fr]">
      <dt class="text-sm text-content-muted">{{ t('workspaceSettings.name') }}</dt>
      <dd class="min-w-0 text-base font-medium break-words text-content">{{ workspace.name }}</dd>

      <dt class="text-sm text-content-muted">{{ t('workspaceSettings.slug') }}</dt>
      <dd class="min-w-0 font-mono text-sm break-all text-content">{{ workspace.slug }}</dd>

      <dt class="text-sm text-content-muted">{{ t('workspaceSettings.status') }}</dt>
      <dd><BaseStatus :variant="statusVariant(workspace.status)" :label="statusLabel(workspace.status)" /></dd>

      <dt class="text-sm text-content-muted">{{ t('workspaceSettings.yourRole') }}</dt>
      <dd class="text-base text-content">{{ workspace.is_owner ? t('workspaceSettings.owner') : t('workspaceSettings.member') }}</dd>

      <dt class="text-sm text-content-muted">{{ t('workspaceSettings.id') }}</dt>
      <dd class="min-w-0 font-mono text-sm break-all text-content">{{ workspace.id }}</dd>
    </dl>
    <p class="mt-6 border-t border-line pt-4 text-sm text-content-muted">{{ t('workspaceSettings.readOnly') }}</p>
  </section>
</template>
