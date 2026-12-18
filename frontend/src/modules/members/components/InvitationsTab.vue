<script setup lang="ts">
import { computed, ref } from 'vue'
import { Mail, UserRoundPlus, UserRoundX } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import BasePagination from '@/components/data-display/BasePagination.vue'
import BaseStatus from '@/components/data-display/BaseStatus.vue'
import BaseTable from '@/components/data-display/BaseTable.vue'
import BaseBadge from '@/components/ui/BaseBadge.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseIconButton from '@/components/ui/BaseIconButton.vue'
import BaseSelect, { type SelectOption } from '@/components/ui/BaseSelect.vue'
import { confirm } from '@/composables/useConfirm'
import { usePermission } from '@/composables/usePermission'
import { useTableQuery } from '@/composables/useTableQuery'
import { useToast } from '@/composables/useToast'
import { useRoleList } from '@/modules/authorization/composables/useRoles'
import InviteMembersDialog from '@/modules/members/components/InviteMembersDialog.vue'
import { useInvitationList, useInvitationMutations } from '@/modules/members/composables/useInvitations'
import { invitationErrorMessage } from '@/modules/members/invitationErrors'
import type { Invitation, InvitationStatus } from '@/modules/members/types'
import { isApiError } from '@/services/http'
import { STATUS_VARIANT } from '@/types/status'
import type { TableColumn } from '@/types/table'
import { formatDate, formatDateTime } from '@/utils/formatDate'

// The invitations of the workspace (the second tab of the members screen): who was invited, until when, and what became of it.
// An invitation that can still be accepted, or whose time is over, can be sent again or withdrawn; the ones that ended cannot.
const { t } = useI18n()
const permission = usePermission()
const toast = useToast()
const { resend, revoke } = useInvitationMutations()

const STATUSES: InvitationStatus[] = ['open', 'expired', 'accepted', 'revoked']
const ALL = '__all__'

const query = useTableQuery({ sortable: ['created_at', 'expires_at', 'email'], filterable: ['status'], defaultSort: '-created_at' })
const list = useInvitationList(query.apiParams)
// The roles an invitation names are shown by name to a person who may read roles, and only counted for the rest.
const canReadRoles = computed(() => permission.can('role.view'))
const roles = useRoleList({ per_page: 100, sort: 'name' }, canReadRoles)
const roleName = computed(() => new Map((roles.data.value?.data ?? []).map((role) => [role.id, role.name])))

const rows = computed(() => list.data.value?.data ?? [])
const total = computed(() => list.data.value?.meta.total ?? 0)
const inviting = ref(false)

const statusOptions = computed<SelectOption[]>(() => [{ value: ALL, label: t('invitations.allStatuses') }, ...STATUSES.map((status) => ({ value: status, label: t(`status.${status.toUpperCase()}`) }))])
const setStatus = (value: string) => query.setFilter('status', value === ALL ? null : value)

const columns = computed<TableColumn[]>(() => [
  { key: 'email', label: t('invitations.colEmail'), rowHeader: true, sortable: true },
  { key: 'status', label: t('invitations.colStatus') },
  { key: 'roles', label: t('invitations.colRoles') },
  { key: 'expires_at', label: t('invitations.colExpires'), sortable: true },
  { key: 'created_at', label: t('invitations.colSent'), sortable: true },
  { key: 'actions', label: t('invitations.colActions'), hideLabel: true, align: 'right' as const },
])

const filtered = computed(() => Object.keys(query.filters.value).length > 0)
// What can still be done with an invitation: only one that has not ended.
const endable = (invitation: Invitation) => invitation.status === 'open' || invitation.status === 'expired'

// 404 means somebody else dealt with it first: nothing is wrong, the list only needs to catch up (the mutation already asked it to).
function explain(error: unknown): void {
  if (!isApiError(error)) throw error
  const message = invitationErrorMessage(error, t)
  if (error.status === 404) toast.info(t('invitations.errorGone'))
  else if (message !== null) toast.error(message)
  else if (error.status === 409 || error.status === 422) toast.error(t('invitations.errorSave'))
  // 401, a plain 403, 429, server trouble and a lost network were already announced by the shared hooks.
}

