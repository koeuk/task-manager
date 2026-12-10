import { Injectable } from '@angular/core';
import { BehaviorSubject } from 'rxjs';
import { BrandColors, BrandingService } from '../../../core/services/branding.service';
import { AuthService } from '../../../core/services/auth.service';
import { ToastService } from '../../../core/services/toast.service';

export interface AppSettings {
  appName: string;
  appLogo: string;    // data URL / image URL; empty = default icon
}

export interface AccentPreset {
  name: string;
  value: string;
}

const DEFAULTS: AppSettings = {
  appName: 'Task Manager',
  appLogo: ''
};

@Injectable({ providedIn: 'root' })
export class AppSettingsService {
  private readonly storageKey = 'admin_app_settings';
  private subject = new BehaviorSubject<AppSettings>(this.load());
  settings$ = this.subject.asObservable();

  readonly accentPresets: AccentPreset[] = [
    { name: 'Slate', value: '#64748b' },
    { name: 'Blue', value: '#2563eb' },
    { name: 'Teal', value: '#0d9488' },
    { name: 'Green', value: '#16a34a' },
    { name: 'Violet', value: '#7c3aed' },
    { name: 'Rose', value: '#e11d48' },
    { name: 'Amber', value: '#d97706' }
  ];

  readonly backgroundPresets: AccentPreset[] = [
    { name: 'Default', value: '#f4f6f8' },
    { name: 'White', value: '#ffffff' },
    { name: 'Warm', value: '#f7f5f2' },
    { name: 'Mint', value: '#eef6f1' },
    { name: 'Sky', value: '#eef4fb' },
    { name: 'Lavender', value: '#f3f1fb' }
  ];

  constructor(private branding: BrandingService, private auth: AuthService, private toast: ToastService) {
    this.apply(this.subject.value);
    this.branding.branding$.subscribe(branding => {
      this.update({ appName: branding.appName });
      if (branding.appLogo !== null) {
        this.update({ appLogo: branding.appLogo });
        return;
      }
      if (!branding.loaded || !this.subject.value.appLogo) return;
      // Publish a logo saved by the old browser-only settings once an admin
      // opens the admin area, or clear orphaned non-data URLs if branding was reset.
      if (this.subject.value.appLogo.startsWith('data:image/')) {
        if (this.auth.currentUserValue?.role === 'admin') {
          this.branding.save(this.subject.value.appLogo, true).subscribe({ error: error => this.toast.error(error) });
        }
      } else {
        this.update({ appLogo: '' });
      }
    });
  }

  /** Colors are shared: saved on the server and applied for everyone. */
  get colors$() { return this.branding.branding$; }

  saveColors(colors: Partial<BrandColors>) { return this.branding.saveColors(colors); }

  saveName(appName: string) { return this.branding.saveName(appName); }

  saveLogo(logo: string) { return this.branding.save(logo); }

  get current(): AppSettings {
    return this.subject.value;
  }

  update(patch: Partial<AppSettings>): void {
    const next = { ...this.subject.value, ...patch };
    this.subject.next(next);
    localStorage.setItem(this.storageKey, JSON.stringify(next));
    this.apply(next);
  }

  reset(): void {
    this.update({ ...DEFAULTS });
  }

  private apply(s: AppSettings): void {
    if (s.appName) {
      document.title = s.appName;
    }
  }

  private load(): AppSettings {
    try {
      const raw = localStorage.getItem(this.storageKey);
      return raw ? { ...DEFAULTS, ...JSON.parse(raw) } : { ...DEFAULTS };
    } catch {
      return { ...DEFAULTS };
    }
  }
}
