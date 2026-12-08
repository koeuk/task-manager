import { Component, OnInit, inject } from '@angular/core';
import { RouterOutlet } from '@angular/router';
import { HttpClient } from '@angular/common/http';
import { ThemeService } from './core/services/theme.service';
import { environment } from '../environments/environment';

@Component({
  selector: 'app-root',
  standalone: true,
  imports: [RouterOutlet],
  templateUrl: './app.component.html',
  styleUrl: './app.component.scss'
})
export class AppComponent implements OnInit {
  private http = inject(HttpClient);
  
  // Injecting here applies the persisted theme as soon as the app boots
  constructor(private themeService: ThemeService) {}

  ngOnInit(): void {
    // Fetch branding logo and set as favicon dynamically
    this.loadBrandingFavicon();
  }

  private loadBrandingFavicon(): void {
    this.http.get<{ appLogo: string | null }>(`${environment.apiUrl}/branding`)
      .subscribe({
        next: (branding) => {
          if (branding.appLogo) {
            this.updateFavicon(branding.appLogo);
          }
        },
        error: (error) => {
          console.warn('Could not load branding favicon:', error);
          // Falls back to default favicon.svg in public folder
        }
      });
  }

  private updateFavicon(logoUrl: string): void {
    // Update or create favicon link elements
    const iconTypes = [
      { rel: 'icon', type: 'image/svg+xml' },
      { rel: 'shortcut icon', type: 'image/x-icon' },
      { rel: 'apple-touch-icon', type: 'image/png' }
    ];

    iconTypes.forEach(({ rel, type }) => {
      let link = document.querySelector(`link[rel="${rel}"]`) as HTMLLinkElement;
      
      if (!link) {
        link = document.createElement('link');
        link.rel = rel;
        link.type = type;
        document.head.appendChild(link);
      }
      
      // Add cache-busting parameter to force reload
      const separator = logoUrl.includes('?') ? '&' : '?';
      link.href = `${logoUrl}${separator}v=${Date.now()}`;
    });

    // Also update the page title if needed
    // document.title = 'Your App Name';
  }
}
