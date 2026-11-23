import { createApp } from 'vue'
import { createPinia } from 'pinia'
import { VueQueryPlugin } from '@tanstack/vue-query'
import App from '@/App.vue'
import { createQueryClient } from '@/app/queryClient'
import { router } from '@/app/router'
import { installAuthGuard } from '@/app/router/guards'
import { setupHttp } from '@/app/setupHttp'
import { i18n } from '@/i18n'
import '@fontsource-variable/inter'
import '@/styles/global.css'
import { initTheme } from '@/composables/useTheme'

initTheme()

const pinia = createPinia()
const queryClient = createQueryClient()

setupHttp({ router, pinia, queryClient, t: (key, params) => i18n.global.t(key, params ?? {}) })
installAuthGuard(router, pinia)

createApp(App).use(pinia).use(router).use(i18n).use(VueQueryPlugin, { queryClient }).mount('#app')
