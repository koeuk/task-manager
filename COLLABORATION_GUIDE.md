# 🤝 Team Collaboration Features Guide

## Overview

Your Task Management System already includes comprehensive team collaboration features! Here's everything you can do:

---

## ✅ Available Features

### 1. **Project Team Management** 👥

#### Invite Users to Projects
```bash
POST /api/projects/{projectId}/invitations
```

**Request:**
```json
{
  "user_id": 2,
  "role": "editor"  // or "member"
}
```

**Response:**
```json
{
  "id": 1,
  "project_id": 1,
  "user_id": 2,
  "invited_by": 1,
  "role": "editor",
  "status": "pending",
  "expires_at": "2024-12-16T10:00:00Z"
}
```

#### View Project Members
```bash
GET /api/projects/{projectId}/members
```

#### Update Member Role
```bash
PUT /api/projects/{projectId}/members/{userId}
```

**Request:**
```json
{
  "role": "editor"  // or "member"
}
```

#### Remove Team Member
```bash
DELETE /api/projects/{projectId}/members/{userId}
```

---

### 2. **Invitation Management** 📨

#### View Your Invitations
```bash
GET /api/notifications
```
Includes pending project invitations

#### Respond to Invitation
```bash
POST /api/invitations/{invitationId}/respond
```

**Request:**
```json
{
  "action": "accept"  // or "reject"
}
```

#### Cancel Invitation (Owner/Inviter Only)
```bash
DELETE /api/projects/{projectId}/invitations/{invitationId}
```

---

### 3. **Task Collaboration Features** ✅

#### Checklist Items
Add subtasks/checkpoints within a task:

```bash
# Add checklist item
POST /api/tasks/{taskId}/checklist
{
  "title": "Review documentation"
}

# Update checklist item
PATCH /api/tasks/{taskId}/checklist/{itemId}
{
  "completed": true
}

# Delete checklist item
DELETE /api/tasks/{taskId}/checklist/{itemId}
```

#### File Attachments 📎
```bash
# Upload attachment
POST /api/tasks/{taskId}/attachments
(multipart form data with file)

# Download attachment
GET /api/tasks/{taskId}/attachments/{attachmentId}

# Delete attachment
DELETE /api/tasks/{taskId}/attachments/{attachmentId}
```

#### Task Dependencies 🔗
Link tasks that must be completed in order:

```bash
# Add dependency (task A depends on task B)
POST /api/tasks/{taskId}/dependencies
{
  "depends_on_id": 5
}

# Remove dependency
DELETE /api/tasks/{taskId}/dependencies/{dependencyId}
```

---

### 4. **Notifications** 🔔

Real-time collaboration notifications:

```bash
# Get all notifications
GET /api/notifications

# Mark notification as read
POST /api/notifications/{notificationId}/read

# Mark all as read
POST /api/notifications/read-all
```

**Notification Types:**
- Project invitations
- Task assignments
- Comments on your tasks
- Checklist completions
- File uploads
- Dependency completions

---

### 5. **Activity Logs** 📊

Track all team activities:

```bash
# Global activity feed
GET /api/activities

# Project-specific activities
GET /api/projects/{projectId}/activities

# Task-specific activities
GET /api/tasks/{taskId}/activities

# Admin audit logs (admin only)
GET /api/admin/audit-logs
```

---

### 6. **Recurring Tasks** 🔄

Tasks can repeat automatically:

```bash
POST /api/tasks
{
  "title": "Weekly team meeting",
  "recurrence": "weekly"  // daily, weekly, monthly
}
```

---

## 🔐 Permissions & Roles

### Project Roles

| Role | Permissions |
|------|------------|
| **Owner** | Full control: invite/remove members, change roles, delete project |
| **Editor** | Create/edit/delete tasks, assign team members, add comments |
| **Member** | View project, view tasks, add comments (read-only) |

### Team Member Rules

✅ **Can Do:**
- Owners can invite new members
- Editors can manage tasks and assign work
- Members can comment and collaborate
- All members receive notifications

❌ **Cannot Do:**
- Members cannot edit tasks
- Non-owners cannot remove team members
- Cannot invite users who aren't registered
- Invitations expire after 7 days

---

## 📱 Database Schema

### New Tables

1. **project_invitations**
   - Tracks pending/accepted/rejected invitations
   - Links to user and project
   - Has expiration date

2. **app_notifications**
   - Persistent notification inbox
   - Links to projects, tasks, invitations
   - Track read/unread status

3. **task_checklist_items**
   - Subtasks within a task
   - Completion tracking

4. **task_attachments**
   - Files attached to tasks
   - Tracks uploader, file metadata

5. **task_dependencies**
   - Task relationships (must complete before)
   - Prevents circular dependencies

