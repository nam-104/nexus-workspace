import { readonly, ref } from 'vue'

// Whether the browser thinks it has a network. One state for the whole page, fed by the window's own events; it is the
// browser's guess (a connected Wi-Fi without internet still says online), so a request that fails stays handled by the
// HTTP client's "network" message.
const online = ref(typeof navigator === 'undefined' ? true : navigator.onLine)
let listening = false

function listen(): void {
  if (listening || typeof window === 'undefined') return
  listening = true
  window.addEventListener('online', () => (online.value = true))
  window.addEventListener('offline', () => (online.value = false))
}

export function useOnline() {
  listen()
  // Read again on use: the state may have changed while no listener was attached (tests, a tab restored from sleep).
  if (typeof navigator !== 'undefined') online.value = navigator.onLine
  return { online: readonly(online) }
}
