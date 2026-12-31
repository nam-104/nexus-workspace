<script setup lang="ts">
import { computed, ref } from 'vue'
import { ArrowRightLeft, Ellipsis, GripVertical, IterationCw } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import BaseBadge from '@/components/ui/BaseBadge.vue'
import BaseDropdown from '@/components/ui/BaseDropdown.vue'
import BaseIconButton from '@/components/ui/BaseIconButton.vue'
import { useDragCard } from '@/modules/projects/components/board/useBoardDrag'
import { PRIORITY_VARIANT } from '@/modules/projects/taskLook'
import type { BoardTask } from '@/modules/projects/types'
import { formatDay } from '@/utils/formatDate'

// A card of the board. The whole card is dragged by a mouse or a finger; its grip is for the keyboard and for assistive
// technology: a press lifts the card, the arrows move it, another press puts it down.
const props = defineProps<{ task: BoardTask; index: number; columnId: string; movable: boolean; lifted: boolean; hintId: string }>()
const emit = defineEmits<{ grip: []; key: [event: KeyboardEvent]; blur: []; place: [kind: 'column' | 'sprint'] }>()

const { t } = useI18n()
const element = ref<HTMLElement | null>(null)
useDragCard({ id: () => props.task.id, index: () => props.index, column: () => props.columnId, fixed: () => !props.movable, element })

const actions = computed(() => [
  { value: 'column', label: t('tasks.moveToColumn'), icon: ArrowRightLeft },
  { value: 'sprint', label: t('tasks.changeSprint'), icon: IterationCw },
])

// A press with the keyboard or by a screen reader comes as a click without a pointer; a mouse drags instead.
function onGrip(event: MouseEvent): void {
  if (event.detail === 0) emit('grip')
}
</script>

<template>
  <li
    ref="element"
    class="board-card flex flex-col gap-2 rounded-lg border bg-surface-raised p-3 text-sm text-content"
    :class="[lifted ? 'border-primary shadow-lg' : 'border-line shadow-sm', movable ? 'cursor-grab select-none' : '']"
    :data-card="task.id"
  >
    <div class="flex min-h-8 items-center justify-between gap-2">
      <span class="font-medium break-all text-content-muted">{{ task.code }}</span>
      <div v-if="movable" class="-my-1 -mr-2 flex shrink-0">
        <BaseIconButton :icon="GripVertical" size="sm" :tooltip="false" :aria-label="t('board.grip', { code: task.code })" :aria-pressed="lifted" :aria-describedby="hintId" :data-grip="task.id" @click="onGrip" @keydown="emit('key', $event)" @blur="emit('blur')" />
        <div data-no-drag>
          <BaseDropdown :items="actions" @select="emit('place', $event === 'column' ? 'column' : 'sprint')">
            <BaseIconButton :icon="Ellipsis" size="sm" :aria-label="t('tasks.actionsOf', { code: task.code })" />
          </BaseDropdown>
        </div>
      </div>
    </div>
    <p class="text-base break-words">{{ task.title }}</p>
    <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5 text-content-muted">
      <BaseBadge :variant="PRIORITY_VARIANT[task.priority]"><span class="sr-only">{{ t('tasks.colPriority') }}: </span>{{ t(`tasks.priority.${task.priority}`) }}</BaseBadge>
      <span v-if="task.due_date !== null">{{ t('board.due', { day: formatDay(task.due_date) }) }}</span>
    </div>
    <p class="break-words text-content-muted"><span class="sr-only">{{ t('tasks.colAssignee') }}: </span>{{ task.assignee_id === null ? t('tasks.unassigned') : (task.assignee_name ?? t('projects.unknownPerson')) }}</p>
  </li>
</template>

<style scoped>
.board-card {
  /* A finger resting on a card lifts it, and must not open the menu of the browser. */
  -webkit-touch-callout: none;
}

/* The copy the drag library leaves where the card would land. */
.board-card[data-dnd-placeholder] {
  visibility: visible;
  opacity: 1;
  border: 2px dashed var(--primary);
  background: var(--info-soft);
  box-shadow: none;
}

.board-card[data-dnd-placeholder] > * {
  visibility: hidden;
}

.board-card[data-dnd-dragging] {
  margin: 0;
  border-color: var(--primary);
  box-shadow: var(--elevation-lg);
}
</style>
