<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { Pencil, Plus, RotateCcw, Trash2, Users } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import { useQueryClient } from '@tanstack/vue-query'
import PageHeader from '@/app/layouts/PageHeader.vue'
import BasePagination from '@/components/data-display/BasePagination.vue'
import BaseTable from '@/components/data-display/BaseTable.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseIconButton from '@/components/ui/BaseIconButton.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseSelect, { type SelectOption } from '@/components/ui/BaseSelect.vue'
import { confirm } from '@/composables/useConfirm'
import { usePermission } from '@/composables/usePermission'
import { useTableQuery } from '@/composables/useTableQuery'
import { useToast } from '@/composables/useToast'
import { useDepartmentTree } from '@/modules/organization/composables/useDepartments'
import { flattenDepartments } from '@/modules/organization/departmentTree'
import TeamFormDialog from '@/modules/teams/components/TeamFormDialog.vue'
import TeamMembersDialog from '@/modules/teams/components/TeamMembersDialog.vue'
import { useTeamList, useTeamMutations } from '@/modules/teams/composables/useTeams'
import { teamErrorMessage } from '@/modules/teams/teamErrors'
import type { Team } from '@/modules/teams/types'
import { isApiError } from '@/services/http'
import type { TableColumn } from '@/types/table'
import { formatDate } from '@/utils/formatDate'

// The teams the person may see (the API narrows the list to the data scope of `team.view`). Page, size, sort and the filters
// (exact name, department) live in the URL. The department name comes from the department tree, asked for only when the person
// may view departments: without that the column shows a dash and the department filter and the create button are not offered
// (a team cannot be made without choosing its department).
const { t } = useI18n()
const permission = usePermission()
const toast = useToast()
const client = useQueryClient()

const query = useTableQuery({ sortable: ['name', 'created_at'], filterable: ['name', 'department_id'], defaultSort: 'name' })
const list = useTeamList(query.apiParams)
const { remove } = useTeamMutations()

const rows = computed(() => list.data.value?.data ?? [])
const total = computed(() => list.data.value?.meta.total ?? 0)
const filtered = computed(() => Object.keys(query.filters.value).length > 0)

const canSeeDepartments = computed(() => permission.can('department.view'))
const departments = useDepartmentTree(canSeeDepartments)
const flat = computed(() => flattenDepartments(departments.data.value ?? []))
const departmentNames = computed(() => new Map(flat.value.map(({ node }) => [node.id, node.name])))

const canCreate = computed(() => permission.can('team.create') && canSeeDepartments.value)
const canUpdate = computed(() => permission.can('team.update'))
const canDelete = computed(() => permission.can('team.delete'))

const ALL = '__all__'
const INDENT = '  '
const departmentOptions = computed<SelectOption[]>(() => [
  { value: ALL, label: t('teams.allDepartments') },
  ...flat.value.map(({ node, depth }) => ({ value: node.id, label: `${INDENT.repeat(depth)}${node.name} (${node.code})` })),
])

// The API matches a team name exactly (there is no search by part of a name), so the box says so. The box follows what is typed at
// once, the list only after a pause (one request per word, not per key).
const FILTER_DELAY = 300
const text = ref(query.filters.value.name ?? '')
let timer: ReturnType<typeof setTimeout> | undefined
watch(text, (value) => {
  clearTimeout(timer)
  timer = setTimeout(() => {
    const name = value.trim()
    if (name !== (query.filters.value.name ?? '')) void query.setFilter('name', name === '' ? null : name)
  }, FILTER_DELAY)
})
// The back button, and "reset", change the address: the box follows it.
watch(
  () => query.filters.value.name,
  (name) => {
    if ((name ?? '') !== text.value.trim()) text.value = name ?? ''
  },
)
onBeforeUnmount(() => clearTimeout(timer))

function resetFilters(): void {
  clearTimeout(timer)
  text.value = ''
  void query.reset()
}

const columns = computed<TableColumn[]>(() => [
  { key: 'name', label: t('teams.colName'), sortable: true, rowHeader: true },
  { key: 'department_id', label: t('teams.colDepartment') },
  { key: 'created_at', label: t('teams.colCreated'), sortable: true },
  { key: 'actions', label: t('teams.colActions'), hideLabel: true, align: 'right' },
])

