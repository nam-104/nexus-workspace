<script setup lang="ts">
import { ref, watch } from 'vue'
import { ChevronDown } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import SidebarLink from '@/app/layouts/SidebarLink.vue'
import { isActivePath } from '@/app/navigation/visibleMenu'
import type { MenuItem } from '@/app/navigation/menu'
import BaseDropdown from '@/components/ui/BaseDropdown.vue'
import BaseTooltip from '@/components/ui/BaseTooltip.vue'

// The menu, already filtered by permission. Open it shows labels and groups that expand; collapsed it shows icons with
// the label as tooltip, and a group opens its children in a menu.
defineProps<{
  items: MenuItem[]
  collapsed: boolean
  label: string
}>()

const { t } = useI18n()
const route = useRoute()
const router = useRouter()

const isActive = (item: MenuItem): boolean => (item.to !== undefined ? isActivePath(item.to, route.path) : false)
const hasActiveChild = (item: MenuItem): boolean => (item.children ?? []).some(isActive)

// A group is open when it holds the current page, unless the person opened or closed it by hand. Going to another page
// puts every group back to that rule.
const chosen = ref<Record<string, boolean>>({})
const isOpen = (item: MenuItem): boolean => chosen.value[item.key] ?? hasActiveChild(item)

function toggle(item: MenuItem): void {
  chosen.value = { ...chosen.value, [item.key]: !isOpen(item) }
}

watch(() => route.path, () => (chosen.value = {}))

const groupItems = (item: MenuItem) =>
  (item.children ?? []).map((child) => ({ value: child.to ?? child.key, label: t(child.labelKey), icon: child.icon }))
</script>

<template>
  <nav :aria-label="label" class="flex flex-col gap-1 p-3">
    <ul class="flex flex-col gap-1">
      <li v-for="item in items" :key="item.key">
        <template v-if="item.children === undefined && item.to !== undefined">
          <BaseTooltip v-if="collapsed" :text="t(item.labelKey)" side="right">
            <SidebarLink :to="item.to" :label="t(item.labelKey)" :icon="item.icon" :active="isActive(item)" collapsed />
          </BaseTooltip>
          <SidebarLink v-else :to="item.to" :label="t(item.labelKey)" :icon="item.icon" :active="isActive(item)" :collapsed="false" />
        </template>

        <template v-else-if="collapsed">
          <BaseDropdown :items="groupItems(item)" align="start" @select="(to: string) => router.push(to)">
            <button
              type="button"
              :aria-label="t(item.labelKey)"
              class="focus-ring flex h-10 w-full items-center justify-center rounded-md"
              :class="[hasActiveChild(item) ? 'bg-info-soft text-info-ink' : 'text-content hover:bg-surface-muted']"
            >
              <component :is="item.icon" class="size-5 shrink-0" aria-hidden="true" />
            </button>
          </BaseDropdown>
        </template>

        <template v-else>
          <button
            type="button"
            :aria-expanded="isOpen(item)"
            :aria-controls="`menu-${item.key}`"
            class="focus-ring flex h-10 w-full items-center gap-3 rounded-md px-3 text-base font-medium"
            :class="hasActiveChild(item) ? 'text-info-ink' : 'text-content hover:bg-surface-muted'"
            @click="toggle(item)"
          >
            <component :is="item.icon" class="size-5 shrink-0" aria-hidden="true" />
            <span class="flex-1 truncate text-left">{{ t(item.labelKey) }}</span>
            <ChevronDown class="size-4 shrink-0 transition-transform" :class="isOpen(item) ? 'rotate-180' : ''" aria-hidden="true" />
          </button>
          <ul v-show="isOpen(item)" :id="`menu-${item.key}`" class="mt-1 flex flex-col gap-1">
            <li v-for="child in item.children" :key="child.key">
              <SidebarLink v-if="child.to !== undefined" :to="child.to" :label="t(child.labelKey)" :icon="child.icon" :active="isActive(child)" :collapsed="false" nested />
            </li>
          </ul>
        </template>
      </li>
    </ul>
  </nav>
</template>
