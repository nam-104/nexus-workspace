<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import { ArrowDown, ArrowUp, Pencil, Trash2 } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import BaseStatus from '@/components/data-display/BaseStatus.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseDialog from '@/components/ui/BaseDialog.vue'
import BaseIconButton from '@/components/ui/BaseIconButton.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import BaseSkeleton from '@/components/ui/BaseSkeleton.vue'
import { useColumnMutations, useColumnOptions } from '@/modules/projects/composables/useProjectParts'
import { columnNameProblem } from '@/modules/projects/fieldRules'
import { projectErrorMessage } from '@/modules/projects/projectErrors'
import { MAX_COLUMNS, TASK_STATUSES, type Project, type ProjectColumn, type TaskStatus } from '@/modules/projects/types'
import { isApiError } from '@/services/http'
import { statusVariant } from '@/types/status'

// The columns of a board: their order, names, new ones and deletion. Each change is saved at once. The page mounts it anew
// each time it opens.
const open = defineModel<boolean>('open', { required: true })
const props = defineProps<{ project: Project }>()

const { t } = useI18n()
const { columns, query } = useColumnOptions(() => props.project.id)
const { create, rename, order, remove, refresh } = useColumnMutations(() => props.project.id)
const busy = computed(() => [create, rename, order, remove].some(({ isPending }) => isPending.value))

const list = ref<HTMLElement | null>(null)
const failure = ref<string | null>(null)
const said = ref('')
const editing = ref<{ id: string; kind: 'rename' | 'delete' } | null>(null)
const newName = ref('')
const newStatus = ref<TaskStatus>('IN_PROGRESS')
const nameError = ref<string | undefined>()
const addError = ref<string | undefined>()
const draft = ref('')
const target = ref('')

const statusOptions = computed(() => TASK_STATUSES.map((value) => ({ value, label: t(`status.${value}`) })))
const isEditing = (column: ProjectColumn, kind: 'rename' | 'delete'): boolean => editing.value?.id === column.id && editing.value.kind === kind
// Every status keeps a column, and the tasks of a deleted one go to another of its status.
const heirs = (column: ProjectColumn): ProjectColumn[] => columns.value.filter(({ id, status }) => status === column.status && id !== column.id)

const problemOf = (name: string): string | undefined => {
  const problem = columnNameProblem(name)
  return problem === null ? undefined : t(`board.${problem}`)
}

// Answers whether it went through. `field` takes what belongs to the name that was typed.
async function save(action: () => Promise<unknown>, field?: (message: string) => void): Promise<boolean> {
  failure.value = null
  try {
    await action()
    return true
  } catch (error) {
    if (!isApiError(error)) throw error
    const message = projectErrorMessage(error, t) ?? (error.status === 404 ? t('board.errorColumnsChanged') : null)
    if (error.code === 'project_column_name_taken' && message !== null && field) field(message)
    else if (error.status === 422 && error.fields.name?.[0] !== undefined && field) field(error.fields.name[0])
    else if (message !== null) {
      // The columns or the project are not what they were when the dialog read them.
      failure.value = message
      editing.value = null
      void refresh()
    } else if (error.status === 409 || error.status === 422) failure.value = t('projects.errorGeneric')
    // 401, a plain 403, 429, server trouble and a lost network were already announced by the shared hooks.
    return false
  }
}

const button = (column: ProjectColumn, name: string): HTMLButtonElement | null => list.value?.querySelector(`[data-row="${column.id}"] [data-do="${name}"]`) ?? null

async function shift(column: ProjectColumn, by: -1 | 1): Promise<void> {
  const ids = columns.value.map(({ id }) => id)
  const at = ids.indexOf(column.id)
  ids.splice(at, 1)
  ids.splice(at + by, 0, column.id)
  const saved = await save(() => order.mutateAsync(ids))
  if (saved) said.value = t('board.saidOrdered', { name: column.name, place: at + by + 1, count: ids.length })
  // A button is off while saving, and stays off at the end of the list: the focus goes to one that works.
  await nextTick()
  const [same, other] = by === -1 ? ['up', 'down'] : ['down', 'up']
  const first = button(column, same!)
  ;(first?.disabled ? button(column, other!) : first)?.focus()
}

async function edit(column: ProjectColumn, kind: 'rename' | 'delete'): Promise<void> {
  editing.value = { id: column.id, kind }
  failure.value = null
  nameError.value = undefined
  draft.value = column.name
  target.value = heirs(column)[0]?.id ?? ''
  await nextTick()
  list.value?.querySelector<HTMLElement>(kind === 'rename' ? '[data-edit] input' : '[data-edit] [data-do="cancel"]')?.focus()
}

async function leave(column: ProjectColumn): Promise<void> {
  const kind = editing.value?.kind
  editing.value = null
  await nextTick()
  if (kind !== undefined) button(column, kind)?.focus()
}

async function saveName(column: ProjectColumn): Promise<void> {
  const name = draft.value.trim()
  nameError.value = problemOf(name)
  if (nameError.value !== undefined || busy.value) return
  if (name === column.name) return leave(column)
  if (await save(() => rename.mutateAsync({ id: column.id, name }), (message) => (nameError.value = message))) {
    said.value = t('board.saidRenamed', { name })
    await leave(column)
  }
}

async function confirmDelete(column: ProjectColumn): Promise<void> {
  if (!(await save(() => remove.mutateAsync({ id: column.id, targetId: target.value })))) return
  said.value = t('board.saidDeleted', { name: column.name })
  editing.value = null
  await nextTick()
  list.value?.focus()
}

