# 🔧 Branding/Logo Upload Fix

## Problem
Getting `404 (Not Found)` error when uploading logo in admin settings:
```
Failed to load resource: /api/admin/branding:1  Failed to load resource: the server responded with a status of 404
```

## ✅ Solution

### Step 1: Clear Backend Cache

```bash
cd backend

# Clear route cache
php artisan route:clear
php artisan route:cache

# Clear config cache  
php artisan config:clear
php artisan config:cache

# (Optional) Clear all caches
php artisan cache:clear
php artisan view:clear
```

### Step 2: Restart Backend Server

```bash
# Stop current server (Ctrl+C)

# Restart on correct port
php artisan serve --port=8000
```

### Step 3: Verify Routes are Loaded

```bash
php artisan route:list --path=branding
```

**Expected output:**
```
PUT    api/admin/branding ......... Api\BrandingController@update
GET    api/branding ............... Api\BrandingController@show
```

### Step 4: Test Endpoints

```bash
# Test public endpoint
curl http://localhost:8000/api/branding

# Should return:
# {"appLogo":null}  or  {"appLogo":"http://..."}
```

---

## ✅ Verify Migration Ran

```bash
cd backend
php artisan migrate:status | grep branding
```

**Expected:**
```
2026_12_08_001000_create_app_branding_table .. Ran
2026_12_08_020000_track_branding_file_storage .. Ran
```

If not ran:
```bash
php artisan migrate
```

---

## 📱 Frontend Configuration

### Check API URL in Frontend

**Admin Panel:** `admin/src/environments/environment.ts`
```typescript
export const environment = {
  production: false,
  apiUrl: 'http://localhost:8000/api'  // ✅ Must match backend port
};
```

**Production:** `admin/src/environments/environment.prod.ts`
```typescript
export const environment = {
  production: true,
  apiUrl: 'https://your-domain.com/api'  // 🔧 Update this!
};
```

---

## 🔐 Authentication Check

The branding endpoint requires admin authentication:

```typescript
// Admin service should send:
headers: {
  'Authorization': 'Bearer YOUR_TOKEN_HERE',
  'Content-Type': 'application/json'
}
```

### Test with cURL

```bash
# 1. Login as admin
curl -X POST http://localhost:8000/api/auth/login \
  -H "Content-Type: application/json" \
  -d '{"email":"admin@example.com","password":"password"}'

# Copy the token from response

# 2. Upload logo
curl -X PUT http://localhost:8000/api/admin/branding \
  -H "Authorization: Bearer YOUR_TOKEN_HERE" \
  -H "Content-Type: application/json" \
  -d '{"appLogo":"data:image/png;base64,iVBORw0KGgo..."}'
```

---

## 🗄️ Database Check

Verify table exists:

```bash
mysql -u root -pkoeuk task_manager -e "DESCRIBE app_branding;"
```

**Expected columns:**
- id
- logo (longtext)
- disk (varchar, nullable)
- path (varchar, nullable)

---

## 📂 Storage Configuration

### Public Disk Setup

```bash
cd backend

# Create symbolic link
php artisan storage:link
```

This creates: `public/storage -> storage/app/public`

### Verify Storage Config

**File:** `backend/config/filesystems.php`

```php
'disks' => [
    'public' => [
        'driver' => 'local',
        'root' => storage_path('app/public'),
        'url' => env('APP_URL').'/storage',
        'visibility' => 'public',
    ],
],
```

### Environment Variable

**File:** `backend/.env`
```env
LOGO_DISK=public
APP_URL=http://localhost:8000
```

---

## 🚨 Common Issues & Fixes

### Issue 1: "Route not found"
**Cause:** Routes not cached properly
**Fix:**
```bash
php artisan route:clear
php artisan route:cache
```

### Issue 2: "File not found after upload"
**Cause:** Storage link missing
**Fix:**
```bash
php artisan storage:link
```

