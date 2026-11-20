<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { Pencil, Trash2, TriangleAlert } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import { onBeforeRouteLeave, RouterLink, useRoute, useRouter } from 'vue-router'
import PageHeader from '@/app/layouts/PageHeader.vue'
import EmptyState from '@/components/data-display/EmptyState.vue'
import BaseBadge from '@/components/ui/BaseBadge.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseSkeleton from '@/components/ui/BaseSkeleton.vue'
import { confirm } from '@/composables/useConfirm'
import { usePermission } from '@/composables/usePermission'
import { useToast } from '@/composables/useToast'
import RenameRoleDialog from '@/modules/authorization/components/RenameRoleDialog.vue'
import RolePermissionMatrix from '@/modules/authorization/components/RolePermissionMatrix.vue'
import { usePermissionCatalog, useRole, useRoleMutations } from '@/modules/authorization/composables/useRoles'
import { permissionLabelKey } from '@/modules/authorization/permissionText'
import { missingPermissions, roleErrorMessage } from '@/modules/authorization/roleErrors'
import type { PermissionInfo, Role } from '@/modules/authorization/types'
import { isApiError } from '@/services/http'
import type { DataScope } from '@/types/auth'
import { formatDateTime } from '@/utils/formatDate'

// One role: who it is, the permissions it holds (read-only until "edit"), and what may be done to it. The edit keeps a
// draft: nothing is sent until "save", and leaving with unsaved changes asks first.
const { t, te } = useI18n()
const route = useRoute()
const router = useRouter()
const permission = usePermission()
const toast = useToast()

const id = computed(() => String(route.params.id))
const roleQuery = useRole(id)
const catalogQuery = usePermissionCatalog()
const { replacePermissions, remove } = useRoleMutations()

const role = computed(() => roleQuery.data.value ?? null)
const catalog = computed<PermissionInfo[]>(() => catalogQuery.data.value?.data ?? [])
const notFound = computed(() => isApiError(roleQuery.error.value) && roleQuery.error.value.status === 404)
const loadFailed = computed(() => (roleQuery.isError.value && !notFound.value) || catalogQuery.isError.value)
const loading = computed(() => (roleQuery.isPending.value || catalogQuery.isPending.value) && !loadFailed.value && !notFound.value)

const canUpdate = computed(() => permission.can('role.update') && role.value?.editable === true)
const canDelete = computed(() => permission.can('role.delete') && role.value !== null && !role.value.is_system)

// What the server holds, as code => scope.
const saved = computed<Record<string, DataScope>>(() => Object.fromEntries((role.value?.permissions ?? []).map((grant) => [grant.code, grant.data_scope])))

const editing = ref(false)
const draft = ref<Record<string, DataScope>>({})
const renaming = ref(false)
const saveError = ref<string | null>(null)
const exceeds = ref<string[]>([])

const changedCount = computed(() => {
  const codes = new Set([...Object.keys(saved.value), ...Object.keys(draft.value)])
  return [...codes].filter((code) => saved.value[code] !== draft.value[code]).length
})
const dirty = computed(() => editing.value && changedCount.value > 0)

function startEditing(): void {
  draft.value = { ...saved.value }
  saveError.value = null
  exceeds.value = []
  editing.value = true
}

async function discard(): Promise<void> {
  if (dirty.value && !(await askToLeave())) return
  editing.value = false
  saveError.value = null
  exceeds.value = []
}

async function askToLeave(): Promise<boolean> {
  return confirm({ title: t('roles.unsavedTitle'), message: t('roles.unsavedMessage'), confirmLabel: t('roles.unsavedConfirm'), cancelLabel: t('roles.unsavedStay'), danger: true })
}

async function save(): Promise<void> {
  if (role.value === null || replacePermissions.isPending.value) return
  saveError.value = null
  exceeds.value = []
  const permissions = catalog.value.filter((entry) => draft.value[entry.code] !== undefined).map((entry) => (entry.scoped ? { code: entry.code, data_scope: draft.value[entry.code] } : { code: entry.code }))
  try {
    await replacePermissions.mutateAsync({ id: role.value.id, permissions })
    editing.value = false
    toast.success(t('roles.saved'))
  } catch (error) {
    if (!isApiError(error)) throw error
    exceeds.value = missingPermissions(error)
    saveError.value = roleErrorMessage(error, t) ?? (error.status === 422 ? t('roles.errorSave') : null)
    // The draft stays: the person keeps what they chose and can change it, or ask someone with more permissions.
  }
}

async function removeRole(current: Role): Promise<void> {
  const sure = await confirm({ title: t('roles.deleteTitle', { name: current.name }), message: t('roles.deleteMessage'), confirmLabel: t('roles.delete'), danger: true })
  if (!sure) return
  try {
    await remove.mutateAsync(current.id)
    toast.success(t('roles.deleted', { name: current.name }))
    await router.push({ name: 'roles' })
  } catch (error) {
    if (!isApiError(error)) throw error
    const message = roleErrorMessage(error, t)
    if (message !== null) toast.error(message)
  }
}

const label = (code: string) => (te(`permissionLabels.${permissionLabelKey(code)}`) ? t(`permissionLabels.${permissionLabelKey(code)}`) : code)

// A change in the matrix that is not saved is not lost by a click on another link, a back button or a closed tab.
onBeforeRouteLeave(async () => (dirty.value ? await askToLeave() : true))

function warnBeforeUnload(event: BeforeUnloadEvent): void {
  if (dirty.value) event.preventDefault()
}

