import { QueryClient } from '@tanstack/vue-query'
import { isApiError } from '@/services/http'

// A request the server refused for the person (4xx) will not work the second time either, so only server trouble is retried.
// networkMode "always": offline, a request is sent anyway and fails with the "network" message. The default would park it
// ("paused") and a list would sit on an empty state that says nothing is there; the strip of OfflineBanner says why.
export function createQueryClient(): QueryClient {
  return new QueryClient({
    defaultOptions: {
      queries: { retry: (count, error) => count < 2 && !(isApiError(error) && error.status < 500), refetchOnWindowFocus: false, networkMode: 'always' },
      mutations: { networkMode: 'always' },
    },
  })
}
