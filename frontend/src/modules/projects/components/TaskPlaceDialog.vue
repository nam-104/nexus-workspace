<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import BaseStatus from '@/components/data-display/BaseStatus.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseDialog from '@/components/ui/BaseDialog.vue'
import BaseSkeleton from '@/components/ui/BaseSkeleton.vue'
import { useToast } from '@/composables/useToast'
import { useColumnOptions, useSprintOptions } from '@/modules/projects/composables/useProjectParts'
import { useTaskMutations } from '@/modules/projects/composables/useTasks'
import { projectErrorMessage } from '@/modules/projects/projectErrors'
import type { Task } from '@/modules/projects/types'
import { isApiError } from '@/services/http'
import { statusVariant } from '@/types/status'

// Puts a task in another column of the board or in another sprint, with one press on where it goes: also the way that needs
// no dragging. The page mounts it anew each time it opens.
const open = defineModel<boolean>('open', { required: true })
const props = defineProps<{ task: Task; kind: 'column' | 'sprint' }>()

const { t } = useI18n()
const toast = useToast()
const { moveToColumn, changeSprint, refreshAll } = useTaskMutations()
const byColumn = computed(() => props.kind === 'column')
const { columns, query: columnQuery } = useColumnOptions(() => props.task.project_id, byColumn)
const { sprints, query: sprintQuery } = useSprintOptions(() => props.task.project_id)
const source = computed(() => (byColumn.value ? columnQuery : sprintQuery))

interface Place {
  id: string | null
  name: string
  status: string | null
}

// A completed sprint takes no more tasks: it is shown only when the task is in it. The running one comes first.
const places = computed<Place[]>(() => {
  if (byColumn.value) return columns.value.map(({ id, name, status }) => ({ id, name, status }))
  const taking = sprints.value.filter(({ id, status }) => status !== 'COMPLETED' || id === props.task.sprint_id)
  const running = (status: string): number => (status === 'ACTIVE' ? 0 : 1)
  return [...[...taking].sort((a, b) => running(a.status) - running(b.status)).map(({ id, name, status }) => ({ id, name, status })), { id: null, name: t('tasks.backlog'), status: null }]
})
const current = computed(() => (byColumn.value ? props.task.column_id : props.task.sprint_id))

const busy = ref<{ id: string | null } | null>(null)

async function choose(place: Place): Promise<void> {
  if (busy.value !== null) return
  busy.value = { id: place.id }
  const { task } = props
  try {
    if (byColumn.value && place.id !== null) await moveToColumn.mutateAsync({ task, columnId: place.id })
    else await changeSprint.mutateAsync({ task, sprintId: place.id })
    toast.success(t('tasks.moved', { code: task.code, place: place.name }))
    open.value = false
  } catch (error) {
    if (!isApiError(error)) throw error
    const message = error.status === 404 ? t('tasks.gone', { code: task.code }) : (projectErrorMessage(error, t) ?? (error.status === 409 || error.status === 422 ? t('projects.errorGeneric') : null))
    // 401, a plain 403, 429, server trouble and a lost network were already announced by the shared hooks.
    if (message === null) return
    // What was chosen from is behind: say why, and show the list as it is now.
    if (error.status === 404) toast.info(message)
    else toast.error(message)
    open.value = false
    await refreshAll()
  } finally {
    busy.value = null
  }
}
</script>

<template>
  <BaseDialog v-model:open="open" :title="byColumn ? t('tasks.moveTitle', { code: task.code }) : t('tasks.sprintTitle', { code: task.code })" :description="task.title" :close-label="t('common.close')">
    <div v-if="source.isPending.value" class="flex flex-col gap-2" aria-busy="true" :aria-label="t('table.loading')">
      <BaseSkeleton v-for="n in 4" :key="n" shape="block" height="2.75rem" />
    </div>
    <p v-else-if="source.isError.value" class="flex flex-wrap items-center gap-2 text-sm text-danger-ink" role="alert">
      {{ t('tasks.placesLoadFailed') }}
      <BaseButton variant="secondary" size="sm" @click="source.refetch()">{{ t('table.retry') }}</BaseButton>
    </p>
    <ul v-else class="flex flex-col divide-y divide-line overflow-hidden rounded-md border border-line" :aria-label="byColumn ? t('tasks.columns') : t('tasks.sprints')">
      <li v-for="place in places" :key="place.id ?? 'backlog'">
        <button
          type="button"
          class="focus-ring flex min-h-11 w-full cursor-pointer items-center justify-between gap-3 px-3 py-2 text-left text-base text-content -outline-offset-2 hover:bg-surface-muted disabled:cursor-default disabled:bg-surface-muted"
          :disabled="place.id === current"
          :aria-busy="busy?.id === place.id || undefined"
          @click="choose(place)"
        >
          <span class="min-w-0 break-words">{{ place.name }}</span>
          <span class="flex shrink-0 items-center gap-2">
            <span v-if="place.id === current" class="text-sm text-content-muted">{{ t('tasks.here') }}</span>
            <span v-else-if="busy !== null && busy.id === place.id" class="text-sm text-content-muted">{{ t('tasks.moving') }}</span>
            <BaseStatus v-if="place.status !== null" :variant="statusVariant(place.status)" :label="byColumn ? t(`status.${place.status}`) : t(`tasks.sprintStatus.${place.status}`)" />
          </span>
        </button>
      </li>
    </ul>
  </BaseDialog>
</template>
