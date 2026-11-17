<script setup lang="ts">
import { toRef, type Component } from 'vue'
import { useLink } from 'vue-router'

// One link of the sidebar. A single <a> as its root, so a tooltip can wrap it. When the sidebar is collapsed only the
// icon shows, and the label stays as the accessible name.
const props = defineProps<{
  to: string
  label: string
  icon: Component
  active: boolean
  collapsed: boolean
  nested?: boolean
}>()

const { href, navigate } = useLink({ to: toRef(props, 'to') })
</script>

<template>
  <a
    :href="href"
    :aria-current="active ? 'page' : undefined"
    :aria-label="collapsed ? label : undefined"
    class="focus-ring flex h-10 items-center gap-3 rounded-md px-3 text-base font-medium"
    :class="[active ? 'bg-info-soft text-info-ink' : 'text-content hover:bg-surface-muted', collapsed ? 'justify-center px-0' : '', nested ? 'pl-10' : '']"
    @click="navigate"
  >
    <component :is="icon" class="size-5 shrink-0" aria-hidden="true" />
    <span v-if="!collapsed" class="truncate">{{ label }}</span>
  </a>
</template>
