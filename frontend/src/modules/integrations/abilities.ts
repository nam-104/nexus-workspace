// What a token may do inside its workspace. The backend decides the list (sanctum.integration in config/sanctum.php); it is
// repeated here because no endpoint serves it, and a test reads the config so the two cannot drift apart unnoticed.
export const ALL_ABILITIES = '*'
export const SPECIFIC_ABILITIES = ['workspace:read', 'departments:read', 'employees:read'] as const

// The lifetime offered when a token is made: the backend's default and its longest.
export const DEFAULT_DAYS = 365
export const MAX_DAYS = 730

// A token that ends within this many days is flagged in the list.
export const EXPIRING_SOON_DAYS = 30

// A locale key cannot carry ":" so it becomes "_": integrationTokens.abilityLabels.workspace_read.
export const abilityLabelKey = (ability: string): string =>
  ability === ALL_ABILITIES ? 'integrationTokens.abilityAll' : `integrationTokens.abilityLabels.${ability.replaceAll(':', '_')}`

export type ExpiryState = 'expired' | 'soon' | 'ok' | 'none'

// Where an expiry date stands now. A token with no date (the API always gives one today) has no state to flag.
export function expiryState(iso: string | null, now: number = Date.now()): ExpiryState {
  if (iso === null) return 'none'
  const end = new Date(iso).getTime()
  if (Number.isNaN(end)) return 'none'
  if (end <= now) return 'expired'
  return end - now < EXPIRING_SOON_DAYS * 24 * 60 * 60 * 1000 ? 'soon' : 'ok'
}
