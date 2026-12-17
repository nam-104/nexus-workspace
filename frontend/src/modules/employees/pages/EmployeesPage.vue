<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import PageHeader from '@/app/layouts/PageHeader.vue'
import BasePagination from '@/components/data-display/BasePagination.vue'
import BaseStatus from '@/components/data-display/BaseStatus.vue'
import BaseTable from '@/components/data-display/BaseTable.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseSelect, { type SelectOption } from '@/components/ui/BaseSelect.vue'
import { usePermission } from '@/composables/usePermission'
import { useTableQuery } from '@/composables/useTableQuery'
import { useEmployeeList } from '@/modules/employees/composables/useEmployees'
import { EMPLOYEE_STATUSES, type Employee } from '@/modules/employees/types'
import { flattenDepartments } from '@/modules/organization/departmentTree'
import { useDepartmentTree } from '@/modules/organization/composables/useDepartments'
import { usePositionList } from '@/modules/organization/composables/usePositions'
import type { TableColumn } from '@/types/table'
import { statusVariant } from '@/types/status'
import { formatDate } from '@/utils/formatDate'

// The employees the person may see (the API narrows the list to the data scope of `employee.view`). Page, size, sort, the
// search text (`filter[q]`: name, code and email) and the filters live in the URL, so F5 and a shared link keep them.
const { t } = useI18n()
const permission = usePermission()

const query = useTableQuery({
  sortable: ['full_name', 'employee_code', 'joined_date', 'created_at'],
  filterable: ['q', 'status', 'department_id', 'position_id'],
  defaultSort: 'full_name',
})
const list = useEmployeeList(query.apiParams)

const rows = computed(() => list.data.value?.data ?? [])
const total = computed(() => list.data.value?.meta.total ?? 0)
const filtered = computed(() => Object.keys(query.filters.value).length > 0)

// Names for the department and position columns and filters come from the lists of those modules, asked for only when the
// person may view them: without the permission the column shows a dash and the filter is not offered (no 403 in the background).
const canSeeDepartments = computed(() => permission.can('department.view'))
const canSeePositions = computed(() => permission.can('position.view'))
const departments = useDepartmentTree(canSeeDepartments)
// A position list has no "all" call: the largest page the API gives is enough for a workspace's job titles.
const positions = usePositionList({ page: 1, per_page: 100, sort: 'name' }, canSeePositions)

const departmentNames = computed(() => new Map(flattenDepartments(departments.data.value ?? []).map(({ node }) => [node.id, node.name])))
const positionNames = computed(() => new Map((positions.data.value?.data ?? []).map((position) => [position.id, position.name])))

const ALL = '__all__'
const INDENT = '  '
const statusOptions = computed<SelectOption[]>(() => [{ value: ALL, label: t('employees.allStatuses') }, ...EMPLOYEE_STATUSES.map((status) => ({ value: status, label: t(`status.${status}`) }))])
const departmentOptions = computed<SelectOption[]>(() => [
  { value: ALL, label: t('employees.allDepartments') },
  ...flattenDepartments(departments.data.value ?? []).map(({ node, depth }) => ({ value: node.id, label: `${INDENT.repeat(depth)}${node.name} (${node.code})` })),
])
const positionOptions = computed<SelectOption[]>(() => [{ value: ALL, label: t('employees.allPositions') }, ...(positions.data.value?.data ?? []).map((position) => ({ value: position.id, label: position.name }))])
const setFilter = (name: string, value: string) => query.setFilter(name, value === ALL ? null : value)

// The box follows what is typed at once, the list only after a pause (one request per word, not per key).
const FILTER_DELAY = 300
const text = ref(query.filters.value.q ?? '')
let timer: ReturnType<typeof setTimeout> | undefined
watch(text, (value) => {
  clearTimeout(timer)
  timer = setTimeout(() => {
    const q = value.trim()
    if (q !== (query.filters.value.q ?? '')) void query.setFilter('q', q === '' ? null : q)
  }, FILTER_DELAY)
})
// The back button changes the address: the box follows it.
watch(
  () => query.filters.value.q,
  (q) => {
    if ((q ?? '') !== text.value.trim()) text.value = q ?? ''
  },
)
onBeforeUnmount(() => clearTimeout(timer))

const columns = computed<TableColumn[]>(() => [
  { key: 'employee_code', label: t('employees.colCode'), sortable: true },
  { key: 'full_name', label: t('employees.colName'), sortable: true, rowHeader: true },
  { key: 'department_id', label: t('employees.colDepartment') },
  { key: 'position_id', label: t('employees.colPosition') },
  { key: 'status', label: t('employees.colStatus') },
  { key: 'joined_date', label: t('employees.colJoined'), sortable: true },
])

const dash = '—'
</script>

<template>
  <PageHeader :description="t('employees.subtitle')" />

  <div class="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
    <BaseInput v-model="text" type="search" :label="t('employees.search')" :placeholder="t('employees.searchPlaceholder')" autocomplete="off" />
    <BaseSelect :label="t('employees.filterStatus')" :options="statusOptions" :model-value="query.filters.value.status ?? ALL" @update:model-value="setFilter('status', $event)" />
    <BaseSelect v-if="canSeeDepartments" :label="t('employees.filterDepartment')" :options="departmentOptions" :model-value="query.filters.value.department_id ?? ALL" @update:model-value="setFilter('department_id', $event)" />
    <BaseSelect v-if="canSeePositions" :label="t('employees.filterPosition')" :options="positionOptions" :model-value="query.filters.value.position_id ?? ALL" @update:model-value="setFilter('position_id', $event)" />
  </div>

  <BaseTable
    :label="t('employees.list')"
    :columns="columns"
    :rows="rows"
    :loading="list.isFetching.value"
    :error="list.isError.value ? t('employees.loadFailed') : null"
    :sort="query.sort.value"
    default-sort="full_name"
    :empty-title="filtered ? t('employees.emptyFilteredTitle') : t('employees.emptyTitle')"
    :empty-description="filtered ? t('employees.emptyFilteredDescription') : t('employees.emptyDescription')"
    @update:sort="query.setSort"
    @retry="list.refetch()"
  >
    <template #cell-full_name="{ row }">
      <div class="min-w-0">
        <div class="break-words font-medium">{{ (row as Employee).full_name }}</div>
        <div v-if="(row as Employee).email" class="break-all text-sm text-content-muted">{{ (row as Employee).email }}</div>
      </div>
    </template>
    <template #cell-department_id="{ row }">{{ departmentNames.get((row as Employee).department_id ?? '') ?? dash }}</template>
    <template #cell-position_id="{ row }">{{ positionNames.get((row as Employee).position_id ?? '') ?? dash }}</template>
    <template #cell-status="{ row }"><BaseStatus :variant="statusVariant((row as Employee).status)" :label="t(`status.${(row as Employee).status}`)" /></template>
    <template #cell-joined_date="{ row }">{{ (row as Employee).joined_date ? formatDate((row as Employee).joined_date as string) : dash }}</template>
  </BaseTable>

  <BasePagination
    v-if="total > 0"
    :page="query.page.value"
    :per-page="query.perPage.value"
    :total="total"
    @update:page="query.setPage"
    @update:per-page="query.setPerPage"
  />
</template>
