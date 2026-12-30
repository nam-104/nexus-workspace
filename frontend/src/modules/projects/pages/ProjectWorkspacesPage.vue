<script setup lang="ts">
import { computed, ref } from 'vue'
import { Pencil, Plus, RotateCcw, Trash2 } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRouter } from 'vue-router'
import PageHeader from '@/app/layouts/PageHeader.vue'
import BasePagination from '@/components/data-display/BasePagination.vue'
import BaseTable from '@/components/data-display/BaseTable.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseIconButton from '@/components/ui/BaseIconButton.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import { useFilterText } from '@/composables/useFilterText'
import { usePermission } from '@/composables/usePermission'
import { useTableQuery } from '@/composables/useTableQuery'
import { useToast } from '@/composables/useToast'
import WorkspaceFormDialog from '@/modules/projects/components/WorkspaceFormDialog.vue'
import { useWorkspaceList, useWorkspaceMutations } from '@/modules/projects/composables/useProjectWorkspaces'
import { useRemoveWorkspace } from '@/modules/projects/composables/useRemoveWorkspace'
import type { ProjectWorkspace } from '@/modules/projects/types'
import type { TableColumn } from '@/types/table'
import { formatDate } from '@/utils/formatDate'

// The project workspaces the person may see (the API narrows the list to the data scope of `project_workspace.view`). Page,
// size, sort and the search live in the URL. What may be done to each row is what the API says of it (abilities).
const { t } = useI18n()
const router = useRouter()
const dash = '—'
const permission = usePermission()
const toast = useToast()

const query = useTableQuery({ sortable: ['name', 'code', 'created_at'], filterable: ['q'], defaultSort: 'name' })
const { text, clear } = useFilterText(query, 'q')
const list = useWorkspaceList(query.apiParams)
const { refresh } = useWorkspaceMutations()

const rows = computed(() => list.data.value?.data ?? [])
const total = computed(() => list.data.value?.meta.total ?? 0)
const searching = computed(() => query.filters.value.q !== undefined)
const canCreate = computed(() => permission.can('project_workspace.create'))

// Someone who sees only the workspaces they are in should read an empty list as "not added yet", not as "there is none".
const emptyDescription = computed(() => {
  if (searching.value) return t('projectWorkspaces.emptyFilteredDescription')
  if (permission.scopeOf('project_workspace.view') !== 'TENANT') return t('projectWorkspaces.emptyNotAdded')
  return canCreate.value ? t('projectWorkspaces.emptyCreate') : t('projectWorkspaces.emptyDescription')
})

const columns = computed<TableColumn[]>(() => [
  { key: 'name', label: t('projectWorkspaces.colName'), sortable: true, rowHeader: true, sticky: true },
  { key: 'code', label: t('projectWorkspaces.colCode'), sortable: true },
  { key: 'description', label: t('projectWorkspaces.colDescription') },
  { key: 'created_at', label: t('projectWorkspaces.colCreated'), sortable: true },
  ...(rows.value.some((row) => row.abilities.update || row.abilities.delete) ? [{ key: 'actions', label: t('projectWorkspaces.colActions'), hideLabel: true, align: 'right' as const }] : []),
])

function resetFilters(): void {
  clear()
  void query.reset()
}

const creating = ref(false)
const editing = ref<ProjectWorkspace | null>(null)
const editOpen = ref(false)

function startEdit(workspace: ProjectWorkspace): void {
  editing.value = workspace
  editOpen.value = true
}

// A new workspace is empty: its page is where people and projects are put in.
function created(workspace: ProjectWorkspace): void {
  toast.success(t('projectWorkspaces.created', { name: workspace.name }))
  void router.push({ name: 'project-workspace', params: { id: workspace.id }, query: { tab: 'members' } })
}

async function editedGone(): Promise<void> {
  if (editing.value !== null) toast.info(t('projectWorkspaces.gone', { name: editing.value.name }))
  await refresh()
}

// The last row of a page takes the page with it.
const { askRemove } = useRemoveWorkspace(async () => {
  if (rows.value.length === 1 && query.page.value > 1) await query.setPage(query.page.value - 1)
})
</script>

<template>
  <PageHeader :description="t('projectWorkspaces.subtitle')">
    <template #actions>
      <BaseButton v-if="canCreate" @click="creating = true">
        <Plus class="size-4" aria-hidden="true" />
        {{ t('projectWorkspaces.create') }}
      </BaseButton>
    </template>
  </PageHeader>

  <div class="mb-4 flex flex-wrap items-end gap-3">
    <BaseInput v-model="text" class="sm:w-80" type="search" maxlength="100" :label="t('projectWorkspaces.search')" :placeholder="t('projectWorkspaces.searchPlaceholder')" autocomplete="off" />
    <BaseButton v-if="searching" variant="ghost" @click="resetFilters">
      <RotateCcw class="size-4" aria-hidden="true" />
      {{ t('projectWorkspaces.resetFilters') }}
    </BaseButton>
  </div>

  <BaseTable
    class="mb-4"
    :label="t('projectWorkspaces.list')"
    :columns="columns"
    :rows="rows"
    :loading="list.isFetching.value"
    :error="list.isError.value ? t('projectWorkspaces.loadFailed') : null"
    :sort="query.sort.value"
    default-sort="name"
    :empty-title="searching ? t('projectWorkspaces.emptyFilteredTitle') : t('projectWorkspaces.emptyTitle')"
    :empty-description="emptyDescription"
    @update:sort="query.setSort"
    @retry="list.refetch()"
  >
    <template #cell-name="{ row }"><RouterLink :to="{ name: 'project-workspace', params: { id: row.id } }" class="focus-ring rounded-sm break-words text-primary hover:underline">{{ row.name }}</RouterLink></template>
    <template #cell-code="{ row }"><span class="whitespace-nowrap">{{ row.code }}</span></template>
    <template #cell-description="{ row }">
      <span v-if="row.description" class="line-clamp-2 max-w-md min-w-36 break-words text-content-muted">{{ row.description }}</span>
      <span v-else class="text-content-muted">{{ dash }}</span>
    </template>
    <template #cell-created_at="{ row }"><span class="whitespace-nowrap">{{ formatDate(row.created_at) }}</span></template>
    <template #cell-actions="{ row }">
      <div class="flex justify-end">
        <BaseIconButton v-if="row.abilities.update" :icon="Pencil" :aria-label="t('projectWorkspaces.editOf', { name: row.name })" @click="startEdit(row)" />
        <BaseIconButton v-if="row.abilities.delete" :icon="Trash2" :aria-label="t('projectWorkspaces.deleteOf', { name: row.name })" @click="askRemove(row)" />
      </div>
    </template>
  </BaseTable>

  <BasePagination v-if="total > 0" :page="query.page.value" :per-page="query.perPage.value" :total="total" @update:page="query.setPage" @update:per-page="query.setPerPage" />

  <WorkspaceFormDialog v-model:open="creating" @saved="created" />
  <WorkspaceFormDialog v-if="editing" v-model:open="editOpen" :workspace="editing" @saved="toast.success(t('projectWorkspaces.saved', { name: $event.name }))" @gone="editedGone" />
</template>
