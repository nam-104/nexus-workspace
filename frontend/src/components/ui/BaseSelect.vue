<script setup lang="ts">
import { computed, useId } from 'vue'
import { Check, ChevronDown, CircleAlert } from 'lucide-vue-next'
import { SelectContent, SelectIcon, SelectItem, SelectItemIndicator, SelectItemText, SelectPortal, SelectRoot, SelectTrigger, SelectValue, SelectViewport } from 'reka-ui'

export interface SelectOption {
  value: string
  label: string
  disabled?: boolean
}

// A plain single choice. Search inside the list (combobox) is a different component when it is needed.
const props = withDefaults(
  defineProps<{
    label: string
    options: SelectOption[]
    modelValue?: string
    placeholder?: string
    hint?: string
    error?: string
    required?: boolean
    disabled?: boolean
    // Takes the label off the screen but keeps it for assistive technology: for a row whose own text already names the field.
    hideLabel?: boolean
  }>(),
  { required: false, disabled: false, hideLabel: false },
)

const emit = defineEmits<{ 'update:modelValue': [value: string] }>()

const id = useId()
const hintId = `${id}-hint`
const errorId = `${id}-error`
const describedBy = computed(() => [props.error ? errorId : null, props.hint ? hintId : null].filter(Boolean).join(' ') || undefined)

// Read from the options and not from the list Reka keeps, which holds on to the first label it saw for a value.
const chosenLabel = computed(() => props.options.find((option) => option.value === props.modelValue)?.label)

function onUpdate(value: unknown): void {
  if (typeof value === 'string') emit('update:modelValue', value)
}
</script>

<template>
  <div class="flex flex-col gap-1.5">
    <label :for="id" :class="hideLabel ? 'sr-only' : 'text-sm font-medium text-content'">
      {{ label }}
      <span v-if="required" class="text-danger-ink" aria-hidden="true">*</span>
    </label>
    <SelectRoot :model-value="modelValue" :disabled="disabled" :required="required" @update:model-value="onUpdate">
      <SelectTrigger
        :id="id"
        :aria-invalid="error ? 'true' : undefined"
        :aria-describedby="describedBy"
        class="focus-ring flex h-9 w-full items-center justify-between gap-2 rounded-md border bg-surface-raised px-3 text-base text-content data-[placeholder]:text-content-muted disabled:cursor-not-allowed disabled:bg-surface-muted disabled:text-content-muted"
        :class="error ? 'border-danger' : 'border-line-strong'"
      >
        <SelectValue class="min-w-0 truncate" :placeholder="placeholder">{{ chosenLabel ?? placeholder }}</SelectValue>
        <SelectIcon class="shrink-0"><ChevronDown class="size-4 text-content-muted" aria-hidden="true" /></SelectIcon>
      </SelectTrigger>
      <SelectPortal>
        <SelectContent position="popper" :side-offset="4" class="z-50 min-w-[var(--reka-select-trigger-width)] overflow-hidden rounded-lg border border-line bg-surface-raised text-content shadow-md">
          <SelectViewport class="max-h-72 p-1">
            <SelectItem
              v-for="option in options"
              :key="option.value"
              :value="option.value"
              :disabled="option.disabled"
              class="focus-ring flex cursor-pointer items-center justify-between gap-2 rounded-md px-2 py-1.5 text-base outline-none data-[disabled]:cursor-not-allowed data-[disabled]:text-content-muted data-[highlighted]:bg-surface-muted"
            >
              <SelectItemText>{{ option.label }}</SelectItemText>
              <SelectItemIndicator><Check class="size-4 text-primary" aria-hidden="true" /></SelectItemIndicator>
            </SelectItem>
          </SelectViewport>
        </SelectContent>
      </SelectPortal>
    </SelectRoot>
    <p v-if="error" :id="errorId" class="flex items-start gap-1.5 text-sm text-danger-ink" role="alert">
      <CircleAlert class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
      <span>{{ error }}</span>
    </p>
    <p v-if="hint" :id="hintId" class="text-sm text-content-muted">{{ hint }}</p>
  </div>
</template>
