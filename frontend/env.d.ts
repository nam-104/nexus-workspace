/// <reference types="vite/client" />

interface ImportMetaEnv {
  readonly VITE_BACKEND_URL?: string
  readonly VITE_PLAYGROUND?: string
}

interface ImportMeta {
  readonly env: ImportMetaEnv
}
