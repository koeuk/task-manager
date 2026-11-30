// Production build (`npm run build`). Set these to your real domains before
// building; `ng serve` uses environment.development.ts instead (see the
// fileReplacements in angular.json).
export const environment = {
  production: true,
  apiUrl: 'https://api.example.com/api',
  /** End-user app, for links/hand-off from the admin panel. */
  userAppUrl: 'https://app.example.com',
  /** Admin panel, for links/hand-off from the user app. */
  adminAppUrl: 'https://admin.example.com',
  appName: 'Task Manager Admin',
  version: '1.0.0'
};
