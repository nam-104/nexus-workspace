# Nexus Workspace - Rules for AI coding agents

Read this file before working. Details: `docs/ui-ux/ui-guidelines.md` (UI), `docs/plan/` (build plan, one file per phase), `docs/architecture/` (architecture and blueprint), `docs/database/` (schema).

Stack: Laravel + PostgreSQL (RLS) backend in `backend/`; Vue 3 + TypeScript (strict) + Vite + Tailwind + Pinia frontend in `frontend/`; Lucide icons. Architecture: `docs/architecture/architecture-blueprint.md`.

## Workflow
- Work task by task following `docs/plan/`. A task is done only when both "Kiểm tra task" and "Kiểm tra chéo" pass. Update the progress table and save evidence in `docs/evidence/<task-id>/`.
- Do not claim "done" without running the tests. If something could not be run, say so.
- Do not commit, push or open merge requests unless the user explicitly asks. Never add `Co-Authored-By` or "Generated with" lines.
- Never put passwords, tokens or keys in code, docs or memory. Use environment variables.
- "Hide" a feature = gate it behind a flag; do not delete code.
- Read surrounding code first and follow its style (naming, comment density, structure).

## Critical review after confirmation
- After the user confirms a plan or approach, do not start implementing right away. First reply with a short critical review: risks, weak assumptions, missed edge cases (tenant isolation, permissions, performance, migrations), conflicts with `docs/plan/`, architecture or security rules, and a better alternative if one exists.
- If a concern is significant, stop and wait for the user's decision. If concerns are minor, list them, say how they will be handled, then proceed.
- If there are no real concerns, say so in one line and proceed. Do not invent objections.

## Backend architecture (Modular Monolith + feature modules + layers)
- Code lives in `backend/app/Modules/<Module>/` with layers Presentation, Application, Domain, Infrastructure; shared kernel in `backend/app/Shared/`. Not every module needs every folder.
- A module may use another module only through its public surface: `Modules\<X>\Contracts\*` and `Modules\<X>\Events\*`. Never import another module's Model, Repository, Application, Domain, Infrastructure or Presentation code.
- `Shared` depends on no module. Use interfaces in `Shared\Contracts` for reverse direction (e.g. `LimitChecker`). No circular dependencies; use Domain Events to notify the other way.
- Each module owns its tables and business logic. Cross-module DB foreign keys are allowed for integrity; cross-module code access is not.
- No business logic in Controllers (receive request, call UseCase, return Resource) and little in Eloquent Models.
- Request validation (shape) goes in FormRequest; business validation goes in the UseCase.
- Transactions are managed in the UseCase when several writes happen (they nest in the request transaction); events/jobs are `afterCommit`.
- Repository is optional: only for complex queries, transaction control, complex tenant/data-scope logic. Do not create Repository/Interface/DTO without a real reason.
- Do not create `BaseService`, `BaseRepository` or a generic CRUD framework.
- Test module boundaries (Deptrac + Pest architecture tests), permissions and tenant isolation.

## Shared foundation (`backend/app/Shared/`)
Read `docs/architecture/shared-foundation.md`. `Shared` is technical infrastructure only, never business logic (payroll, leave, task-transition rules stay in their module).
- Add to `Shared` only with at least two real users or a recorded architectural reason; create folders only when the first component needs them.
- `Shared` never depends on a business module. Do not create `Helper.php`, `CommonService`, `BaseService` or `Utils` catch-alls.
- Helper = small pure stateless function; anything needing DB/Redis/config/keys is a Service (injected). Formatter = display only (exports, mail, PDF), Normalizer = canonical form before storing. Traits only for small stable behavior, never business logic.
- Never write your own crypto, hashing, random-token or HTML-sanitizing algorithm; use the framework or an approved library. Passwords use Laravel `Hash` (Argon2id) directly.
- API returns structured data (money as integer minor units + currency, UTC ISO 8601 dates); formatting for display belongs to the frontend.
- Do not wrap Laravel (Cache, Mail, Queue, Storage, transactions) mechanically. Every `Shared` component has unit tests.

