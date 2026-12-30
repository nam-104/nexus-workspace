<script setup lang="ts">
import { computed, ref } from 'vue'
import { Archive, ArchiveRestore, Pencil, Plus, RotateCcw, Trash2 } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRouter } from 'vue-router'
import PageHeader from '@/app/layouts/PageHeader.vue'
import BasePagination from '@/components/data-display/BasePagination.vue'
import BaseStatus from '@/components/data-display/BaseStatus.vue'
import BaseTable from '@/components/data-display/BaseTable.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseIconButton from '@/components/ui/BaseIconButton.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import BaseSkeleton from '@/components/ui/BaseSkeleton.vue'
import { useFilterText } from '@/composables/useFilterText'
import { usePermission } from '@/composables/usePermission'
import { useTableQuery } from '@/composables/useTableQuery'
import { useToast } from '@/composables/useToast'
import ProjectFormDialog from '@/modules/projects/components/ProjectFormDialog.vue'
import { useProjectActions } from '@/modules/projects/composables/useProjectActions'
import { useProjectList, useProjectMutations } from '@/modules/projects/composables/useProjects'
import { useWorkspaceOptions } from '@/modules/projects/composables/useProjectWorkspaces'
import { PROJECT_STATUSES, type Project } from '@/modules/projects/types'
import { statusVariant } from '@/types/status'
import type { TableColumn } from '@/types/table'
import { formatDate } from '@/utils/formatDate'

// The projects the person may see (the API narrows the list to the data scope of `project.view`). Page, size, sort and
// filters live in the URL. One choice stands for the status and the archive: with none, everything but archived projects.
const { t } = useI18n()
const router = useRouter()
const permission = usePermission()
const toast = useToast()
const dash = '—'
const ANY = 'any'

const query = useTableQuery({ sortable: ['name', 'code', 'status', 'created_at'], filterable: ['q', 'workspace_id', 'status'], defaultSort: 'name' })
const { text, clear } = useFilterText(query, 'q')

const status = computed(() => PROJECT_STATUSES.find((value) => value === query.filters.value.status) ?? null)
const params = computed(() => {
  const result = { ...query.apiParams.value }
  delete result['filter[status]']
  if (status.value === null) result['filter[archived]'] = 'false'
  else result['filter[status]'] = status.value
  return result
})
const list = useProjectList(params)
const { refresh } = useProjectMutations()
const rows = computed(() => list.data.value?.data ?? [])
const total = computed(() => list.data.value?.meta.total ?? 0)
const filtered = computed(() => query.filters.value.q !== undefined || query.filters.value.workspace_id !== undefined || status.value !== null)

const seesWorkspaces = computed(() => permission.can('project_workspace.view'))
const { workspaces, names, loaded, loading: namesLoading } = useWorkspaceOptions()
const openTo = computed(() => workspaces.value.filter((workspace) => workspace.abilities.create_project))
const canCreate = computed(() => permission.can('project.create') && openTo.value.length > 0)

const workspaceOptions = computed(() => [{ value: ANY, label: t('projects.allWorkspaces') }, ...workspaces.value.map((workspace) => ({ value: workspace.id, label: workspace.name }))])
const statusOptions = computed(() => [{ value: ANY, label: t('projects.notArchived') }, ...PROJECT_STATUSES.map((value) => ({ value, label: t(`status.${value}`) }))])

// Someone who sees only the projects they are in should read an empty list as "not added yet", not as "there is none".
const emptyDescription = computed(() => {
  if (filtered.value) return t('projects.emptyFilteredDescription')
  if (canCreate.value) return t('projects.emptyCreate')
  if (permission.scopeOf('project.view') !== 'TENANT') return t('projects.emptyNotAdded')
  return permission.can('project.create') && loaded.value ? t('projects.emptyNoWorkspace') : t('projects.emptyDescription')
})

const columns = computed<TableColumn[]>(() => [
  { key: 'name', label: t('projects.colName'), sortable: true, rowHeader: true, sticky: true },
  { key: 'code', label: t('projects.colCode'), sortable: true },
  ...(seesWorkspaces.value ? [{ key: 'workspace_id', label: t('projects.colWorkspace') }] : []),
  { key: 'status', label: t('projects.colStatus'), sortable: true },
  { key: 'created_at', label: t('projects.colCreated'), sortable: true },
  ...(rows.value.some(({ abilities }) => abilities.update || abilities.restore || abilities.delete) ? [{ key: 'actions', label: t('projects.colActions'), hideLabel: true, align: 'right' as const }] : []),
])

function resetFilters(): void {
  clear()
  void query.reset()
}

const creating = ref(false)
const editing = ref<Project | null>(null)
const editOpen = ref(false)

