<script setup lang="ts">
import { computed, nextTick, ref, useId } from 'vue'
import { Columns3Cog, TriangleAlert } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import EmptyState from '@/components/data-display/EmptyState.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseSkeleton from '@/components/ui/BaseSkeleton.vue'
import { usePermission } from '@/composables/usePermission'
import { useToast } from '@/composables/useToast'
import { arrange, findCard, orderOf, overCard, overColumn, placeOf, step, type BoardOrder, type CardPlace, type Direction } from '@/modules/projects/boardOrder'
import BoardCard from '@/modules/projects/components/board/BoardCard.vue'
import BoardColumn from '@/modules/projects/components/board/BoardColumn.vue'
import BoardColumnsDialog from '@/modules/projects/components/board/BoardColumnsDialog.vue'
import BoardDragArea from '@/modules/projects/components/board/BoardDragArea.vue'
import TaskFilterBar from '@/modules/projects/components/TaskFilterBar.vue'
import TaskPlaceDialog from '@/modules/projects/components/TaskPlaceDialog.vue'
import { useBoard } from '@/modules/projects/composables/useBoard'
import { usePeopleOptions, useSprintOptions } from '@/modules/projects/composables/useProjectParts'
import { useBoardFilters } from '@/modules/projects/composables/useTaskFilters'
import { taskErrorMessage } from '@/modules/projects/projectErrors'
import type { Board, BoardTask, Project } from '@/modules/projects/types'
import { isApiError } from '@/services/http'

// The tasks of a project as a Kanban board. A card is moved by a mouse, a finger or the keyboard (see BoardCard), or from
// its menu. It stands in its new place at once and goes back when the server refuses.
const props = defineProps<{ project: Project }>()

const { t } = useI18n()
const toast = useToast()
const permission = usePermission()
const hintId = useId()

const { sprints, query: sprintQuery } = useSprintOptions(() => props.project.id)
const peopleQuery = usePeopleOptions(() => props.project.id)
// Which sprint the board opens on is only known with the sprints; without them it shows every task.
const ready = computed(() => !sprintQuery.isLoading.value)
const filters = useBoardFilters(sprints)
const { query, move, loadMore, loadingMore, failedMore } = useBoard(() => props.project.id, filters.boardParams, ready)

const board = computed(() => query.data.value ?? null)
const canMove = (task: BoardTask): boolean => task.abilities.update && !query.isPlaceholderData.value
const anyMovable = computed(() => board.value?.columns.some(({ tasks }) => tasks.some(canMove)) ?? false)
const isEmpty = computed(() => board.value?.columns.every(({ total }) => total === 0) ?? false)
const emptyWords = computed(() => {
  if (filters.narrowed.value) return t('tasks.emptyFilteredTitle')
  return permission.scopeOf('task.view') === 'OWN' ? t('tasks.emptyOwn') : t('board.empty')
})

// While a card is lifted the board stands still as it was then, whatever is read meanwhile; only `order` changes.
interface Lift {
  card: string
  by: 'pointer' | 'keyboard'
  board: Board
  from: CardPlace
  order: BoardOrder
}
const lift = ref<Lift | null>(null)
const shown = computed(() => (lift.value === null ? board.value : arrange(lift.value.board, lift.value.order)))
const said = ref('')

const codeOf = (card: string): string => findCard(lift.value?.board ?? board.value ?? undefined, card)?.code ?? ''
function whereNow({ card, order, board: { columns } }: Lift): { code: string; column: string; place: number; count: number } {
  const place = placeOf(order, card)!
  return { code: codeOf(card), column: columns[place.column]!.name, place: place.index + 1, count: order[place.column]!.cards.length }
}

function start(card: string, by: Lift['by']): void {
  if (board.value === null) return
  const order = orderOf(board.value)
  const from = placeOf(order, card)
  if (from === null) return
  lift.value = { card, by, board: board.value, from, order }
  if (by === 'keyboard') said.value = t('board.saidLifted', whereNow(lift.value))
}

function reorder(next: (order: BoardOrder) => BoardOrder): void {
  if (lift.value !== null) lift.value.order = next(lift.value.order)
}

function cancel(): void {
  if (lift.value === null) return
  said.value = t('board.saidCancelled', { code: codeOf(lift.value.card) })
  lift.value = null
}

async function drop(): Promise<void> {
  const done = lift.value
  if (done === null) return
  const place = placeOf(done.order, done.card)!
  const where = whereNow(done)
  said.value = t('board.saidDropped', where)
  if (place.column === done.from.column && place.index === done.from.index) {
    lift.value = null
    return
  }
  const { id, cards } = done.order[place.column]!
  try {
    await move(done.card, id, cards[place.index - 1] ?? null, () => {
      if (lift.value === done) lift.value = null
    })
  } catch (error) {
    if (!isApiError(error)) throw error
    said.value = t('board.saidRefused', { code: where.code })
    const message = taskErrorMessage(error, where.code, t)
    // What the shared hooks announced already (a lost network, server trouble) is not said twice.
    if (message !== null) toast.error(message)
  }
}

