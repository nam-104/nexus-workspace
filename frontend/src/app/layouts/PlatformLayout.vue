<script setup lang="ts">
import { computed } from 'vue'
import { useRouter } from 'vue-router'
import AppShell from '@/app/layouts/AppShell.vue'
import { PLATFORM_MENU } from '@/app/navigation/menu'
import { visibleMenu } from '@/app/navigation/visibleMenu'
import { useAuth } from '@/composables/useAuth'
import { usePermission } from '@/composables/usePermission'

// The frame of the platform administration (/admin/*): the same shell, marked as the platform, with no workspace to
// choose. Who may open it is decided by the permission of each route, like everywhere else. No route uses it yet.
const router = useRouter()
const auth = useAuth()
const permission = usePermission()

const menu = computed(() => visibleMenu(PLATFORM_MENU, permission.canAny))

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
  <AppShell variant="platform" :menu="menu" :user="auth.user" @logout="logout">
    <slot />
  </AppShell>
</template>
