<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { Pencil, Plus, Trash2 } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import { useQueryClient } from '@tanstack/vue-query'
import PageHeader from '@/app/layouts/PageHeader.vue'
import BasePagination from '@/components/data-display/BasePagination.vue'
import BaseTable from '@/components/data-display/BaseTable.vue'
import BaseBadge from '@/components/ui/BaseBadge.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseIconButton from '@/components/ui/BaseIconButton.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import { confirm } from '@/composables/useConfirm'
import { usePermission } from '@/composables/usePermission'
import { useTableQuery } from '@/composables/useTableQuery'
import { useToast } from '@/composables/useToast'
import PositionFormDialog from '@/modules/organization/components/PositionFormDialog.vue'
import { usePositionList, usePositionMutations } from '@/modules/organization/composables/usePositions'
import { organizationErrorMessage } from '@/modules/organization/organizationErrors'
import type { Position } from '@/modules/organization/types'
import { isApiError } from '@/services/http'
import type { TableColumn } from '@/types/table'
import { formatDate } from '@/utils/formatDate'

// The positions (job titles) of the workspace: a paged, sortable list that can be filtered by code. The API matches the
// code exactly (there is no search by name), so the box says so. Page, size, sort and filter live in the URL.
const { t } = useI18n()
const permission = usePermission()
const toast = useToast()
const client = useQueryClient()

const query = useTableQuery({ sortable: ['name', 'code', 'level', 'created_at'], filterable: ['code'], defaultSort: 'name' })
const list = usePositionList(query.apiParams)
const { remove } = usePositionMutations()

const rows = computed(() => list.data.value?.data ?? [])
const total = computed(() => list.data.value?.meta.total ?? 0)
const canCreate = computed(() => permission.can('position.create'))
const canUpdate = computed(() => permission.can('position.update'))
const canDelete = computed(() => permission.can('position.delete'))
const filtered = computed(() => query.filters.value.code !== undefined)

// The box follows what is typed at once, the list only after a pause (one request per word, not per key). The code is kept in
// capitals, which is how codes are stored.
const FILTER_DELAY = 300
const text = ref(query.filters.value.code ?? '')
let timer: ReturnType<typeof setTimeout> | undefined
watch(text, (value) => {
  clearTimeout(timer)
  timer = setTimeout(() => {
    const code = value.trim().toUpperCase()
    if (code !== (query.filters.value.code ?? '')) void query.setFilter('code', code === '' ? null : code)
  }, FILTER_DELAY)
})
// The back button changes the address: the box follows it.
watch(
  () => query.filters.value.code,
  (code) => {
    if ((code ?? '') !== text.value.trim().toUpperCase()) text.value = code ?? ''
  },
)
onBeforeUnmount(() => clearTimeout(timer))

const columns = computed<TableColumn[]>(() => [
  { key: 'name', label: t('organization.colPositionName'), sortable: true, rowHeader: true },
  { key: 'code', label: t('organization.colCode'), sortable: true },
  { key: 'level', label: t('organization.colLevel'), sortable: true, align: 'right' },
  { key: 'created_at', label: t('organization.colCreated'), sortable: true },
  ...(canUpdate.value || canDelete.value ? [{ key: 'actions', label: t('organization.colActions'), hideLabel: true, align: 'right' as const }] : []),
])

const creating = ref(false)
const editing = ref<Position | null>(null)
const editOpen = ref(false)

function startEdit(position: Position): void {
  editing.value = position
  editOpen.value = true
}

async function askRemove(position: Position): Promise<void> {
  const sure = await confirm({ title: t('organization.deletePositionTitle', { name: position.name }), message: t('organization.deletePositionMessage'), confirmLabel: t('organization.deletePosition'), danger: true })
  if (!sure) return
  try {
    await remove.mutateAsync(position.id)
    toast.success(t('organization.positionDeleted', { name: position.name }))
  } catch (error) {
    if (!isApiError(error)) throw error
    if (error.status === 404) {
      // Someone else deleted it first: nothing is wrong, the list only needs to catch up.
      toast.info(t('organization.positionGone', { name: position.name }))
      await client.invalidateQueries({ queryKey: ['positions'] })
      return
    }
    const message = organizationErrorMessage(error, t)
    if (message !== null) toast.error(message)
    else if (error.status === 409 || error.status === 422) toast.error(t('organization.errorGeneric'))
  }
}
</script>

<template>
  <PageHeader :description="t('organization.positionsSubtitle')">
    <template #actions>
      <BaseButton v-if="canCreate" @click="creating = true">
        <Plus class="size-4" aria-hidden="true" />
        {{ t('organization.createPosition') }}
      </BaseButton>
    </template>
  </PageHeader>

  <div class="mb-4 grid grid-cols-1 gap-3 sm:max-w-sm">
    <BaseInput :model-value="text" type="search" :label="t('organization.filterPositionCode')" :placeholder="t('organization.filterPositionCodePlaceholder')" :hint="t('organization.filterPositionCodeHint')" autocomplete="off" @update:model-value="text = $event.toUpperCase()" />
  </div>

  <BaseTable
    :label="t('organization.positionList')"
    :columns="columns"
    :rows="rows"
    :loading="list.isFetching.value"
    :error="list.isError.value ? t('organization.positionsLoadFailed') : null"
    :sort="query.sort.value"
    default-sort="name"
    :empty-title="filtered ? t('organization.positionsEmptyFilteredTitle') : t('organization.positionsEmptyTitle')"
    :empty-description="filtered ? t('organization.positionsEmptyFilteredDescription') : t('organization.positionsEmptyDescription')"
    @update:sort="query.setSort"
    @retry="list.refetch()"
  >
    <template #cell-code="{ row }"><BaseBadge variant="neutral">{{ (row as Position).code }}</BaseBadge></template>
    <template #cell-level="{ row }">{{ (row as Position).level }}</template>
    <template #cell-created_at="{ row }">{{ formatDate((row as Position).created_at) }}</template>
    <template #cell-actions="{ row }">
      <div class="flex justify-end">
        <BaseIconButton v-if="canUpdate" :icon="Pencil" :aria-label="t('organization.editPositionOf', { name: (row as Position).name })" @click="startEdit(row as Position)" />
        <BaseIconButton v-if="canDelete" :icon="Trash2" :aria-label="t('organization.deletePositionOf', { name: (row as Position).name })" @click="askRemove(row as Position)" />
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

  <PositionFormDialog v-model:open="creating" @saved="toast.success(t('organization.positionCreated', { name: $event }))" />
  <PositionFormDialog v-if="editing" v-model:open="editOpen" :position="editing" @saved="toast.success(t('organization.positionUpdated', { name: $event }))" />
</template>