---

## 🎯 Usage Examples

### Example 1: Creating a Team Project

```bash
# 1. Create project (as owner)
POST /api/projects
{
  "name": "Website Redesign",
  "description": "Q1 2024 redesign project"
}

# 2. Invite team members
POST /api/projects/1/invitations
{
  "user_id": 2,
  "role": "editor"
}

POST /api/projects/1/invitations
{
  "user_id": 3,
  "role": "member"
}

# 3. Members accept invitations
POST /api/invitations/1/respond
{
  "action": "accept"
}
```

### Example 2: Collaborative Task

```bash
# 1. Create task with checklist
POST /api/tasks
{
  "project_id": 1,
  "title": "Design homepage mockup",
  "assigned_to": 2
}

# 2. Add checklist items
POST /api/tasks/1/checklist
{"title": "Create wireframes"}

POST /api/tasks/1/checklist
{"title": "Get client feedback"}

# 3. Upload design files
POST /api/tasks/1/attachments
(upload file)

# 4. Add comment
POST /api/comments
{
  "task_id": 1,
  "comment": "First draft ready for review!"
}
```

### Example 3: Task Dependencies

```bash
# Task 2 depends on Task 1
POST /api/tasks/2/dependencies
{
  "depends_on_id": 1
}

# Task 3 depends on Task 2
POST /api/tasks/3/dependencies
{
  "depends_on_id": 2
}

# Result: Must complete 1 → 2 → 3 in order
```

---

## 🔧 Configuration

### File Upload Settings

Edit `backend/config/uploads.php`:

```php
return [
    'logo_disk' => env('LOGO_DISK', 'public'),
    'attachment_disk' => env('ATTACHMENT_DISK', 'public'),
    'max_attachment_size' => 10 * 1024 * 1024, // 10MB
];
```

### Notification Settings

Notifications are stored in database and can be:
- Fetched via API
- Marked as read individually or in bulk
- Filtered by type or project

---

## 🐛 Troubleshooting

### Branding/Logo Upload 404 Error

**Problem:** Getting 404 on `/api/admin/branding`

**Solution:**
```bash
cd backend

# Clear and cache routes
php artisan route:clear
php artisan route:cache

# Clear config
php artisan config:clear
php artisan config:cache

# Restart server
php artisan serve --port=8000
```

**Test endpoint:**
```bash
curl http://localhost:8000/api/branding
# Should return: {"appLogo":"..."}
```

### Invitations Not Working

1. Check invitation hasn't expired (7 days)
2. Verify user exists in system
3. Check inviter has owner/editor permission
4. Ensure project exists and is accessible

### Notifications Not Showing

1. Check `/api/notifications` endpoint
2. Verify auth token is valid
3. Check database table `app_notifications`

---

## 📚 API Reference Summary

| Endpoint | Method | Description |
|----------|--------|-------------|
| `/api/projects/{id}/members` | GET | List team members |
| `/api/projects/{id}/invitations` | POST | Invite user |
| `/api/invitations/{id}/respond` | POST | Accept/reject |
| `/api/tasks/{id}/checklist` | POST | Add checklist item |
| `/api/tasks/{id}/attachments` | POST | Upload file |
| `/api/tasks/{id}/dependencies` | POST | Add dependency |
| `/api/notifications` | GET | Get notifications |
| `/api/activities` | GET | Activity feed |
| `/api/admin/branding` | PUT | Update logo (admin) |

---

## 🎨 Frontend Integration

### Admin Panel Features
- ✅ Dashboard with KPIs
- ✅ User management
- ✅ Activity audit logs
- ✅ System branding/logo upload

### User App Features  
- ✅ Project collaboration
- ✅ Task assignments
- ✅ Comments
- ✅ Notification inbox
- ⏳ File attachments (UI pending)
- ⏳ Checklist items (UI pending)
- ⏳ Task dependencies (UI pending)

---

## 🚀 Next Steps

To fully utilize collaboration features:

1. **Update Frontend** - Add UI for:
   - Project member management
   - Invitation acceptance
   - Checklist items
   - File attachments
   - Task dependencies

2. **Add Email Notifications** - Configure mail driver to send:
   - Invitation emails
   - Task assignment notifications
   - Comment notifications

3. **Real-time Updates** - Consider adding WebSocket support for:
   - Live notifications
   - Real-time task updates
   - Instant comments

---

## 📞 Support

For issues or questions:
1. Check API endpoint with curl/Postman
2. Review Laravel logs: `backend/storage/logs/laravel.log`
3. Check browser console for frontend errors
4. Verify database migrations ran successfully

**Backend is running:** http://localhost:8000
**API root:** http://localhost:8000/api
**API docs:** http://localhost:8000/docs (if Scribe generated)
