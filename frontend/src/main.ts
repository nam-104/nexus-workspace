import { createApp } from 'vue'
import { createPinia } from 'pinia'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import App from '@/App.vue'
import { router } from '@/app/router'
import '@fontsource-variable/inter'
import '@/styles/global.css'
import { initTheme } from '@/composables/useTheme'

initTheme()

createApp(App)
  .use(createPinia())
  .use(router)
  .use(VueQueryPlugin, { queryClient: new QueryClient() })
  .mount('#app')
