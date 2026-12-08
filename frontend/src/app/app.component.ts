import { DOCUMENT } from '@angular/common';
import { Component, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { RouterOutlet } from '@angular/router';
import { BrandingService } from './core/services/branding.service';
import { ThemeService } from './core/services/theme.service';

@Component({
  selector: 'app-root',
  standalone: true,
  imports: [RouterOutlet],
  templateUrl: './app.component.html',
  styleUrl: './app.component.scss'
})
export class AppComponent {
  private document = inject(DOCUMENT);

  // Injecting ThemeService here applies the persisted theme as soon as the app boots
  constructor(private themeService: ThemeService, branding: BrandingService) {
    // The tab icon follows the app logo, including when an admin changes it.
    branding.branding$.pipe(takeUntilDestroyed()).subscribe(({ appLogo, loaded }) => {
      if (loaded) this.setFavicon(appLogo || 'favicon.svg');
    });
  }

  /**
   * Replace every icon link with a single one. No `type` is set: the logo can be
   * any image format, and browsers skip an icon whose declared type is wrong.
   */
  private setFavicon(href: string): void {
    this.document.head
      .querySelectorAll('link[rel~="icon"], link[rel="apple-touch-icon"]')
      .forEach(el => el.remove());

    const link = this.document.createElement('link');
    link.rel = 'icon';
    link.href = href;
    this.document.head.appendChild(link);
  }
}
