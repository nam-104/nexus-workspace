<script setup lang="ts">
import { X } from 'lucide-vue-next'
import { DialogClose, DialogContent, DialogDescription, DialogOverlay, DialogPortal, DialogRoot, DialogTitle } from 'reka-ui'
import BaseIconButton from '@/components/ui/BaseIconButton.vue'

export type DialogSize = 'sm' | 'md' | 'lg'

// A modal for quick create or edit. Focus is trapped inside, Escape closes it, and focus returns to what opened it.
// Destructive confirmation is ConfirmDialog, not this. `dismissible` false is for a dialog that holds something that cannot
// be shown again (a new token): Escape, a click outside and the close button are all off, the content closes it itself.
withDefaults(
  defineProps<{
    open: boolean
    title: string
    description?: string
    closeLabel: string
    size?: DialogSize
    closeOnOverlay?: boolean
    dismissible?: boolean
  }>(),
  { size: 'md', closeOnOverlay: true, dismissible: true },
)

const emit = defineEmits<{ 'update:open': [open: boolean] }>()

const sizes: Record<DialogSize, string> = { sm: 'max-w-sm', md: 'max-w-lg', lg: 'max-w-2xl' }
</script>

<template>
  <DialogRoot :open="open" @update:open="emit('update:open', $event)">
    <DialogPortal>
      <DialogOverlay class="fixed inset-0 z-50 bg-overlay" />
      <DialogContent
        class="fixed top-1/2 left-1/2 z-50 flex max-h-[calc(100dvh-2rem)] w-[calc(100%-2rem)] -translate-x-1/2 -translate-y-1/2 flex-col rounded-xl border border-line bg-surface-raised text-content shadow-lg"
        :class="sizes[size]"
        v-bind="description ? {} : { 'aria-describedby': undefined }"
        @interact-outside="(event) => (!closeOnOverlay || !dismissible) && event.preventDefault()"
        @escape-key-down="(event) => !dismissible && event.preventDefault()"
      >
        <header class="flex items-start justify-between gap-4 border-b border-line px-5 py-4">
          <div class="flex flex-col gap-1">
            <DialogTitle class="text-xl font-semibold">{{ title }}</DialogTitle>
            <DialogDescription v-if="description" class="text-sm text-content-muted">{{ description }}</DialogDescription>
          </div>
          <DialogClose v-if="dismissible" as-child>
            <BaseIconButton :icon="X" :aria-label="closeLabel" size="sm" :tooltip="false" />
          </DialogClose>
        </header>
        <div class="overflow-y-auto px-5 py-4">
          <slot />
        </div>
        <footer v-if="$slots.footer" class="flex flex-wrap justify-end gap-2 border-t border-line px-5 py-4">
          <slot name="footer" />
        </footer>
      </DialogContent>
    </DialogPortal>
  </DialogRoot>
</template>
