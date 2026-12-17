<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { ArrowRightLeft, Download, Ellipsis, Eye, Pencil, Plus, RotateCcw, Trash2, Upload } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import { useQueryClient } from '@tanstack/vue-query'
import { useRouter } from 'vue-router'
import PageHeader from '@/app/layouts/PageHeader.vue'
import BasePagination from '@/components/data-display/BasePagination.vue'
import BaseStatus from '@/components/data-display/BaseStatus.vue'
import BaseTable from '@/components/data-display/BaseTable.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseDropdown, { type DropdownItem } from '@/components/ui/BaseDropdown.vue'
import BaseIconButton from '@/components/ui/BaseIconButton.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseSelect, { type SelectOption } from '@/components/ui/BaseSelect.vue'
import { confirm } from '@/composables/useConfirm'
import { usePermission } from '@/composables/usePermission'
import { useTableQuery } from '@/composables/useTableQuery'
import { useToast } from '@/composables/useToast'
import EmployeeDrawer from '@/modules/employees/components/EmployeeDrawer.vue'
import EmployeeImportDialog from '@/modules/employees/components/EmployeeImportDialog.vue'
import EmployeeStatusDialog from '@/modules/employees/components/EmployeeStatusDialog.vue'
import { useEmployeeList, useEmployeeMutations } from '@/modules/employees/composables/useEmployees'
import { employeeErrorMessage } from '@/modules/employees/employeeErrors'
import { EMPLOYEE_STATUSES, type Employee } from '@/modules/employees/types'
import { flattenDepartments } from '@/modules/organization/departmentTree'
import { useDepartmentTree } from '@/modules/organization/composables/useDepartments'
import { usePositionList } from '@/modules/organization/composables/usePositions'
import { isApiError } from '@/services/http'
import type { TableColumn } from '@/types/table'
import { statusVariant } from '@/types/status'
import { formatDate } from '@/utils/formatDate'
import { saveFile } from '@/utils/saveFile'

// The employees the person may see (the API narrows the list to the data scope of `employee.view`). Page, size, sort, the
// search text (`filter[q]`: name, code and email) and the filters live in the URL, so F5 and a shared link keep them.
const { t } = useI18n()
const router = useRouter()
const permission = usePermission()
const toast = useToast()
const client = useQueryClient()

const query = useTableQuery({
  sortable: ['full_name', 'employee_code', 'joined_date', 'created_at'],
  filterable: ['q', 'status', 'department_id', 'position_id'],
  defaultSort: 'full_name',
})
const list = useEmployeeList(query.apiParams)
const { remove, exportCsv } = useEmployeeMutations()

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
const departmentName = (employee: Employee): string | null => departmentNames.value.get(employee.department_id ?? '') ?? null
const positionName = (employee: Employee): string | null => positionNames.value.get(employee.position_id ?? '') ?? null

const canCreate = computed(() => permission.can('employee.create'))
const canUpdate = computed(() => permission.can('employee.update'))
const canDelete = computed(() => permission.can('employee.delete'))
// Import creates employees (so it needs employee.create as well); export holds what the list holds (employee.view, the page's own).
const canImport = computed(() => permission.can('employee.import') && permission.can('employee.create'))
const canExport = computed(() => permission.can('employee.export'))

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
// The back button, and "reset", change the address: the box follows it.
watch(
  () => query.filters.value.q,
  (q) => {
    if ((q ?? '') !== text.value.trim()) text.value = q ?? ''
  },
)
onBeforeUnmount(() => clearTimeout(timer))

// Reset takes away the search, every filter, the sort and the page at once, and the typed text with them.
function resetFilters(): void {
  clearTimeout(timer)
  text.value = ''
  void query.reset()
}

const hasActions = computed(() => canUpdate.value || canDelete.value || rows.value.length > 0)
const columns = computed<TableColumn[]>(() => [
  // The name stays in view while the table is scrolled sideways on a phone, so a row is never a set of cells with no name.
  { key: 'full_name', label: t('employees.colName'), sortable: true, rowHeader: true, sticky: true },
  { key: 'employee_code', label: t('employees.colCode'), sortable: true },
  { key: 'department_id', label: t('employees.colDepartment') },
  { key: 'position_id', label: t('employees.colPosition') },
  { key: 'status', label: t('employees.colStatus') },
  { key: 'joined_date', label: t('employees.colJoined'), sortable: true },
  ...(hasActions.value ? [{ key: 'actions', label: t('employees.colActions'), hideLabel: true, align: 'right' as const }] : []),
])

const dash = '—'

// What is open: the quick look, the status dialog. Each is mounted for one employee at a time and for as long as it is shown.
const viewing = ref<Employee | null>(null)
const viewOpen = ref(false)
const statusFor = ref<Employee | null>(null)
const statusOpen = ref(false)

function startView(employee: Employee): void {
  viewing.value = employee
  viewOpen.value = true
}

function startEdit(id: string): void {
  viewOpen.value = false
  void router.push({ name: 'employee-edit', params: { id } })
}

function startStatus(employee: Employee): void {
  statusFor.value = employee
  statusOpen.value = true
}

const moreItems = computed<DropdownItem[]>(() => [
  ...(canUpdate.value ? [{ value: 'status', label: t('employees.changeStatus'), icon: ArrowRightLeft }] : []),
  ...(canDelete.value ? [{ value: 'delete', label: t('employees.delete'), icon: Trash2, danger: true }] : []),
])

function choose(employee: Employee, action: string): void {
  if (action === 'status') startStatus(employee)
  else if (action === 'delete') void askRemove(employee)
}

