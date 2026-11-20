import { computed, ref } from 'vue'
import { defineStore } from 'pinia'
import { authApi } from '@/services/api/auth'
import type { Workspace } from '@/types/auth'

// The workspace the person is working in: the id goes out as X-Tenant-ID. The choice is remembered in sessionStorage
// (an id is not a secret, and the server checks membership on every request): one workspace per browser tab, so two
// tabs on two workspaces never overwrite each other, and F5 keeps it. Only a workspace that is active, with an active
// membership, can be chosen.
const STORAGE_KEY = 'nexus.tenant'

// Before 14.3 the choice lived in localStorage, shared by every tab; that copy is dropped, never read.
try {
  localStorage.removeItem(STORAGE_KEY)
} catch {
  // Blocked storage: nothing to drop.
}

export function isEligible(workspace: Workspace): boolean {
  return workspace.status === 'ACTIVE' && workspace.membership_status === 'ACTIVE'
}

function readStored(): string | null {
  try {
    return sessionStorage.getItem(STORAGE_KEY)
  } catch {
    return null
  }
}

function writeStored(id: string | null): void {
  try {
    if (id === null) sessionStorage.removeItem(STORAGE_KEY)
    else sessionStorage.setItem(STORAGE_KEY, id)
  } catch {
    // Private mode or blocked storage: the choice is simply not remembered.
  }
}

export const useTenant = defineStore('tenant', () => {
  const workspaces = ref<Workspace[]>([])
  const status = ref<'idle' | 'loading' | 'ready'>('idle')
  const currentId = ref<string | null>(readStored())
  let inflight: Promise<void> | null = null

  const eligible = computed(() => workspaces.value.filter(isEligible))
  const current = computed(() => eligible.value.find((workspace) => workspace.id === currentId.value) ?? null)

  function setCurrent(id: string | null): void {
    currentId.value = id
    writeStored(id)
  }

  // Reads the list, keeps the remembered choice only if it is still allowed, and picks the workspace itself when the
  // person has just one.
  function load(): Promise<void> {
    inflight ??= (async () => {
      status.value = 'loading'
      // After a reset (a session that ended) the remembered choice is still in storage.
      if (currentId.value === null) currentId.value = readStored()
      try {
        workspaces.value = await authApi.workspaces()
        if (currentId.value !== null && current.value === null) setCurrent(null)
        const only = eligible.value[0]
        if (currentId.value === null && eligible.value.length === 1 && only !== undefined) setCurrent(only.id)
        status.value = 'ready'
      } catch (error) {
        status.value = 'idle'
        throw error
      } finally {
        inflight = null
      }
    })()
    return inflight
  }

  function select(id: string): boolean {
    if (!eligible.value.some((workspace) => workspace.id === id)) return false
    if (currentId.value !== id) setCurrent(id)
    return true
  }

  // The choice is no longer valid (the server said so): forget it, so the person is asked again.
  function forget(): void {
    setCurrent(null)
  }

  // Signing out: nothing of the person stays in memory; the remembered choice stays unless forget() is called.
  function reset(): void {
    workspaces.value = []
    status.value = 'idle'
    currentId.value = null
    inflight = null
  }

  return { workspaces, status, currentId, eligible, current, load, select, forget, reset }
})
