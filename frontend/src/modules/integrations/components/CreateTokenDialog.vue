<script setup lang="ts">
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue'
import { Check, Copy, TriangleAlert } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseDialog from '@/components/ui/BaseDialog.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseSwitch from '@/components/ui/BaseSwitch.vue'
import { useToast } from '@/composables/useToast'
import { ALL_ABILITIES, abilityLabelKey, DEFAULT_DAYS, MAX_DAYS, SPECIFIC_ABILITIES } from '@/modules/integrations/abilities'
import { useTokenMutations } from '@/modules/integrations/composables/useTokens'
import { tokenErrorMessage } from '@/modules/integrations/tokenErrors'
import type { IssuedToken } from '@/modules/integrations/types'
import { isApiError } from '@/services/http'

// Makes a token in two steps. First the form (a name, what it may do, how long it lasts). Then, because the server shows
// the secret only once, the token with a copy button: that step cannot be left by Escape, a click outside or a close
// button, only by "I have saved the token", and the secret is dropped from memory the moment the dialog goes away.
const open = defineModel<boolean>('open', { required: true })

const { t } = useI18n()
const toast = useToast()
const { create } = useTokenMutations()

const form = reactive({ name: '', all: false, specific: new Set<string>(), days: String(DEFAULT_DAYS) })
const errors = reactive<{ name?: string; abilities?: string; days?: string }>({})
const formError = ref<string | null>(null)

// The secret lives only here, never in the cache, the address or the storage.
const issued = ref<IssuedToken | null>(null)
const copied = ref(false)
const tokenText = ref<HTMLElement | null>(null)
let copiedTimer: ReturnType<typeof setTimeout> | undefined

function reset(): void {
  form.name = ''
  form.all = false
  form.specific = new Set()
  form.days = String(DEFAULT_DAYS)
  errors.name = errors.abilities = errors.days = undefined
  formError.value = null
}

function forget(): void {
  issued.value = null
  copied.value = false
  clearTimeout(copiedTimer)
  create.reset()
}

watch(open, (isOpen) => {
  if (isOpen) reset()
  else forget()
})
onBeforeUnmount(forget)

function setAll(on: boolean): void {
  form.all = on
  // "Everything" covers the specific abilities, so only it is sent and the others are cleared.
  if (on) form.specific = new Set()
}

function setSpecific(ability: string, on: boolean): void {
  const next = new Set(form.specific)
  if (on) next.add(ability)
  else next.delete(ability)
  form.specific = next
}

const abilities = computed(() => (form.all ? [ALL_ABILITIES] : SPECIFIC_ABILITIES.filter((ability) => form.specific.has(ability))))

// eslint-disable-next-line no-control-regex
const CONTROL = /[\x00-\x1F\x7F]/

function validate(): number | null {
  const name = form.name.trim()
  errors.name = name === '' ? t('integrationTokens.nameRequired') : name.length > 100 ? t('integrationTokens.nameTooLong') : CONTROL.test(name) ? t('integrationTokens.nameInvalid') : undefined
  errors.abilities = abilities.value.length === 0 ? t('integrationTokens.abilitiesRequired') : undefined
  const days = /^[0-9]{1,4}$/.test(form.days.trim()) ? Number(form.days) : NaN
  const valid = Number.isInteger(days) && days >= 1 && days <= MAX_DAYS
  errors.days = valid ? undefined : t('integrationTokens.daysInvalid', { max: MAX_DAYS })
  return errors.name === undefined && errors.abilities === undefined && valid ? days : null
}

async function submit(): Promise<void> {
  formError.value = null
  const days = validate()
  if (create.isPending.value || days === null) return
  try {
    issued.value = await create.mutateAsync({ name: form.name.trim(), abilities: abilities.value, expires_in_days: days })
    // The mutation keeps its last answer; the secret has been taken, so the copy there is dropped.
    create.reset()
  } catch (error) {
    if (!isApiError(error)) throw error
    const message = tokenErrorMessage(error, t)
    if (message !== null) formError.value = message
    else if (error.status === 422) {
      errors.name = error.fields.name?.[0]
      errors.days = error.fields.expires_in_days?.[0]
      errors.abilities = Object.entries(error.fields).find(([key]) => key.startsWith('abilities'))?.[1][0]
      if (errors.name === undefined && errors.days === undefined && errors.abilities === undefined) formError.value = t('integrationTokens.errorSave')
    }
  }
}

