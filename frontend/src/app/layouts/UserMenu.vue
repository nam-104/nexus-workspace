<script setup lang="ts">
import { LogOut } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import BaseAvatar from '@/components/data-display/BaseAvatar.vue'
import BaseDropdown from '@/components/ui/BaseDropdown.vue'
import type { User } from '@/types/auth'

// The signed-in person: name and avatar, with a menu for what they can do about themselves (sign out for now).
defineProps<{ user: User }>()

const emit = defineEmits<{ logout: [] }>()

const { t } = useI18n()
const items = [{ value: 'logout', label: t('shell.logout'), icon: LogOut }]
</script>

<template>
  <BaseDropdown :items="items" @select="emit('logout')">
    <button type="button" class="focus-ring flex h-9 items-center gap-2 rounded-md px-1 text-base font-medium text-content hover:bg-surface-muted" :title="user.email">
      <BaseAvatar :name="user.full_name" :src="user.avatar_url" size="md" />
      <span class="sr-only md:not-sr-only md:max-w-40 md:truncate">{{ user.full_name }}</span>
    </button>
  </BaseDropdown>
</template>
