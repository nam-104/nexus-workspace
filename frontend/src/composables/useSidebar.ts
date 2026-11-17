import { computed, ref, watch } from 'vue'
import { defineStore } from 'pinia'

// The sidebar: fixed on a desktop (open or collapsed), a drawer below 1024px. Without a choice of the person it is open
// from 1280px and collapsed between 1024px and 1279px; a choice is remembered in localStorage.
export const SIDEBAR_STORAGE_KEY = 'nexus.sidebar'
const DESKTOP = '(min-width: 1024px)'
const WIDE = '(min-width: 1280px)'

type Choice = 'open' | 'collapsed' | null

function readChoice(): Choice {
  try {
    const stored = localStorage.getItem(SIDEBAR_STORAGE_KEY)
    return stored === 'open' || stored === 'collapsed' ? stored : null
  } catch {
    return null
  }
}

function writeChoice(choice: 'open' | 'collapsed'): void {
  try {
    localStorage.setItem(SIDEBAR_STORAGE_KEY, choice)
  } catch {
    // Blocked storage: the choice lasts for this page only.
  }
}

// A media query as a ref that follows the window. Without matchMedia (very old browsers) it stays `fallback`.
function useQuery(query: string, fallback: boolean) {
  const matches = ref(fallback)
  if (typeof window.matchMedia === 'function') {
    const list = window.matchMedia(query)
    matches.value = list.matches
    list.addEventListener('change', (event) => {
      matches.value = event.matches
    })
  }
  return matches
}

export const useSidebar = defineStore('sidebar', () => {
  const isDesktop = useQuery(DESKTOP, true)
  const isWide = useQuery(WIDE, true)
  const choice = ref<Choice>(readChoice())
  const drawerOpen = ref(false)

  const collapsed = computed(() => isDesktop.value && (choice.value === null ? !isWide.value : choice.value === 'collapsed'))

  // The button of the topbar: collapse or open the fixed sidebar, or open or close the drawer.
  function toggle(): void {
    if (isDesktop.value) {
      choice.value = collapsed.value ? 'open' : 'collapsed'
      writeChoice(choice.value)
    } else {
      drawerOpen.value = !drawerOpen.value
    }
  }

  function closeDrawer(): void {
    drawerOpen.value = false
  }

  // A drawer left open while the window grows into a desktop would come back open when it shrinks again.
  watch(isDesktop, (desktop) => {
    if (desktop) drawerOpen.value = false
  })

  return { isDesktop, collapsed, drawerOpen, toggle, closeDrawer }
})
