<script setup lang="ts">
import { computed, ref } from 'vue'
import { UserCog, UserMinus, UserPlus } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import BasePagination from '@/components/data-display/BasePagination.vue'
import BaseStatus from '@/components/data-display/BaseStatus.vue'
import BaseTable from '@/components/data-display/BaseTable.vue'
import BaseBadge from '@/components/ui/BaseBadge.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseIconButton from '@/components/ui/BaseIconButton.vue'
import { useAuth } from '@/composables/useAuth'
import { confirm } from '@/composables/useConfirm'
import { usePermission } from '@/composables/usePermission'
import { useTableQuery } from '@/composables/useTableQuery'
import { useToast } from '@/composables/useToast'
import AddWorkspaceMembersDialog from '@/modules/projects/components/AddWorkspaceMembersDialog.vue'
import WorkspaceRoleDialog from '@/modules/projects/components/WorkspaceRoleDialog.vue'
import { useWorkspaceMembers, useWorkspaceMutations } from '@/modules/projects/composables/useProjectWorkspaces'
import { workspaceErrorMessage } from '@/modules/projects/projectWorkspaceErrors'
import type { ProjectWorkspace, ProjectWorkspaceMember, WorkspaceRole } from '@/modules/projects/types'
import { isApiError } from '@/services/http'
import { statusVariant } from '@/types/status'
import type { TableColumn } from '@/types/table'
import { formatDate } from '@/utils/formatDate'

// Who is in a project workspace and with which role. Page, size and sort live in the URL. `left` says the person took
// themselves out and can no longer see the workspace; `gone` that the workspace is no more.
const props = defineProps<{ workspace: ProjectWorkspace }>()
const emit = defineEmits<{ left: []; gone: [] }>()

const { t, te } = useI18n()
const auth = useAuth()
const permission = usePermission()
const toast = useToast()
const { removeMember, refresh } = useWorkspaceMutations()

const query = useTableQuery({ sortable: ['created_at', 'role'], filterable: [], defaultSort: 'created_at' })
const list = useWorkspaceMembers(() => props.workspace.id, query.apiParams)
const rows = computed(() => list.data.value?.data ?? [])
const total = computed(() => list.data.value?.meta.total ?? 0)
const canManage = computed(() => props.workspace.abilities.manage_members)

const nameOf = (member: ProjectWorkspaceMember): string => member.full_name ?? t('projectWorkspaces.unknownPerson')
const isSelf = (member: ProjectWorkspaceMember): boolean => member.user_id === auth.user?.id
const statusLabel = (code: string): string => (te(`status.${code}`) ? t(`status.${code}`) : code)

const columns = computed<TableColumn[]>(() => [
  { key: 'full_name', label: t('projectWorkspaces.colPerson'), rowHeader: true, sticky: true },
  { key: 'role', label: t('projectWorkspaces.colRole'), sortable: true },
  { key: 'status', label: t('projectWorkspaces.colStatus') },
  { key: 'created_at', label: t('projectWorkspaces.colJoined'), sortable: true },
  ...(canManage.value ? [{ key: 'actions', label: t('projectWorkspaces.colActions'), hideLabel: true, align: 'right' as const }] : []),
])

const adding = ref(false)
const changing = ref<ProjectWorkspaceMember | null>(null)
const changeOpen = ref(false)

function startChange(member: ProjectWorkspaceMember): void {
  changing.value = member
  changeOpen.value = true
}

function roleSaved(role: WorkspaceRole): void {
  if (changing.value !== null) toast.success(t('projectWorkspaces.roleSaved', { name: nameOf(changing.value), role: t(`projectWorkspaces.role.${role}`) }))
}

// The person, or the whole workspace, is no longer there: reading again tells which, and the page answers for the second.
async function memberGone(name: string): Promise<void> {
  toast.info(t('projectWorkspaces.memberGone', { name }))
  await refresh()
}

