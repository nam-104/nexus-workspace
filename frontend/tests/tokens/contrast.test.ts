import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const css = readFileSync(resolve(__dirname, '../../src/styles/tokens.css'), 'utf8')

function block(selector: string): Record<string, string> {
  const start = css.indexOf(`${selector} {`)
  expect(start, `block ${selector}`).toBeGreaterThanOrEqual(0)
  const body = css.slice(start, css.indexOf('\n}', start))
  return Object.fromEntries([...body.matchAll(/^\s*--([\w-]+):\s*([^;]+);/gm)].map((match) => [match[1] as string, (match[2] as string).trim()]))
}

const themes = { light: block(':root'), dark: block(":root[data-theme='dark']") }

function channel(value: number): number {
  const s = value / 255
  return s <= 0.03928 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4
}

function luminance(hex: string): number {
  const match = /^#([0-9a-f]{3}|[0-9a-f]{6})$/i.exec(hex)
  if (!match) throw new Error(`Not an opaque hex colour: ${hex}`)
  const digits = (match[1] as string).length === 3 ? [...(match[1] as string)].map((digit) => digit + digit).join('') : (match[1] as string)
  const n = parseInt(digits, 16)
  return 0.2126 * channel((n >> 16) & 255) + 0.7152 * channel((n >> 8) & 255) + 0.0722 * channel(n & 255)
}

export function contrast(a: string, b: string): number {
  const [light, dark] = [luminance(a), luminance(b)].sort((x, y) => y - x) as [number, number]
  return (light + 0.05) / (dark + 0.05)
}

// [foreground token, background token, minimum ratio, why]
const SURFACES = ['surface', 'surface-raised', 'surface-muted']
const STATUSES = ['success', 'warning', 'danger', 'info']
const pairs: Array<[string, string, number, string]> = [
  ...SURFACES.flatMap((surface): Array<[string, string, number, string]> => [
    ['text', surface, 4.5, 'body text'],
    ['text-muted', surface, 4.5, 'secondary text'],
    ['primary', surface, 4.5, 'links and brand text'],
    ['border-strong', surface, 3, 'control boundary'],
    ['focus', surface, 3, 'focus ring'],
    ...STATUSES.map((status): [string, string, number, string] => [status, surface, 3, `${status} border and icon`]),
  ]),
  ['primary-contrast', 'primary', 4.5, 'text on a primary button'],
  ['danger-contrast', 'danger', 4.5, 'text on a danger button'],
  ...STATUSES.flatMap((status): Array<[string, string, number, string]> => [
    [`${status}-ink`, `${status}-soft`, 4.5, `${status} text on its background`],
    [`${status}-ink`, 'surface', 4.5, `${status} text on the page`],
  ]),
]

describe.each(Object.entries(themes))('%s theme', (_name, tokens) => {
  it.each(pairs)('%s on %s is at least %d:1 (%s)', (foreground, background, minimum) => {
    expect(contrast(tokens[foreground] as string, tokens[background] as string)).toBeGreaterThanOrEqual(minimum)
  })
})

describe('token sets', () => {
  it('define the same tokens in both themes, except the layout sizes (theme-independent)', () => {
    const themed = (tokens: Record<string, string>) => Object.keys(tokens).filter((name) => !/^(topbar|sidebar)-/.test(name)).sort()
    expect(themed(themes.dark)).toEqual(themed(themes.light))
  })

  it('measure contrast correctly (white on black is 21:1, equal colours 1:1)', () => {
    expect(contrast('#ffffff', '#000000')).toBeCloseTo(21, 5)
    expect(contrast('#2563eb', '#2563eb')).toBeCloseTo(1, 5)
  })

  it('use the brand colour from ui-guidelines for the light primary', () => {
    expect(themes.light.primary).toBe('#2563eb')
  })
})
