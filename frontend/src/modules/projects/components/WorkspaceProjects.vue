<script setup lang="ts">
import { computed, ref } from 'vue'
import { Plus } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRouter } from 'vue-router'
import BasePagination from '@/components/data-display/BasePagination.vue'
import BaseStatus from '@/components/data-display/BaseStatus.vue'
import BaseTable from '@/components/data-display/BaseTable.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import { useFilterText } from '@/composables/useFilterText'
import { usePermission } from '@/composables/usePermission'
import { useTableQuery } from '@/composables/useTableQuery'
import { useToast } from '@/composables/useToast'
import ProjectFormDialog from '@/modules/projects/components/ProjectFormDialog.vue'
import { useProjectList } from '@/modules/projects/composables/useProjects'
import type { Project, ProjectWorkspace } from '@/modules/projects/types'
import { statusVariant } from '@/types/status'
import type { TableColumn } from '@/types/table'
import { formatDate } from '@/utils/formatDate'

// The projects of one project workspace the person may see. Page, size, sort and filters live in the URL. Archived projects
// are left out until asked for (?filter[archived]=true): a workspace with only archived ones cannot be deleted either, so
// they must be easy to find.
const props = defineProps<{ workspace: ProjectWorkspace }>()

const { t } = useI18n()
const router = useRouter()
const permission = usePermission()
const toast = useToast()

const query = useTableQuery({ sortable: ['name', 'code', 'status', 'created_at'], filterable: ['q', 'archived'], defaultSort: 'name' })
const { text } = useFilterText(query, 'q')

const archived = computed(() => query.filters.value.archived === 'true')
const params = computed(() => ({ ...query.apiParams.value, 'filter[workspace_id]': props.workspace.id, 'filter[archived]': String(archived.value) }))
const list = useProjectList(params)
const rows = computed(() => list.data.value?.data ?? [])
const total = computed(() => list.data.value?.meta.total ?? 0)
const searching = computed(() => query.filters.value.q !== undefined)

const archivedOptions = computed(() => [
  { value: 'false', label: t('projectWorkspaces.projectsLive') },
  { value: 'true', label: t('projectWorkspaces.projectsArchived') },
])

const emptyTitle = computed(() => (searching.value ? t('projectWorkspaces.projectsNoMatch') : archived.value ? t('projectWorkspaces.projectsNoArchived') : t('projectWorkspaces.projectsEmpty')))
// Someone who is not told of every project should not read an empty list as "there is none".
const emptyDescription = computed(() => (searching.value || permission.scopeOf('project.view') === 'TENANT' ? undefined : t('projectWorkspaces.projectsOnlyYours')))

const columns = computed<TableColumn[]>(() => [
  { key: 'name', label: t('projectWorkspaces.colProject'), sortable: true, rowHeader: true, sticky: true },
  { key: 'code', label: t('projectWorkspaces.colCode'), sortable: true },
  { key: 'status', label: t('projectWorkspaces.colStatus'), sortable: true },
  { key: 'created_at', label: t('projectWorkspaces.colCreated'), sortable: true },
])

const creating = ref(false)

function created(project: Project): void {
  toast.success(t('projects.created', { name: project.name }))
  void router.push({ name: 'project', params: { id: project.id } })
}
</script>

<template>
  <div class="flex flex-col gap-4">
    <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end">
      <BaseInput v-model="text" class="sm:w-64" type="search" maxlength="100" :label="t('projectWorkspaces.searchProjects')" :placeholder="t('projectWorkspaces.searchPlaceholder')" autocomplete="off" />
      <BaseSelect class="sm:w-56" :label="t('projectWorkspaces.filterArchived')" :options="archivedOptions" :model-value="String(archived)" @update:model-value="query.setFilter('archived', $event === 'true' ? 'true' : null)" />
      <BaseButton v-if="workspace.abilities.create_project" class="self-start sm:ml-auto sm:self-auto" @click="creating = true">
        <Plus class="size-4" aria-hidden="true" />
        {{ t('projects.create') }}
      </BaseButton>
    </div>

    <BaseTable
      :label="t('projectWorkspaces.projectList')"
      :columns="columns"
      :rows="rows"
      :loading="list.isFetching.value"
      :error="list.isError.value ? t('projectWorkspaces.projectsLoadFailed') : null"
      :sort="query.sort.value"
      default-sort="name"
      :empty-title="emptyTitle"
      :empty-description="emptyDescription"
      @update:sort="query.setSort"
      @retry="list.refetch()"
    >
      <template #cell-name="{ row }"><RouterLink :to="{ name: 'project', params: { id: row.id } }" class="focus-ring rounded-sm break-words text-primary hover:underline">{{ row.name }}</RouterLink></template>
      <template #cell-code="{ row }"><span class="whitespace-nowrap">{{ row.code }}</span></template>
      <template #cell-status="{ row }"><BaseStatus :variant="statusVariant(row.status)" :label="t(`status.${row.status}`)" /></template>
      <template #cell-created_at="{ row }"><span class="whitespace-nowrap">{{ formatDate(row.created_at) }}</span></template>
    </BaseTable>

    <BasePagination v-if="total > 0" :page="query.page.value" :per-page="query.perPage.value" :total="total" @update:page="query.setPage" @update:per-page="query.setPerPage" />

    <ProjectFormDialog v-model:open="creating" :workspaces="[workspace]" @saved="created" />
  </div>
</template>
