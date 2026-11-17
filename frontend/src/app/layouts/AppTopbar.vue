<script setup lang="ts">
import { computed } from 'vue'
import { Hexagon, Menu, PanelLeftClose, PanelLeftOpen } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import ThemeToggle from '@/app/layouts/ThemeToggle.vue'
import UserMenu from '@/app/layouts/UserMenu.vue'
import WorkspaceSwitcher from '@/app/layouts/WorkspaceSwitcher.vue'
import BaseBadge from '@/components/ui/BaseBadge.vue'
import BaseIconButton from '@/components/ui/BaseIconButton.vue'
import type { User, Workspace } from '@/types/auth'

// The bar across the top, 64px: the button of the sidebar (collapse it on a desktop, open the drawer on a phone), the
// name of the product, the workspace (or the platform badge), the theme and the person.
const props = defineProps<{
  variant: 'workspace' | 'platform'
  isDesktop: boolean
  collapsed: boolean
  drawerOpen: boolean
  user: User | null
  workspaces: Workspace[]
  currentWorkspaceId: string | null
}>()

const emit = defineEmits<{ toggleSidebar: []; selectWorkspace: [id: string]; logout: [] }>()

const { t } = useI18n()

const toggle = computed(() => {
  if (!props.isDesktop) return { icon: Menu, label: t('shell.openMenu'), expanded: props.drawerOpen }
  return props.collapsed
    ? { icon: PanelLeftOpen, label: t('shell.expandSidebar'), expanded: false }
    : { icon: PanelLeftClose, label: t('shell.collapseSidebar'), expanded: true }
})
</script>

<template>
  <header
    class="sticky top-0 z-30 flex items-center gap-2 border-b bg-surface-raised px-3 sm:gap-3 sm:px-4"
    :class="variant === 'platform' ? 'border-warning' : 'border-line'"
    :style="{ height: 'var(--topbar-height)' }"
  >
    <BaseIconButton
      :icon="toggle.icon"
      :aria-label="toggle.label"
      :aria-expanded="toggle.expanded"
      :aria-controls="isDesktop ? 'app-sidebar' : undefined"
      @click="emit('toggleSidebar')"
    />
    <div class="flex items-center gap-2 text-lg font-semibold text-content">
      <Hexagon class="size-6 shrink-0 text-primary" aria-hidden="true" />
      <span class="sr-only sm:not-sr-only">{{ t('app.name') }}</span>
    </div>
    <BaseBadge v-if="variant === 'platform'" variant="warning">{{ t('shell.platformBadge') }}</BaseBadge>
    <WorkspaceSwitcher v-else :workspaces="workspaces" :current-id="currentWorkspaceId" @select="emit('selectWorkspace', $event)" />
    <div class="ml-auto flex items-center gap-1 sm:gap-2">
      <ThemeToggle />
      <UserMenu v-if="user !== null" :user="user" @logout="emit('logout')" />
    </div>
  </header>
</template>
