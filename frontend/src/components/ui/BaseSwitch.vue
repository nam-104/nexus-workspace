<script setup lang="ts">
import { computed, useId } from 'vue'

defineOptions({ inheritAttrs: false })

// An on/off setting that takes effect as it is chosen (or when the form is saved), shown as a switch. It is a native
// checkbox with role="switch", so Space toggles it and assistive technology reads "on" or "off". The label is always
// there for assistive technology; `hideLabel` only takes it off the screen, for a row whose own text already names it.
const props = withDefaults(
  defineProps<{
    label: string
    modelValue?: boolean
    hint?: string
    hideLabel?: boolean
    disabled?: boolean
  }>(),
  { modelValue: false, hideLabel: false, disabled: false },
)

const emit = defineEmits<{ 'update:modelValue': [value: boolean] }>()

const id = useId()
const hintId = `${id}-hint`
const describedBy = computed(() => (props.hint ? hintId : undefined))

function onChange(event: Event): void {
  emit('update:modelValue', (event.target as HTMLInputElement).checked)
}
</script>

<template>
  <div class="flex items-start gap-3">
    <span class="relative mt-0.5 inline-flex h-6 w-11 shrink-0">
      <input
        v-bind="$attrs"
        :id="id"
        type="checkbox"
        role="switch"
        :checked="modelValue"
        :disabled="disabled"
        :aria-describedby="describedBy"
        class="focus-ring peer absolute inset-0 z-10 size-full cursor-pointer appearance-none rounded-full opacity-0 disabled:cursor-not-allowed"
        @change="onChange"
      >
      <span
        class="pointer-events-none absolute inset-0 rounded-full border border-line-strong bg-surface-muted transition-colors peer-checked:border-primary peer-checked:bg-primary peer-disabled:opacity-50 peer-focus-visible:outline-2 peer-focus-visible:outline-offset-2 peer-focus-visible:outline-focus"
        aria-hidden="true"
      />
      <span
        class="pointer-events-none absolute top-0.5 left-0.5 size-5 rounded-full bg-content-muted transition-transform peer-checked:translate-x-5 peer-checked:bg-primary-contrast peer-disabled:opacity-50"
        aria-hidden="true"
      />
    </span>
    <span class="flex min-w-0 flex-col gap-0.5">
      <label :for="id" :class="hideLabel ? 'sr-only' : 'text-base text-content'">{{ label }}</label>
      <span v-if="hint" :id="hintId" class="text-sm text-content-muted">{{ hint }}</span>
    </span>
  </div>
</template>
