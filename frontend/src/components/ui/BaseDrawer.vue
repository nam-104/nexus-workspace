<script setup lang="ts">
import { X } from 'lucide-vue-next'
import { DialogClose, DialogContent, DialogDescription, DialogOverlay, DialogPortal, DialogRoot, DialogTitle } from 'reka-ui'
import BaseIconButton from '@/components/ui/BaseIconButton.vue'

export type DrawerSide = 'left' | 'right'

// A panel from the edge of the screen: the right for detail, quick edit and filters; the left for the mobile menu.
withDefaults(
  defineProps<{
    open: boolean
    title: string
    description?: string
    closeLabel: string
    side?: DrawerSide
  }>(),
  { side: 'right' },
)

const emit = defineEmits<{ 'update:open': [open: boolean] }>()

const sides: Record<DrawerSide, string> = {
  left: 'left-0 border-r',
  right: 'right-0 border-l',
}
</script>

<template>
  <DialogRoot :open="open" @update:open="emit('update:open', $event)">
    <DialogPortal>
      <DialogOverlay class="fixed inset-0 z-50 bg-overlay" />
      <DialogContent
        class="fixed top-0 bottom-0 z-50 flex w-[min(24rem,100%)] flex-col border-line bg-surface-raised text-content shadow-lg"
        :class="sides[side]"
        :data-side="side"
        v-bind="description ? {} : { 'aria-describedby': undefined }"
      >
        <header class="flex items-start justify-between gap-4 border-b border-line px-5 py-4">
          <div class="flex flex-col gap-1">
            <DialogTitle class="text-xl font-semibold">{{ title }}</DialogTitle>
            <DialogDescription v-if="description" class="text-sm text-content-muted">{{ description }}</DialogDescription>
          </div>
          <DialogClose as-child>
            <BaseIconButton :icon="X" :aria-label="closeLabel" size="sm" :tooltip="false" />
          </DialogClose>
        </header>
        <div class="flex-1 overflow-y-auto px-5 py-4">
          <slot />
        </div>
        <footer v-if="$slots.footer" class="flex flex-wrap justify-end gap-2 border-t border-line px-5 py-4">
          <slot name="footer" />
        </footer>
      </DialogContent>
    </DialogPortal>
  </DialogRoot>
</template>
