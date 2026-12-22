import type { RouteLocationNormalizedLoaded } from 'vue-router'

/** The session a route shows, itself or one of its runs; null on a page that shows none. */
export function sessionIdOf(route: Pick<RouteLocationNormalizedLoaded, 'name' | 'params'>): string | null {
  return route.name === 'session' || route.name === 'run' ? String(route.params.id) : null
}
