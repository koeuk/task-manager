// Production build (`npm run build`). Laravel serves the app and the API from
// one domain (app at /, admin area at /admin inside the same app, API at /api),
// so the API URL is same-origin and relative. `ng serve` uses
// environment.development.ts instead (see fileReplacements in angular.json).
export const environment = {
  production: true,
  apiUrl: '/api',
  appName: 'Task Manager',
  version: '1.0.0'
};
