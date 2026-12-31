<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import { ChartLine, CirclePlay, Ellipsis, IterationCw, ListTodo, Pencil, Plus, Trash2, TriangleAlert } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import BaseStatus from '@/components/data-display/BaseStatus.vue'
import EmptyState from '@/components/data-display/EmptyState.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseDropdown from '@/components/ui/BaseDropdown.vue'
import BaseIconButton from '@/components/ui/BaseIconButton.vue'
import BaseSkeleton from '@/components/ui/BaseSkeleton.vue'
import { confirm } from '@/composables/useConfirm'
import { usePermission } from '@/composables/usePermission'
import { useToast } from '@/composables/useToast'
import SprintBurndown from '@/modules/projects/components/sprints/SprintBurndown.vue'
import SprintCompleteDialog from '@/modules/projects/components/sprints/SprintCompleteDialog.vue'
import SprintFormDialog from '@/modules/projects/components/sprints/SprintFormDialog.vue'
import { useSprintOptions } from '@/modules/projects/composables/useProjectParts'
import { useSprintMutations } from '@/modules/projects/composables/useSprints'
import { sprintErrorMessage } from '@/modules/projects/projectErrors'
import { daysBetween, today } from '@/modules/projects/sprintDays'
import type { Project, Sprint } from '@/modules/projects/types'
import { isApiError, type ApiError } from '@/services/http'
import { statusVariant } from '@/types/status'
import { formatDate, formatDay } from '@/utils/formatDate'

// The sprints of a project: the running one with its burndown, the ones to come, and the completed ones, latest first.
// Changing them is changing the project (abilities.update), so an archived project only shows them.
const props = defineProps<{ project: Project }>()

const { t } = useI18n()
const toast = useToast()
const permission = usePermission()
const { sprints, names, query } = useSprintOptions(() => props.project.id)
const { start, remove, refreshAll } = useSprintMutations(() => props.project.id)
const busy = computed(() => start.isPending.value || remove.isPending.value)
const canChange = computed(() => props.project.abilities.update)
const seesTasks = computed(() => permission.can('task.view'))

const COMPLETED_SHOWN = 10
const shown = ref(COMPLETED_SHOWN)
const active = computed(() => sprints.value.find(({ status }) => status === 'ACTIVE'))
const completed = computed(() => sprints.value.filter(({ status }) => status === 'COMPLETED').sort((a, b) => b.start_date.localeCompare(a.start_date)))
const groups = computed(() =>
  [
    { key: 'active', title: t('sprints.activeTitle'), list: active.value === undefined ? [] : [active.value] },
    { key: 'planned', title: t('sprints.plannedTitle'), list: sprints.value.filter(({ status }) => status === 'PLANNED').sort((a, b) => a.start_date.localeCompare(b.start_date)) },
    { key: 'completed', title: t('sprints.completedTitle'), list: completed.value.slice(0, shown.value) },
  ].filter(({ key, list }) => list.length > 0 || key === 'active'),
)

// Where the running sprint is among its days; it may start early and go on past the last one.
function progress({ start_date: first, end_date: last }: Sprint): string {
  const now = today()
  if (now < first) return t('sprints.startsIn', { count: daysBetween(now, first) })
  if (now > last) return t('sprints.overdue', { count: daysBetween(last, now) })
  return t('sprints.dayOf', { day: daysBetween(first, now) + 1, count: daysBetween(first, last) + 1 })
}

const opened = ref<ReadonlySet<string>>(new Set())
const toggle = (id: string): void => void (opened.value = opened.value.has(id) ? new Set([...opened.value].filter((other) => other !== id)) : new Set([...opened.value, id]))

const root = ref<HTMLElement | null>(null)
// What had the focus went away with the sprint.
async function takeFocus(): Promise<void> {
  await nextTick()
  root.value?.focus()
}

// Refused for the state it is in now, which someone else changed: say so and show that state.
async function refused(error: ApiError, sprint: Sprint | null): Promise<void> {
  if (error.status === 404 && sprint !== null) toast.info(t('sprints.gone', { name: sprint.name }))
  else {
    const message = sprintErrorMessage(error, names.value, t)
    // 401, a plain 403, 429, server trouble and a lost network were already announced by the shared hooks.
    if (message === null && error.status !== 404) return
    if (message !== null) toast.error(message)
  }
  await refreshAll()
}