async function add(): Promise<void> {
  const name = newName.value.trim()
  addError.value = problemOf(name)
  if (addError.value !== undefined || busy.value) return
  if (await save(() => create.mutateAsync({ name, status: newStatus.value }), (message) => (addError.value = message))) {
    said.value = t('board.saidAdded', { name })
    newName.value = ''
  }
}
</script>

<template>
  <BaseDialog v-model:open="open" :title="t('board.manage')" :description="t('board.manageDescription')" :close-label="t('common.close')">
    <div v-if="query.isPending.value" class="flex flex-col gap-2" role="status" aria-busy="true" :aria-label="t('table.loading')">
      <BaseSkeleton v-for="n in 5" :key="n" shape="block" height="3rem" />
    </div>
    <p v-else-if="query.isError.value" class="flex flex-wrap items-center gap-2 text-sm text-danger-ink" role="alert">
      {{ t('board.columnsLoadFailed') }}
      <BaseButton variant="secondary" size="sm" @click="query.refetch()">{{ t('table.retry') }}</BaseButton>
    </p>
    <div v-else class="flex flex-col gap-4">
      <p v-if="failure" class="rounded-md border border-danger bg-danger-soft px-3 py-2 text-sm text-danger-ink" role="alert">{{ failure }}</p>
      <p class="sr-only" role="status">{{ said }}</p>

      <ol ref="list" tabindex="-1" class="flex flex-col divide-y divide-line rounded-md border border-line outline-none" :aria-label="t('tasks.columns')">
        <li v-for="(column, index) in columns" :key="column.id" :data-row="column.id" class="flex flex-col gap-3 px-3 py-2">
          <form v-if="isEditing(column, 'rename')" data-edit class="flex flex-col gap-3" novalidate @submit.prevent="saveName(column)">
            <BaseInput v-model="draft" :label="t('board.fieldName')" :error="nameError" required autocomplete="off" />
            <div class="flex justify-end gap-2">
              <BaseButton variant="secondary" size="sm" @click="leave(column)">{{ t('common.cancel') }}</BaseButton>
              <BaseButton type="submit" size="sm" :loading="rename.isPending.value">{{ t('projects.save') }}</BaseButton>
            </div>
          </form>
          <template v-else>
            <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1">
              <div class="flex min-w-0 flex-1 basis-40 flex-col items-start gap-1">
                <span class="max-w-full text-base font-medium break-words text-content">{{ column.name }}</span>
                <BaseStatus :variant="statusVariant(column.status)" :label="t(`status.${column.status}`)" />
              </div>
              <div class="flex shrink-0">
                <BaseIconButton data-do="up" :icon="ArrowUp" :disabled="index === 0 || busy" :aria-label="t('board.up', { name: column.name })" @click="shift(column, -1)" />
                <BaseIconButton data-do="down" :icon="ArrowDown" :disabled="index === columns.length - 1 || busy" :aria-label="t('board.down', { name: column.name })" @click="shift(column, 1)" />
                <BaseIconButton data-do="rename" :icon="Pencil" :disabled="busy" :aria-label="t('board.renameOf', { name: column.name })" @click="edit(column, 'rename')" />
                <BaseIconButton v-if="heirs(column).length > 0" data-do="delete" :icon="Trash2" :disabled="busy" :aria-label="t('board.deleteOf', { name: column.name })" @click="edit(column, 'delete')" />
              </div>
            </div>
            <div v-if="isEditing(column, 'delete')" data-edit class="flex flex-col gap-3 rounded-md bg-surface-muted p-3">
              <p class="text-sm text-content">{{ heirs(column).length > 1 ? t('board.deleteChoose', { name: column.name }) : t('board.deleteInto', { name: column.name, target: heirs(column)[0]!.name }) }}</p>
              <BaseSelect v-if="heirs(column).length > 1" v-model="target" :label="t('board.fieldTarget')" :options="heirs(column).map(({ id, name }) => ({ value: id, label: name }))" />
              <div class="flex justify-end gap-2">
                <BaseButton data-do="cancel" variant="secondary" size="sm" @click="leave(column)">{{ t('common.cancel') }}</BaseButton>
                <BaseButton variant="danger" size="sm" :loading="remove.isPending.value" @click="confirmDelete(column)">{{ t('board.deleteConfirm') }}</BaseButton>
              </div>
            </div>
          </template>
        </li>
      </ol>

      <p v-if="columns.length >= MAX_COLUMNS" class="text-sm text-content-muted">{{ t('board.full', { count: MAX_COLUMNS }) }}</p>
      <form v-else class="flex flex-col gap-3" novalidate @submit.prevent="add">
        <h3 class="text-base font-semibold text-content">{{ t('board.addTitle') }}</h3>
        <div class="grid gap-3 sm:grid-cols-[1fr_12rem] sm:items-start">
          <BaseInput v-model="newName" :label="t('board.fieldName')" :placeholder="t('board.namePlaceholder')" :error="addError" required autocomplete="off" />
          <BaseSelect :model-value="newStatus" :label="t('board.fieldStatus')" :options="statusOptions" @update:model-value="newStatus = $event as TaskStatus" />
        </div>
        <p class="text-sm text-content-muted">{{ t('board.addHint') }}</p>
        <div class="flex justify-end gap-2">
          <BaseButton variant="secondary" @click="open = false">{{ t('projects.done') }}</BaseButton>
          <BaseButton type="submit" :loading="create.isPending.value">{{ t('board.add') }}</BaseButton>
        </div>
      </form>
    </div>
  </BaseDialog>
</template>
