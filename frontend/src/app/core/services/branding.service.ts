import { Injectable } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { BehaviorSubject, tap } from 'rxjs';
import { environment } from '../../../environments/environment';

export interface BrandColors {
  accent: string;     // primary buttons and highlights
  background: string; // page background (light mode)
}

export interface Branding extends BrandColors { appName: string; appLogo: string | null; loaded?: boolean; }

/** As sent by the API: a color is null until an admin picks one. */
interface BrandingResponse { appName?: string; appLogo: string | null; accent?: string | null; background?: string | null; }

const DEFAULT_COLORS: BrandColors = { accent: '#64748b', background: '#f4f6f8' };
const CACHE_KEY = 'app_colors';

/** The logo and colors an admin sets for everyone. */
@Injectable({ providedIn: 'root' })
export class BrandingService {
  // Last known colors, so a page load doesn't flash the defaults first.
  private subject = new BehaviorSubject<Branding>({ appName: 'Task Manager', appLogo: null, ...DEFAULT_COLORS, ...this.cachedColors() });
  branding$ = this.subject.asObservable();

  constructor(private http: HttpClient) {
    this.applyColors(this.subject.value);
    document.title = this.subject.value.appName;
    this.refresh();
  }

  get current(): Branding { return this.subject.value; }

  refresh(): void {
    this.http.get<BrandingResponse>(`${environment.apiUrl}/branding`).subscribe({
      next: response => this.set({ appName: response.appName ?? 'Task Manager', appLogo: response.appLogo, ...this.colorsFrom(response) }),
      error: () => {} // Keep the default icon and last known colors when branding is unavailable.
    });
  }

  save(appLogo: string, onlyIfUnconfigured = false) {
    return this.http.put<{ appLogo: string | null }>(`${environment.apiUrl}/admin/branding`, { appLogo, onlyIfUnconfigured }).pipe(
      tap(response => this.set({ appLogo: response.appLogo }))
    );
  }

  saveName(appName: string) {
    return this.http.put<BrandingResponse>(`${environment.apiUrl}/admin/branding/name`, { appName }).pipe(
      tap(response => this.set({ appName: response.appName ?? appName }))
    );
  }

  saveColors(colors: Partial<BrandColors>) {
    return this.http.put<BrandingResponse>(`${environment.apiUrl}/admin/branding/colors`, colors).pipe(
      tap(response => this.set(this.colorsFrom(response)))
    );
  }

  private set(patch: Partial<Branding>): void {
    const next = { ...this.subject.value, ...patch, loaded: true };
    this.applyColors(next);
    document.title = next.appName;
    try {
      localStorage.setItem(CACHE_KEY, JSON.stringify({ appName: next.appName, accent: next.accent, background: next.background }));
    } catch {} // Only a cache.
    this.subject.next(next);
  }

  private colorsFrom(response: BrandingResponse): BrandColors {
    return {
      accent: response.accent ?? DEFAULT_COLORS.accent,
      background: response.background ?? DEFAULT_COLORS.background
    };
  }

  private applyColors({ accent, background }: BrandColors): void {
    const root = document.documentElement.style;
    root.setProperty('--app-accent', accent);
    root.setProperty('--app-bg', background);
  }

  private cachedColors(): Partial<Branding> {
    try {
      return JSON.parse(localStorage.getItem(CACHE_KEY) || '{}');
    } catch {
      return {};
    }
  }
}
