import { Injectable } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { BehaviorSubject, Observable, throwError, timer } from 'rxjs';
import { tap, catchError, map, retry } from 'rxjs/operators';
import { User, LoginCredentials, RegisterCredentials, AuthResponse } from '../models/user.model';
import { Router } from '@angular/router';
import { environment } from '../../../environments/environment';

@Injectable({
  providedIn: 'root'
})
export class AuthService {
  private apiUrl = `${environment.apiUrl}/auth`;
  private userKey = 'auth_user';
  private currentUserSubject = new BehaviorSubject<User | null>(this.readStoredUser());
  public currentUser$ = this.currentUserSubject.asObservable();

  constructor(
    private http: HttpClient,
    private router: Router
  ) {
    // Revalidate the persisted session in the background on app start
    this.loadCurrentUser();
  }

  private loadCurrentUser(): void {
    const token = this.getToken();
    if (!token) return;

    this.getCurrentUser().pipe(
      // Only a 401 means the login has expired. Anything else (offline, server
      // restarting, too many requests) is temporary: stay signed in and retry.
      retry({ count: 5, delay: (err, attempt) => err.status === 401 ? throwError(() => err) : timer(attempt * 5000) })
    ).subscribe({
      next: user => { if (this.getToken() === token) this.setUser(user); },
      error: err => {
        // Ignore a late answer about a login that has since been replaced.
        if (err.status !== 401 || this.getToken() !== token) return;
        this.clearSession();
        this.router.navigate(['/dashboard']);
      }
    });
  }

  register(credentials: RegisterCredentials): Observable<AuthResponse> {
    return this.http.post<AuthResponse>(`${this.apiUrl}/register`, credentials)
      .pipe(
        tap(response => {
          if (response.user.role === 'admin') {
            throw new Error('Admin users cannot register through this portal');
          }
          this.setToken(response.token);
          this.setUser(response.user);
        }),
        catchError(error => {
          console.error('Registration error:', error);
          return throwError(() => error);
        })
      );
  }

  login(credentials: LoginCredentials): Observable<AuthResponse> {
    return this.http.post<AuthResponse>(`${this.apiUrl}/login`, credentials)
      .pipe(
        tap(response => {
          this.setToken(response.token);
          this.setUser(response.user);
        }),
        catchError(error => {
          console.error('Login error:', error);
          return throwError(() => error);
        })
      );
  }

  /** Sign in with the ID token from Google's button. Creates the account on first use. */
  loginWithGoogle(credential: string): Observable<AuthResponse & { created: boolean }> {
    return this.http.post<AuthResponse & { created: boolean }>(`${this.apiUrl}/google`, { credential }).pipe(
      tap(response => {
        this.setToken(response.token);
        this.setUser(response.user);
      })
    );
  }

  /** The Google client id, or null when Google sign-in is turned off on the server. */
  googleClientId(): Observable<string | null> {
    return this.http.get<{ googleClientId: string | null }>(`${this.apiUrl}/config`).pipe(map(r => r.googleClientId));
  }

  logout(): void {
    const token = this.getToken();

    if (token) {
      this.http.post(`${this.apiUrl}/logout`, {}).subscribe({
        complete: () => this.finishLogout(),
        error: () => this.finishLogout()
      });
    } else {
      this.finishLogout();
    }
  }

  /**
   * Drop the stored session without calling the API.
   *
   * Used when the token is already known to be dead (a 401 came back), where
   * POSTing to /auth/logout with it would only produce another 401.
   */
  clearSession(): void {
    this.clearToken();
    this.currentUserSubject.next(null);
  }

  /**
   * Clear the session and navigate to landing page.
   */
  private finishLogout(): void {
    this.clearToken();
    this.currentUserSubject.next(null);
    this.router.navigate(['/dashboard']);
  }

  getCurrentUser(): Observable<User> {
    return this.http.get<User>(`${this.apiUrl}/me`);
  }

  updateProfile(data: { name?: string; email?: string; phone?: string | null }): Observable<User> {
    return this.http.put<{ message: string; user: User }>(`${this.apiUrl}/profile`, data)
      .pipe(
        map(response => response.user),
        tap(user => this.setUser(user))
      );
  }

  changePassword(data: { password: string; password_confirmation: string }): Observable<{ message: string }> {
    return this.http.post<{ message: string }>(`${this.apiUrl}/change-password`, data);
  }

  uploadAvatar(file: File): Observable<{ message: string; user: User; avatar: string }> {
    const form = new FormData();
    form.append('avatar', file);
    return this.http.post<{ message: string; user: User; avatar: string }>(`${this.apiUrl}/avatar`, form).pipe(
      tap(res => this.setUser(res.user))
    );
  }

  forgotPassword(email: string): Observable<{ message: string; email?: string; token?: string }> {
    return this.http.post<{ message: string; email?: string; token?: string }>(`${this.apiUrl}/forgot-password`, { email });
  }

  resetPassword(data: { email: string; token: string; password: string; password_confirmation: string }): Observable<{ message: string }> {
    return this.http.post<{ message: string }>(`${this.apiUrl}/reset-password`, data);
  }

  isAuthenticated(): boolean {
    return !!this.getToken();
  }

  getToken(): string | null {
    return localStorage.getItem('auth_token');
  }

  private setToken(token: string): void {
    localStorage.setItem('auth_token', token);
  }

  private clearToken(): void {
    localStorage.removeItem('auth_token');
    localStorage.removeItem(this.userKey);
  }

  private setUser(user: User): void {
    localStorage.setItem(this.userKey, JSON.stringify(user));
    this.currentUserSubject.next(user);
  }

  private readStoredUser(): User | null {
    const raw = localStorage.getItem(this.userKey);
    try {
      return raw ? (JSON.parse(raw) as User) : null;
    } catch {
      return null;
    }
  }

  get currentUserValue(): User | null {
    return this.currentUserSubject.value;
  }
}