import { afterEach, describe, expect, it, vi } from 'vitest'
import { PLACE_KINDS } from '@/modules/projects/memberPlaces'
import { projectsApi } from '@/modules/projects/services/projectsApi'
import { http } from '@/services/http'
import locale from '@/locales/vi.json'
import { candidate, paged, project, projectMember } from '../../support/projects'

afterEach(() => vi.restoreAllMocks())

// What goes over the wire is the contract with the backend (Projects in the Scribe docs).
describe('projectsApi', () => {
  it('reads one, its people and who can be added', async () => {
    const get = vi.spyOn(http, 'get')
    get.mockResolvedValueOnce({ data: project() })
    expect(await projectsApi.get('p/1')).toEqual(project())
    get.mockResolvedValueOnce(paged([projectMember()]))
    await projectsApi.members('p1', { sort: 'role' })
    get.mockResolvedValueOnce(paged([candidate('u1', 'An')]))
    await projectsApi.candidates('p1', { 'filter[q]': 'an' })
    expect(get.mock.calls).toEqual([['/projects/p%2F1'], ['/projects/p1/members', { query: { sort: 'role' } }], ['/projects/p1/member-candidates', { query: { 'filter[q]': 'an' } }]])
  })

  it('changes a project and its people through the endpoint of each', async () => {
    const post = vi.spyOn(http, 'post').mockResolvedValue({ data: project() })
    const patch = vi.spyOn(http, 'patch').mockResolvedValue({ data: project() })
    const remove = vi.spyOn(http, 'delete').mockResolvedValue(undefined)
    const input = { workspace_id: 'w1', code: 'A', name: 'B', description: null }
    expect(await projectsApi.create(input)).toEqual(project())
    await projectsApi.changeStatus('p1', 'ON_HOLD')
    await projectsApi.archive('p1')
    await projectsApi.restore('p1')
    await projectsApi.addMember('p1', 'u1', 'MANAGER')
    await projectsApi.update('p1', { description: null })
    await projectsApi.changeRole('p1', 'u1', 'VIEWER')
    await projectsApi.remove('p1')
    await projectsApi.removeMember('p1', 'u1')
    expect(post.mock.calls).toEqual([['/projects', input], ['/projects/p1/status', { status: 'ON_HOLD' }], ['/projects/p1/archive'], ['/projects/p1/restore'], ['/projects/p1/members', { user_id: 'u1', role: 'MANAGER' }]])
    expect(patch.mock.calls).toEqual([['/projects/p1', { description: null }], ['/projects/p1/members/u1', { role: 'VIEWER' }]])
    expect(remove.mock.calls.map((call) => call[0])).toEqual(['/projects/p1', '/projects/p1/members/u1'])
  })
})

describe('the texts of both kinds of place', () => {
  // The member components build these keys at run time, out of sight of the lint rule for missing keys.
  const sources = import.meta.glob('/src/modules/projects/components/{MembersPanel,AddMembersDialog,MemberRoleDialog}.vue', { query: '?raw', import: 'default', eager: true })
  const code = Object.values(sources).join('\n')
  const named = [...code.matchAll(/say\('(\w+)'/g), ...code.matchAll(/(?:\? |: )'(leaveMessage\w*|noCandidate\w*)'/g)].map((match) => match[1] ?? '')
  const used = [...new Set(named)]

  it.each(Object.entries(PLACE_KINDS))('name every key, role and hint for a %s', (_kind, { words, roles }) => {
    const texts = locale[words] as Record<string, unknown>
    expect(used.length).toBeGreaterThan(30)
    expect(used.filter((key) => typeof texts[key] !== 'string')).toEqual([])
    expect(Object.keys(texts.role as object)).toEqual(roles)
    expect(Object.keys(texts.roleHint as object)).toEqual(roles)
  })
})
