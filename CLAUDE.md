# CLAUDE.md

Task management monorepo: a Laravel REST API plus two separate Angular 18 frontends under `frontend/`.
There is no workspace tooling — each app has its own manifest and is installed/run independently.

## Layout

| Path | What | Runs on |
|---|---|---|
| `backend/` | Laravel 13.8 API (PHP 8.3, Sanctum, MySQL) | `:8000` |
| `frontend/admin/` | Angular 18 admin panel (chart.js) | `:4201`, calls `:8000` |
| `frontend/user/` | Angular 18 end-user app (chart.js) | `:4200`, calls `:8000` |

In development both frontends point at the same API (`:8000`). One backend process serves both.

**Production is a single Laravel deployment.** `npm run build` writes the user app to
`backend/public/app/` (served at `/`, assets at `/app/` via `deployUrl`) and the admin panel to
`backend/public/admin/` (`baseHref /admin/`). `routes/web.php` + `SpaController` return the right
`index.html` for page URLs, excluding `api|docs|sanctum|storage|up`. Both builds are gitignored.

Environments follow the Angular convention: `environment.ts` is **production** and uses
same-origin relative URLs (`/api`, `/`, `/admin/`); `environment.development.ts` is local and is
swapped in by `ng serve` via `fileReplacements`. Both carry `apiUrl`, `userAppUrl` and
`adminAppUrl`; never hard-code `localhost` in app code. Links between the apps go through
`core/utils/app-link.ts`, which only appends `?token=` across origins (local dev ports).
`CORS_ALLOWED_ORIGINS` in `.env` only matters for cross-origin setups such as local dev.

## Commands

```bash
# backend
cd backend
php artisan serve --port=8000     # what both frontends expect
php artisan migrate
composer test                     # clears config, then artisan test
./vendor/bin/pint                 # formatter — run before committing PHP
php artisan scribe:generate       # regenerates API docs at /docs

# frontends (identical scripts in frontend/admin/ and frontend/user/)
npm start                         # ng serve, defaults to :4200
npm start -- --port 4201          # admin — no port is set in angular.json
npm run build                     # writes into backend/public/{app,admin}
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

Both apps: standalone components, lazy `loadComponent` routes, `core/{services,guards,interceptors,models,utils}`
and `features/<domain>/<component>/`. No NgRx — state is root-provided services holding RxJS
`BehaviorSubject`s (`AuthService.currentUser$`, `ThemeService.isDark$`, admin's `AppSettingsService.settings$`).
Components call the HTTP services directly and keep local state.

Two shared modules in `frontend/user/` that exist to prevent recurring bugs — use them, don't hand-roll:

- `frontend/user/src/app/core/utils/date-utils.ts` — `parseApiDate` / `toDateString`. API dates are
  parsed through these to avoid the UTC day-shift that caused several past fixes.
- `frontend/user/src/app/core/utils/task-meta.ts` — status/priority labels and colors, centralized.

`frontend/admin/` has no equivalents; the two frontends duplicate their models and services rather
than sharing a library. That's the existing state, not a target to refactor toward.

## Auth — read before touching

The two apps authenticate very differently.

**Admin** has a real login and rejects non-`admin` roles client-side in `auth.service.ts`.

**User requires authentication.** Routes are protected by `authGuard` which redirects unauthenticated visitors to `/landing`. Users must sign in or register to access the dashboard and their projects/tasks.

Both apps store the Sanctum bearer token in `localStorage` under `auth_token`. In production
they share one origin, so they share that session: admin must **not** call `logout()` for a valid
non-admin session (it would revoke the user app's token too) — it just treats it as no access. The
`AuthInterceptor` injects `Injector` rather than `AuthService` to break a construction cycle,
and skips 401-logout for `/auth/*` URLs — both intentional.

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
