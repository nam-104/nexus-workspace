import { afterEach, describe, expect, it, vi } from 'vitest'
import { projectsApi } from '@/modules/projects/services/projectsApi'
import { tasksApi } from '@/modules/projects/services/tasksApi'
import { http } from '@/services/http'
import { paged, sprint, task } from '../../support/projects'

afterEach(() => vi.restoreAllMocks())

// What goes over the wire is the contract with the backend (Tasks, Board columns and Sprints in the Scribe docs).
describe('tasksApi', () => {
  it('reads the tasks, and the columns and sprints of a project', async () => {
    const get = vi.spyOn(http, 'get').mockResolvedValue(paged([task()]))
    expect(await tasksApi.list({ 'filter[project_id]': 'p1' })).toEqual(paged([task()]))
    await projectsApi.columns('p1', { sort: 'position' })
    get.mockResolvedValueOnce(paged([sprint()]))
    await projectsApi.sprints('p1', { page: 1 })
    expect(get.mock.calls).toEqual([['/tasks', { query: { 'filter[project_id]': 'p1' } }], ['/projects/p1/columns', { query: { sort: 'position' } }], ['/projects/p1/sprints', { query: { page: 1 } }]])
  })

  it('creates, changes and moves a task', async () => {
    const post = vi.spyOn(http, 'post').mockResolvedValue({ data: task() })
    const patch = vi.spyOn(http, 'patch').mockResolvedValue({ data: task() })
    expect(await tasksApi.create({ project_id: 'p1', title: 'A' })).toEqual(task())
    expect(await tasksApi.move('t1', { column_id: 'c1', after_task_id: null, board_version: 2 })).toEqual(task())
    expect(await tasksApi.update('t1', { sprint_id: null })).toEqual(task())
    expect(post.mock.calls).toEqual([['/tasks', { project_id: 'p1', title: 'A' }], ['/tasks/t1/move', { column_id: 'c1', after_task_id: null, board_version: 2 }]])
    expect(patch.mock.calls).toEqual([['/tasks/t1', { sprint_id: null }]])
  })
})
