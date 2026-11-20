<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { Building2, ChevronRight, LogOut, TriangleAlert, UsersRound } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import BaseStatus from '@/components/data-display/BaseStatus.vue'
import EmptyState from '@/components/data-display/EmptyState.vue'
import BaseBadge from '@/components/ui/BaseBadge.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseSkeleton from '@/components/ui/BaseSkeleton.vue'
import { safeRedirect } from '@/app/router/redirect'
import { useAuth } from '@/composables/useAuth'
import { isEligible, useTenant } from '@/composables/useTenant'
import { statusVariant } from '@/types/status'
import type { Workspace } from '@/types/auth'

// Where a person chooses the workspace to work in: the first time with several, and again when the one they were in is
// gone. A person with just one workspace never sees this page (useTenant picks it and the page moves on at once).
const { t, te } = useI18n()
const route = useRoute()
const router = useRouter()
const auth = useAuth()
const tenant = useTenant()

const state = ref<'loading' | 'ready' | 'error'>('loading')

const reason = computed(() => {
  const value = Array.isArray(route.query.reason) ? route.query.reason[0] : route.query.reason
  return value === 'removed' || value === 'unavailable' ? value : null
})

const empty = computed(() => tenant.workspaces.length === 0)
const allBlocked = computed(() => tenant.workspaces.length > 0 && tenant.eligible.length === 0)

async function load(): Promise<void> {
  state.value = 'loading'
  try {
    // Always asked again: what was true when the person last looked (the reason they are here) may have changed.
    await tenant.load()
    state.value = 'ready'
  } catch {
    // The shared hooks already told the person about a server or network failure.
    state.value = 'error'
    return
  }
  // One workspace to enter: no choice to make.
  if (tenant.eligible.length === 1 && tenant.current !== null) await router.replace(safeRedirect(route.query.redirect))
}

onMounted(load)

async function choose(workspace: Workspace): Promise<void> {
  if (!tenant.select(workspace.id)) return
  await router.push(safeRedirect(route.query.redirect))
}

async function logout(): Promise<void> {
  try {
    await auth.logout()
  } catch {
    // The session is gone from this browser either way, and the failure was already reported.
  }
  await router.push({ name: 'login' })
}

function statusLabel(code: string): string {
  return te(`status.${code}`) ? t(`status.${code}`) : code
}

// Why a workspace cannot be entered, in words: the workspace itself, or the person's place in it.
function blockedReason(workspace: Workspace): { variant: ReturnType<typeof statusVariant>; label: string } {
  if (workspace.status !== 'ACTIVE') return { variant: statusVariant(workspace.status), label: t('workspaces.workspaceStatus', { status: statusLabel(workspace.status) }) }
  return { variant: statusVariant(workspace.membership_status), label: t('workspaces.membershipStatus', { status: statusLabel(workspace.membership_status) }) }
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <div class="flex flex-col gap-1">
      <h1 class="text-title font-semibold text-content">{{ t('shell.workspaces') }}</h1>
      <p class="text-base text-content-muted">{{ t('workspaces.subtitle') }}</p>
    </div>

    <p v-if="reason !== null" class="flex items-start gap-2 rounded-md border border-warning bg-warning-soft px-3 py-2 text-sm text-warning-ink" role="status">
      <TriangleAlert class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
      <span>{{ t(`workspaces.${reason}`) }}</span>
    </p>

    <div v-if="state === 'loading'" class="flex flex-col gap-3" aria-busy="true" :aria-label="t('workspaces.loading')">
      <BaseSkeleton v-for="n in 3" :key="n" shape="block" height="4.25rem" />
    </div>

    <EmptyState v-else-if="state === 'error'" :title="t('workspaces.errorTitle')" :icon="TriangleAlert">
      <template #action>
        <BaseButton variant="secondary" @click="load">{{ t('workspaces.retry') }}</BaseButton>
      </template>
    </EmptyState>

    <EmptyState v-else-if="empty" :title="t('workspaces.emptyTitle')" :description="t('workspaces.emptyDescription')" :icon="UsersRound" />

    <template v-else>
      <p v-if="allBlocked" class="text-sm text-content-muted" role="status">{{ t('workspaces.allBlocked') }}</p>
      <ul class="flex flex-col gap-3" :aria-label="t('workspaces.list')">
        <li v-for="workspace in tenant.workspaces" :key="workspace.id">
          <button
            v-if="isEligible(workspace)"
            type="button"
            class="focus-ring flex w-full items-center gap-3 rounded-lg border border-line-strong bg-surface-raised p-3 text-left transition-colors hover:bg-surface-muted"
            @click="choose(workspace)"
          >
            <span class="flex size-10 shrink-0 items-center justify-center rounded-md bg-info-soft text-info-ink"><Building2 class="size-5" aria-hidden="true" /></span>
            <span class="flex min-w-0 flex-1 flex-col gap-0.5">
              <span class="truncate text-base font-medium text-content">{{ workspace.name }}</span>
              <span class="flex flex-wrap items-center gap-1.5">
                <span class="truncate text-sm text-content-muted">{{ workspace.slug }}</span>
                <BaseBadge v-if="workspace.is_owner" variant="primary">{{ t('workspaces.owner') }}</BaseBadge>
                <BaseBadge v-if="workspace.id === tenant.currentId" variant="success">{{ t('workspaces.current') }}</BaseBadge>
              </span>
            </span>
            <ChevronRight class="size-5 shrink-0 text-content-muted" aria-hidden="true" />
          </button>
          <div v-else class="flex w-full items-center gap-3 rounded-lg border border-line bg-surface-muted p-3" aria-disabled="true">
            <span class="flex size-10 shrink-0 items-center justify-center rounded-md bg-surface text-content-muted"><Building2 class="size-5" aria-hidden="true" /></span>
            <span class="flex min-w-0 flex-1 flex-col gap-1">
              <span class="truncate text-base font-medium text-content-muted">{{ workspace.name }}</span>
              <span class="flex flex-wrap items-center gap-1.5">
                <BaseStatus :variant="blockedReason(workspace).variant" :label="blockedReason(workspace).label" />
                <BaseBadge v-if="workspace.is_owner" variant="neutral">{{ t('workspaces.owner') }}</BaseBadge>
              </span>
            </span>
          </div>
        </li>
      </ul>
    </template>

    <div class="flex justify-center border-t border-line pt-4">
      <BaseButton variant="ghost" @click="logout">
        <LogOut class="size-4" aria-hidden="true" />
        {{ t('shell.logout') }}
      </BaseButton>
    </div>
  </div>
</template>
