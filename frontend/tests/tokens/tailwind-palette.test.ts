import tailwindcss from '@tailwindcss/vite'
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join, resolve } from 'node:path'
import { build } from 'vite'
import { afterAll, beforeAll, describe, expect, it } from 'vitest'

// Builds a throw-away page with the real global.css and reads the CSS Tailwind produced.
const GLOBAL_CSS = resolve(__dirname, '../../src/styles/global.css').replaceAll('\\', '/')
const ALLOWED = ['bg-surface', 'bg-surface-raised', 'text-content', 'text-content-muted', 'border-line', 'text-danger-ink', 'bg-danger-soft', 'bg-primary', 'text-primary-contrast', 'ring-focus', 'rounded-lg', 'shadow-md', 'text-base', 'text-title', 'font-sans', 'p-4']
const FORBIDDEN = ['bg-red-500', 'text-blue-600', 'border-gray-200', 'bg-white', 'text-black', 'text-2xl', 'rounded-3xl', 'shadow-2xl', 'font-serif']

let directory = ''
let output = ''

beforeAll(async () => {
  directory = mkdtempSync(join(tmpdir(), 'nexus-tailwind-'))
  writeFileSync(join(directory, 'entry.css'), `@import '${GLOBAL_CSS}';\n`)
  writeFileSync(
    join(directory, 'index.html'),
    `<!doctype html><html><head><link rel="stylesheet" href="./entry.css"></head><body><div class="${[...ALLOWED, ...FORBIDDEN].join(' ')}"></div></body></html>`,
  )
  const result = await build({
    root: directory,
    configFile: false,
    logLevel: 'silent',
    plugins: [tailwindcss()],
    build: { write: false, rollupOptions: { input: join(directory, 'index.html') } },
  })
  const outputs = (Array.isArray(result) ? result : [result]).flatMap((item) => ('output' in item ? item.output : []))
  output = outputs.filter((item) => item.fileName.endsWith('.css')).map((item) => ('source' in item ? String(item.source) : '')).join('\n')
}, 60_000)

afterAll(() => rmSync(directory, { recursive: true, force: true }))

// Tailwind escapes nothing in these class names, so the class selector is the literal name.
const defines = (name: string) => output.includes(`.${name}`)

describe('Tailwind only exposes the design tokens', () => {
  it.each(ALLOWED)('generates .%s', (name) => {
    expect(defines(name)).toBe(true)
  })

  it.each(FORBIDDEN)('does not generate .%s', (name) => {
    expect(defines(name)).toBe(false)
  })
})
