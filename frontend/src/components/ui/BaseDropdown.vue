<script setup lang="ts">
import type { Component } from 'vue'
import { DropdownMenuContent, DropdownMenuItem, DropdownMenuPortal, DropdownMenuRoot, DropdownMenuTrigger } from 'reka-ui'

export interface DropdownItem {
  value: string
  label: string
  icon?: Component
  danger?: boolean
  disabled?: boolean
}

// A menu of actions opened from the trigger in the default slot (a button that carries its own accessible name). It is not modal:
// a modal menu hides the rest of the page from assistive technology while the trigger, which is part of that page, keeps the focus
// (axe: aria-hidden-focus), and it leaves the page unlocked when a dialog is opened from one of its items.
defineProps<{
  items: DropdownItem[]
  align?: 'start' | 'center' | 'end'
}>()

const emit = defineEmits<{ select: [value: string] }>()
</script>

<template>
  <DropdownMenuRoot :modal="false">
    <DropdownMenuTrigger as-child>
      <slot />
    </DropdownMenuTrigger>
    <DropdownMenuPortal>
      <DropdownMenuContent
        :align="align ?? 'end'"
        :side-offset="4"
        class="z-50 min-w-40 rounded-lg border border-line bg-surface-raised p-1 text-content shadow-md"
      >
        <DropdownMenuItem
          v-for="item in items"
          :key="item.value"
          :disabled="item.disabled"
          class="focus-ring flex cursor-pointer items-center gap-2 rounded-md px-2 py-1.5 text-base outline-none data-[disabled]:cursor-not-allowed data-[disabled]:text-content-muted data-[highlighted]:bg-surface-muted"
          :class="item.danger ? 'text-danger-ink' : ''"
          @select="emit('select', item.value)"
        >
          <component :is="item.icon" v-if="item.icon" class="size-4 shrink-0" aria-hidden="true" />
          {{ item.label }}
        </DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenuPortal>
  </DropdownMenuRoot>
</template>
