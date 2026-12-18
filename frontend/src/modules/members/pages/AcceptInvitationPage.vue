<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { Eye, EyeOff, Link2Off } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseIconButton from '@/components/ui/BaseIconButton.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseSkeleton from '@/components/ui/BaseSkeleton.vue'
import { useAuth } from '@/composables/useAuth'
import { useToast } from '@/composables/useToast'
import { acceptErrorMessage } from '@/modules/members/invitationErrors'
import { invitationsApi } from '@/modules/members/services/invitationsApi'
import { isApiError } from '@/services/http'
import { formatDateTime } from '@/utils/formatDate'

// What a person sees from the link in the invitation mail (/accept-invitation?token=...): no sign-in, no workspace, the token is the
// key. The page first asks whether the account made for the invitation still needs a password, then accepts. It does not sign the
// person in: they go to the sign-in page afterwards. Every wrong token is the same 404, said once as "no longer valid".
const MIN_LENGTH = 12

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const toast = useToast()
const auth = useAuth()

const token = typeof route.query.token === 'string' ? route.query.token : ''
const state = ref<'loading' | 'ready' | 'invalid'>(token === '' ? 'invalid' : 'loading')
const needsPassword = ref(false)
const expiresAt = ref<string | null>(null)

const form = reactive({ password: '', confirmation: '' })
const fieldErrors = reactive<{ password?: string; confirmation?: string }>({})
const formError = ref<string | null>(null)
const wrongAccount = ref(false)
const submitting = ref(false)
const signingOut = ref(false)
const showPassword = ref(false)

const inspect = computed(() => state.value === 'loading')

async function load(): Promise<void> {
  if (token === '') return
  state.value = 'loading'
  try {
    const found = await invitationsApi.inspect(token)
    needsPassword.value = found.needs_password
    expiresAt.value = found.expires_at
    state.value = 'ready'
  } catch (error) {
    if (!isApiError(error)) throw error
    // A wrong token and a refusal to look (429, server trouble) both leave nothing to do here; the shared hook said the second.
    state.value = 'invalid'
  }
}
onMounted(load)

function validate(): boolean {
  if (!needsPassword.value) return true
  if (form.password === '') fieldErrors.password = t('reset.passwordRequired')
  else if (form.password.length < MIN_LENGTH) fieldErrors.password = t('reset.passwordTooShort')
  else fieldErrors.password = undefined
  if (form.confirmation === '') fieldErrors.confirmation = t('reset.confirmationRequired')
  else if (form.confirmation !== form.password) fieldErrors.confirmation = t('reset.mismatch')
  else fieldErrors.confirmation = undefined
  return fieldErrors.password === undefined && fieldErrors.confirmation === undefined
}

async function submit(): Promise<void> {
  if (submitting.value || !validate()) return
  formError.value = null
  wrongAccount.value = false
  submitting.value = true
  try {
    const joined = await invitationsApi.accept(needsPassword.value ? { token, password: form.password, passwordConfirmation: form.confirmation } : { token })
    toast.success(t('accept.done', { name: joined.name }))
    await router.push({ name: 'login' })
  } catch (error) {
    if (!isApiError(error)) throw error
    if (error.status === 404) {
      state.value = 'invalid'
    } else if (error.code === 'invitation_wrong_account') {
      wrongAccount.value = true
      formError.value = acceptErrorMessage(error, t)
    } else if (error.code === 'invitation_password_not_needed') {
      // The account has a password of its own after all: ask for none and let the person press the button again.
      needsPassword.value = false
      formError.value = acceptErrorMessage(error, t)
    } else if (error.status === 422 && (error.fields.password !== undefined || error.fields.password_confirmation !== undefined)) {
      fieldErrors.password = error.fields.password?.[0]
      fieldErrors.confirmation = error.fields.password_confirmation?.[0]
    } else {
      formError.value = acceptErrorMessage(error, t) ?? (error.status === 422 ? t('accept.notPossible') : null)
    }
    // 429, server trouble and a lost network were already announced by the shared hooks.
  } finally {
    submitting.value = false
  }
}

// The person is signed in as somebody else: signing out lets them accept as themselves (the invitation is for another address).
async function signOut(): Promise<void> {
  signingOut.value = true
  try {
    await auth.logout()
    wrongAccount.value = false
    formError.value = null
  } finally {
    signingOut.value = false
  }
}
</script>

<template>
  <div v-if="state === 'invalid'" class="flex flex-col items-center gap-6 text-center">
    <div class="flex flex-col items-center gap-3">
      <Link2Off class="size-10 text-danger" aria-hidden="true" />
      <h1 class="text-title font-semibold text-content">{{ t('accept.invalidTitle') }}</h1>
      <p class="text-base text-content-muted" role="alert">{{ t('accept.invalid') }}</p>
    </div>
    <RouterLink
      :to="{ name: 'login' }"
      class="focus-ring inline-flex h-11 w-full items-center justify-center rounded-md border border-transparent bg-primary px-5 text-lg font-medium text-primary-contrast hover:bg-[color-mix(in_srgb,var(--primary),black_10%)]"
    >
      {{ t('accept.toLogin') }}
    </RouterLink>
  </div>

  <div v-else-if="inspect" class="flex flex-col gap-4" role="status" :aria-label="t('accept.loading')">
    <BaseSkeleton class="h-7 w-2/3" />
    <BaseSkeleton class="h-5 w-full" />
    <BaseSkeleton class="h-11 w-full" />
  </div>

  <div v-else class="flex flex-col gap-6">
    <div class="flex flex-col gap-1">
      <h1 class="text-title font-semibold text-content">{{ t('accept.title') }}</h1>
      <p class="text-base text-content-muted">{{ needsPassword ? t('accept.subtitlePassword') : t('accept.subtitle') }}</p>
      <p v-if="expiresAt" class="text-sm text-content-muted">{{ t('accept.expires', { date: formatDateTime(expiresAt) }) }}</p>
    </div>

    <div v-if="formError" class="flex flex-col items-start gap-2 rounded-md border border-danger bg-danger-soft px-3 py-2 text-sm text-danger-ink" role="alert">
      <p>{{ formError }}</p>
      <BaseButton v-if="wrongAccount" variant="secondary" size="sm" :loading="signingOut" @click="signOut">{{ t('accept.signOut') }}</BaseButton>
    </div>

    <form class="flex flex-col gap-4" novalidate @submit.prevent="submit">
      <template v-if="needsPassword">
        <BaseInput v-model="form.password" :type="showPassword ? 'text' : 'password'" :label="t('reset.password')" :hint="t('reset.passwordHint')" autocomplete="new-password" :error="fieldErrors.password" required>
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
        <BaseInput v-model="form.confirmation" :type="showPassword ? 'text' : 'password'" :label="t('reset.passwordConfirmation')" autocomplete="new-password" :error="fieldErrors.confirmation" required />
      </template>
      <BaseButton type="submit" size="lg" :loading="submitting">{{ t('accept.submit') }}</BaseButton>
    </form>
  </div>
</template>
