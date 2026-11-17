<script setup lang="ts">
import { computed } from 'vue'
import { Monitor, Moon, Sun } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import BaseDropdown from '@/components/ui/BaseDropdown.vue'
import BaseIconButton from '@/components/ui/BaseIconButton.vue'
import { useTheme, type ThemeMode } from '@/composables/useTheme'

// Light, dark or the system's choice. The icon shows the mode that is on now.
const { t } = useI18n()
const { mode, setMode } = useTheme()

const icons = { light: Sun, dark: Moon, system: Monitor } as const
const items = computed(() => (['light', 'dark', 'system'] as const).map((value) => ({ value, label: t(`theme.${value}`), icon: icons[value] })))
</script>

<template>
  <BaseDropdown :items="items" @select="(value: string) => setMode(value as ThemeMode)">
    <BaseIconButton :icon="icons[mode]" :aria-label="t('theme.label', { mode: t(`theme.${mode}`) })" />
  </BaseDropdown>
</template>