const grip = (card: string): HTMLElement | null => document.querySelector(`[data-grip="${card}"]`)

function onGrip(card: string): void {
  if (lift.value === null) start(card, 'keyboard')
  else void drop()
  void nextTick(() => grip(card)?.focus())
}

const ARROWS: Record<string, Direction> = { ArrowUp: 'up', ArrowDown: 'down', ArrowLeft: 'left', ArrowRight: 'right' }

async function onKey(event: KeyboardEvent): Promise<void> {
  if (lift.value?.by !== 'keyboard') return
  const { card } = lift.value
  const direction = ARROWS[event.key]
  if (event.key === 'Escape') cancel()
  else if (direction !== undefined) {
    reorder((order) => step(order, card, direction))
    said.value = t('board.saidMoved', whereNow(lift.value))
  } else return
  event.preventDefault()
  event.stopPropagation()
  // In another column the card is drawn anew: the focus follows it.
  await nextTick()
  grip(card)?.focus()
  grip(card)?.closest('[data-card]')?.scrollIntoView({ block: 'nearest', inline: 'nearest' })
}

// Leaving the card while it is lifted gives the move up. The focus also goes for a moment when the card is drawn anew.
function onBlur(card: string): void {
  setTimeout(() => {
    if (lift.value?.by === 'keyboard' && lift.value.card === card && document.activeElement !== grip(card)) cancel()
  })
}

const placing = ref<{ task: BoardTask; kind: 'column' | 'sprint' } | null>(null)
const placeOpen = ref(false)
function startPlacing(task: BoardTask, kind: 'column' | 'sprint'): void {
  placing.value = { task, kind }
  placeOpen.value = true
}

const managing = ref(false)
</script>

<template>
  <div class="flex flex-col gap-4">
    <div class="flex flex-wrap items-end justify-between gap-3">
      <TaskFilterBar class="w-full sm:w-auto" :filters="filters" :sprints="sprintQuery.data.value" :people="peopleQuery.data.value" />
      <BaseButton v-if="project.abilities.update" variant="secondary" @click="managing = true">
        <Columns3Cog class="size-4" aria-hidden="true" />
        {{ t('board.manage') }}
      </BaseButton>
    </div>

    <EmptyState v-if="query.isError.value && shown === null" :title="t('board.loadFailed')" :icon="TriangleAlert">
      <template #action><BaseButton variant="secondary" @click="query.refetch()">{{ t('table.retry') }}</BaseButton></template>
    </EmptyState>

    <div v-else-if="shown === null" class="flex gap-3 overflow-hidden" role="status" aria-busy="true" :aria-label="t('table.loading')">
      <BaseSkeleton v-for="n in 5" :key="n" class="shrink-0" shape="block" width="18rem" height="24rem" />
    </div>

    <template v-else>
      <p v-if="isEmpty" class="text-base text-content-muted">{{ emptyWords }}</p>
      <BoardDragArea
        @lift="start($event, 'pointer')"
        @over-card="(card, target, below) => reorder((order) => overCard(order, card, target, below))"
        @over-column="(card, column) => reorder((order) => overColumn(order, card, column))"
        @drop="drop"
        @cancel="cancel"
      >
        <div class="focus-ring relative flex gap-3 overflow-x-auto rounded-lg pb-3" role="region" tabindex="0" :aria-label="t('board.label')" :aria-busy="query.isPlaceholderData.value || undefined">
          <BoardColumn
            v-for="column in shown.columns"
            :key="column.id"
            :column="column"
            :can-drop="anyMovable"
            :loading-more="loadingMore.has(column.id)"
            :failed-more="failedMore.has(column.id)"
            :still="lift !== null"
            @more="loadMore(column.id)"
          >
            <BoardCard
              v-for="(task, index) in column.tasks"
              :key="task.id"
              :task="task"
              :index="index"
              :column-id="column.id"
              :movable="canMove(task)"
              :lifted="lift?.by === 'keyboard' && lift.card === task.id"
              :hint-id="hintId"
              @grip="onGrip(task.id)"
              @key="onKey"
              @blur="onBlur(task.id)"
              @place="startPlacing(task, $event)"
            />
          </BoardColumn>
        </div>
      </BoardDragArea>
      <p :id="hintId" class="sr-only">{{ t('board.gripHint') }}</p>
      <p class="sr-only" role="status">{{ said }}</p>
      <p v-if="lift?.by === 'keyboard'" class="fixed inset-x-4 bottom-4 z-40 mx-auto w-fit rounded-lg border border-line bg-surface-raised px-4 py-2 text-sm text-content shadow-lg" aria-hidden="true">{{ t('board.keysHint') }}</p>
    </template>

    <TaskPlaceDialog v-if="placing" :key="`${placing.kind}-${placing.task.id}-${placing.task.board_version}`" v-model:open="placeOpen" :task="placing.task" :kind="placing.kind" />
    <BoardColumnsDialog v-if="managing" v-model:open="managing" :project="project" />
  </div>
</template>
