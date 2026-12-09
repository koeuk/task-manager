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
      if (loaded) this.roundIcon(appLogo || 'favicon.svg').then(href => this.setFavicon(href));
    });
  }

  /**
   * Crop the icon to a circle. Falls back to the original image when it can't be
   * drawn, e.g. a logo on another domain that doesn't allow cross-origin reads.
   */
  private roundIcon(src: string): Promise<string> {
    return new Promise(resolve => {
      const img = new Image();
      img.crossOrigin = 'anonymous';
      img.onload = () => {
        try {
          const size = 64;
          const canvas = this.document.createElement('canvas');
          canvas.width = canvas.height = size;
          const ctx = canvas.getContext('2d')!;
          ctx.beginPath();
          ctx.arc(size / 2, size / 2, size / 2, 0, Math.PI * 2);
          ctx.clip();
          // Cover the circle, like object-fit: cover.
          const scale = Math.max(size / (img.naturalWidth || size), size / (img.naturalHeight || size));
          const w = (img.naturalWidth || size) * scale, h = (img.naturalHeight || size) * scale;
          ctx.drawImage(img, (size - w) / 2, (size - h) / 2, w, h);
          resolve(canvas.toDataURL('image/png'));
        } catch {
          resolve(src);
        }
      };
      img.onerror = () => resolve(src);
      img.src = src;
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