async function sendAgain(invitation: Invitation): Promise<void> {
  try {
    await resend.mutateAsync(invitation.id)
    toast.success(t('invitations.resent', { email: invitation.email }))
  } catch (error) {
    explain(error)
  }
}

async function withdraw(invitation: Invitation): Promise<void> {
  const sure = await confirm({ title: t('invitations.revokeTitle', { email: invitation.email }), message: t('invitations.revokeMessage'), confirmLabel: t('invitations.revokeConfirm'), danger: true })
  if (!sure) return
  try {
    await revoke.mutateAsync(invitation.id)
    toast.success(t('invitations.revoked', { email: invitation.email }))
  } catch (error) {
    explain(error)
  }
}
</script>

<template>
  <div class="mb-4 flex flex-wrap items-end justify-between gap-3">
    <div class="w-full sm:w-64">
      <BaseSelect :label="t('invitations.filterStatus')" :options="statusOptions" :model-value="query.filters.value.status ?? ALL" @update:model-value="setStatus" />
    </div>
    <BaseButton @click="inviting = true">
      <UserRoundPlus class="size-4" aria-hidden="true" />
      {{ t('invitations.invite') }}
    </BaseButton>
  </div>

  <BaseTable
    :label="t('invitations.list')"
    :columns="columns"
    :rows="rows"
    :loading="list.isFetching.value"
    :error="list.isError.value ? t('invitations.loadFailed') : null"
    :sort="query.sort.value"
    default-sort="-created_at"
    :empty-title="filtered ? t('invitations.emptyFilteredTitle') : t('invitations.emptyTitle')"
    :empty-description="filtered ? t('invitations.emptyFilteredDescription') : t('invitations.emptyDescription')"
    @update:sort="query.setSort"
    @retry="list.refetch()"
  >
    <template #cell-email="{ row }">
      <span class="break-all font-medium text-content">{{ (row as Invitation).email }}</span>
    </template>
    <template #cell-status="{ row }">
      <BaseStatus :variant="STATUS_VARIANT[(row as Invitation).status.toUpperCase()] ?? 'neutral'" :label="t(`status.${(row as Invitation).status.toUpperCase()}`)" />
    </template>
    <template #cell-roles="{ row }">
      <div v-if="(row as Invitation).role_ids.length > 0" class="flex flex-wrap gap-1">
        <template v-if="canReadRoles">
          <BaseBadge v-for="id in (row as Invitation).role_ids" :key="id" variant="neutral">{{ roleName.get(id) ?? t('invitations.roleGone') }}</BaseBadge>
        </template>
        <span v-else class="text-sm text-content-muted">{{ t('invitations.roleCount', { count: (row as Invitation).role_ids.length }) }}</span>
      </div>
      <span v-else class="text-sm text-content-muted">{{ t('invitations.noRoles') }}</span>
    </template>
    <template #cell-expires_at="{ row }">{{ formatDateTime((row as Invitation).expires_at) }}</template>
    <template #cell-created_at="{ row }">{{ formatDate((row as Invitation).created_at) }}</template>
    <template #cell-actions="{ row }">
      <div v-if="endable(row as Invitation)" class="flex justify-end gap-1">
        <BaseIconButton
          :icon="Mail"
          :aria-label="t('invitations.resendTo', { email: (row as Invitation).email })"
          :loading="resend.isPending.value && resend.variables.value === (row as Invitation).id"
          @click="sendAgain(row as Invitation)"
        />
        <BaseIconButton :icon="UserRoundX" :aria-label="t('invitations.revokeOf', { email: (row as Invitation).email })" @click="withdraw(row as Invitation)" />
      </div>
    </template>
  </BaseTable>

  <BasePagination v-if="total > 0" :page="query.page.value" :per-page="query.perPage.value" :total="total" @update:page="query.setPage" @update:per-page="query.setPerPage" />

  <InviteMembersDialog v-model:open="inviting" />
</template>
