# Task Management System

A full-stack task management application built with Laravel (Backend) and Angular (Frontend).

## Project Structure

```
task-management/
├── backend/       # Laravel REST API (also serves the built frontend)
└── frontend/      # Angular 21 app — user pages + admin area (/admin, admins only)
```

## Features

### User Features
- User registration and authentication
- Create, edit, and delete projects
- Create and manage task lists within projects
- Create, assign, and track tasks
- Add comments to tasks
- Update task status (todo, in_progress, review, completed)
- Set task priorities (low, medium, high, critical)
- Filter and search tasks
- Invite existing accounts to projects with viewer/editor access and seven-day acceptance
- Persistent notification inbox for invitations, assignments, comments, and due dates
- Task checklists with completion progress
- Private task attachments with authenticated downloads (up to 10 MB)
- Daily, weekly, and monthly tasks that generate their next occurrence on completion
- Same-project task dependencies with cycle checks and blocked-completion validation

### Admin Features
- Dashboard with system statistics
- User management
- View reports and analytics
- Monitor project progress
- Track user productivity

## Technology Stack

### Backend (Laravel)
- **Framework**: Laravel 13
- **Database**: MySQL
- **Authentication**: Laravel Sanctum
- **API**: RESTful JSON API

### Frontend (Angular)
- **Framework**: Angular 21
- **One app, two roles**: regular users get the task app; admins also get the admin area at `/admin`
- **UI Library**: Angular Material
- **HTTP Client**: Angular HttpClient
- **CSS Framework**: SCSS
- **Theming**: Light/dark mode with a persisted toggle

## Installation

### Prerequisites
- PHP 8.2+
- Composer
- Node.js 22.12+ (22.x LTS)
- npm
- MySQL

### Backend Setup

1. Navigate to backend directory:
```bash
cd backend
```

2. Install dependencies:
```bash
composer install
```

3. Configure environment:
```bash
cp .env.example .env
```

4. Update `.env` with your database credentials:
```
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=task_manager
DB_USERNAME=your_username
DB_PASSWORD=your_password
```

5. Generate application key:
```bash
php artisan key:generate
```

6. Run migrations:
```bash
php artisan migrate
```

7. Start the server:
```bash
php artisan serve --port=8001
```

### Password recovery

Configure a delivery mailer such as SMTP and a verified sender in `backend/.env`. The log mailer disables password recovery. With a database queue, run `php artisan queue:work` to deliver reset codes. Codes expire after 60 minutes by default. Google-only users can use this flow to set their first password.

### Frontend Setup

```bash
cd frontend
npm install
npm start        # http://localhost:4200
```

Sign in as an admin to reach the admin area at `http://localhost:4200/admin`; regular users are
redirected away from it. From the repo root you can also run `npm --prefix frontend start`.

## API Endpoints

### Authentication
- `POST /api/auth/register` - User registration
- `POST /api/auth/login` - User login
- `POST /api/auth/logout` - User logout
- `GET /api/auth/me` - Get authenticated user
- `PUT /api/auth/profile` - Update profile
- `POST /api/auth/change-password` - Change password

### Projects
- `GET /api/projects` - List all projects
- `POST /api/projects` - Create project
- `GET /api/projects/{id}` - Get project details
- `PUT /api/projects/{id}` - Update project
- `DELETE /api/projects/{id}` - Delete project

### Tasks
- `GET /api/tasks` - List all tasks
- `POST /api/tasks` - Create task
- `GET /api/tasks/{id}` - Get task details
- `PUT /api/tasks/{id}` - Update task
- `DELETE /api/tasks/{id}` - Delete task
- `POST /api/tasks/reorder` - Reorder tasks

### Task Lists
- `GET /api/task-lists` - List all task lists
- `POST /api/task-lists` - Create task list
- `PUT /api/task-lists/{id}` - Update task list
- `DELETE /api/task-lists/{id}` - Delete task list
- `POST /api/task-lists/reorder` - Reorder task lists

