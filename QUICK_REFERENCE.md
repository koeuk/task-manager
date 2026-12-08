# 🚀 Quick Reference Card

## Start Everything
```bash
# Terminal 1: Backend
cd backend && php artisan serve --port=8000

# Terminal 2: User App
cd user && npm start

# Terminal 3: Admin Panel
cd admin && npm start -- --port 4201
```

## Access Points
| Service | URL |
|---------|-----|
| Backend API | http://localhost:8000 |
| User App | http://localhost:4200 |
| Admin Panel | http://localhost:4201 |

## Test API
```bash
# Health check
curl http://localhost:8000/api

# Get branding
curl http://localhost:8000/api/branding

# Login
curl -X POST http://localhost:8000/api/auth/login \
  -H "Content-Type: application/json" \
  -d '{"email":"admin@example.com","password":"password"}'
```

## Collaboration Features (NEW!)

### Invite User to Project
```bash
POST /api/projects/{id}/invitations
{
  "user_id": 2,
  "role": "editor"
}
```

### Accept Invitation
```bash
POST /api/invitations/{id}/respond
{
  "action": "accept"
}
```

### Add Checklist to Task
```bash
POST /api/tasks/{id}/checklist
{
  "title": "Review documentation"
}
```

### Upload File to Task
```bash
POST /api/tasks/{id}/attachments
(multipart form data)
```

### Add Task Dependency
```bash
POST /api/tasks/{id}/dependencies
{
  "depends_on_id": 5
}
```

### Get Notifications
```bash
GET /api/notifications
```

## Fix Branding 404
```bash
cd backend
php artisan route:cache
php artisan config:cache
php artisan serve --port=8000
```

## Database
```bash
# Run migrations
php artisan migrate

# Check status
php artisan migrate:status

# Access MySQL
mysql -u root -pkoeuk task_manager
```

## Troubleshooting

| Issue | Fix |
|-------|-----|
| Routes not found | `php artisan route:cache` |
| Config issues | `php artisan config:cache` |
| Port in use | Change port or kill process |
| CORS error | Check `config/cors.php` |
| Auth error | Verify token in localStorage |

## Documentation Files
- **STATUS_SUMMARY.md** - Current system status
- **COLLABORATION_GUIDE.md** - Full API guide
- **BRANDING_FIX.md** - Logo upload fix
- **QUICKSTART.md** - Detailed startup guide
- **API_PLAN.md** - API documentation
- **CLAUDE.md** - Technical reference

## Create Admin User
```bash
cd backend
php artisan tinker
```
```php
\App\Models\User::create([
    'name' => 'Admin',
    'email' => 'admin@example.com',
    'password' => bcrypt('password'),
    'role' => 'admin'
]);
```

## System Requirements
- ✅ PHP 8.4.20
- ✅ Composer 2.7.1
- ✅ Node.js 22.22.2
- ✅ npm 10.9.7
- ✅ MySQL (port 3306)

## Key Features
✅ Authentication with JWT
✅ Project & Task Management
✅ **Team Invitations**
✅ **Multiple Assignees**
✅ **Checklist Items**
✅ **File Attachments**
✅ **Task Dependencies**
✅ **Notifications**
✅ **Activity Logs**
✅ **Logo/Branding Upload**

**Backend Status:** ✅ 100% Complete
**Frontend Status:** 🔶 Needs collaboration UI
