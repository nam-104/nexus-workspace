<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { Link2, UserCheck, UserCog, UserX } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import PageHeader from '@/app/layouts/PageHeader.vue'
import BaseAvatar from '@/components/data-display/BaseAvatar.vue'
import BasePagination from '@/components/data-display/BasePagination.vue'
import BaseStatus from '@/components/data-display/BaseStatus.vue'
import BaseTable from '@/components/data-display/BaseTable.vue'
import BaseBadge from '@/components/ui/BaseBadge.vue'
import BaseIconButton from '@/components/ui/BaseIconButton.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseSelect, { type SelectOption } from '@/components/ui/BaseSelect.vue'
import { useAuth } from '@/composables/useAuth'
import { confirm } from '@/composables/useConfirm'
import { usePermission } from '@/composables/usePermission'
import { useTableQuery } from '@/composables/useTableQuery'
import { useToast } from '@/composables/useToast'
import { useRoleList } from '@/modules/authorization/composables/useRoles'
import MemberEmployeeDialog from '@/modules/members/components/MemberEmployeeDialog.vue'
import MemberRolesDialog from '@/modules/members/components/MemberRolesDialog.vue'
import { useMemberList, useMemberMutations } from '@/modules/members/composables/useMembers'
import { memberErrorMessage } from '@/modules/members/memberErrors'
import type { Member } from '@/modules/members/types'
import { isApiError } from '@/services/http'
import { STATUS_VARIANT } from '@/types/status'
import type { TableColumn } from '@/types/table'
import { formatDate } from '@/utils/formatDate'

// The people of the workspace: a paged list that can be searched (name or e-mail) and filtered by role and status. Everything
// that decides which rows are shown lives in the URL, so F5, the back button and a shared link keep it.
const { t } = useI18n()
const permission = usePermission()
const auth = useAuth()
const toast = useToast()
const { suspend, reactivate } = useMemberMutations()

const STATUSES = ['ACTIVE', 'INVITED', 'SUSPENDED']
// A select cannot hold an empty value, so "everything" has a word of its own.
const ALL = '__all__'
const SEARCH_DELAY = 300

const query = useTableQuery({ sortable: ['created_at'], filterable: ['role_id', 'membership_status'], defaultSort: '-created_at' })
const list = useMemberList(query.apiParams)
const roles = useRoleList({ per_page: 100, sort: 'name' })

const rows = computed(() => list.data.value?.data ?? [])
const total = computed(() => list.data.value?.meta.total ?? 0)
const editing = ref<Member | null>(null)
const dialogOpen = ref(false)
const linking = ref<Member | null>(null)
const linkOpen = ref(false)

// The box follows what is typed at once, the list only after a pause (one request per word, not per key).
const text = ref(query.search.value)
let timer: ReturnType<typeof setTimeout> | undefined
watch(text, (value) => {
  clearTimeout(timer)
  timer = setTimeout(() => {
    if (value.trim() !== query.search.value) void query.setSearch(value)
  }, SEARCH_DELAY)
})
// The back button changes the address: the box follows it.
watch(query.search, (value) => {
  if (value !== text.value.trim()) text.value = value
})
onBeforeUnmount(() => clearTimeout(timer))

const roleOptions = computed<SelectOption[]>(() => [{ value: ALL, label: t('members.allRoles') }, ...(roles.data.value?.data ?? []).map((role) => ({ value: role.id, label: role.name }))])
const statusOptions = computed<SelectOption[]>(() => [{ value: ALL, label: t('members.allStatuses') }, ...STATUSES.map((status) => ({ value: status, label: t(`status.${status}`) }))])
const setFilter = (name: string, value: string) => query.setFilter(name, value === ALL ? null : value)

// Roles are given with role.assign; status and the employee link are member.update (the link also needs employee.view to find the employee).
const canAssign = computed(() => permission.can('role.assign'))
const canManage = computed(() => permission.can('member.update'))
const canLink = computed(() => canManage.value && permission.can('employee.view'))

const columns = computed<TableColumn[]>(() => [
  { key: 'member', label: t('members.colMember'), rowHeader: true },
  { key: 'roles', label: t('members.colRoles') },
  { key: 'membership_status', label: t('members.colStatus') },
  { key: 'created_at', label: t('members.colJoined'), sortable: true },
  ...(canAssign.value || canManage.value ? [{ key: 'actions', label: t('members.colActions'), hideLabel: true, align: 'right' as const }] : []),
])

const displayName = (member: Member) => member.full_name || member.email

// Why the roles of a row cannot be changed here, or null when they can (the endpoint refuses the same cases).
function lockedReason(member: Member): string | null {
  if (member.id === auth.user?.id) return t('members.lockedSelf')
  if (member.is_owner) return t('members.lockedOwner')
  if (member.membership_status === 'SUSPENDED') return t('members.lockedSuspended')
  return null
}

// Why a member cannot be suspended, or null (the endpoint refuses the same cases). A suspended member is let back instead, never locked.
function suspendLockedReason(member: Member): string | null {
  if (member.id === auth.user?.id) return t('members.lockedSuspendSelf')
  if (member.is_owner) return t('members.lockedSuspendOwner')
  if (member.membership_status === 'INVITED') return t('members.lockedInvited')
  return null
}

const linkLockedReason = (member: Member): string | null => (member.membership_status === 'INVITED' ? t('members.lockedInvited') : null)

// What a refused status change says; the list catches up by itself (the mutations invalidate on settle). 401, a plain 403,
// 429, server trouble and a lost network were already announced by the shared hooks.
function explain(error: unknown): void {
  if (!isApiError(error)) throw error
  const message = memberErrorMessage(error, t)
  if (error.status === 404) toast.info(t('members.errorGone'))
  else if (message !== null) toast.error(message)
  else if (error.status === 409 || error.status === 422) toast.error(t('members.errorStatusSave'))
}

