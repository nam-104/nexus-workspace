import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'
import vi from '@/locales/vi.json'
import { ALL_ABILITIES, abilityLabelKey, DEFAULT_DAYS, expiryState, MAX_DAYS, SPECIFIC_ABILITIES } from '@/modules/integrations/abilities'
import { tokenErrorMessage } from '@/modules/integrations/tokenErrors'
import { ApiError } from '@/services/http'
import { inDays } from '../../support/tokens'

// config/sanctum.php is the source of truth for what a token may do and for how long it lives. Reading it here means a
// change there turns this test red, instead of the form offering something the server refuses (or missing something new).
// Vitest runs from frontend/, the repository root is one level up.
const CONFIG = readFileSync(resolve(process.cwd(), '../backend/config/sanctum.php'), 'utf8')

function configAbilities(): string[] {
  const list = /'integration'\s*=>\s*\[[^\]]*?'abilities'\s*=>\s*\[([^\]]*)\]/s.exec(CONFIG)?.[1] ?? ''
  return [...list.matchAll(/'([^']+)'/g)].map((match) => match[1] as string)
}

const configNumber = (variable: string): number => Number(new RegExp(`'${variable}',\\s*(\\d+)`).exec(CONFIG)?.[1])

describe('abilities of a token', () => {
  it('reads the config of the backend (a parse that finds nothing would pass the other tests for nothing)', () => {
    expect(configAbilities()).toContain('*')
    expect(configAbilities().length).toBeGreaterThanOrEqual(2)
  })

  it('offers exactly what the backend accepts', () => {
    expect([...configAbilities()].sort()).toEqual([ALL_ABILITIES, ...SPECIFIC_ABILITIES].sort())
  })

  it('has a Vietnamese label for each ability', () => {
    const labels = vi.integrationTokens.abilityLabels as Record<string, string>
    for (const ability of SPECIFIC_ABILITIES) expect(labels[abilityLabelKey(ability).split('.').pop() as string]).toBeTruthy()
    expect(abilityLabelKey(ALL_ABILITIES)).toBe('integrationTokens.abilityAll')
  })

  it('offers the default and the longest lifetime of the backend', () => {
    expect(DEFAULT_DAYS).toBe(configNumber('SANCTUM_INTEGRATION_DEFAULT_DAYS'))
    expect(MAX_DAYS).toBe(configNumber('SANCTUM_INTEGRATION_MAX_DAYS'))
  })
})

describe('expiryState', () => {
  it('is expired at and after the moment, soon within 30 days, ok beyond', () => {
    const now = Date.parse('2026-11-20T00:00:00Z')
    expect(expiryState('2026-11-19T00:00:00Z', now)).toBe('expired')
    expect(expiryState('2026-11-20T00:00:00Z', now)).toBe('expired')
    expect(expiryState('2026-12-19T00:00:00Z', now)).toBe('soon')
    expect(expiryState('2026-12-21T00:00:00Z', now)).toBe('ok')
  })

  it('judges by the clock now when none is given', () => {
    expect(expiryState(inDays(-1))).toBe('expired')
    expect(expiryState(inDays(5))).toBe('soon')
    expect(expiryState(inDays(100))).toBe('ok')
  })

  it('has nothing to say about no date or an unreadable one', () => {
    expect(expiryState(null)).toBe('none')
    expect(expiryState('not a date')).toBe('none')
  })
})

describe('tokenErrorMessage', () => {
  const t = (key: string) => `T:${key}`
  const error = (status: number, code: string) => new ApiError({ status, code, message: 'm' })

  it('puts the limit into words', () => {
    expect(tokenErrorMessage(error(409, 'integration_token_limit_reached'), t)).toBe('T:integrationTokens.errorLimit')
  })

  it('leaves what it does not know to the caller', () => {
    expect(tokenErrorMessage(error(422, 'validation_failed'), t)).toBeNull()
    expect(tokenErrorMessage(error(500, 'server_error'), t)).toBeNull()
    expect(tokenErrorMessage(new Error('x'), t)).toBeNull()
  })
})
