<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute } from 'vue-router'
import AppLayout from '@/app/layouts/AppLayout.vue'
import AuthLayout from '@/app/layouts/AuthLayout.vue'
import PlatformLayout from '@/app/layouts/PlatformLayout.vue'
import ConfirmHost from '@/components/feedback/ConfirmHost.vue'
import ErrorBoundary from '@/components/feedback/ErrorBoundary.vue'
import OfflineBanner from '@/components/feedback/OfflineBanner.vue'
import ToastContainer from '@/components/feedback/ToastContainer.vue'

const { t } = useI18n()
const route = useRoute()

const layouts = { app: AppLayout, platform: PlatformLayout, auth: AuthLayout }

// The frame of the page being shown. It lives as long as the next page asks for the same one, so a sidebar that is
// open stays open from page to page.
const layout = computed(() => (route.meta.layout === undefined ? null : layouts[route.meta.layout]))
</script>

<template>
  <OfflineBanner />
  <ErrorBoundary>
    <component :is="layout" v-if="layout !== null">
      <RouterView />
    </component>
    <RouterView v-else />
  </ErrorBoundary>
  <ConfirmHost />
  <ToastContainer :label="t('common.notifications')" :dismiss-label="t('common.dismiss')" />
</template>
