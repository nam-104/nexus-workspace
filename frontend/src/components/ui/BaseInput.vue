<script setup lang="ts">
import { computed, useId } from 'vue'
import { CircleAlert } from 'lucide-vue-next'

defineOptions({ inheritAttrs: false })

const props = withDefaults(
  defineProps<{
    label: string
    modelValue?: string
    type?: 'text' | 'email' | 'password' | 'search' | 'tel' | 'url' | 'number'
    placeholder?: string
    hint?: string
    error?: string
    required?: boolean
    disabled?: boolean
    readonly?: boolean
  }>(),
  { modelValue: '', type: 'text', required: false, disabled: false, readonly: false },
)

const emit = defineEmits<{ 'update:modelValue': [value: string] }>()

const id = useId()
const hintId = `${id}-hint`
const errorId = `${id}-error`
const describedBy = computed(() => [props.error ? errorId : null, props.hint ? hintId : null].filter(Boolean).join(' ') || undefined)

function onInput(event: Event): void {
  emit('update:modelValue', (event.target as HTMLInputElement).value)
}
</script>

<template>
  <div class="flex flex-col gap-1.5">
    <label :for="id" class="text-sm font-medium text-content">
      {{ label }}
      <span v-if="required" class="text-danger-ink" aria-hidden="true">*</span>
    </label>
    <input
      v-bind="$attrs"
      :id="id"
      :type="type"
      :value="modelValue"
      :placeholder="placeholder"
      :required="required"
      :disabled="disabled"
      :readonly="readonly"
      :aria-invalid="error ? 'true' : undefined"
      :aria-describedby="describedBy"
      class="focus-ring h-9 w-full rounded-md border bg-surface-raised px-3 text-base text-content placeholder:text-content-muted read-only:bg-surface-muted disabled:cursor-not-allowed disabled:bg-surface-muted disabled:text-content-muted"
      :class="error ? 'border-danger' : 'border-line-strong'"
      @input="onInput"
    >
    <p v-if="error" :id="errorId" class="flex items-start gap-1.5 text-sm text-danger-ink" role="alert">
      <CircleAlert class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
      <span>{{ error }}</span>
    </p>
    <p v-if="hint" :id="hintId" class="text-sm text-content-muted">{{ hint }}</p>
  </div>
</template>
