<script setup lang="ts">
import { computed } from 'vue'
import { ChevronRight, Ellipsis, FolderInput, FolderPlus, Pencil, Trash2 } from 'lucide-vue-next'
import { TreeItem, TreeRoot } from 'reka-ui'
import { useI18n } from 'vue-i18n'
import BaseBadge from '@/components/ui/BaseBadge.vue'
import BaseDropdown, { type DropdownItem } from '@/components/ui/BaseDropdown.vue'
import BaseIconButton from '@/components/ui/BaseIconButton.vue'
import type { DepartmentNode } from '@/modules/organization/types'

// The departments as a tree that opens and closes. Arrow keys move, open and close (Right opens, Left closes or goes up,
// Home and End jump), as the WAI-ARIA tree pattern asks. A row has one button, a menu of what the person may do to it, so a
// long tree is not a long run of Tab stops and a narrow screen keeps room for the name. Which actions are in the menu is
// decided by the page (an action the person may not do is left out, not locked), and the server checks them again.
const expanded = defineModel<string[]>('expanded', { required: true })
const props = defineProps<{
  nodes: DepartmentNode[]
  label: string
  canCreate: boolean
  canUpdate: boolean
  canDelete: boolean
}>()
const emit = defineEmits<{
  addChild: [node: DepartmentNode]
  edit: [node: DepartmentNode]
  move: [node: DepartmentNode]
  remove: [node: DepartmentNode]
}>()

const { t } = useI18n()
const children = (node: DepartmentNode) => (node.children.length > 0 ? node.children : undefined)

// Past this many levels a department stops moving right: the depth stays in aria-level, and the name keeps its room on a phone.
const MAX_INDENT_LEVELS = 5
const indent = (level: number) => `${Math.min(level - 1, MAX_INDENT_LEVELS) * 1.25}rem`

const items = computed<DropdownItem[]>(() => [
  ...(props.canCreate ? [{ value: 'addChild', label: t('organization.addChildAction'), icon: FolderPlus }] : []),
  ...(props.canUpdate ? [{ value: 'edit', label: t('organization.editAction'), icon: Pencil }, { value: 'move', label: t('organization.moveAction'), icon: FolderInput }] : []),
  ...(props.canDelete ? [{ value: 'remove', label: t('organization.deleteAction'), icon: Trash2, danger: true }] : []),
])

function choose(node: DepartmentNode, action: string): void {
  if (action === 'addChild') emit('addChild', node)
  else if (action === 'edit') emit('edit', node)
  else if (action === 'move') emit('move', node)
  else if (action === 'remove') emit('remove', node)
}
</script>

<template>
  <TreeRoot
    v-slot="{ flattenItems }"
    v-model:expanded="expanded"
    :items="nodes"
    :get-key="(node: DepartmentNode) => node.id"
    :get-children="children"
    :aria-label="label"
    class="divide-y divide-line rounded-lg border border-line bg-surface"
  >
    <TreeItem
      v-for="item in flattenItems"
      :key="item._id"
      v-slot="{ isExpanded }"
      v-bind="item.bind"
      class="focus-ring flex items-center gap-2 py-1.5 pr-2 data-[highlighted]:bg-surface-muted"
      :style="{ paddingLeft: `calc(0.5rem + ${indent(item.level)})` }"
    >
      <span class="flex size-6 shrink-0 items-center justify-center" aria-hidden="true">
        <ChevronRight v-if="item.hasChildren" class="size-4 text-content-muted transition-transform" :class="isExpanded ? 'rotate-90' : ''" />
      </span>
      <span class="flex min-w-0 flex-1 flex-wrap items-center gap-x-3 gap-y-1">
        <span class="min-w-0 font-medium break-words text-content">{{ item.value.name }}</span>
        <BaseBadge variant="neutral">{{ item.value.code }}</BaseBadge>
      </span>
      <BaseDropdown v-if="items.length > 0" :items="items" @select="choose(item.value, $event)">
        <BaseIconButton :icon="Ellipsis" :aria-label="t('organization.actionsOf', { name: item.value.name })" @click.stop />
      </BaseDropdown>
    </TreeItem>
  </TreeRoot>
</template>
