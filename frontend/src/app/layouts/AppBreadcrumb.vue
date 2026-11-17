<script setup lang="ts">
import { ChevronRight } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'

export interface BreadcrumbItem {
  label: string
  to?: string
}

// Where the page sits: the parents are links, the last item is the page itself.
defineProps<{ items: BreadcrumbItem[] }>()

const { t } = useI18n()
</script>

<template>
  <nav :aria-label="t('shell.breadcrumb')">
    <ol class="flex flex-wrap items-center gap-1 text-sm text-content-muted">
      <li v-for="(item, index) in items" :key="index" class="flex items-center gap-1">
        <ChevronRight v-if="index > 0" class="size-4 shrink-0" aria-hidden="true" />
        <RouterLink v-if="item.to !== undefined && index < items.length - 1" :to="item.to" class="focus-ring rounded-sm hover:text-content hover:underline">
          {{ item.label }}
        </RouterLink>
        <span v-else :aria-current="index === items.length - 1 ? 'page' : undefined" :class="index === items.length - 1 ? 'text-content' : ''">{{ item.label }}</span>
      </li>
    </ol>
  </nav>
</template>
