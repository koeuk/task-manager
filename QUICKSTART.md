# 🚀 Quick Start Guide

Two processes: the Laravel API and one Angular app. Regular users and admins use the same
app; the admin area lives at `/admin` and only opens for accounts with the `admin` role.

## Starting the Application

### 1. Backend (Laravel API) - Port 8000

```bash
cd backend
php artisan serve --port=8000
```

**Access:** http://localhost:8000 · API docs at http://localhost:8000/docs

---

### 2. Frontend (Angular) - Port 4200

```bash
cd frontend
npm install  # First time only
npm start
```

Or from the repo root: `npm --prefix frontend start`

**Access:** http://localhost:4200

**For everyone:**
- Registration and sign-in
- Dashboard, projects, tasks, calendar, activity log
- Settings (account, security, appearance) and light/dark mode

**Admins only** (http://localhost:4200/admin, or **Admin Panel** in the user menu):
- Admin dashboard with charts
- User management
- Projects, tasks, reports, audit logs, notifications

Admins are taken to `/admin` after signing in. Regular users who open an `/admin` URL are sent
back to their dashboard.

---

## Database Setup (First Time Only)

```bash
cd backend

# Run migrations
php artisan migrate

# (Optional) Seed sample data
php artisan db:seed
```

To make an account an admin:

```bash
php artisan tinker
>>> App\Models\User::where('email', 'you@example.com')->update(['role' => 'admin'])
```

---

## Testing the API

### Register a User
```bash
curl -X POST http://localhost:8000/api/auth/register \
  -H "Content-Type: application/json" \
  -d '{
    "name": "John Doe",
    "email": "john@example.com",
    "password": "password123",
    "password_confirmation": "password123"
  }'
```

### Login
```bash
curl -X POST http://localhost:8000/api/auth/login \
  -H "Content-Type: application/json" \
  -d '{
    "email": "john@example.com",
    "password": "password123"
  }'
```

---

## Ports Summary

| Service | Port | URL |
|---------|------|-----|
| **Backend API** | 8000 | http://localhost:8000 |
| **Frontend** | 4200 | http://localhost:4200 (admin area: `/admin`) |
| **MySQL** | 3306 | localhost:3306 |

---

## System Requirements

- PHP 8.3+
- Composer
- Node.js 22.12+ (22.x LTS) and npm
- MySQL

---

## Common Commands

### Backend
```bash
./vendor/bin/pint             # Format code
composer test                 # Run tests
php artisan scribe:generate   # Generate API docs
php artisan config:clear      # Clear config cache
```

### Frontend
```bash
npm run build   # Production build → backend/public/app
npm test        # Unit tests (Karma)
```

---

## Environment Files

### Backend: `backend/.env`
```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=task_manager
DB_USERNAME=root
DB_PASSWORD=your_password
```

### Frontend: `frontend/src/environments/environment.development.ts`
```typescript
apiUrl: 'http://localhost:8000/api'
```
(`environment.ts` is the production build, which uses relative `/api` because Laravel
serves the app; see Deployment in README.md.)

---

## Troubleshooting

### Backend won't start
- Check if port 8000 is available: `lsof -i :8000`
- Verify database connection in `.env`
- Run `php artisan key:generate`

### Frontend won't start
- Delete `node_modules` and run `npm install` again
- Check if port 4200 is available
- Clear npm cache: `npm cache clean --force`

### Can't open /admin
- Your account needs the `admin` role (see Database Setup)
- Sign out and back in after changing the role

### Database connection error
- Make sure MySQL is running
- Verify credentials in `backend/.env`
- Run migrations: `php artisan migrate`

---

## Next Steps

1. ✅ Start the backend and the frontend
2. 📱 Open http://localhost:4200 and sign in
3. 👑 Admins: open http://localhost:4200/admin
4. 📚 View API docs at http://localhost:8000/docs

**Need help?** See `README.md` and `CLAUDE.md` (technical reference).