async function askRemove(member: ProjectWorkspaceMember): Promise<void> {
  const name = nameOf(member)
  const self = isSelf(member)
  const sure = await confirm({
    title: self ? t('projectWorkspaces.leaveTitle', { workspace: props.workspace.name }) : t('projectWorkspaces.removeTitle', { name }),
    message: self ? t(permission.scopeOf('project_workspace.manage_members') === 'TENANT' ? 'projectWorkspaces.leaveMessageAdmin' : 'projectWorkspaces.leaveMessage') : t('projectWorkspaces.removeMessage'),
    confirmLabel: self ? t('projectWorkspaces.leaveConfirm') : t('projectWorkspaces.removeConfirm'),
    danger: true,
  })
  if (!sure) return
  try {
    await removeMember.mutateAsync({ id: props.workspace.id, userId: member.user_id })
    toast.success(self ? t('projectWorkspaces.left', { workspace: props.workspace.name }) : t('projectWorkspaces.removed', { name }))
    // Seen only as a member of it (not by the whole tenant): the page of the workspace is no longer theirs to read.
    if (self && permission.scopeOf('project_workspace.view') !== 'TENANT') return emit('left')
    if (rows.value.length === 1 && query.page.value > 1) await query.setPage(query.page.value - 1)
    await refresh()
  } catch (error) {
    if (!isApiError(error)) throw error
    if (error.status === 404) return memberGone(name)
    const message = workspaceErrorMessage(error, t)
    if (message !== null) toast.error(message)
    else if (error.status === 409 || error.status === 422) toast.error(t('projectWorkspaces.errorGeneric'))
  }
}
</script>

<template>
  <div class="flex flex-col gap-4">
    <div v-if="canManage" class="flex justify-end">
      <BaseButton @click="adding = true">
        <UserPlus class="size-4" aria-hidden="true" />
        {{ t('projectWorkspaces.addPeople') }}
      </BaseButton>
    </div>

    <BaseTable
      :label="t('projectWorkspaces.memberList')"
      :columns="columns"
      :rows="rows"
      row-key="user_id"
      :loading="list.isFetching.value"
      :error="list.isError.value ? t('projectWorkspaces.membersLoadFailed') : null"
      :sort="query.sort.value"
      default-sort="created_at"
      :empty-title="t('projectWorkspaces.membersEmptyTitle')"
      :empty-description="canManage ? t('projectWorkspaces.membersEmptyManage') : undefined"
      @update:sort="query.setSort"
      @retry="list.refetch()"
    >
      <template #cell-full_name="{ row }">
        <div class="min-w-32 break-words">
          {{ nameOf(row) }}
          <span v-if="isSelf(row)" class="font-normal text-content-muted">{{ t('projectWorkspaces.you') }}</span>
        </div>
      </template>
      <template #cell-role="{ row }"><BaseBadge :variant="row.role === 'OWNER' ? 'primary' : 'neutral'">{{ t(`projectWorkspaces.role.${row.role}`) }}</BaseBadge></template>
      <template #cell-status="{ row }"><BaseStatus :variant="statusVariant(row.status)" :label="statusLabel(row.status)" /></template>
      <template #cell-created_at="{ row }"><span class="whitespace-nowrap">{{ formatDate(row.created_at) }}</span></template>
      <template #cell-actions="{ row }">
        <div class="flex justify-end">
          <BaseIconButton :icon="UserCog" :aria-label="t('projectWorkspaces.changeRoleOf', { name: nameOf(row) })" @click="startChange(row)" />
          <BaseIconButton :icon="UserMinus" :aria-label="isSelf(row) ? t('projectWorkspaces.leave') : t('projectWorkspaces.removeOf', { name: nameOf(row) })" @click="askRemove(row)" />
        </div>
      </template>
    </BaseTable>

    <BasePagination v-if="total > 0" :page="query.page.value" :per-page="query.perPage.value" :total="total" @update:page="query.setPage" @update:per-page="query.setPerPage" />

    <AddWorkspaceMembersDialog v-if="adding" v-model:open="adding" :workspace="workspace" @gone="emit('gone')" />
    <WorkspaceRoleDialog
      v-if="changing"
      :key="changing.user_id"
      v-model:open="changeOpen"
      :member="changing"
      :name="nameOf(changing)"
      :self="isSelf(changing)"
      @saved="roleSaved"
      @gone="memberGone(nameOf(changing))"
    />
  </div>
</template>
