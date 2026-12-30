<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { ChevronLeft, ChevronRight } from 'lucide-vue-next'
import BaseIconButton from '@/components/ui/BaseIconButton.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import { PER_PAGE_OPTIONS } from '@/composables/useTableQuery'

// Reads the page the API answered (current_page, per_page, total); it does not fetch or count anything itself.
const props = withDefaults(
  defineProps<{
    page: number
    perPage: number
    total: number
    perPageOptions?: readonly number[]
  }>(),
  { perPageOptions: () => PER_PAGE_OPTIONS },
)

const emit = defineEmits<{ 'update:page': [page: number]; 'update:perPage': [perPage: number] }>()

const { t } = useI18n()

const pageCount = computed(() => Math.max(1, Math.ceil(props.total / props.perPage)))
const from = computed(() => (props.page - 1) * props.perPage + 1)
const to = computed(() => Math.min(props.page * props.perPage, props.total))
const sizeOptions = computed(() => props.perPageOptions.map((size) => ({ value: String(size), label: t('pagination.perPageOption', { size }) })))

function onPerPage(value: string): void {
  const size = Number(value)
  if (size !== props.perPage) emit('update:perPage', size)
}
</script>

<template>
  <nav :aria-label="t('pagination.label')" class="flex flex-wrap items-center justify-between gap-x-6 gap-y-3 text-sm text-content">
    <p class="text-content-muted">{{ total === 0 ? t('pagination.empty') : t('pagination.range', { from, to, total }) }}</p>
    <div class="flex w-full flex-wrap items-center justify-between gap-x-4 gap-y-3 sm:w-auto">
      <BaseSelect class="whitespace-nowrap" :label="t('pagination.perPage')" hide-label :options="sizeOptions" :model-value="String(perPage)" @update:model-value="onPerPage" />
      <div class="flex items-center gap-2">
        <BaseIconButton :icon="ChevronLeft" variant="secondary" :aria-label="t('pagination.previous')" :disabled="page <= 1" @click="emit('update:page', page - 1)" />
        <span class="min-w-24 text-center font-medium" aria-live="polite">{{ t('pagination.pageOf', { page, pages: pageCount }) }}</span>
        <BaseIconButton :icon="ChevronRight" variant="secondary" :aria-label="t('pagination.next')" :disabled="page >= pageCount" @click="emit('update:page', page + 1)" />
      </div>
    </div>
  </nav>
</template>
