<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute } from 'vue-router'
import AppSidebar from '@/app/layouts/AppSidebar.vue'
import AppTopbar from '@/app/layouts/AppTopbar.vue'
import type { MenuItem } from '@/app/navigation/menu'
import BaseDrawer from '@/components/ui/BaseDrawer.vue'
import { useSidebar } from '@/composables/useSidebar'
import type { User, Workspace } from '@/types/auth'

// The frame of every page after sign-in: topbar, sidebar (a drawer on a phone) and the page. It knows nothing of the
// stores: the layouts that use it hand in the person, the workspaces and the menu already filtered by permission.
defineProps<{
  variant: 'workspace' | 'platform'
  menu: MenuItem[]
  user: User | null
  workspaces?: Workspace[]
  currentWorkspaceId?: string | null
}>()

const emit = defineEmits<{ selectWorkspace: [id: string]; logout: [] }>()

const { t } = useI18n()
const route = useRoute()
const sidebar = useSidebar()

const main = ref<HTMLElement | null>(null)

// The link at the very top of the page: a keyboard user skips the topbar and the menu. The browser's own jump to
// #main-content would also leave the focus behind, so the focus is moved by hand.
function skip(): void {
  main.value?.focus()
}

// The drawer is never open on a desktop (the sidebar store closes it as the window grows), so it needs no condition.
// A link chosen in the drawer takes the person to the page, and the drawer gets out of the way.
watch(() => route.fullPath, () => sidebar.closeDrawer())
</script>

<template>
  <div class="flex min-h-screen flex-col bg-surface text-content">
    <a
      href="#main-content"
      class="focus-ring sr-only rounded-md bg-primary px-4 py-2 text-base font-medium text-primary-contrast focus:not-sr-only focus:fixed focus:top-2 focus:left-2 focus:z-50"
      @click.prevent="skip"
    >
      {{ t('shell.skipToContent') }}
    </a>

    <AppTopbar
      :variant="variant"
      :is-desktop="sidebar.isDesktop"
      :collapsed="sidebar.collapsed"
      :drawer-open="sidebar.drawerOpen"
      :user="user"
      :workspaces="workspaces ?? []"
      :current-workspace-id="currentWorkspaceId ?? null"
      @toggle-sidebar="sidebar.toggle()"
      @select-workspace="emit('selectWorkspace', $event)"
      @logout="emit('logout')"
    />

    <div class="flex flex-1 items-start">
      <aside
        v-if="sidebar.isDesktop"
        id="app-sidebar"
        class="sticky shrink-0 overflow-y-auto border-r border-line bg-surface-raised"
        :style="{
          top: 'var(--topbar-height)',
          height: 'calc(100vh - var(--topbar-height))',
          width: sidebar.collapsed ? 'var(--sidebar-width-collapsed)' : 'var(--sidebar-width)',
        }"
      >
        <AppSidebar :items="menu" :collapsed="sidebar.collapsed" :label="t('shell.menu')" />
      </aside>

      <main id="main-content" ref="main" tabindex="-1" class="min-w-0 flex-1 p-4 outline-none sm:p-6">
        <slot />
      </main>
    </div>

    <BaseDrawer
      :open="sidebar.drawerOpen"
      :title="t('shell.menu')"
      :close-label="t('common.close')"
      side="left"
      @update:open="sidebar.drawerOpen = $event"
    >
      <AppSidebar :items="menu" :collapsed="false" :label="t('shell.menu')" />
    </BaseDrawer>
  </div>
</template>
