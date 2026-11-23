<script setup lang="ts">
import { onErrorCaptured, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import ServerErrorPage from '@/app/pages/ServerErrorPage.vue'
import AuthLayout from '@/app/layouts/AuthLayout.vue'

// Mounted once in App.vue around the frame and the page. A screen that breaks while it is drawn (setup, render, a hook
// of its life) is replaced by the "something went wrong" page instead of a white screen, and the next navigation puts
// the application back. Errors thrown in an event handler or a watcher are not drawing errors: the screen is still
// there and usually has its own message, so they go on to Vue's own handler.
const route = useRoute()
const failed = ref(false)

const NOT_DRAWING = /handler|watcher|scheduler|directive|transition/

onErrorCaptured((error, _instance, info) => {
  if (NOT_DRAWING.test(info)) return
  console.error(error)
  failed.value = true
  return false
})

watch(() => route.fullPath, () => (failed.value = false))
</script>

<template>
  <AuthLayout v-if="failed"><ServerErrorPage /></AuthLayout>
  <slot v-else />
</template>