## Security and performance (mandatory standards)
Read `docs/security/security-policy.md`, `docs/security/tenant-isolation.md`, `docs/architecture/performance-guidelines.md`. Do not add security libraries or mechanisms on your own judgment.
- Classify data (Public/Internal/Confidential/Sensitive). Confidential/Sensitive data (salary, contract, national ID, secrets) gets its own permission (e.g. `employee.salary.view`), application-level encryption, and audit; hiding a button is never protection.
- Never trust `tenant_id` from request body/query. Never put `tenant_id` or sensitive fields in `$fillable`; never use `$guarded = []`. Cross-tenant resource access returns 404.
- Passwords: Argon2id. Never log passwords, tokens, secrets or full personal data. Secrets only via environment variables.
- Every list endpoint: paginated (default 20, max 100), filters/sort through a whitelist, response fields through API Resources only; no N+1.
- Every foreign-key column has an index leading with it; tenant tables use composite indexes starting with `tenant_id`.
- Cache keys carry the tenant (`t:{tenant_id}:...`); permission caches are versioned and invalidated on change; do not cache membership long-term or cache sensitive data just for speed.
- Queue jobs carry `tenant_id`, are idempotent, retry with backoff, and reset all tenant/user context after running. Long or external work goes to queues, not the request.
- New endpoints must pass the cross-tenant route sweep (tag `sec`). Optimize only from measurements (`EXPLAIN ANALYZE`, query counts, k6).

## Multi-tenancy (backend)
- Every tenant table: `tenant_id NOT NULL`, `UNIQUE (tenant_id, id)`, composite FKs, RLS enabled and forced, `BelongsToTenant`.
- The app connects as `nexus_app` (non-owner, no BYPASSRLS). RLS tests must run as that role.
- `X-Tenant-ID` is only a request; membership is verified on every request. Never trust it alone.
- Background jobs/commands carry `tenant_id` and restore the context before running.
- Keep the request transaction short: no external I/O (mail, webhooks, payments, uploads) inside it; use queue jobs.

## UI/UX
### General
- Follow the design system; reuse shared components; do not duplicate them.
- Keep business logic out of shared UI components; module code lives in `modules/<name>/`.
- Shared components never import from modules.
- Do not add UI libraries without approval.

### Sources of truth and external skills
- The docs in `docs/ui-ux/*` (`design-system.md`, `component-catalog.md`, `interaction-patterns.md`, `responsive-guidelines.md`, `accessibility.md`) and the existing base components always win over any external UI skill; never change a token, layout or pattern that is already agreed.
- External UI skills (`web-design-guidelines`, `impeccable`) are for supplementary review only (accessibility, spacing, visual hierarchy). Never apply React or Next.js skills or patterns (such as `vercel-composition-patterns`) to this Vue 3 codebase.
- A screen that calls a new API maps every business error (409, 422, 403) and the data scope as the OpenAPI describes them, and is checked against the real API, not only against mocks.

### Icons & actions
- Use Lucide icons only. Never emoji or characters as icons.
- Icon-only buttons for common table actions (View `eye`, Edit `pencil`, Delete `trash-2`, More `ellipsis`, Copy `copy`, Download `download`).
- Every icon-only button needs a tooltip, `aria-label` and a clickable area of at least 36x36px.
- Primary actions (Create, Save, Submit) use icon + text.
- Destructive actions require a confirmation dialog.

### Buttons
- Primary (one per area), Secondary, Ghost (toolbar/table), Danger (destructive).
- Always implement loading (blocks double submit) and disabled states.

### Layout, tables, forms
- All authenticated pages use the shared layouts, page header and breadcrumb.
- Lists: reuse `BaseTable` and `BasePagination`; search above the table; filters in popover/dropdown; action column right-aligned; filters/sort/page kept in the URL.
- Forms: visible labels above inputs, errors next to fields (not color alone), placeholder is not a label, keep values on validation errors, block duplicate submit.
- Use shared dialog/drawer; no modal for complex multi-step flows.

### Styling & responsive
- Use CSS variables/design tokens; no hardcoded colors; support light and dark.
- One business status = one color everywhere (`BaseStatus`).
- Desktop, tablet and mobile (375/768/1280/1920). Tables need a mobile strategy; forms become one column.

### Hard rules
1. No `window.alert/confirm/prompt`; use Toast and ConfirmDialog.
2. No API calls inside shared UI components; use `services/` and composables.
3. Hiding a button by permission is convenience only; the backend must still authorize.
4. User-facing text goes through i18n.
5. TypeScript strict; avoid `any`.

### Before finishing a UI task
- Verify loading, empty, error and success states.
- Verify permission-based visibility for each role.
- Verify responsive behavior at 4 viewports.
- Verify keyboard navigation and focus states; run axe.
- Take screenshots, open and inspect them, save to `docs/evidence/<task-id>/`.
- Run lint, `vue-tsc`, unit tests and Playwright.