const creating = ref(false)
const renaming = ref<Team | null>(null)
const renameOpen = ref(false)
const viewing = ref<Team | null>(null)
const viewOpen = ref(false)

function startRename(team: Team): void {
  renaming.value = team
  renameOpen.value = true
}

function startMembers(team: Team): void {
  viewing.value = team
  viewOpen.value = true
}

async function askRemove(team: Team): Promise<void> {
  const sure = await confirm({ title: t('teams.deleteTitle', { name: team.name }), message: t('teams.deleteMessage'), confirmLabel: t('teams.deleteConfirm'), danger: true })
  if (!sure) return
  try {
    await remove.mutateAsync(team.id)
    toast.success(t('teams.deleted', { name: team.name }))
  } catch (error) {
    if (!isApiError(error)) throw error
    if (error.status === 404) {
      // Someone else deleted it first: nothing is wrong, the list only needs to catch up.
      toast.info(t('teams.gone', { name: team.name }))
      await client.invalidateQueries({ queryKey: ['teams'] })
      return
    }
    const message = teamErrorMessage(error, t)
    if (message !== null) toast.error(message)
    else if (error.status === 409 || error.status === 422) toast.error(t('teams.errorGeneric'))
  }
}
</script>

<template>
  <PageHeader :description="t('teams.subtitle')">
    <template #actions>
      <BaseButton v-if="canCreate" @click="creating = true">
        <Plus class="size-4" aria-hidden="true" />
        {{ t('teams.create') }}
      </BaseButton>
    </template>
  </PageHeader>

  <div class="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:max-w-3xl">
    <BaseInput v-model="text" type="search" :label="t('teams.filterName')" :placeholder="t('teams.filterNamePlaceholder')" :hint="t('teams.filterNameHint')" autocomplete="off" />
    <BaseSelect
      v-if="canSeeDepartments"
      :label="t('teams.filterDepartment')"
      :options="departmentOptions"
      :model-value="query.filters.value.department_id ?? ALL"
      @update:model-value="query.setFilter('department_id', $event === ALL ? null : $event)"
    />
  </div>
  <div v-if="filtered" class="mb-4 flex">
    <BaseButton variant="ghost" size="sm" @click="resetFilters">
      <RotateCcw class="size-4" aria-hidden="true" />
      {{ t('teams.resetFilters') }}
    </BaseButton>
  </div>

  <BaseTable
    :label="t('teams.list')"
    :columns="columns"
    :rows="rows"
    :loading="list.isFetching.value"
    :error="list.isError.value ? t('teams.loadFailed') : null"
    :sort="query.sort.value"
    default-sort="name"
    :empty-title="filtered ? t('teams.emptyFilteredTitle') : t('teams.emptyTitle')"
    :empty-description="filtered ? t('teams.emptyFilteredDescription') : t('teams.emptyDescription')"
    @update:sort="query.setSort"
    @retry="list.refetch()"
  >
    <template #cell-name="{ row }"><span class="break-words font-medium">{{ (row as Team).name }}</span></template>
    <template #cell-department_id="{ row }">{{ departmentNames.get((row as Team).department_id) ?? '—' }}</template>
    <template #cell-created_at="{ row }">{{ formatDate((row as Team).created_at) }}</template>
    <template #cell-actions="{ row }">
      <div class="flex justify-end">
        <BaseIconButton :icon="Users" :aria-label="t('teams.membersOf', { name: (row as Team).name })" @click="startMembers(row as Team)" />
        <BaseIconButton v-if="canUpdate" :icon="Pencil" :aria-label="t('teams.renameOf', { name: (row as Team).name })" @click="startRename(row as Team)" />
        <BaseIconButton v-if="canDelete" :icon="Trash2" :aria-label="t('teams.deleteOf', { name: (row as Team).name })" @click="askRemove(row as Team)" />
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

  <TeamFormDialog v-model:open="creating" :nodes="departments.data.value ?? []" @saved="toast.success(t('teams.created', { name: $event }))" />
  <TeamFormDialog v-if="renaming" v-model:open="renameOpen" :team="renaming" @saved="toast.success(t('teams.renamed', { name: $event }))" />
  <TeamMembersDialog v-if="viewing" v-model:open="viewOpen" :team="viewing" />
</template>