async function askRemove(employee: Employee): Promise<void> {
  const sure = await confirm({
    title: t('employees.deleteTitle', { name: employee.full_name }),
    message: t('employees.deleteMessage'),
    confirmLabel: t('employees.deleteConfirm'),
    danger: true,
  })
  if (!sure) return
  try {
    await remove.mutateAsync(employee.id)
    toast.success(t('employees.deleted', { name: employee.full_name }))
  } catch (error) {
    if (!isApiError(error)) throw error
    if (error.status === 404) {
      // Someone else deleted it first: nothing is wrong, the list only needs to catch up.
      toast.info(t('employees.gone', { name: employee.full_name }))
      await client.invalidateQueries({ queryKey: ['employees'] })
      return
    }
    const message = employeeErrorMessage(error, t)
    if (message !== null) toast.error(message)
    else if (error.status === 409 || error.status === 422) toast.error(t('employees.errorGeneric'))
  }
}

const importOpen = ref(false)

// The file holds what the list holds: the same filters and sort, not the page (the whole result goes, up to the server's ceiling).
async function exportFile(): Promise<void> {
  if (exportCsv.isPending.value) return
  const params = Object.fromEntries(Object.entries(query.apiParams.value).filter(([name]) => name !== 'page' && name !== 'per_page'))
  try {
    const file = await exportCsv.mutateAsync(params)
    saveFile(file.blob, file.filename ?? 'employees.csv')
    toast.success(t('employees.exported'))
  } catch (error) {
    if (!isApiError(error)) throw error
    if (error.code === 'export_too_large') {
      const count = Number(error.details.count)
      const limit = Number(error.details.limit)
      toast.error(t('employees.exportTooLarge', { count: Number.isFinite(count) ? count.toLocaleString('vi-VN') : '?', limit: Number.isFinite(limit) ? limit.toLocaleString('vi-VN') : '?' }))
    } else if (error.status === 422 || error.status === 409) toast.error(t('employees.errorGeneric'))
    // 401, a plain 403, 429, server trouble and a lost network were already announced by the shared hooks.
  }
}

function statusSaved(name: string, status: string): void {
  toast.success(t('employees.statusChanged', { name, status: t(`status.${status}`) }))
}
</script>

<template>
  <PageHeader :description="t('employees.subtitle')">
    <template #actions>
      <BaseButton v-if="canImport" variant="secondary" @click="importOpen = true">
        <Upload class="size-4" aria-hidden="true" />
        {{ t('employees.import') }}
      </BaseButton>
      <BaseButton v-if="canExport" variant="secondary" :loading="exportCsv.isPending.value" @click="exportFile">
        <Download class="size-4" aria-hidden="true" />
        {{ t('employees.export') }}
      </BaseButton>
      <BaseButton v-if="canCreate" @click="router.push({ name: 'employee-new' })">
        <Plus class="size-4" aria-hidden="true" />
        {{ t('employees.create') }}
      </BaseButton>
    </template>
  </PageHeader>

  <div class="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
    <BaseInput v-model="text" type="search" :label="t('employees.search')" :placeholder="t('employees.searchPlaceholder')" autocomplete="off" />
    <BaseSelect :label="t('employees.filterStatus')" :options="statusOptions" :model-value="query.filters.value.status ?? ALL" @update:model-value="setFilter('status', $event)" />
    <BaseSelect v-if="canSeeDepartments" :label="t('employees.filterDepartment')" :options="departmentOptions" :model-value="query.filters.value.department_id ?? ALL" @update:model-value="setFilter('department_id', $event)" />
    <BaseSelect v-if="canSeePositions" :label="t('employees.filterPosition')" :options="positionOptions" :model-value="query.filters.value.position_id ?? ALL" @update:model-value="setFilter('position_id', $event)" />
  </div>
  <div v-if="filtered" class="mb-4 flex">
    <BaseButton variant="ghost" size="sm" @click="resetFilters">
      <RotateCcw class="size-4" aria-hidden="true" />
      {{ t('employees.resetFilters') }}
    </BaseButton>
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
    <template #cell-department_id="{ row }">{{ departmentName(row as Employee) ?? dash }}</template>
    <template #cell-position_id="{ row }">{{ positionName(row as Employee) ?? dash }}</template>
    <template #cell-status="{ row }"><BaseStatus :variant="statusVariant((row as Employee).status)" :label="t(`status.${(row as Employee).status}`)" /></template>
    <template #cell-joined_date="{ row }">{{ (row as Employee).joined_date ? formatDate((row as Employee).joined_date as string) : dash }}</template>
    <template #cell-actions="{ row }">
      <div class="flex justify-end">
        <BaseIconButton :icon="Eye" :aria-label="t('employees.viewOf', { name: (row as Employee).full_name })" @click="startView(row as Employee)" />
        <BaseIconButton v-if="canUpdate" :icon="Pencil" :aria-label="t('employees.editOf', { name: (row as Employee).full_name })" @click="startEdit((row as Employee).id)" />
        <BaseDropdown v-if="moreItems.length > 0" :items="moreItems" @select="choose(row as Employee, $event)">
          <BaseIconButton :icon="Ellipsis" :aria-label="t('employees.moreOf', { name: (row as Employee).full_name })" />
        </BaseDropdown>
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

  <EmployeeDrawer v-if="viewing" v-model:open="viewOpen" :employee="viewing" :department-name="departmentName(viewing)" :position-name="positionName(viewing)" @edit="startEdit" />
  <EmployeeImportDialog v-if="canImport" v-model:open="importOpen" />
  <EmployeeStatusDialog v-if="statusFor" v-model:open="statusOpen" :employee="statusFor" @saved="statusSaved" />
</template>
