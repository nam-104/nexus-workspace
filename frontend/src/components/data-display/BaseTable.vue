<script setup lang="ts" generic="Row extends object">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { ArrowDown, ArrowUp, ChevronsUpDown, TriangleAlert } from 'lucide-vue-next'
import EmptyState from '@/components/data-display/EmptyState.vue'
import LoadingOverlay from '@/components/feedback/LoadingOverlay.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseSkeleton from '@/components/ui/BaseSkeleton.vue'
import type { TableColumn } from '@/types/table'
import { directionOf, nextSort } from '@/utils/tableSort'

// A table of rows it is given: it does not fetch, filter or page. Sort and selection are v-models, so the page keeps
// them in the URL (useTableQuery) or in its own state. Cell content: slot "cell-<column key>" with { row, value }.
// Shown in this order: skeleton (first load), error, empty, rows; a reload over rows dims them with LoadingOverlay.
const props = withDefaults(
  defineProps<{
    label: string
    columns: TableColumn[]
    rows: Row[]
    rowKey?: string
    loading?: boolean
    error?: string | null
    sort?: string
    defaultSort?: string
    selectable?: boolean
    selected?: string[]
    // The name read for a row's checkbox; defaults to the row key.
    rowLabel?: (row: Row) => string
    emptyTitle?: string
    emptyDescription?: string
  }>(),
  { rowKey: 'id', loading: false, error: null, sort: '', defaultSort: '', selectable: false, selected: () => [] },
)

const emit = defineEmits<{ 'update:sort': [sort: string]; 'update:selected': [selected: string[]]; retry: [] }>()

const { t } = useI18n()

const SKELETON_ROWS = 5

const showSkeleton = computed(() => props.loading && props.rows.length === 0)
const showOverlay = computed(() => props.loading && props.rows.length > 0)
const showError = computed(() => !props.loading && props.error !== null)
// No rows while loading is the skeleton, which comes first in the template, so "loading" needs no check here.
const showEmpty = computed(() => props.error === null && props.rows.length === 0)
const showRows = computed(() => props.rows.length > 0 && !showError.value)
// With no row and no retry button there is nothing to focus inside the scrolling area, and on a narrow screen the header
// alone can be wider than it (axe: scrollable-region-focusable): the area itself then takes the keyboard stop.
const needsFocusStop = computed(() => showSkeleton.value || showEmpty.value)
const spanAll = computed(() => props.columns.length + (props.selectable ? 1 : 0))
const hasSticky = computed(() => props.columns.some((column) => column.sticky))

function cellValue(row: Row, key: string): unknown {
  return (row as Record<string, unknown>)[key]
}

function keyOf(row: Row): string {
  return String(cellValue(row, props.rowKey))
}

const pageKeys = computed(() => props.rows.map(keyOf))
const allSelected = computed(() => pageKeys.value.length > 0 && pageKeys.value.every((key) => props.selected.includes(key)))
const someSelected = computed(() => !allSelected.value && pageKeys.value.some((key) => props.selected.includes(key)))

// Selection also covers rows of other pages: only this page's rows are touched.
function toggleAll(): void {
  const rest = props.selected.filter((key) => !pageKeys.value.includes(key))
  emit('update:selected', allSelected.value ? rest : [...rest, ...pageKeys.value])
}

function toggleRow(row: Row): void {
  const key = keyOf(row)
  emit('update:selected', props.selected.includes(key) ? props.selected.filter((item) => item !== key) : [...props.selected, key])
}

function ariaSort(column: TableColumn): 'ascending' | 'descending' | 'none' | undefined {
  if (!column.sortable) return undefined
  const direction = directionOf(props.sort, column.key)
  return direction === null ? 'none' : direction === 'asc' ? 'ascending' : 'descending'
}

const ALIGN = { left: 'text-left', center: 'text-center', right: 'text-right' } as const
const PINNED_BODY = 'bg-surface-raised group-hover:bg-surface-muted group-data-[selected]:bg-surface-muted'

// Pinned cells need their own background, or the cells scrolling underneath show through.
function cellClass(column: TableColumn, header: boolean): string[] {
  const classes: string[] = [ALIGN[column.align ?? 'left']]
  if (column.sticky) {
    classes.push('sticky z-10 border-r border-line max-w-40 sm:max-w-none', props.selectable ? 'left-10' : 'left-0')
    classes.push(header ? 'bg-surface-muted' : PINNED_BODY)
  }
  return classes
}

function pinnedCheckboxClass(header: boolean): string {
  if (!hasSticky.value) return ''
  return `sticky left-0 z-10 ${header ? 'bg-surface-muted' : PINNED_BODY}`
}
</script>

