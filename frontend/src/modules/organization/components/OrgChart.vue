<script setup lang="ts">
import OrgChartNode from '@/modules/organization/components/OrgChartNode.vue'
import type { DepartmentNode } from '@/modules/organization/types'

// The organisation chart: the departments as boxes, each under its parent. A very deep or wide chart scrolls inside its own
// frame (reachable with the keyboard) instead of making the page scroll sideways.
const collapsed = defineModel<string[]>('collapsed', { required: true })
defineProps<{ nodes: DepartmentNode[]; label: string }>()

function toggle(id: string): void {
  collapsed.value = collapsed.value.includes(id) ? collapsed.value.filter((item) => item !== id) : [...collapsed.value, id]
}
</script>

<template>
  <div class="focus-ring overflow-x-auto rounded-lg border border-line bg-surface p-4" role="region" :aria-label="label" tabindex="0">
    <ul class="flex min-w-max flex-col gap-2">
      <OrgChartNode v-for="node in nodes" :key="node.id" :node="node" :collapsed="collapsed" @toggle="toggle" />
    </ul>
  </div>
</template>
