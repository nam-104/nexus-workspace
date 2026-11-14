// Runs before the first paint so the page never flashes the wrong theme. Kept as a same-origin file (no inline script)
// so a strict Content-Security-Policy stays possible. Mirrors src/composables/useTheme.ts (a test keeps them in step).
;(function () {
  var mode = 'system'
  try {
    var stored = localStorage.getItem('nexus.theme')
    if (stored === 'light' || stored === 'dark' || stored === 'system') mode = stored
  } catch {
    // Storage can be blocked; fall back to the system preference.
  }
  var dark = mode === 'dark' || (mode === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches)
  document.documentElement.dataset.theme = dark ? 'dark' : 'light'
})()