onMounted(() => window.addEventListener('beforeunload', warnBeforeUnload))
onBeforeUnmount(() => window.removeEventListener('beforeunload', warnBeforeUnload))

// Another role (the id of the address changed) starts from its own saved state.
watch(id, () => {
  editing.value = false
})
</script>

<template>
  <div v-if="loading" class="flex flex-col gap-4" aria-busy="true" :aria-label="t('table.loading')">
    <BaseSkeleton width="16rem" height="2rem" />
    <BaseSkeleton shape="block" height="6rem" />
    <BaseSkeleton shape="block" height="12rem" />
  </div>

  <EmptyState v-else-if="notFound" :title="t('roles.notFoundTitle')" :description="t('roles.notFoundDescription')">
    <template #action>
      <RouterLink :to="{ name: 'roles' }" class="focus-ring rounded-sm font-medium text-primary hover:underline">{{ t('roles.back') }}</RouterLink>
    </template>
  </EmptyState>

  <EmptyState v-else-if="loadFailed" :title="t('roles.errorLoad')" :icon="TriangleAlert">
    <template #action>
      <BaseButton variant="secondary" @click="roleQuery.refetch(); catalogQuery.refetch()">{{ t('table.retry') }}</BaseButton>
    </template>
  </EmptyState>

  <template v-else-if="role !== null">
    <PageHeader :title="role.name" :breadcrumb="[{ label: t('roles.title'), to: '/roles' }, { label: role.name }]">
      <template #actions>
        <BaseButton v-if="canUpdate && !editing" @click="startEditing">
          <Pencil class="size-4" aria-hidden="true" />
          {{ t('roles.edit') }}
        </BaseButton>
        <BaseButton v-if="canUpdate && !editing" variant="secondary" @click="renaming = true">{{ t('roles.rename') }}</BaseButton>
        <BaseButton v-if="canDelete && !editing" variant="danger" :loading="remove.isPending.value" @click="removeRole(role)">
          <Trash2 class="size-4" aria-hidden="true" />
          {{ t('roles.delete') }}
        </BaseButton>
      </template>
    </PageHeader>

    <dl class="mb-6 grid grid-cols-1 gap-4 rounded-lg border border-line bg-surface-raised p-4 sm:grid-cols-2 lg:grid-cols-4">
      <div class="flex flex-col gap-1">
        <dt class="text-sm text-content-muted">{{ t('roles.infoCode') }}</dt>
        <dd class="text-base break-all text-content">{{ role.code }}</dd>
      </div>
      <div class="flex flex-col gap-1">
        <dt class="text-sm text-content-muted">{{ t('roles.infoType') }}</dt>
        <dd><BaseBadge :variant="role.is_system ? 'info' : 'neutral'">{{ role.is_system ? t('roles.typeSystem') : t('roles.typeCustom') }}</BaseBadge></dd>
      </div>
      <div class="flex flex-col gap-1">
        <dt class="text-sm text-content-muted">{{ t('roles.infoCreated') }}</dt>
        <dd class="text-base text-content">{{ formatDateTime(role.created_at) }}</dd>
      </div>
      <div class="flex flex-col gap-1">
        <dt class="text-sm text-content-muted">{{ t('roles.infoUpdated') }}</dt>
        <dd class="text-base text-content">{{ formatDateTime(role.updated_at) }}</dd>
      </div>
    </dl>

    <p v-if="!role.editable" class="mb-4 rounded-md border border-info bg-info-soft px-3 py-2 text-sm text-info-ink" role="note">{{ t('roles.ownerNote') }}</p>
    <p v-else-if="!canUpdate" class="mb-4 text-sm text-content-muted" role="note">{{ t('roles.readOnlyNote') }}</p>

    <div v-if="saveError || exceeds.length > 0" class="mb-4 rounded-md border border-danger bg-danger-soft px-3 py-2 text-sm text-danger-ink" role="alert">
      <p v-if="saveError">{{ saveError }}</p>
      <ul v-if="exceeds.length > 0" class="mt-1 list-disc pl-5">
        <li v-for="code in exceeds" :key="code">{{ label(code) }}</li>
      </ul>
    </div>

    <div class="mb-3 flex flex-col gap-1">
      <h2 class="text-lg font-semibold text-content">{{ t('roles.matrix') }}</h2>
      <p class="text-sm text-content-muted">{{ t('roles.matrixHint') }}</p>
    </div>

    <RolePermissionMatrix v-if="editing" v-model="draft" :catalog="catalog" :baseline="saved" editable />
    <RolePermissionMatrix v-else :model-value="saved" :catalog="catalog" />

    <div v-if="editing" class="sticky bottom-0 z-20 -mx-4 mt-6 flex flex-wrap items-center justify-between gap-3 border-t border-line bg-surface-raised px-4 py-3 sm:mx-0 sm:rounded-lg sm:border" role="region" :aria-label="t('roles.edit')">
      <p class="text-sm text-content-muted" role="status">{{ t('roles.changedCount', { count: changedCount }) }}</p>
      <div class="flex gap-2">
        <BaseButton variant="secondary" @click="discard">{{ t('roles.discard') }}</BaseButton>
        <BaseButton :loading="replacePermissions.isPending.value" :disabled="changedCount === 0" @click="save">{{ t('roles.save') }}</BaseButton>
      </div>
    </div>

    <RenameRoleDialog v-model:open="renaming" :role="role" @renamed="toast.success(t('roles.renamed'))" />
  </template>
</template>
