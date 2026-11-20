import { test } from '@playwright/test'
import { OWNER_EMAIL, OWNER_SLUGS, SOLO_EMAIL, SOLO_SLUG, basePassword, seed, setPasswordByMail } from './support'

// Prepares the two accounts every other test signs in with: workspaces through the e2e command, then a password
// chosen through the real invitation/reset mail (the same path a person takes), so nothing here writes a password.
test('the test accounts and their workspaces exist, with the password of this run', async ({ page }) => {
  seed(OWNER_EMAIL, ...OWNER_SLUGS)
  seed(SOLO_EMAIL, SOLO_SLUG)
  await setPasswordByMail(page, OWNER_EMAIL, basePassword())
  await setPasswordByMail(page, SOLO_EMAIL, basePassword())
})
