import { Injectable } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { BehaviorSubject, tap } from 'rxjs';
import { environment } from '../../../environments/environment';

export interface Branding { appLogo: string | null; loaded?: boolean; }

@Injectable({ providedIn: 'root' })
export class BrandingService {
  private subject = new BehaviorSubject<Branding>({ appLogo: null });
  branding$ = this.subject.asObservable();

  constructor(private http: HttpClient) { this.refresh(); }

  refresh(): void {
    this.http.get<Branding>(`${environment.apiUrl}/branding`).subscribe({
      next: branding => this.subject.next({ ...branding, loaded: true }),
      error: () => {} // Keep the default icon when branding is unavailable.
    });
  }

  save(appLogo: string, onlyIfUnconfigured = false) {
    return this.http.put<Branding>(`${environment.apiUrl}/admin/branding`, { appLogo, onlyIfUnconfigured }).pipe(
      tap(branding => this.subject.next({ ...branding, loaded: true }))
    );
  }
}