async function askSuspend(member: Member): Promise<void> {
  const name = displayName(member)
  const sure = await confirm({ title: t('members.suspendTitle', { name }), message: t('members.suspendMessage'), confirmLabel: t('members.suspendConfirm'), danger: true })
  if (!sure) return
  try {
    await suspend.mutateAsync({ userId: member.id, reason: null })
    toast.success(t('members.suspended', { name }))
  } catch (error) {
    explain(error)
  }
}

async function letBack(member: Member): Promise<void> {
  try {
    await reactivate.mutateAsync(member.id)
    toast.success(t('members.reactivated', { name: displayName(member) }))
  } catch (error) {
    explain(error)
  }
}

function link(member: Member): void {
  linking.value = member
  linkOpen.value = true
}

function edit(member: Member): void {
  editing.value = member
  dialogOpen.value = true
}

const filtered = computed(() => query.search.value !== '' || Object.keys(query.filters.value).length > 0)
</script>

<template>
  <PageHeader :description="t('members.subtitle')" />

  <div class="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_minmax(0,1fr)]">
    <BaseInput v-model="text" type="search" :label="t('members.search')" :placeholder="t('members.searchPlaceholder')" autocomplete="off" />
    <BaseSelect :label="t('members.filterRole')" :options="roleOptions" :model-value="query.filters.value.role_id ?? ALL" @update:model-value="setFilter('role_id', $event)" />
    <BaseSelect :label="t('members.filterStatus')" :options="statusOptions" :model-value="query.filters.value.membership_status ?? ALL" @update:model-value="setFilter('membership_status', $event)" />
  </div>

  <BaseTable
    :label="t('members.list')"
    :columns="columns"
    :rows="rows"
    :loading="list.isFetching.value"
    :error="list.isError.value ? t('members.loadFailed') : null"
    :sort="query.sort.value"
    default-sort="-created_at"
    :empty-title="filtered ? t('members.emptyFilteredTitle') : t('members.emptyTitle')"
    :empty-description="filtered ? t('members.emptyFilteredDescription') : t('members.emptyDescription')"
    @update:sort="query.setSort"
    @retry="list.refetch()"
  >
    <template #cell-member="{ row }">
      <div class="flex min-w-0 items-center gap-3">
        <BaseAvatar :name="displayName(row as Member)" />
        <div class="flex min-w-0 flex-col">
          <span class="truncate font-medium text-content">{{ displayName(row as Member) }}</span>
          <span class="truncate text-sm text-content-muted">{{ (row as Member).email }}</span>
        </div>
      </div>
    </template>
    <template #cell-roles="{ row }">
      <div class="flex flex-wrap gap-1">
        <BaseBadge v-if="(row as Member).is_owner" variant="info">{{ t('members.owner') }}</BaseBadge>
        <BaseBadge v-for="role in (row as Member).roles.filter((item) => item.code !== 'owner')" :key="role.id" variant="neutral">{{ role.name }}</BaseBadge>
        <span v-if="!(row as Member).is_owner && (row as Member).roles.length === 0" class="text-sm text-content-muted">{{ t('members.noRoles') }}</span>
      </div>
    </template>
    <template #cell-membership_status="{ row }">
      <div class="flex flex-col items-start gap-0.5">
        <BaseStatus :variant="STATUS_VARIANT[(row as Member).membership_status] ?? 'neutral'" :label="t(`status.${(row as Member).membership_status}`)" />
        <span v-if="(row as Member).membership_status === 'SUSPENDED'" class="text-sm text-content-muted">
          {{ (row as Member).suspension_reason === 'EMPLOYEE_TERMINATED' ? t('members.suspendedByEmployee') : t('members.suspendedByHand') }}
        </span>
      </div>
    </template>
    <template #cell-created_at="{ row }">{{ formatDate((row as Member).joined_at) }}</template>
    <template #cell-actions="{ row }">
      <div class="flex justify-end gap-1">
        <BaseIconButton
          v-if="canAssign"
          :icon="UserCog"
          :aria-label="lockedReason(row as Member) ?? t('members.changeRoles', { name: displayName(row as Member) })"
          :disabled="lockedReason(row as Member) !== null"
          @click="edit(row as Member)"
        />
        <BaseIconButton
          v-if="canLink"
          :icon="Link2"
          :aria-label="linkLockedReason(row as Member) ?? t('members.employeeOf', { name: displayName(row as Member) })"
          :disabled="linkLockedReason(row as Member) !== null"
          @click="link(row as Member)"
        />
        <BaseIconButton
          v-if="canManage && (row as Member).membership_status === 'SUSPENDED'"
          :icon="UserCheck"
          :aria-label="t('members.reactivateOf', { name: displayName(row as Member) })"
          :loading="reactivate.isPending.value && reactivate.variables.value === (row as Member).id"
          @click="letBack(row as Member)"
        />
        <BaseIconButton
          v-else-if="canManage"
          :icon="UserX"
          :aria-label="suspendLockedReason(row as Member) ?? t('members.suspendOf', { name: displayName(row as Member) })"
          :disabled="suspendLockedReason(row as Member) !== null"
          @click="askSuspend(row as Member)"
        />
      </div>
    </template>
  </BaseTable>

  <BasePagination
    v-if="total > 0"
    :page="query.page.value"
    :per-page="query.perPage.value"
    :total="total"
    @update:page="query.setPage"
    @update:per-page="query.setPerPage"
  />

  <MemberRolesDialog v-if="editing" v-model:open="dialogOpen" :member="editing" />
  <MemberEmployeeDialog v-if="linking" v-model:open="linkOpen" :member="linking" />
</template>
