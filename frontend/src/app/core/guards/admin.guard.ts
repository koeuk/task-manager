import { inject } from '@angular/core';
import { CanActivateFn, Router } from '@angular/router';
import { of } from 'rxjs';
import { catchError, map } from 'rxjs/operators';
import { AuthService } from '../services/auth.service';

/**
 * Admin area (/admin/*): only accounts with the `admin` role. Everyone else is
 * sent to their dashboard. On a hard refresh the profile may still be loading,
 * so it is fetched before deciding instead of bouncing an admin away.
 */
export const adminGuard: CanActivateFn = () => {
  const authService = inject(AuthService);
  const router = inject(Router);
  const home = router.createUrlTree(['/dashboard']);

  if (!authService.isAuthenticated()) return home;

  const known = authService.currentUserValue;
  if (known) return known.role === 'admin' ? true : home;

  return authService.getCurrentUser().pipe(
    map(user => (user.role === 'admin' ? true : home)),
    catchError(() => of(home))
  );
};