async function run(sprint: Sprint, action: () => Promise<unknown>, done: string): Promise<void> {
  try {
    await action()
    toast.success(done)
    await takeFocus()
  } catch (error) {
    if (!isApiError(error)) throw error
    await refused(error, sprint)
  }
}

async function askStart(sprint: Sprint): Promise<void> {
  const { id, name } = sprint
  if (!(await confirm({ title: t('sprints.startTitle', { name }), message: t('sprints.startMessage'), confirmLabel: t('sprints.startConfirm') }))) return
  await run(sprint, () => start.mutateAsync(id), t('sprints.started', { name }))
}

async function askRemove(sprint: Sprint): Promise<void> {
  const { id, name } = sprint
  if (!(await confirm({ title: t('sprints.deleteTitle', { name }), message: t('sprints.deleteMessage'), confirmLabel: t('sprints.deleteConfirm'), danger: true }))) return
  await run(sprint, () => remove.mutateAsync(id), t('sprints.deleted', { name }))
}

// The dialogs start from what they are given, so each opening is a new one.
const form = ref<{ sprint: Sprint | null; key: number } | null>(null)
const formOpen = ref(false)
const closing = ref<{ sprint: Sprint; key: number } | null>(null)
const closeOpen = ref(false)
let opening = 0

function edit(sprint: Sprint | null): void {
  form.value = { sprint, key: ++opening }
  formOpen.value = true
}

function askComplete(sprint: Sprint): void {
  closing.value = { sprint, key: ++opening }
  closeOpen.value = true
}

function finished({ name }: Sprint): void {
  toast.success(t('sprints.completed', { name }))
  void takeFocus()
}

const actions = (sprint: Sprint) => [
  { value: 'edit', label: t('sprints.edit'), icon: Pencil },
  ...(sprint.status === 'PLANNED' ? [{ value: 'delete', label: t('sprints.delete'), icon: Trash2, danger: true }] : []),
]

function choose(sprint: Sprint, action: string): void {
  if (action === 'edit') edit(sprint)
  if (action === 'delete') void askRemove(sprint)
}
</script>

