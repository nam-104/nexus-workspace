<script setup lang="ts">
import { computed, useId } from 'vue'
import { CircleAlert } from 'lucide-vue-next'

// Text of several lines. The same label, hint and error as BaseInput, so the two sit side by side in a form.
defineOptions({ inheritAttrs: false })

const props = withDefaults(
  defineProps<{
    label: string
    modelValue?: string
    rows?: number
    placeholder?: string
    hint?: string
    error?: string
    required?: boolean
    disabled?: boolean
  }>(),
  { modelValue: '', rows: 4, required: false, disabled: false },
)

const emit = defineEmits<{ 'update:modelValue': [value: string] }>()

const id = useId()
const hintId = `${id}-hint`
const errorId = `${id}-error`
const describedBy = computed(() => [props.error ? errorId : null, props.hint ? hintId : null].filter(Boolean).join(' ') || undefined)

function onInput(event: Event): void {
  emit('update:modelValue', (event.target as HTMLTextAreaElement).value)
}
</script>

<template>
  <div class="flex flex-col gap-1.5">
    <label :for="id" class="text-sm font-medium text-content">
      {{ label }}
      <span v-if="required" class="text-danger-ink" aria-hidden="true">*</span>
    </label>
    <textarea
      v-bind="$attrs"
      :id="id"
      :value="modelValue"
      :rows="rows"
      :placeholder="placeholder"
      :required="required"
      :disabled="disabled"
      :aria-invalid="error ? 'true' : undefined"
      :aria-describedby="describedBy"
      class="focus-ring w-full resize-y rounded-md border bg-surface-raised px-3 py-2 text-base text-content placeholder:text-content-muted disabled:cursor-not-allowed disabled:bg-surface-muted disabled:text-content-muted"
      :class="error ? 'border-danger' : 'border-line-strong'"
      @input="onInput"
    />
    <p v-if="error" :id="errorId" class="flex items-start gap-1.5 text-sm text-danger-ink" role="alert">
      <CircleAlert class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
      <span>{{ error }}</span>
    </p>
    <p v-if="hint" :id="hintId" class="text-sm text-content-muted">{{ hint }}</p>
  </div>
</template>
