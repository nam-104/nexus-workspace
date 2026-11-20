<script setup lang="ts">
import { computed, ref } from 'vue'
import { MailCheck } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import { useCountdown } from '@/composables/useCountdown'
import { authApi } from '@/services/api/auth'
import { isApiError } from '@/services/http'

// How soon the same address may be asked again from this screen; the server has its own limits behind it.
const RESEND_AFTER = 30

const { t } = useI18n()
const email = ref('')
const emailError = ref<string | undefined>()
const submitting = ref(false)
const sent = ref(false)
const { seconds: waitSeconds, start: startWait } = useCountdown()
const rateLimited = ref(false)

const locked = computed(() => submitting.value || waitSeconds.value > 0)

async function submit(): Promise<void> {
  if (locked.value) return
  emailError.value = email.value.trim() === '' ? t('forgot.emailRequired') : undefined
  if (emailError.value !== undefined) return
  submitting.value = true
  rateLimited.value = false
  try {
    await authApi.forgotPassword(email.value.trim())
    // The same answer whether or not the address has an account: the screen must not say which exist.
    sent.value = true
    startWait(RESEND_AFTER)
  } catch (error) {
    if (!isApiError(error)) throw error
    if (error.status === 429) {
      rateLimited.value = true
      startWait(error.retryAfter ?? 60)
    } else if (error.status === 422) {
      emailError.value = error.fields.email?.[0]
    }
    // Server trouble and network failure were already announced by the shared hooks.
  } finally {
    submitting.value = false
  }
}

function useOtherEmail(): void {
  sent.value = false
  email.value = ''
}
</script>

<template>
  <div v-if="sent" class="flex flex-col gap-6">
    <div class="flex flex-col items-center gap-3 text-center">
      <MailCheck class="size-10 text-primary" aria-hidden="true" />
      <h1 class="text-title font-semibold text-content">{{ t('forgot.sentTitle') }}</h1>
      <p class="text-base text-content-muted" role="status">{{ t('forgot.sent') }}</p>
    </div>
    <div class="flex flex-col gap-2">
      <BaseButton variant="secondary" :disabled="waitSeconds > 0" @click="submit">
        {{ waitSeconds > 0 ? t('forgot.resendIn', { seconds: waitSeconds }) : t('forgot.resend') }}
      </BaseButton>
      <BaseButton variant="ghost" @click="useOtherEmail">{{ t('forgot.otherEmail') }}</BaseButton>
      <RouterLink :to="{ name: 'login' }" class="focus-ring rounded-sm text-center text-sm font-medium text-primary hover:underline">{{ t('forgot.back') }}</RouterLink>
    </div>
  </div>

  <div v-else class="flex flex-col gap-6">
    <div class="flex flex-col gap-1">
      <h1 class="text-title font-semibold text-content">{{ t('forgot.title') }}</h1>
      <p class="text-base text-content-muted">{{ t('forgot.subtitle') }}</p>
    </div>

    <p v-if="rateLimited && waitSeconds > 0" class="rounded-md border border-warning bg-warning-soft px-3 py-2 text-sm text-warning-ink" role="status">
      {{ t('forgot.rateLimited', { seconds: waitSeconds }) }}
    </p>

    <form class="flex flex-col gap-4" novalidate @submit.prevent="submit">
      <BaseInput v-model="email" type="email" :label="t('forgot.email')" autocomplete="username" :error="emailError" required />
      <BaseButton type="submit" size="lg" :loading="submitting" :disabled="waitSeconds > 0">{{ t('forgot.submit') }}</BaseButton>
    </form>

    <RouterLink :to="{ name: 'login' }" class="focus-ring self-center rounded-sm text-sm font-medium text-primary hover:underline">{{ t('forgot.back') }}</RouterLink>
  </div>
</template>
