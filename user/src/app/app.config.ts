import { ApplicationConfig, provideZoneChangeDetection } from '@angular/core';
import { provideRouter } from '@angular/router';
import { provideHttpClient, withInterceptors } from '@angular/common/http';
import { provideAnimationsAsync } from '@angular/platform-browser/animations/async';
import { MAT_DIALOG_DEFAULT_OPTIONS } from '@angular/material/dialog';
import { provideNativeDateAdapter } from '@angular/material/core';

import { routes } from './app.routes';
import { authInterceptor } from './core/interceptors/auth.interceptor';

export const appConfig: ApplicationConfig = {
  providers: [
    provideZoneChangeDetection({ eventCoalescing: true }),
    provideRouter(routes),
    provideAnimationsAsync(),
    provideHttpClient(
      withInterceptors([authInterceptor])
    ),
    // Dialogs close only via their own buttons - never by clicking the backdrop
    // or pressing Escape, so a half-filled form can't be lost by a stray click.
    // autoFocus 'dialog': focus the dialog container on open. The default
    // ('first-tabbable') lands on the header's close button, which then shows
    // its focus highlight as if hovered the moment every dialog opens.
    // App-wide so datepicker popups (rendered in a CDK overlay outside the
    // component tree) can resolve DateAdapter.
    provideNativeDateAdapter(),
    { provide: MAT_DIALOG_DEFAULT_OPTIONS, useValue: { disableClose: true, autoFocus: 'dialog' } }
  ]
};
