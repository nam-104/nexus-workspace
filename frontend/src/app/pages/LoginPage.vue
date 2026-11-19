<script setup lang="ts">
import { computed, onBeforeUnmount, reactive, ref } from 'vue'
import { Eye, EyeOff } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseIconButton from '@/components/ui/BaseIconButton.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import { safeRedirect } from '@/app/router/redirect'
import { useAuth } from '@/composables/useAuth'
import { isApiError } from '@/services/http'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const auth = useAuth()

const form = reactive({ email: '', password: '' })
const fieldErrors = reactive<{ email?: string; password?: string }>({})
const formError = ref<string | null>(null)
const submitting = ref(false)
const showPassword = ref(false)

// 429: the form stays shut until the time the server named has passed.
const waitSeconds = ref(0)
let timer: ReturnType<typeof setInterval> | null = null

function stopTimer(): void {
  if (timer !== null) clearInterval(timer)
  timer = null
}

function startWait(seconds: number): void {
  stopTimer()
  waitSeconds.value = seconds
  timer = setInterval(() => {
    waitSeconds.value -= 1
    if (waitSeconds.value <= 0) {
      waitSeconds.value = 0
      stopTimer()
    }
  }, 1000)
}

onBeforeUnmount(stopTimer)

const locked = computed(() => submitting.value || waitSeconds.value > 0)

function validate(): boolean {
  fieldErrors.email = form.email.trim() === '' ? t('login.emailRequired') : undefined
  fieldErrors.password = form.password === '' ? t('login.passwordRequired') : undefined
  return fieldErrors.email === undefined && fieldErrors.password === undefined
}

async function submit(): Promise<void> {
  if (locked.value) return
  formError.value = null
  if (!validate()) return
  submitting.value = true
  try {
    await auth.login(form.email.trim(), form.password)
    await router.push(safeRedirect(route.query.redirect))
  } catch (error) {
    if (!isApiError(error)) throw error
    if (error.status === 429) {
      startWait(error.retryAfter ?? 60)
    } else if (error.code === 'invalid_credentials') {
      // One message for a wrong e-mail and a wrong password: the screen must not say which accounts exist.
      formError.value = t('login.invalidCredentials')
    } else if (error.code === 'account_disabled') {
      formError.value = t('login.accountDisabled')
    } else if (error.status === 422) {
      fieldErrors.email = error.fields.email?.[0]
      fieldErrors.password = error.fields.password?.[0]
      if (fieldErrors.email === undefined && fieldErrors.password === undefined) formError.value = t('login.invalidCredentials')
    }
    // Server trouble and network failure were already announced by the shared hooks.
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <div class="flex flex-col gap-1">
      <h1 class="text-title font-semibold text-content">{{ t('login.title') }}</h1>
      <p class="text-base text-content-muted">{{ t('login.subtitle') }}</p>
    </div>

    <p v-if="formError" class="rounded-md border border-danger bg-danger-soft px-3 py-2 text-sm text-danger-ink" role="alert">{{ formError }}</p>
    <p v-if="waitSeconds > 0" class="rounded-md border border-warning bg-warning-soft px-3 py-2 text-sm text-warning-ink" role="status">
      {{ t('login.rateLimited', { seconds: waitSeconds }) }}
    </p>

    <form class="flex flex-col gap-4" novalidate @submit.prevent="submit">
      <BaseInput v-model="form.email" type="email" :label="t('login.email')" autocomplete="username" :error="fieldErrors.email" required />
      <BaseInput
        v-model="form.password"
        :type="showPassword ? 'text' : 'password'"
        :label="t('login.password')"
        autocomplete="current-password"
        :error="fieldErrors.password"
        required
      >
        <template #suffix>
          <BaseIconButton
            :icon="showPassword ? EyeOff : Eye"
            size="sm"
            :aria-label="showPassword ? t('login.hidePassword') : t('login.showPassword')"
            :aria-pressed="showPassword"
            @click="showPassword = !showPassword"
          />
        </template>
      </BaseInput>
      <div class="flex justify-end">
        <RouterLink :to="{ name: 'forgot-password' }" class="focus-ring rounded-sm text-sm font-medium text-primary hover:underline">{{ t('login.forgot') }}</RouterLink>
      </div>
      <BaseButton type="submit" size="lg" :loading="submitting" :disabled="waitSeconds > 0">{{ t('login.submit') }}</BaseButton>
    </form>
  </div>
</template>
