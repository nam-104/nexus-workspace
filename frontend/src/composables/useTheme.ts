import { computed, ref, watchEffect } from 'vue'

export type ThemeMode = 'light' | 'dark' | 'system'

// Same key as public/theme-init.js.
export const THEME_STORAGE_KEY = 'nexus.theme'

const mode = ref<ThemeMode>('system')
const prefersDark = ref(false)
const resolved = computed<'light' | 'dark'>(() => (mode.value === 'system' ? (prefersDark.value ? 'dark' : 'light') : mode.value))

function isMode(value: unknown): value is ThemeMode {
  return value === 'light' || value === 'dark' || value === 'system'
}

function readStored(): ThemeMode {
  try {
    const stored = localStorage.getItem(THEME_STORAGE_KEY)
    return isMode(stored) ? stored : 'system'
  } catch {
    return 'system'
  }
}

/** Applies the stored choice, follows the system preference while the mode is "system". Returns a stop function. */
export function initTheme(): () => void {
  mode.value = readStored()
  const query = window.matchMedia('(prefers-color-scheme: dark)')
  const onChange = (event: MediaQueryListEvent) => {
    prefersDark.value = event.matches
  }
  prefersDark.value = query.matches
  query.addEventListener('change', onChange)
  const stop = watchEffect(
    () => {
      document.documentElement.dataset.theme = resolved.value
    },
    { flush: 'sync' },
  )
  return () => {
    stop()
    query.removeEventListener('change', onChange)
  }
}

export function useTheme() {
  function setMode(next: ThemeMode): void {
    mode.value = next
    try {
      localStorage.setItem(THEME_STORAGE_KEY, next)
    } catch {
      // Storage can be blocked; the choice then lasts for this page only.
    }
  }

  return { mode, resolved, setMode }
}
