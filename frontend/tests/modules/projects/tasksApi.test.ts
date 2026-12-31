import { afterEach, describe, expect, it, vi } from 'vitest'
import { projectsApi } from '@/modules/projects/services/projectsApi'
import { tasksApi } from '@/modules/projects/services/tasksApi'
import { http } from '@/services/http'
import { board, column, paged, sprint, task } from '../../support/projects'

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

  it('reads the board and changes its columns', async () => {
    const get = vi.spyOn(http, 'get').mockResolvedValue({ data: board() })
    const post = vi.spyOn(http, 'post').mockResolvedValue({ data: column('c1', 'A', 'DONE', 1) })
    const patch = vi.spyOn(http, 'patch').mockResolvedValue({ data: column('c1', 'B', 'DONE', 1) })
    const put = vi.spyOn(http, 'put').mockResolvedValue({ data: [] })
    const remove = vi.spyOn(http, 'delete').mockResolvedValue(undefined)
    expect(await projectsApi.board('p1', { 'filter[q]': 'a' })).toEqual(board())
    expect((await projectsApi.createColumn('p1', { name: 'A', status: 'DONE' })).name).toBe('A')
    expect((await projectsApi.renameColumn('p1', 'c1', 'B')).name).toBe('B')
    await projectsApi.orderColumns('p1', ['c2', 'c1'])
    await projectsApi.removeColumn('p1', 'c1', 'c2')
    expect(get.mock.calls).toEqual([['/projects/p1/board', { query: { 'filter[q]': 'a' } }]])
    expect(post.mock.calls).toEqual([['/projects/p1/columns', { name: 'A', status: 'DONE' }]])
    expect(patch.mock.calls).toEqual([['/projects/p1/columns/c1', { name: 'B' }]])
    expect(put.mock.calls).toEqual([['/projects/p1/columns/order', { column_ids: ['c2', 'c1'] }]])
    expect(remove.mock.calls).toEqual([['/projects/p1/columns/c1', { query: { target_column_id: 'c2' } }]])
  })
})
