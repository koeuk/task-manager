# CLAUDE.md

Task management monorepo: a Laravel REST API plus one Angular 18 app in `frontend/`. The app
serves both regular users and admins; the admin area lives inside it, separated by role.
There is no workspace tooling — backend and frontend are installed and run independently.

## Layout

| Path | What | Runs on |
|---|---|---|
| `backend/` | Laravel 13.8 API (PHP 8.3, Sanctum, MySQL) | `:8000` |
| `frontend/` | Angular 18 app (Material, Tailwind, chart.js) | `:4200`, calls `:8000` |
| `frontend/src/app/admin/` | Admin area, routed at `/admin/*` | same app |

**Production is a single Laravel deployment.** `npm run build` writes the app to
`backend/public/app/` (served at `/`, assets at `/app/` via `deployUrl`). `routes/web.php` +
the invokable `SpaController` return its `index.html` for every page URL (including `/admin/...`),
excluding `api|docs|sanctum|storage|up`. The build is gitignored.

Environments follow the Angular convention: `environment.ts` is **production** and uses the
same-origin relative `apiUrl` `/api`; `environment.development.ts` is local and is swapped in by
`ng serve` via `fileReplacements`. Never hard-code `localhost` in app code.
`CORS_ALLOWED_ORIGINS` in `.env` only matters for cross-origin setups such as local dev (`:4200`).

## Commands

```bash
# backend
cd backend
php artisan serve --port=8000     # what the frontend expects
php artisan migrate
composer test                     # clears config, then artisan test
./vendor/bin/pint                 # formatter — run before committing PHP
php artisan scribe:generate       # regenerates API docs at /docs

# frontend (or from the repo root: npm --prefix frontend <script>)
cd frontend
npm start                         # ng serve on :4200; admin area at /admin
npm run build                     # writes into backend/public/app
npm test                          # Karma (ChromeHeadless needs CHROME_BIN)
```

## Domain model

`backend/app/Models/` — five entities:

```
User ──< Project ──< TaskList ──< Task ──< Comment
         (owner_id; created_by / assigned_to point at User)
         (project_user pivot = members, role member|editor)
```

- **Task** — priority `low|medium|high|critical`, status `todo|in_progress|review|completed`,
  plus `position` for drag-ordering and `completed_at`.
- **Project** — status `planning|active|on_hold|completed|archived`. Has an `owner_id` and a
  `project_user` member pivot (see Authorization). Also carries a nullable `workspace_id`
  that nothing uses; it's a placeholder, not a live feature.
- **User** — role `user|admin`, `isAdmin()` helper. Note this model configures itself with
  PHP attributes (`#[Fillable]`, `#[Hidden]`) rather than the usual `$fillable` properties.

Cascade behavior lives in `backend/database/migrations/2026_06_28_*`: task_lists and tasks
cascade with their project; `task_list_id` and `assigned_to` null out.

## Authorization — the project is the boundary

Everything hangs off `Project`, in `backend/app/Models/Project.php`:

- `scopeVisibleTo($user)` — filters a query to owned + member projects. **Admins are
  deliberately unscoped**, because the admin panel calls these same controllers.
- `isVisibleTo($user)` — read check.
- `isWritableBy($user)` — write check. Owner, `editor` pivot role, or admin. Plain
  `member` is read-only.

Every controller routes through these rather than checking `Auth::id()` directly, including
nested resources (`TaskListController` and `TaskController` check `$task->project`, and
`CommentController` reaches through `task.project`). Follow that when adding endpoints.

One firm convention: **an invisible resource returns 404, not 403**, so IDs can't be probed.
403 is only for "you can see this but may not change it." Reorder endpoints validate every
ID in the batch *before* mutating anything, so a mixed owned/foreign payload can't partially
apply. Project delete is owner-only, stricter than `isWritableBy`.

## API

Everything is declared in `backend/routes/api.php`:

- Public, `throttle:10,1` — `POST /api/auth/{register,login,forgot-password,reset-password}`
- `auth:sanctum` + `throttle:60,1` — auth profile endpoints, `apiResource` for projects /
  task-lists / tasks / comments, plus `GET /api/dashboard`
- `/api/admin/*` behind `App\Http\Middleware\IsAdmin` — dashboard, reports, user CRUD,
  role change, password reset

Controllers are deliberately thin: **no Form Requests and no API Resources**. Validation is
inline and Eloquent models are returned directly. Match that style rather than introducing a
resource layer for one endpoint. Scribe docblocks (`@group`, `@bodyParam`, `@response`) on the
controllers are the source for `/docs`.

Mail driver is `log`, so password-reset tokens land in `storage/logs`, not an inbox.

## Frontend conventions

Standalone components, lazy `loadComponent` routes, `core/{services,guards,interceptors,models,utils}`,
`features/<domain>/<component>/`, `layouts/`, `shared/`. No NgRx — state is root-provided services
holding RxJS `BehaviorSubject`s (`AuthService.currentUser$`, `ThemeService.isDark$`, admin's
`AppSettingsService.settings$`). Components call the HTTP services directly and keep local state.

The admin area (`src/app/admin/`) was a separate app and keeps its own
`core/ features/ layouts/ shared/` tree, routes in `admin/admin.routes.ts`, and its own
`AdminLayoutComponent`. Its `core/services/{auth,theme,toast}.service.ts` are **re-exports** of the
main services — one session, one theme. Its other services (project, task, user, dashboard,
audit-log, notification, app-settings) are admin-specific. Absolute links inside it must start with
`/admin/`.

Shared helpers — use them, don't hand-roll:

- `core/utils/date-utils.ts` — `parseApiDate` / `toDateString`. API dates are parsed through these
  to avoid the UTC day-shift that caused several past fixes.
- `core/utils/task-meta.ts` — status/priority labels and colors (admin: `admin/core/utils/task-meta.ts`).
- `core/utils/time-utils.ts` — `relativeTime()` ("5m ago"); admin has its own copy.

## Auth — read before touching

One sign-in for everyone (landing page / login dialog). Admins land on `/admin` after login.

- `authGuard` protects signed-in routes; unauthenticated visitors go to `/landing`.
- `adminGuard` (`core/guards/admin.guard.ts`) protects `/admin/*`: non-admins are sent to
  `/dashboard`. On a hard refresh it fetches the profile before deciding. This is UX only — the
  real boundary is the `IsAdmin` middleware on `/api/admin/*`.

The Sanctum bearer token is stored in `localStorage` under `auth_token`. The `AuthInterceptor`
injects `Injector` rather than `AuthService` to break a construction cycle, and skips 401-logout
for `/auth/*` URLs — both intentional. Changing a password does not ask for the current password
(product decision); it signs out every other session.

## Known gaps

Worth knowing before you trust something, and fair game to fix if asked:

- **Pre-existing projects are shared with everyone.** The ownership migration backfilled every
  old project as `editor` for every existing user, to avoid yanking access at migration time.
  Only projects created after `2026_07_19` get the tighter default.
- **No real tests.** `backend/tests/` holds the untouched Laravel stubs; the Angular apps have
  Karma configured but no specs. Only `DatabaseSeeder` and `UserFactory` exist — no domain seeders.
- `README.md` says Laravel 11 (it's 13.8) and `.env.example` still ships sqlite (it's MySQL).
  The four planning docs (`API_PLAN.md`, `ADMIN_PLAN.md`, `USER_PLAN.md`,
  `backend/DATABASE_SCHEMA.md`) describe an `api.service.ts`, an `error.interceptor.ts`, and
  separate model files that were never built or got merged. Trust the code over the docs.
