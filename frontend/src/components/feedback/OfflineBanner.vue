<script setup lang="ts">
import { WifiOff } from 'lucide-vue-next'
import { watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useOnline } from '@/composables/useOnline'
import { useToast } from '@/composables/useToast'

// Mounted once in App.vue. While the browser is offline a strip stays at the top of every page (the page below keeps
// its place, nothing is replaced); when the network comes back it goes and a short message says so. Vue Query reads
// what failed again by itself on reconnect.
const { t } = useI18n()
const toast = useToast()
const { online } = useOnline()

watch(online, (isOnline, wasOnline) => {
  if (isOnline && !wasOnline) toast.success(t('offline.back'))
})
</script>

<template>
  <div v-if="!online" role="status" class="sticky top-0 z-40 flex items-center justify-center gap-2 border-b border-warning bg-warning-soft px-4 py-2 text-sm text-warning-ink">
    <WifiOff class="size-4 shrink-0" aria-hidden="true" />
    <p>{{ t('offline.banner') }}</p>
  </div>
</template>