### Comments
- `GET /api/tasks/{taskId}/comments` - List task comments
- `POST /api/comments` - Add comment
- `PUT /api/comments/{id}` - Update comment
- `DELETE /api/comments/{id}` - Delete comment

### Admin Endpoints
- `GET /api/admin/dashboard` - Dashboard statistics
- `GET /api/admin/reports` - Generate reports
- `GET /api/admin/users` - List all users
- `PUT /api/admin/users/{id}/role` - Update user role

## User Roles

### User
- Can create and manage their own projects
- Can create and complete tasks
- Can add comments

### Admin
- All user permissions
- Access to admin dashboard
- Can manage all users
- Can view system-wide statistics
- Can generate reports

## Database Schema

The database consists of the following main tables:
- users (with role field for admin/user)
- projects
- task_lists
- tasks
- comments

For detailed schema information, see `backend/DATABASE_SCHEMA.md`

## Development Status

✅ Backend API (Laravel)
- Database migrations
- Models and relationships
- Authentication with Sanctum
- API controllers (projects, task lists, tasks, comments, admin)
- Admin middleware
- CORS configuration

✅ Frontend (Angular, one app)
- Login/register, dashboard, projects (list + detail), tasks, calendar, activity log, settings
- Admin area (`/admin`, admin role only): dashboard with charts, users, projects, tasks, reports,
  audit logs, notifications, settings
- Light/dark mode

## License

This project is open-source software.

## Deployment

Laravel serves everything from one domain, so only the backend is deployed:

| URL | Served from |
|---|---|
| `/api/*`, `/docs`, `/up` | Laravel |
| every other page, including `/admin/...` | `backend/public/app/` (Angular build) |

```bash
cd frontend && npm ci && npm run build          # -> backend/public/app
cd ../backend && composer install --no-dev && php artisan migrate --force
php artisan storage:link && php artisan config:cache && php artisan route:cache
```

Point the web server's document root at `backend/public`. The production build uses the
same-origin relative API URL `/api`, so no domains need configuring.

The app logo is shared across users and browsers. Admins upload or remove it in
**Settings → Appearance**; regular users can only read it. Run migrations before
serving this version to create `app_branding`. An existing browser-only admin logo
is published when that admin next opens the admin area, provided no shared logo
has been configured yet. Users see the updated logo when they load the app again.


### Collaboration setup and behavior

Run `php artisan migrate --force` from `backend/` before serving this version. The
migration adds collaboration tables and recurrence fields without changing existing
project memberships or task data.

- Open **Project → Members** to invite a registered email, change access, remove a
  member, or cancel a pending invitation. The recipient accepts or declines in
  **Notifications**. Invitations expire after seven days. All members can view and
  comment. Invitations and existing members have separate permission checkboxes for
  creating, editing, and deleting tasks; managing board columns; editing project
  details; and inviting/managing members. Inviters can only grant permissions they
  currently hold. Pending invitations are rechecked against the inviter's current
  access when accepted. Existing viewer/editor access is preserved by the permissions
  migration; project deletion remains restricted to the owner and admins. Removing a member unassigns
  their project tasks. Invitations appear in-app and queue an email to the recipient.
- Both notification bells show the persisted unread count and refresh every minute.
  The inbox supports individual and bulk read actions. Assignment and comment
  notifications are delivered to the assignee/creator where applicable, excluding
  the actor and people who no longer have project access.
- Task details contain checklists, attachments, repeat frequency, and blockers.
  Admins can open the same details from the task row's **View task details** action.
  Downloads require a current session and project access. Files are stored under
  `backend/storage/app/private/task-attachments`, never the public storage link.
- Completing a repeating task generates one successor. Dates advance from the old
  dates (or today if no due date), monthly dates clamp to the last valid day, and
  checklist titles carry forward unchecked. Attachments, comments, and dependencies
  stay with the old occurrence. Reopening and completing it again does not create
  another successor. Set the new occurrence's repeat frequency to “Does not repeat”
  to stop a series.
