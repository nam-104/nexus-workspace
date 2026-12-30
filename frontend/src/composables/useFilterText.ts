import { onBeforeUnmount, ref, watch, type Ref } from 'vue'
import type { useTableQuery } from '@/composables/useTableQuery'

export const FILTER_DELAY = 300

// The box of a text filter kept in the URL (?filter[name]=): it follows what is typed at once, the address and so the list
// only after a pause (one request per word, not per key). The back button and "reset" change the address: the box follows.
export function useFilterText(query: ReturnType<typeof useTableQuery>, name: string): { text: Ref<string>; clear: () => void } {
  const text = ref(query.filters.value[name] ?? '')
  let timer: ReturnType<typeof setTimeout> | undefined

  watch(text, (value) => {
    clearTimeout(timer)
    timer = setTimeout(() => {
      const next = value.trim()
      if (next !== (query.filters.value[name] ?? '')) void query.setFilter(name, next === '' ? null : next)
    }, FILTER_DELAY)
  })
  watch(
    () => query.filters.value[name],
    (value) => {
      if ((value ?? '') !== text.value.trim()) text.value = value ?? ''
    },
  )
  onBeforeUnmount(() => clearTimeout(timer))

  // For "reset": emptying the box also replaces what was typed a moment ago and still waits (see the watch above).
  function clear(): void {
    text.value = ''
  }

  return { text, clear }
}
