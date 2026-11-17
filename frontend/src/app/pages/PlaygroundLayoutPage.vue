<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute } from 'vue-router'
import { BarChart3, Building2, LayoutDashboard, Settings, Users, Wallet } from 'lucide-vue-next'
import AppShell from '@/app/layouts/AppShell.vue'
import PageHeader from '@/app/layouts/PageHeader.vue'
import type { MenuItem } from '@/app/navigation/menu'
import BaseButton from '@/components/ui/BaseButton.vue'
import type { User, Workspace } from '@/types/auth'

// Developer-only preview of the frame (route registered only when VITE_PLAYGROUND=true): made-up person, workspaces and
// menu, every link inside this page. ?variant=platform shows the platform frame. The screenshots of 13.7 are taken here.
const { t } = useI18n()
const route = useRoute()

const base = '/playground/layout'
const menu: MenuItem[] = [
  { key: 'dashboard', labelKey: 'menu.dashboard', icon: LayoutDashboard, to: `${base}/dashboard` },
  {
    key: 'people',
    labelKey: 'layoutPreview.menuPeople',
    icon: Users,
    children: [
      { key: 'employees', labelKey: 'layoutPreview.menuEmployees', icon: Users, to: `${base}/employees` },
      { key: 'departments', labelKey: 'layoutPreview.menuDepartments', icon: Building2, to: `${base}/departments` },
    ],
  },
  { key: 'payroll', labelKey: 'layoutPreview.menuPayroll', icon: Wallet, to: `${base}/payroll` },
  { key: 'reports', labelKey: 'layoutPreview.menuReports', icon: BarChart3, to: `${base}/reports` },
  { key: 'settings', labelKey: 'layoutPreview.menuSettings', icon: Settings, to: `${base}/settings` },
]

const user: User = { id: 'u1', email: 'an@example.com', full_name: t('layoutPreview.userName'), avatar_url: null, status: 'ACTIVE' }
const workspaces: Workspace[] = [
  { id: 'w1', name: t('layoutPreview.workspaceOne'), slug: 'alpha', status: 'ACTIVE', membership_status: 'ACTIVE', is_owner: true },
  { id: 'w2', name: t('layoutPreview.workspaceTwo'), slug: 'beta', status: 'ACTIVE', membership_status: 'ACTIVE', is_owner: false },
]

const variant = computed(() => (route.query.variant === 'platform' ? 'platform' : 'workspace'))
const cards = ['cardOne', 'cardTwo', 'cardThree'] as const
</script>

<template>
  <AppShell :variant="variant" :menu="menu" :user="user" :workspaces="workspaces" current-workspace-id="w1">
    <PageHeader
      :title="t('layoutPreview.title')"
      :description="t('layoutPreview.description')"
      :breadcrumb="[{ label: t('layoutPreview.parent'), to: `${base}/employees` }, { label: t('layoutPreview.current') }]"
    >
      <template #actions>
        <BaseButton>{{ t('layoutPreview.add') }}</BaseButton>
      </template>
    </PageHeader>
    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
      <section v-for="card in cards" :key="card" class="rounded-lg border border-line bg-surface-raised p-4 shadow-sm">
        <h2 class="text-base font-medium text-content-muted">{{ t(`layoutPreview.${card}`) }}</h2>
        <p class="mt-2 text-title font-semibold text-content">128</p>
      </section>
    </div>
  </AppShell>
</template>
