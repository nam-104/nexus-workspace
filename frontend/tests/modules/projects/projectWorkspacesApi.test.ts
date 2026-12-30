import { afterEach, describe, expect, it, vi } from 'vitest'
import { projectsApi } from '@/modules/projects/services/projectsApi'
import { projectWorkspacesApi } from '@/modules/projects/services/projectWorkspacesApi'
import { http } from '@/services/http'
import { candidate, paged, project, workspace, workspaceMember } from '../../support/projects'

afterEach(() => vi.restoreAllMocks())

// What goes over the wire is the contract with the backend (Project workspaces and Projects in the Scribe docs).
describe('projectWorkspacesApi', () => {
  it('reads the list, one, the members, the candidates and the projects with the parameters as they are', async () => {
    const get = vi.spyOn(http, 'get')
    get.mockResolvedValueOnce(paged([workspace()]))
    await projectWorkspacesApi.list({ page: 2, 'filter[q]': 'mob' })
    get.mockResolvedValueOnce({ data: workspace() })
    expect(await projectWorkspacesApi.get('w/1')).toEqual(workspace())
    get.mockResolvedValueOnce(paged([workspaceMember()]))
    await projectWorkspacesApi.members('w1', { sort: 'role' })
    get.mockResolvedValueOnce(paged([candidate('u1', 'An')]))
    await projectWorkspacesApi.candidates('w1', { 'filter[q]': 'an' })
    get.mockResolvedValueOnce(paged([project()]))
    await projectsApi.list({ 'filter[workspace_id]': 'w1' })
    expect(get.mock.calls).toEqual([
      ['/project-workspaces', { query: { page: 2, 'filter[q]': 'mob' } }],
      ['/project-workspaces/w%2F1'],
      ['/project-workspaces/w1/members', { query: { sort: 'role' } }],
      ['/project-workspaces/w1/member-candidates', { query: { 'filter[q]': 'an' } }],
      ['/projects', { query: { 'filter[workspace_id]': 'w1' } }],
    ])
  })

  it('creates, changes only what it is given, and adds or changes a member', async () => {
    const post = vi.spyOn(http, 'post').mockResolvedValue({ data: workspace() })
    const patch = vi.spyOn(http, 'patch').mockResolvedValue({ data: workspace() })
    expect(await projectWorkspacesApi.create({ code: 'A', name: 'B', description: null })).toEqual(workspace())
    await projectWorkspacesApi.addMember('w1', 'u1', 'VIEWER')
    await projectWorkspacesApi.update('w1', { description: null })
    await projectWorkspacesApi.changeRole('w1', 'u1', 'OWNER')
    expect(post.mock.calls).toEqual([['/project-workspaces', { code: 'A', name: 'B', description: null }], ['/project-workspaces/w1/members', { user_id: 'u1', role: 'VIEWER' }]])
    expect(patch.mock.calls).toEqual([['/project-workspaces/w1', { description: null }], ['/project-workspaces/w1/members/u1', { role: 'OWNER' }]])
  })

  it('deletes a workspace and takes a person out by the ids in the address', async () => {
    const remove = vi.spyOn(http, 'delete').mockResolvedValue(undefined)
    await projectWorkspacesApi.remove('w1')
    await projectWorkspacesApi.removeMember('w1', 'u1')
    expect(remove.mock.calls.map((call) => call[0])).toEqual(['/project-workspaces/w1', '/project-workspaces/w1/members/u1'])
  })
})
