<script setup lang="ts">
import { computed, ref } from 'vue'
import { ArrowRightLeft, Ellipsis, IterationCw } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import BasePagination from '@/components/data-display/BasePagination.vue'
import BaseStatus from '@/components/data-display/BaseStatus.vue'
import BaseTable from '@/components/data-display/BaseTable.vue'
import BaseBadge, { type BadgeVariant } from '@/components/ui/BaseBadge.vue'
import BaseDropdown from '@/components/ui/BaseDropdown.vue'
import BaseIconButton from '@/components/ui/BaseIconButton.vue'
import BaseSkeleton from '@/components/ui/BaseSkeleton.vue'
import { usePermission } from '@/composables/usePermission'
import TaskFilterBar from '@/modules/projects/components/TaskFilterBar.vue'
import TaskPlaceDialog from '@/modules/projects/components/TaskPlaceDialog.vue'
import { usePeopleOptions, useSprintOptions } from '@/modules/projects/composables/useProjectParts'
import { TASK_SORT, useTaskFilters } from '@/modules/projects/composables/useTaskFilters'
import { useTaskList } from '@/modules/projects/composables/useTasks'
import type { Project, Task, TaskPriority } from '@/modules/projects/types'
import { statusVariant } from '@/types/status'
import type { TableColumn } from '@/types/table'
import { formatDay } from '@/utils/formatDate'

// The tasks of a project as a table: those the person may see (the API narrows them to the scope of `task.view`). Filters,
// sort and page live in the URL. A task opens nothing yet: its page comes with P3-13.
const props = defineProps<{ project: Project }>()

const { t } = useI18n()
const permission = usePermission()
const dash = '—'
const PRIORITY: Record<TaskPriority, BadgeVariant> = { URGENT: 'danger', HIGH: 'warning', MEDIUM: 'info', LOW: 'neutral' }

const filters = useTaskFilters()
const { query, filtered } = filters
const list = useTaskList(() => props.project.id, filters.listParams)
const rows = computed(() => list.data.value?.data ?? [])
const total = computed(() => list.data.value?.meta.total ?? 0)

const { names: sprintNames, query: sprintQuery } = useSprintOptions(() => props.project.id)
const peopleQuery = usePeopleOptions(() => props.project.id)

const columns = computed<TableColumn[]>(() => [
  { key: 'number', label: t('tasks.colCode'), sortable: true },
  { key: 'title', label: t('tasks.colTitle'), sortable: true, rowHeader: true, sticky: true },
  { key: 'status', label: t('tasks.colStatus'), sortable: true },
  { key: 'priority', label: t('tasks.colPriority') },
  { key: 'assignee_id', label: t('tasks.colAssignee') },
  { key: 'due_date', label: t('tasks.colDue'), sortable: true },
  { key: 'sprint_id', label: t('tasks.colSprint') },
  ...(rows.value.some(({ abilities }) => abilities.update) ? [{ key: 'actions', label: t('tasks.colActions'), hideLabel: true, align: 'right' as const }] : []),
])

const emptyDescription = computed(() => {
  if (filtered.value) return t('projects.emptyFilteredDescription')
  if (permission.scopeOf('task.view') === 'OWN') return t('tasks.emptyOwn')
  return props.project.abilities.create_task ? t('tasks.emptyCreate') : t('tasks.emptyDescription')
})

const actions = computed(() => [
  { value: 'column', label: t('tasks.moveToColumn'), icon: ArrowRightLeft },
  { value: 'sprint', label: t('tasks.changeSprint'), icon: IterationCw },
])
const placing = ref<{ task: Task; kind: 'column' | 'sprint' } | null>(null)
const placeOpen = ref(false)

function startPlacing(task: Task, action: string): void {
  placing.value = { task, kind: action === 'column' ? 'column' : 'sprint' }
  placeOpen.value = true
}
</script>

<template>
  <div class="flex flex-col gap-4">
    <TaskFilterBar :filters="filters" :sprints="sprintQuery.data.value" :people="peopleQuery.data.value" />

    <BaseTable
      :label="t('tasks.list')"
      :columns="columns"
      :rows="rows"
      :loading="list.isFetching.value"
      :error="list.isError.value ? t('tasks.loadFailed') : null"
      :sort="query.sort.value"
      :default-sort="TASK_SORT"
      :empty-title="filtered ? t('tasks.emptyFilteredTitle') : t('tasks.emptyTitle')"
      :empty-description="emptyDescription"
      @update:sort="query.setSort"
      @retry="list.refetch()"
    >
      <template #cell-number="{ row }"><span class="whitespace-nowrap text-content-muted">{{ row.code }}</span></template>
      <template #cell-title="{ row }"><div class="min-w-32 break-words sm:min-w-48">{{ row.title }}</div></template>
      <template #cell-status="{ row }"><BaseStatus :variant="statusVariant(row.status)" :label="t(`status.${row.status}`)" /></template>
      <template #cell-priority="{ row }"><BaseBadge :variant="PRIORITY[row.priority]">{{ t(`tasks.priority.${row.priority}`) }}</BaseBadge></template>
      <template #cell-assignee_id="{ row }">
        <div class="min-w-28 break-words" :class="row.assignee_id === null ? 'text-content-muted' : ''">{{ row.assignee_id === null ? t('tasks.unassigned') : (row.assignee_name ?? t('projects.unknownPerson')) }}</div>
      </template>
      <template #cell-due_date="{ row }"><span class="whitespace-nowrap">{{ row.due_date === null ? dash : formatDay(row.due_date) }}</span></template>
      <template #cell-sprint_id="{ row }">
        <span v-if="row.sprint_id === null" class="text-content-muted">{{ t('tasks.backlog') }}</span>
        <BaseSkeleton v-else-if="sprintQuery.isLoading.value" width="5rem" />
        <div v-else class="min-w-24 break-words">{{ sprintNames.get(row.sprint_id) ?? dash }}</div>
      </template>
      <template #cell-actions="{ row }">
        <BaseDropdown v-if="row.abilities.update" :items="actions" @select="startPlacing(row, $event)">
          <BaseIconButton :icon="Ellipsis" :aria-label="t('tasks.actionsOf', { code: row.code })" />
        </BaseDropdown>
      </template>
    </BaseTable>

    <BasePagination v-if="total > 0" :page="query.page.value" :per-page="query.perPage.value" :total="total" @update:page="query.setPage" @update:per-page="query.setPerPage" />

    <TaskPlaceDialog v-if="placing" :key="`${placing.kind}-${placing.task.id}-${placing.task.board_version}`" v-model:open="placeOpen" :task="placing.task" :kind="placing.kind" />
  </div>
</template>
