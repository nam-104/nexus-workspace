<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute } from 'vue-router'
import AppBreadcrumb, { type BreadcrumbItem } from '@/app/layouts/AppBreadcrumb.vue'

// The top of a page: breadcrumb, title, description and the actions of the page (slot). Title and breadcrumb come from
// the route (meta.titleKey and meta.breadcrumb) unless the page passes its own, which a page with a name known only
// at run time (an employee) must.
const props = defineProps<{
  title?: string
  description?: string
  breadcrumb?: BreadcrumbItem[]
}>()

const { t } = useI18n()
const route = useRoute()

const heading = computed(() => props.title ?? (route.meta.titleKey ? t(route.meta.titleKey) : ''))

// The parents of the route plus the page itself; a page with no parent has no trail to show.
const trail = computed<BreadcrumbItem[]>(() => {
  const parents = route.meta.breadcrumb ?? []
  if (props.breadcrumb !== undefined) return props.breadcrumb
  if (parents.length === 0) return []
  return [...parents.map((parent) => ({ label: t(parent.labelKey), to: parent.to })), { label: heading.value }]
})
</script>

<template>
  <header class="mb-6 flex flex-col gap-2">
    <AppBreadcrumb v-if="trail.length > 0" :items="trail" />
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div class="flex min-w-0 flex-col gap-1">
        <h1 v-if="heading" class="text-title font-semibold text-content">{{ heading }}</h1>
        <p v-if="description" class="text-base text-content-muted">{{ description }}</p>
      </div>
      <div v-if="$slots.actions" class="flex flex-wrap items-center gap-2">
        <slot name="actions" />
      </div>
    </div>
  </header>
</template>
