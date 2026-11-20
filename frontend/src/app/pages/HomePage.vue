<script setup lang="ts">
import { LayoutDashboard } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import PageHeader from '@/app/layouts/PageHeader.vue'
import EmptyState from '@/components/data-display/EmptyState.vue'
import { useTenant } from '@/composables/useTenant'

// The home page of a workspace. Until a module has something to show here it says where the work will appear.
const { t } = useI18n()
const tenant = useTenant()
</script>

<template>
  <PageHeader />
  <EmptyState
    :icon="LayoutDashboard"
    :title="t('home.welcomeTitle', { workspace: tenant.current?.name ?? '' })"
    :description="t('home.welcomeDescription')"
  />
</template>
