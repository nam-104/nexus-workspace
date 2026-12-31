<script setup lang="ts">
import { DragDropProvider, type DragEndEvent, type DragOverEvent, type DragStartEvent } from '@dnd-kit/vue'
import { COLUMN, plugins, sensors } from '@/modules/projects/components/board/useBoardDrag'

// Turns what the drag library reports into what the board needs: which card was lifted, what it is over, and how it ended.
const emit = defineEmits<{
  lift: [card: string]
  overCard: [card: string, target: string, below: boolean]
  overColumn: [card: string, column: string]
  drop: []
  cancel: []
}>()

function onStart({ operation }: DragStartEvent): void {
  if (operation.source) emit('lift', String(operation.source.id))
}

function onOver({ operation: { source, target, shape } }: DragOverEvent): void {
  if (!source || !target || source.id === target.id) return
  if (target.type === COLUMN) emit('overColumn', String(source.id), String(target.id))
  else emit('overCard', String(source.id), String(target.id), shape !== null && target.shape !== undefined && shape.current.center.y > target.shape.center.y)
}

function onEnd({ canceled }: DragEndEvent): void {
  if (canceled) emit('cancel')
  else emit('drop')
}
</script>

<template>
  <DragDropProvider :sensors="sensors" :plugins="plugins" @drag-start="onStart" @drag-over="onOver" @drag-end="onEnd"><slot /></DragDropProvider>
</template>
