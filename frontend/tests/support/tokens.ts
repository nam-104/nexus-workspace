import type { IntegrationToken } from '@/modules/integrations/types'

const DAY = 24 * 60 * 60 * 1000
export const inDays = (days: number): string => new Date(Date.now() + days * DAY).toISOString()

export const token = (overrides: Partial<IntegrationToken> = {}): IntegrationToken => ({
  id: 't1',
  name: 'Đồng bộ ERP',
  abilities: ['employees:read', 'departments:read'],
  last_used_at: '2026-11-18T03:00:00+00:00',
  expires_at: inDays(200),
  created_at: '2026-11-02T00:00:00+00:00',
  created_by_user_id: 'u-me',
  ...overrides,
})

export const SOON_TOKEN = token({ id: 't-soon', name: 'Script báo cáo', abilities: ['workspace:read'], last_used_at: null, expires_at: inDays(10), created_by_user_id: 'u-hoa' })
export const EXPIRED_TOKEN = token({ id: 't-old', name: 'Thử nghiệm cũ', abilities: ['*'], expires_at: inDays(-3), created_by_user_id: 'u-gone' })

export const SECRET = '0198a1c2-0000-7000-8000-000000000009|S3cretValueThatIsLongEnoughToWrapOnAPhoneScreen0123456789'
export const ISSUED = { id: 't-new', name: 'ERP mới', token: SECRET, token_type: 'Bearer', abilities: ['employees:read'], expires_at: inDays(365) }