// Selects the token text, so it can be copied by hand when the clipboard is not available (an insecure page, a refusal).
function selectToken(): void {
  const node = tokenText.value
  const selection = window.getSelection()
  if (node === null || selection === null) return
  const range = document.createRange()
  range.selectNodeContents(node)
  selection.removeAllRanges()
  selection.addRange(range)
}

async function copy(): Promise<void> {
  if (issued.value === null) return
  try {
    await navigator.clipboard.writeText(issued.value.token)
    copied.value = true
    clearTimeout(copiedTimer)
    copiedTimer = setTimeout(() => (copied.value = false), 2000)
    toast.success(t('integrationTokens.copied'))
  } catch {
    selectToken()
    toast.warning(t('integrationTokens.copyFailed'))
  }
}

function done(): void {
  open.value = false
}
</script>

<template>
  <BaseDialog
    v-model:open="open"
    :title="issued ? t('integrationTokens.issuedTitle') : t('integrationTokens.createTitle')"
    :description="issued ? issued.name : undefined"
    :close-label="t('common.close')"
    :dismissible="issued === null"
  >
    <div v-if="issued" class="flex flex-col gap-4">
      <div class="flex items-start gap-2 rounded-md border border-warning bg-warning-soft px-3 py-2 text-sm text-warning-ink" role="alert">
        <TriangleAlert class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
        <p>{{ t('integrationTokens.onlyOnce') }}</p>
      </div>
      <div class="flex flex-col gap-1.5">
        <span id="issued-token-label" class="text-sm font-medium text-content">{{ t('integrationTokens.tokenLabel') }}</span>
        <code
          ref="tokenText"
          aria-labelledby="issued-token-label"
          class="rounded-md border border-line-strong bg-surface-muted px-3 py-2 font-mono text-sm break-all text-content select-all"
          data-testid="issued-token"
        >{{ issued.token }}</code>
      </div>
      <div class="flex flex-wrap justify-end gap-2">
        <BaseButton variant="secondary" @click="copy">
          <component :is="copied ? Check : Copy" class="size-4" aria-hidden="true" />
          {{ copied ? t('integrationTokens.copiedShort') : t('integrationTokens.copy') }}
        </BaseButton>
        <BaseButton @click="done">{{ t('integrationTokens.saved') }}</BaseButton>
      </div>
    </div>

    <form v-else class="flex flex-col gap-4" novalidate @submit.prevent="submit">
      <p v-if="formError" class="rounded-md border border-danger bg-danger-soft px-3 py-2 text-sm text-danger-ink" role="alert">{{ formError }}</p>
      <BaseInput v-model="form.name" :label="t('integrationTokens.fieldName')" :hint="t('integrationTokens.nameHint')" :error="errors.name" required autocomplete="off" />

      <fieldset class="m-0 flex min-w-0 flex-col gap-3 border-0 p-0" :aria-describedby="errors.abilities ? 'abilities-error' : undefined">
        <legend class="mb-2 text-sm font-medium text-content">{{ t('integrationTokens.fieldAbilities') }} <span class="text-danger-ink" aria-hidden="true">*</span></legend>
        <BaseSwitch :label="t('integrationTokens.abilityAll')" :hint="t('integrationTokens.abilityAllHint')" :model-value="form.all" @update:model-value="setAll" />
        <BaseSwitch
          v-for="ability in SPECIFIC_ABILITIES"
          :key="ability"
          :label="t(abilityLabelKey(ability))"
          :model-value="form.specific.has(ability)"
          :disabled="form.all"
          @update:model-value="setSpecific(ability, $event)"
        />
        <p v-if="errors.abilities" id="abilities-error" class="text-sm text-danger-ink" role="alert">{{ errors.abilities }}</p>
      </fieldset>

      <BaseInput
        v-model="form.days"
        type="number"
        inputmode="numeric"
        min="1"
        :max="MAX_DAYS"
        :label="t('integrationTokens.fieldDays')"
        :hint="t('integrationTokens.daysHint', { max: MAX_DAYS })"
        :error="errors.days"
        required
      />

      <div class="flex justify-end gap-2">
        <BaseButton variant="secondary" @click="open = false">{{ t('common.cancel') }}</BaseButton>
        <BaseButton type="submit" :loading="create.isPending.value">{{ t('integrationTokens.create') }}</BaseButton>
      </div>
    </form>
  </BaseDialog>
</template>
