<script setup lang="ts">
import { computed } from 'vue'
import { ChevronDown, ChevronRight } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import BaseBadge from '@/components/ui/BaseBadge.vue'
import BaseIconButton from '@/components/ui/BaseIconButton.vue'
import type { DepartmentNode } from '@/modules/organization/types'

// One box of the organisation chart and, below it, the boxes of its sub-departments joined to it by lines. A box with
// sub-departments has a button that closes or opens them. The chart only shows: nothing here changes a department.
const props = defineProps<{
  node: DepartmentNode
  collapsed: string[]
  // A box under another one is joined to the line of its parent; the top ones are not.
  joined?: boolean
}>()
const emit = defineEmits<{ toggle: [id: string] }>()

const { t } = useI18n()
const hasChildren = computed(() => props.node.children.length > 0)
const isCollapsed = computed(() => props.collapsed.includes(props.node.id))
</script>

<template>
  <li class="relative" :class="joined ? 'before:absolute before:top-[1.125rem] before:-left-6 before:w-6 before:border-t before:border-line-strong' : ''">
    <div class="flex w-fit max-w-full items-center gap-2 rounded-lg border border-line bg-surface-raised py-1 pr-3 pl-1">
      <BaseIconButton
        v-if="hasChildren"
        :icon="isCollapsed ? ChevronRight : ChevronDown"
        :aria-label="isCollapsed ? t('organization.expandBranch', { name: node.name }) : t('organization.collapseBranch', { name: node.name })"
        :aria-expanded="!isCollapsed"
        @click="emit('toggle', node.id)"
      />
      <span v-else class="size-9 shrink-0" aria-hidden="true" />
      <span class="min-w-0 font-medium break-words text-content">{{ node.name }}</span>
      <BaseBadge variant="neutral">{{ node.code }}</BaseBadge>
      <span v-if="hasChildren" class="text-sm whitespace-nowrap text-content-muted">{{ t('organization.childCount', { count: node.children.length }) }}</span>
    </div>
    <ul v-if="hasChildren && !isCollapsed" class="mt-2 ml-[1.125rem] flex flex-col gap-2 border-l border-line-strong pl-6">
      <OrgChartNode v-for="child in node.children" :key="child.id" :node="child" :collapsed="collapsed" joined @toggle="emit('toggle', $event)" />
    </ul>
  </li>
</template>
