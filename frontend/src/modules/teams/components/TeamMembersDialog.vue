<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { UserMinus, UserPlus } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import { useQueryClient } from '@tanstack/vue-query'
import BasePagination from '@/components/data-display/BasePagination.vue'
import BaseTable from '@/components/data-display/BaseTable.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseDialog from '@/components/ui/BaseDialog.vue'
import BaseIconButton from '@/components/ui/BaseIconButton.vue'
import { confirm } from '@/composables/useConfirm'
import { usePermission } from '@/composables/usePermission'
import { useToast } from '@/composables/useToast'
import TeamMemberPicker from '@/modules/teams/components/TeamMemberPicker.vue'
import { useEmployeeNames, useTeamMembers, useTeamMutations } from '@/modules/teams/composables/useTeams'
import { teamErrorMessage } from '@/modules/teams/teamErrors'
import type { Team, TeamMember } from '@/modules/teams/types'
import { isApiError } from '@/services/http'
import type { TableColumn } from '@/types/table'
import { formatDate } from '@/utils/formatDate'

// The people of one team: who is in it, taking a person out, and putting one in. A member is named by employee id by the API, so
// the names are looked up in the employee list when the person may view employees; without that permission (or when a name is
// not found) the row says the name cannot be shown instead of showing an id.
const open = defineModel<boolean>('open', { required: true })
const props = defineProps<{ team: Team }>()

const { t } = useI18n()
const permission = usePermission()
const toast = useToast()
const client = useQueryClient()
const { removeMember } = useTeamMutations()

const PAGE_SIZE = 20
const page = ref(1)
const params = computed(() => ({ page: page.value, per_page: PAGE_SIZE, sort: 'created_at' }))
const list = useTeamMembers(
  () => (open.value ? props.team.id : null),
  params,
)
const rows = computed(() => list.data.value?.data ?? [])
const total = computed(() => list.data.value?.meta.total ?? 0)

const canManage = computed(() => permission.can('team.manage_members'))
const canSeeEmployees = computed(() => permission.can('employee.view'))
const canAdd = computed(() => canManage.value && canSeeEmployees.value)
const names = useEmployeeNames(
  () => rows.value.map((member) => member.employee_id),
  canSeeEmployees,
)
const nameOf = (member: TeamMember): string => names.data.value?.get(member.employee_id) ?? t('teams.unknownEmployee')
const memberIds = computed(() => new Set(rows.value.map((member) => member.employee_id)))

const adding = ref(false)
watch(open, (isOpen) => {
  if (isOpen) return
  page.value = 1
  adding.value = false
})

const columns = computed<TableColumn[]>(() => [
  { key: 'employee_id', label: t('teams.colEmployee'), rowHeader: true },
  { key: 'created_at', label: t('teams.colJoinedTeam') },
  ...(canManage.value ? [{ key: 'actions', label: t('teams.colActions'), hideLabel: true, align: 'right' as const }] : []),
])

async function askRemove(member: TeamMember): Promise<void> {
  const name = nameOf(member)
  const sure = await confirm({ title: t('teams.removeMemberTitle', { name }), message: t('teams.removeMemberMessage'), confirmLabel: t('teams.removeMemberConfirm'), danger: true })
  if (!sure) return
  try {
    await removeMember.mutateAsync({ id: props.team.id, employeeId: member.employee_id })
    toast.success(t('teams.memberRemoved', { name, team: props.team.name }))
    if (rows.value.length === 1 && page.value > 1) page.value -= 1
  } catch (error) {
    if (!isApiError(error)) throw error
    if (error.status === 404) {
      // Already out, or the team is gone: nothing is wrong, the list only has to catch up.
      toast.info(t('teams.memberGone', { name }))
      await client.invalidateQueries({ queryKey: ['teams'] })
      return
    }
    const message = teamErrorMessage(error, t)
    if (message !== null) toast.error(message)
    else if (error.status === 409 || error.status === 422) toast.error(t('teams.errorGeneric'))
  }
}

function added(name: string): void {
  toast.success(t('teams.memberAdded', { name, team: props.team.name }))
}

async function teamGone(): Promise<void> {
  open.value = false
  toast.info(t('teams.gone', { name: props.team.name }))
  await client.invalidateQueries({ queryKey: ['teams'] })
}
</script>

<template>
  <BaseDialog v-model:open="open" size="lg" :title="t('teams.membersTitle', { name: team.name })" :description="t('teams.membersDescription')" :close-label="t('common.close')">
    <div class="flex flex-col gap-4">
      <div v-if="canAdd" class="flex justify-end">
        <BaseButton v-if="!adding" variant="secondary" @click="adding = true">
          <UserPlus class="size-4" aria-hidden="true" />
          {{ t('teams.addMember') }}
        </BaseButton>
        <BaseButton v-else variant="ghost" @click="adding = false">{{ t('teams.doneAdding') }}</BaseButton>
      </div>
      <TeamMemberPicker v-if="adding && canAdd" :team="team" :member-ids="memberIds" @added="added" @gone="teamGone" />

      <p v-if="!canSeeEmployees" class="text-sm text-content-muted">{{ t('teams.namesHidden') }}</p>

      <BaseTable
        :label="t('teams.memberList')"
        :columns="columns"
        :rows="rows"
        row-key="employee_id"
        :loading="list.isFetching.value"
        :error="list.isError.value ? t('teams.membersLoadFailed') : null"
        :empty-title="t('teams.membersEmptyTitle')"
        :empty-description="t('teams.membersEmptyDescription')"
        @retry="list.refetch()"
      >
        <template #cell-employee_id="{ row }">{{ nameOf(row as TeamMember) }}</template>
        <template #cell-created_at="{ row }">{{ formatDate((row as TeamMember).created_at) }}</template>
        <template #cell-actions="{ row }">
          <div class="flex justify-end">
            <BaseIconButton :icon="UserMinus" :aria-label="t('teams.removeMemberOf', { name: nameOf(row as TeamMember) })" @click="askRemove(row as TeamMember)" />
          </div>
        </template>
      </BaseTable>

      <BasePagination v-if="total > 0" :page="page" :per-page="PAGE_SIZE" :total="total" :per-page-options="[PAGE_SIZE]" @update:page="page = $event" />
    </div>
  </BaseDialog>
</template>
