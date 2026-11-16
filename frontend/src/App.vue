<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import ConfirmHost from '@/components/feedback/ConfirmHost.vue'
import ToastContainer from '@/components/feedback/ToastContainer.vue'

const { t } = useI18n()
</script>

<template>
  <RouterView />
  <ConfirmHost />
  <ToastContainer :label="t('common.notifications')" :dismiss-label="t('common.dismiss')" />
</template>
