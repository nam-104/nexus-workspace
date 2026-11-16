import 'vue-router'

// What a route declares for the guards (src/app/router/guards.ts).
declare module 'vue-router' {
  interface RouteMeta {
    // public: anyone. guest: only people not signed in (sign-in pages). user: signed in, no workspace needed.
    // tenant (the default): signed in with a workspace chosen and its permissions known.
    access?: 'public' | 'guest' | 'user' | 'tenant'
    // The permission (any of them, when a list) the page needs; without it the person lands on the 403 page.
    permission?: string | string[]
    // Locale key of the title of a placeholder page, until the real page exists (P1-14 onwards).
    titleKey?: string
  }
}