<template>
  <div class="overflow-hidden rounded-lg border border-line bg-surface-raised text-content">
    <p v-if="showSkeleton" class="sr-only" role="status">{{ t('table.loading') }}</p>
    <LoadingOverlay :active="showOverlay" :label="t('table.loading')">
      <!-- A container, so that the empty and error states take the width that is in sight (cqw) and stay there when the columns are wider. -->
      <div class="@container overflow-x-auto" v-bind="needsFocusStop ? { tabindex: 0, role: 'region', 'aria-label': label } : {}">
        <table class="w-full border-collapse text-sm" :aria-busy="showSkeleton || undefined">
          <caption class="sr-only">{{ label }}</caption>
          <thead>
            <tr class="border-b border-line-strong bg-surface-muted">
              <th v-if="selectable" scope="col" class="w-10 px-3 py-3" :class="pinnedCheckboxClass(true)">
                <input
                  type="checkbox"
                  class="focus-ring size-4 cursor-pointer accent-primary"
                  :aria-label="t('table.selectAll')"
                  :checked="allSelected"
                  :indeterminate="someSelected"
                  :disabled="rows.length === 0"
                  @change="toggleAll"
                >
              </th>
              <th
                v-for="column in columns"
                :key="column.key"
                scope="col"
                class="px-3 py-3 font-semibold whitespace-nowrap text-content"
                :class="cellClass(column, true)"
                :aria-sort="ariaSort(column)"
              >
                <button
                  v-if="column.sortable"
                  type="button"
                  class="focus-ring -mx-1 inline-flex cursor-pointer items-center gap-1 rounded-sm px-1 py-0.5"
                  @click="emit('update:sort', nextSort(sort, column.key, defaultSort))"
                >
                  <span :class="{ 'sr-only': column.hideLabel }">{{ column.label }}</span>
                  <ArrowUp v-if="directionOf(sort, column.key) === 'asc'" class="size-4" aria-hidden="true" />
                  <ArrowDown v-else-if="directionOf(sort, column.key) === 'desc'" class="size-4" aria-hidden="true" />
                  <ChevronsUpDown v-else class="size-4 text-content-muted" aria-hidden="true" />
                </button>
                <span v-else :class="{ 'sr-only': column.hideLabel }">{{ column.label }}</span>
              </th>
            </tr>
          </thead>
          <tbody>
            <template v-if="showSkeleton">
              <tr v-for="n in SKELETON_ROWS" :key="n" class="border-b border-line last:border-b-0" data-skeleton>
                <td v-for="index in spanAll" :key="index" class="px-3 py-4"><BaseSkeleton width="75%" /></td>
              </tr>
            </template>
            <tr v-else-if="showError">
              <td :colspan="spanAll">
                <EmptyState class="sticky left-0 w-[100cqw]" :title="t('table.errorTitle')" :description="error ?? undefined" :icon="TriangleAlert">
                  <template #action><BaseButton variant="secondary" @click="emit('retry')">{{ t('table.retry') }}</BaseButton></template>
                </EmptyState>
              </td>
            </tr>
            <tr v-else-if="showEmpty">
              <td :colspan="spanAll">
                <EmptyState class="sticky left-0 w-[100cqw]" :title="emptyTitle ?? t('table.emptyTitle')" :description="emptyDescription">
                  <template v-if="$slots['empty-action']" #action><slot name="empty-action" /></template>
                </EmptyState>
              </td>
            </tr>
            <template v-if="showRows">
              <tr
                v-for="row in rows"
                :key="keyOf(row)"
                class="group border-b border-line last:border-b-0 hover:bg-surface-muted data-[selected]:bg-surface-muted"
                :data-selected="selected.includes(keyOf(row)) || undefined"
              >
                <td v-if="selectable" class="w-10 px-3 py-4" :class="pinnedCheckboxClass(false)">
                  <input
                    type="checkbox"
                    class="focus-ring size-4 cursor-pointer accent-primary"
                    :aria-label="t('table.selectRow', { name: rowLabel ? rowLabel(row) : keyOf(row) })"
                    :checked="selected.includes(keyOf(row))"
                    @change="toggleRow(row)"
                  >
                </td>
                <component
                  :is="column.rowHeader ? 'th' : 'td'"
                  v-for="column in columns"
                  :key="column.key"
                  :scope="column.rowHeader ? 'row' : undefined"
                  class="px-3 py-4"
                  :class="[cellClass(column, false), column.rowHeader ? 'font-medium' : 'font-normal']"
                >
                  <slot :name="`cell-${column.key}`" :row="row" :value="cellValue(row, column.key)">{{ cellValue(row, column.key) }}</slot>
                </component>
              </tr>
            </template>
          </tbody>
        </table>
      </div>
    </LoadingOverlay>
  </div>
</template>
