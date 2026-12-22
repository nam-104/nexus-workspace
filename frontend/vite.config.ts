import { fileURLToPath, URL } from 'node:url'
import vue from '@vitejs/plugin-vue'
import tailwindcss from '@tailwindcss/vite'
import { defineConfig } from 'vitest/config'

const backend = process.env.VITE_BACKEND_URL ?? 'http://localhost:8000'

// Same origin as the SPA, so the session cookie and CSRF work without CORS. The dev server and the preview of a build (the
// real-backend e2e run on CI) proxy alike.
const proxy = {
  '/api': { target: backend, changeOrigin: false },
  // The CSRF cookie of the cookie session is issued outside /api/v1.
  '/sanctum': { target: backend, changeOrigin: false },
}

// The component playground (/playground) is on for the dev server and off for builds, unless VITE_PLAYGROUND says otherwise.
export default defineConfig(({ command }) => ({
  define: {
    'import.meta.env.VITE_PLAYGROUND': JSON.stringify(process.env.VITE_PLAYGROUND ?? (command === 'serve' ? 'true' : 'false')),
  },
  plugins: [vue(), tailwindcss()],
  resolve: {
    alias: { '@': fileURLToPath(new URL('./src', import.meta.url)) },
  },
  server: { port: 5173, proxy },
  preview: { proxy },
  test: {
    environment: 'jsdom',
    setupFiles: ['tests/setup.ts'],
    include: ['tests/**/*.test.ts', 'src/**/*.test.ts'],
    exclude: ['tests/fixtures/**', 'node_modules/**'],
  },
}))
