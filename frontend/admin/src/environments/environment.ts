// Production build (`npm run build`). Both apps are served by Laravel from one
// domain (user app at /, admin panel at /admin/, API at /api), so every URL is
// same-origin and relative: no domains to configure. `ng serve` uses
// environment.development.ts instead (see fileReplacements in angular.json).
export const environment = {
  production: true,
  apiUrl: '/api',
  /** End-user app, for links/hand-off from the admin panel. */
  userAppUrl: '/',
  /** Admin panel, for links/hand-off from the user app. */
  adminAppUrl: '/admin/',
  appName: 'Task Manager Admin',
  version: '1.0.0'
};