function startEdit(project: Project): void {
  editing.value = project
  editOpen.value = true
}

function created(project: Project): void {
  toast.success(t('projects.created', { name: project.name }))
  void router.push({ name: 'project', params: { id: project.id } })
}

async function editedGone(): Promise<void> {
  if (editing.value !== null) toast.info(t('projects.gone', { name: editing.value.name }))
  await refresh()
}

// The last row of a page takes the page with it.
const { askArchive, bringBack, askRemove, busy } = useProjectActions(async () => {
  if (rows.value.length === 1 && query.page.value > 1) await query.setPage(query.page.value - 1)
})
</script>

<template>
  <PageHeader :description="t('projects.subtitle')">
    <template #actions>
      <BaseButton v-if="canCreate" @click="creating = true">
        <Plus class="size-4" aria-hidden="true" />
        {{ t('projects.create') }}
      </BaseButton>
    </template>
  </PageHeader>

  <div class="mb-4 flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end">
    <BaseInput v-model="text" class="sm:w-64" type="search" maxlength="100" :label="t('projects.search')" :placeholder="t('projects.searchPlaceholder')" autocomplete="off" />
    <BaseSelect
      v-if="seesWorkspaces"
      class="sm:w-56"
      :label="t('projects.colWorkspace')"
      :options="workspaceOptions"
      :model-value="query.filters.value.workspace_id ?? ANY"
      @update:model-value="query.setFilter('workspace_id', $event === ANY ? null : $event)"
    />
    <BaseSelect class="sm:w-48" :label="t('projects.colStatus')" :options="statusOptions" :model-value="status ?? ANY" @update:model-value="query.setFilter('status', $event === ANY ? null : $event)" />
    <BaseButton v-if="filtered" class="self-start sm:self-auto" variant="ghost" @click="resetFilters">
      <RotateCcw class="size-4" aria-hidden="true" />
      {{ t('projects.resetFilters') }}
    </BaseButton>
  </div>

  <BaseTable
    class="mb-4"
    :label="t('projects.list')"
    :columns="columns"
    :rows="rows"
    :loading="list.isFetching.value"
    :error="list.isError.value ? t('projects.loadFailed') : null"
    :sort="query.sort.value"
    default-sort="name"
    :empty-title="filtered ? t('projects.emptyFilteredTitle') : t('projects.emptyTitle')"
    :empty-description="emptyDescription"
    @update:sort="query.setSort"
    @retry="list.refetch()"
  >
    <template #cell-name="{ row }"><RouterLink :to="{ name: 'project', params: { id: row.id } }" class="focus-ring rounded-sm break-words text-primary hover:underline">{{ row.name }}</RouterLink></template>
    <template #cell-code="{ row }"><span class="whitespace-nowrap">{{ row.code }}</span></template>
    <template #cell-workspace_id="{ row }"><BaseSkeleton v-if="namesLoading" width="6rem" /><div v-else class="min-w-28 break-words">{{ names.get(row.workspace_id) ?? dash }}</div></template>
    <template #cell-status="{ row }"><BaseStatus class="whitespace-nowrap" :variant="statusVariant(row.status)" :label="t(`status.${row.status}`)" /></template>
    <template #cell-created_at="{ row }"><span class="whitespace-nowrap">{{ formatDate(row.created_at) }}</span></template>
    <template #cell-actions="{ row }">
      <div class="flex justify-end">
        <BaseIconButton v-if="row.abilities.update" :icon="Pencil" :aria-label="t('projects.editOf', { name: row.name })" @click="startEdit(row)" />
        <BaseIconButton v-if="row.abilities.update" :icon="Archive" :disabled="busy" :aria-label="t('projects.archiveOf', { name: row.name })" @click="askArchive(row)" />
        <BaseIconButton v-if="row.abilities.restore" :icon="ArchiveRestore" :disabled="busy" :aria-label="t('projects.restoreOf', { name: row.name })" @click="bringBack(row)" />
        <BaseIconButton v-if="row.abilities.delete" :icon="Trash2" :disabled="busy" :aria-label="t('projects.deleteOf', { name: row.name })" @click="askRemove(row)" />
      </div>
    </template>
  </BaseTable>

  <BasePagination v-if="total > 0" :page="query.page.value" :per-page="query.perPage.value" :total="total" @update:page="query.setPage" @update:per-page="query.setPerPage" />

  <ProjectFormDialog v-model:open="creating" :workspaces="openTo" @saved="created" />
  <ProjectFormDialog v-if="editing" v-model:open="editOpen" :project="editing" @saved="toast.success(t('projects.saved', { name: $event.name }))" @gone="editedGone" />
</template>
