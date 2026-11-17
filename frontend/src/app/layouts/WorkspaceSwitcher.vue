<script setup lang="ts">
import { computed } from 'vue'
import { Building2, ChevronsUpDown } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import BaseDropdown from '@/components/ui/BaseDropdown.vue'
import type { Workspace } from '@/types/auth'

// The workspace the person is in, and a menu to move to another. With only one workspace there is nothing to choose,
// so the name is shown as plain text.
const props = defineProps<{
  workspaces: Workspace[]
  currentId: string | null
}>()

const emit = defineEmits<{ select: [id: string] }>()

const { t } = useI18n()
const current = computed(() => props.workspaces.find((workspace) => workspace.id === props.currentId) ?? null)
const items = computed(() => props.workspaces.map((workspace) => ({ value: workspace.id, label: workspace.name, icon: Building2, disabled: workspace.id === props.currentId })))
</script>

<template>
  <div v-if="current !== null" class="min-w-0">
    <div v-if="workspaces.length < 2" class="flex h-9 items-center gap-2 px-2 text-base font-medium text-content">
      <Building2 class="size-4 shrink-0 text-content-muted" aria-hidden="true" />
      <span class="sr-only">{{ t('shell.workspace') }}: </span>
      <span class="max-w-40 truncate">{{ current.name }}</span>
    </div>
    <BaseDropdown v-else :items="items" align="start" @select="(id: string) => emit('select', id)">
      <button
        type="button"
        class="focus-ring flex h-9 max-w-full items-center gap-2 rounded-md border border-line-strong bg-surface-raised px-2 text-base font-medium text-content hover:bg-surface-muted"
      >
        <Building2 class="size-4 shrink-0 text-content-muted" aria-hidden="true" />
        <span class="sr-only">{{ t('shell.workspace') }}: </span>
        <span class="max-w-28 truncate sm:max-w-48">{{ current.name }}</span>
        <ChevronsUpDown class="size-4 shrink-0 text-content-muted" aria-hidden="true" />
      </button>
    </BaseDropdown>
  </div>
</template>
