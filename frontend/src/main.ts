import { createApp } from 'vue'
import { createPinia } from 'pinia'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import App from '@/App.vue'
import { router } from '@/app/router'
import { installAuthGuard } from '@/app/router/guards'
import { setupHttp } from '@/app/setupHttp'
import { i18n } from '@/i18n'
import { isApiError } from '@/services/http'
import '@fontsource-variable/inter'
import '@/styles/global.css'
import { initTheme } from '@/composables/useTheme'

initTheme()

const pinia = createPinia()
// A request the server refused for the person (4xx) will not work the second time either, so only server trouble is retried.
const queryClient = new QueryClient({
  defaultOptions: { queries: { retry: (count, error) => count < 2 && !(isApiError(error) && error.status < 500), refetchOnWindowFocus: false } },
})

setupHttp({ router, pinia, queryClient, t: (key, params) => i18n.global.t(key, params ?? {}) })
installAuthGuard(router, pinia)

createApp(App).use(pinia).use(router).use(i18n).use(VueQueryPlugin, { queryClient }).mount('#app')
