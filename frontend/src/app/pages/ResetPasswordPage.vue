<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { Eye, EyeOff, Link2Off } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseIconButton from '@/components/ui/BaseIconButton.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import { useCountdown } from '@/composables/useCountdown'
import { useToast } from '@/composables/useToast'
import { authApi } from '@/services/api/auth'
import { isApiError } from '@/services/http'

// The same minimum as the API (ResetPasswordRequest).
const MIN_LENGTH = 12

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const toast = useToast()

const first = (value: unknown): string => {
  const candidate = Array.isArray(value) ? value[0] : value
  return typeof candidate === 'string' ? candidate : ''
}

// The link in the mail carries both; without them (or once the server says the token is no good) there is nothing to do here.
const token = first(route.query.token)
const email = first(route.query.email)
const linkInvalid = ref(token === '' || email === '')

const form = reactive({ password: '', confirmation: '' })
const fieldErrors = reactive<{ password?: string; confirmation?: string }>({})
const submitting = ref(false)
const showPassword = ref(false)
const { seconds: waitSeconds, start: startWait } = useCountdown()
const locked = computed(() => submitting.value || waitSeconds.value > 0)

function validate(): boolean {
  if (form.password === '') fieldErrors.password = t('reset.passwordRequired')
  else if (form.password.length < MIN_LENGTH) fieldErrors.password = t('reset.passwordTooShort')
  else fieldErrors.password = undefined
  if (form.confirmation === '') fieldErrors.confirmation = t('reset.confirmationRequired')
  else if (form.confirmation !== form.password) fieldErrors.confirmation = t('reset.mismatch')
  else fieldErrors.confirmation = undefined
  return fieldErrors.password === undefined && fieldErrors.confirmation === undefined
}

async function submit(): Promise<void> {
  if (locked.value || !validate()) return
  submitting.value = true
  try {
    await authApi.resetPassword({ email, token, password: form.password, passwordConfirmation: form.confirmation })
    toast.success(t('reset.done'))
    await router.push({ name: 'login' })
  } catch (error) {
    if (!isApiError(error)) throw error
    if (error.status === 429) {
      startWait(error.retryAfter ?? 60)
    } else if (error.code === 'invalid_reset_token') {
      linkInvalid.value = true
    } else if (error.status === 422) {
      fieldErrors.password = error.fields.password?.[0]
      fieldErrors.confirmation = error.fields.password_confirmation?.[0]
    }
    // Server trouble and network failure were already announced by the shared hooks.
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <div v-if="linkInvalid" class="flex flex-col items-center gap-6 text-center">
    <div class="flex flex-col items-center gap-3">
      <Link2Off class="size-10 text-danger" aria-hidden="true" />
      <h1 class="text-title font-semibold text-content">{{ t('reset.invalidTitle') }}</h1>
      <p class="text-base text-content-muted" role="alert">{{ t('reset.invalid') }}</p>
    </div>
    <RouterLink
      :to="{ name: 'forgot-password' }"
      class="focus-ring inline-flex h-11 w-full items-center justify-center rounded-md border border-transparent bg-primary px-5 text-lg font-medium text-primary-contrast hover:bg-[color-mix(in_srgb,var(--primary),black_10%)]"
    >
      {{ t('reset.requestNew') }}
    </RouterLink>
  </div>

  <div v-else class="flex flex-col gap-6">
    <div class="flex flex-col gap-1">
      <h1 class="text-title font-semibold text-content">{{ t('reset.title') }}</h1>
      <p class="text-base break-words text-content-muted">{{ t('reset.subtitle', { email }) }}</p>
    </div>

    <p v-if="waitSeconds > 0" class="rounded-md border border-warning bg-warning-soft px-3 py-2 text-sm text-warning-ink" role="status">
      {{ t('reset.rateLimited', { seconds: waitSeconds }) }}
    </p>

    <form class="flex flex-col gap-4" novalidate @submit.prevent="submit">
      <BaseInput
        v-model="form.password"
        :type="showPassword ? 'text' : 'password'"
        :label="t('reset.password')"
        :hint="t('reset.passwordHint')"
        autocomplete="new-password"
        :error="fieldErrors.password"
        required
      >
        <template #suffix>
          <BaseIconButton
            :icon="showPassword ? EyeOff : Eye"
            size="sm"
            :aria-label="showPassword ? t('reset.hidePassword') : t('reset.showPassword')"
            :aria-pressed="showPassword"
            @click="showPassword = !showPassword"
          />
        </template>
      </BaseInput>
      <BaseInput
        v-model="form.confirmation"
        :type="showPassword ? 'text' : 'password'"
        :label="t('reset.passwordConfirmation')"
        autocomplete="new-password"
        :error="fieldErrors.confirmation"
        required
      />
      <BaseButton type="submit" size="lg" :loading="submitting" :disabled="waitSeconds > 0">{{ t('reset.submit') }}</BaseButton>
    </form>
  </div>
</template>
