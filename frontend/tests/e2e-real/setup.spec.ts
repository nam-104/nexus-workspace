import { test } from '@playwright/test'
import { DEPT_EMAIL, OWNER_EMAIL, OWNER_SLUGS, SOLO_EMAIL, SOLO_SLUG, TEAM, TEAM_OWNER_EMAIL, basePassword, seed, seedDepartmentMember, seedTeam, setPasswordByMail } from './support'

// Prepares the two accounts every other test signs in with: workspaces through the e2e command, then a password
// chosen through the real invitation/reset mail (the same path a person takes), so nothing here writes a password.
test('the test accounts and their workspaces exist, with the password of this run', async ({ page }) => {
  seed(OWNER_EMAIL, ...OWNER_SLUGS)
  seed(SOLO_EMAIL, SOLO_SLUG)
  await setPasswordByMail(page, OWNER_EMAIL, basePassword())
  await setPasswordByMail(page, SOLO_EMAIL, basePassword())
})

// P1-15: the workspace with an owner and a member of each role, each with the password of this run.
test('the team workspace and its members exist, with the password of this run', async ({ page }) => {
  seedTeam()
  for (const email of [TEAM_OWNER_EMAIL, ...Object.values(TEAM).map((member) => member.email)]) {
    await setPasswordByMail(page, email, basePassword())
  }
})

// P2-10: one more member of the team workspace, whose reach (a role of department scope, given by the test) is one department.
test('the department-scope member exists, with the password of this run', async ({ page }) => {
  seedTeam()
  seedDepartmentMember()
  await setPasswordByMail(page, DEPT_EMAIL, basePassword())
})