<template>
  <div ref="root" tabindex="-1" class="flex flex-col gap-6 outline-none">
    <div v-if="query.isPending.value" class="flex flex-col gap-3" role="status" aria-busy="true" :aria-label="t('table.loading')">
      <BaseSkeleton shape="block" height="20rem" />
      <BaseSkeleton v-for="n in 2" :key="n" shape="block" height="5rem" />
    </div>

    <EmptyState v-else-if="query.data.value === undefined" :title="t('table.errorTitle')" :description="t('sprints.loadFailed')" :icon="TriangleAlert">
      <template #action><BaseButton variant="secondary" @click="query.refetch()">{{ t('table.retry') }}</BaseButton></template>
    </EmptyState>

    <EmptyState v-else-if="sprints.length === 0" :title="t('sprints.emptyTitle')" :description="canChange ? t('sprints.emptyCreate') : t('sprints.emptyDescription')" :icon="IterationCw">
      <template v-if="canChange" #action>
        <BaseButton @click="edit(null)"><Plus class="size-4" aria-hidden="true" />{{ t('sprints.create') }}</BaseButton>
      </template>
    </EmptyState>

    <template v-else>
      <section v-for="group in groups" :key="group.key" :data-group="group.key" class="flex flex-col gap-3" :aria-labelledby="`sprints-${group.key}`">
        <div class="flex min-h-9 flex-wrap items-center justify-between gap-3">
          <h2 :id="`sprints-${group.key}`" class="text-lg font-semibold text-content">{{ group.title }}</h2>
          <BaseButton v-if="group.key === 'active' && canChange" @click="edit(null)"><Plus class="size-4" aria-hidden="true" />{{ t('sprints.create') }}</BaseButton>
        </div>
        <p v-if="group.key === 'active' && active === undefined" class="text-base text-content-muted">{{ t('sprints.noneRunning') }}</p>
        <p v-if="group.key === 'planned' && canChange && active !== undefined" id="sprints-blocked" class="text-sm text-content-muted">{{ t('sprints.startBlocked') }}</p>

        <ul v-if="group.list.length > 0" class="flex flex-col divide-y divide-line rounded-lg border border-line bg-surface-raised">
          <li v-for="sprint in group.list" :key="sprint.id" :data-sprint="sprint.id" class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-3">
              <div class="flex min-w-0 flex-1 basis-60 flex-col gap-1">
                <div class="flex flex-wrap items-center gap-2">
                  <h3 class="min-w-0 text-base font-semibold break-words text-content">{{ sprint.name }}</h3>
                  <BaseStatus :variant="statusVariant(sprint.status)" :label="t(`tasks.sprintStatus.${sprint.status}`)" />
                </div>
                <p class="flex flex-wrap gap-x-4 text-sm text-content-muted">
                  <span>{{ t('sprints.days', { start: formatDay(sprint.start_date), end: formatDay(sprint.end_date) }) }}</span>
                  <span v-if="sprint.status === 'ACTIVE'">{{ progress(sprint) }}</span>
                  <span v-if="sprint.completed_at !== null">{{ t('sprints.completedOn', { day: formatDate(sprint.completed_at) }) }}</span>
                </p>
                <p v-if="sprint.goal" class="max-w-prose text-base break-words whitespace-pre-line text-content">{{ sprint.goal }}</p>
              </div>
              <div class="flex flex-wrap items-center gap-2">
                <RouterLink
                  v-if="seesTasks"
                  :to="{ query: { 'filter[sprint_id]': sprint.id } }"
                  :aria-label="t('sprints.seeTasksOf', { name: sprint.name })"
                  class="focus-ring inline-flex h-8 items-center gap-1.5 rounded-md px-2 text-sm font-medium text-primary hover:underline"
                >
                  <ListTodo class="size-4" aria-hidden="true" />{{ t('sprints.seeTasks') }}
                </RouterLink>
                <BaseButton
                  v-if="sprint.status === 'COMPLETED'"
                  variant="secondary"
                  size="sm"
                  :aria-expanded="opened.has(sprint.id)"
                  :aria-label="t(opened.has(sprint.id) ? 'sprints.burndown.hideOf' : 'sprints.burndown.showOf', { name: sprint.name })"
                  @click="toggle(sprint.id)"
                >
                  <ChartLine class="size-4" aria-hidden="true" />{{ t(opened.has(sprint.id) ? 'sprints.burndown.hide' : 'sprints.burndown.show') }}
                </BaseButton>
                <template v-if="canChange && sprint.status !== 'COMPLETED'">
                  <BaseButton v-if="sprint.status === 'ACTIVE'" variant="secondary" size="sm" @click="askComplete(sprint)">{{ t('sprints.complete') }}</BaseButton>
                  <BaseButton
                    v-else
                    variant="secondary"
                    size="sm"
                    :disabled="busy || active !== undefined"
                    :aria-label="t('sprints.startOf', { name: sprint.name })"
                    :aria-describedby="active === undefined ? undefined : 'sprints-blocked'"
                    @click="askStart(sprint)"
                  >
                    <CirclePlay class="size-4" aria-hidden="true" />{{ t('sprints.start') }}
                  </BaseButton>
                  <BaseDropdown :items="actions(sprint)" @select="choose(sprint, $event)">
                    <BaseIconButton :icon="Ellipsis" size="sm" :disabled="busy" :aria-label="t('sprints.moreOf', { name: sprint.name })" />
                  </BaseDropdown>
                </template>
              </div>
            </div>
            <SprintBurndown v-if="sprint.status === 'ACTIVE' || (sprint.status === 'COMPLETED' && opened.has(sprint.id))" :sprint="sprint" />
          </li>
        </ul>
        <BaseButton v-if="group.key === 'completed' && completed.length > shown" class="self-start" variant="secondary" size="sm" @click="shown += COMPLETED_SHOWN">{{ t('sprints.showMore', { count: completed.length - shown }) }}</BaseButton>
      </section>
    </template>

    <SprintFormDialog
      v-if="form"
      :key="`form-${form.key}`"
      v-model:open="formOpen"
      :project-id="project.id"
      :sprint="form.sprint"
      @saved="toast.success(t(form.sprint === null ? 'sprints.created' : 'sprints.saved', { name: $event.name }))"
      @refused="refused($event, form.sprint)"
    />
    <SprintCompleteDialog v-if="closing" :key="`close-${closing.key}`" v-model:open="closeOpen" :sprint="closing.sprint" @completed="finished(closing.sprint)" @refused="refused($event, closing.sprint)" />
  </div>
</template>
