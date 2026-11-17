<script setup lang="ts">
import { computed } from 'vue'
import { useRouter } from 'vue-router'
import AppShell from '@/app/layouts/AppShell.vue'
import { APP_MENU } from '@/app/navigation/menu'
import { visibleMenu } from '@/app/navigation/visibleMenu'
import { useAuth } from '@/composables/useAuth'
import { usePermission } from '@/composables/usePermission'
import { useTenant } from '@/composables/useTenant'

// The frame of the pages of a workspace, wired to who is signed in, the workspaces and the permissions.
const router = useRouter()
const auth = useAuth()
const tenant = useTenant()
const permission = usePermission()

const menu = computed(() => visibleMenu(APP_MENU, permission.canAny))

// Another workspace has other data and other permissions: start again from its home page rather than leave the person
// on a page they may not be allowed to see there.
function selectWorkspace(id: string): void {
  if (tenant.select(id)) void router.push({ name: 'home' })
}

async function logout(): Promise<void> {
  try {
    await auth.logout()
  } catch {
    // The session is gone from this browser either way (useAuth clears it), and the failure was already reported.
  }
  await router.push({ name: 'login' })
}
</script>

<template>
  <AppShell
    variant="workspace"
    :menu="menu"
    :user="auth.user"
    :workspaces="tenant.eligible"
    :current-workspace-id="tenant.currentId"
    @select-workspace="selectWorkspace"
    @logout="logout"
  >
    <slot />
  </AppShell>
</template>