- A task cannot depend on itself, another project's task, or a dependency that
  creates a cycle. All blockers must be completed before the task can be completed.

For invitation emails, set `FRONTEND_URL` to the public website URL (for example,
`https://ticklist.site`) in `backend/.env`. Set `MAIL_MAILER=smtp`, your provider's
`MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_SCHEME` (as required
by your provider), and a verified `MAIL_FROM_ADDRESS` / `MAIL_FROM_NAME`.
The default `MAIL_MAILER=log` only writes emails to the application log; it does
not deliver them. Use `QUEUE_CONNECTION=database`, run the migrations, and keep
`php artisan queue:work --tries=3 --timeout=60` running under a process manager.
After changing settings, run `php artisan config:cache` and `php artisan queue:restart`.
Email jobs are dispatched after the invitation transaction commits and retry
delivery failures. Cancelled, answered, expired, or deleted invitations are skipped
when the worker processes them. Check `php artisan queue:failed` for failed delivery
and use `php artisan queue:retry <id>` after fixing the mail configuration.
The email links to Notifications; signing in with the invited account is required
to accept. Only registered accounts can be invited.

Enable Laravel's scheduler on the deployment host for deadline reminders:

```cron
* * * * * cd /path/to/task-management/backend && php artisan schedule:run >> /dev/null 2>&1
```

`tasks:remind` runs daily at 08:00 in `REMINDER_TIMEZONE` (default `UTC`; for Cambodia,
set `REMINDER_TIMEZONE=Asia/Phnom_Penh` and rebuild the config cache). It creates
in-app reminders for overdue tasks and tasks due within three days, with one reminder
per recipient/task/due-date/calendar-day. Run `php artisan tasks:remind` manually to
verify scheduling. No queue worker or mail service is needed for these notifications.

Preserve `storage/app/private` across deployments and back it up with the database.
For ephemeral hosting, mount persistent storage there before enabling uploads.
Configure PHP's `upload_max_filesize` to at least `10M` and `post_max_size` higher
than `10M`, along with the web server's request-body limit.

### DigitalOcean Spaces uploads

The S3 adapter is included in Composer dependencies. To send new profile photos
and task attachments to Spaces, deploy the code and run `composer install --no-dev
--optimize-autoloader` and `php artisan migrate --force` from `backend/`. Set these
values in the production environment, supplying Spaces credentials privately:

```dotenv
AVATAR_DISK=s3
TASK_ATTACHMENTS_DISK=s3
AWS_ACCESS_KEY_ID=your_spaces_key
AWS_SECRET_ACCESS_KEY=your_spaces_secret
AWS_DEFAULT_REGION=us-east-1
AWS_BUCKET=task-manage-images
AWS_ENDPOINT=https://sgp1.digitaloceanspaces.com
AWS_URL=https://task-manage-images.sgp1.digitaloceanspaces.com
AWS_USE_PATH_STYLE_ENDPOINT=false
```

Run `php artisan config:cache`, then upload a new profile photo. Photos are stored
under `avatars/` as public objects, while `task-attachments/` objects are private
and downloaded through the authenticated API. The key needs object read/write,
delete, and visibility/ACL permissions for this bucket. Keep bucket listing restricted.
Backend uploads do not require browser CORS settings on the bucket.

Each upload records its disk; existing local attachments and photos remain valid
and are not moved automatically. Retain the old local files when deploying.
Without the two upload disk settings, local development keeps using `public` for
avatars and `local` for attachments. The shared app logo is stored in the database.

The existing Laravel scheduler retries failed file deletions every minute using
`uploads:cleanup`; run `php artisan uploads:cleanup` to retry manually after a
Spaces outage. Cleanup records commit with task/project deletion and survive
temporary cloud failures. No queue worker is required.

The backend feature tests run with `php artisan test`; PHP's SQLite PDO extension
is required for the isolated in-memory test database.