### Issue 3: "Permission denied"
**Cause:** Storage directory not writable
**Fix:**
```bash
chmod -R 775 storage bootstrap/cache
```

### Issue 4: "CORS error"
**Cause:** Backend not accepting frontend origin
**Fix:** `backend/config/cors.php`
```php
'paths' => ['api/*'],
'allowed_origins' => [
    'http://localhost:4200',  // User app
    'http://localhost:4201',  // Admin panel
    'https://your-production-domain.com'
],
```

### Issue 5: "401 Unauthorized"
**Cause:** Admin token not sent or expired
**Fix:**
1. Check admin is logged in
2. Verify token in localStorage: `auth_token`
3. Check AuthInterceptor is adding Bearer token

---

## 📝 Logo Upload Specifications

### Accepted Formats
- PNG
- JPEG
- GIF
- WebP
- SVG (sanitized - no scripts)

### Size Limits
- Maximum: 512 KB
- Recommended: Under 100 KB for fast loading

### Encoding
Must be base64-encoded data URI:
```
data:image/png;base64,iVBORw0KGgoAAAANS...
```

---

## 🧪 Test Upload from Browser Console

```javascript
// Open admin panel (http://localhost:4201)
// Open browser DevTools > Console
// Run:

fetch('http://localhost:8000/api/admin/branding', {
  method: 'PUT',
  headers: {
    'Authorization': 'Bearer ' + localStorage.getItem('auth_token'),
    'Content-Type': 'application/json'
  },
  body: JSON.stringify({
    appLogo: 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='
  })
})
.then(r => r.json())
.then(console.log)
.catch(console.error);
```

---

## ✅ Final Checklist

- [ ] Backend server running on port 8000
- [ ] Routes cached: `php artisan route:cache`
- [ ] Config cached: `php artisan config:cache`
- [ ] Storage linked: `php artisan storage:link`
- [ ] Migration ran: `app_branding` table exists
- [ ] Frontend API URL matches backend port
- [ ] Admin logged in with valid token
- [ ] CORS configured for frontend origin

---

## 🎯 Quick Fix Command

```bash
cd backend
php artisan route:clear && \
php artisan config:clear && \
php artisan cache:clear && \
php artisan route:cache && \
php artisan config:cache && \
php artisan storage:link && \
php artisan serve --port=8000
```

Then test:
```bash
curl http://localhost:8000/api/branding
```

Should return: `{"appLogo":null}` or `{"appLogo":"http://..."}`

---

## 📞 Still Not Working?

1. **Check Laravel logs:**
   ```bash
   tail -f backend/storage/logs/laravel.log
   ```

2. **Check browser network tab:**
   - Request URL
   - Request headers (Authorization?)
   - Response status and body

3. **Verify controller exists:**
   ```bash
   ls backend/app/Http/Controllers/Api/BrandingController.php
   ```

4. **Check if another process is using port 8000:**
   ```bash
   lsof -i :8000
   ```

5. **Restart everything:**
   ```bash
   # Stop backend (Ctrl+C)
   # Stop frontend (Ctrl+C)
   # Clear browser cache
   # Restart backend: php artisan serve --port=8000
   # Restart frontend: npm start -- --port 4201
   ```

---

## 🌐 Production Deployment

For production, update:

1. **Environment file:**
   ```env
   APP_URL=https://api.yourdomain.com
   LOGO_DISK=s3  # If using S3
   ```

2. **Frontend environment:**
   ```typescript
   apiUrl: 'https://api.yourdomain.com/api'
   ```

3. **Storage config (if using S3):**
   ```php
   's3' => [
       'driver' => 's3',
       'key' => env('AWS_ACCESS_KEY_ID'),
       'secret' => env('AWS_SECRET_ACCESS_KEY'),
       'region' => env('AWS_DEFAULT_REGION'),
       'bucket' => env('AWS_BUCKET'),
   ],
   ```

4. **Cache in production:**
   ```bash
   php artisan config:cache
   php artisan route:cache
   php artisan view:cache
   ```
