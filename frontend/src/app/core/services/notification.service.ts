import { DestroyRef, Injectable } from '@angular/core';
import { HttpClient, HttpParams } from '@angular/common/http';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { BehaviorSubject, Subject, catchError, distinctUntilChanged, merge, of, switchMap, tap, timer } from 'rxjs';
import { environment } from '../../../environments/environment';
import { AuthService } from './auth.service';

export interface InboxNotification {
  id: number;
  kind: string;
  title: string;
  body: string;
  project_id: number | null;
  task_id: number | null;
  invitation_id: number | null;
  read_at: string | null;
  created_at: string;
  invitation?: { status: string; expires_at: string } | null;
}
export interface InboxPage { data: InboxNotification[]; total: number; unread_count: number; }
export interface AppNotification extends InboxNotification {
  icon: string;
  subtitle: string;
  overdue: boolean;
  dueDate?: string;
  time: string;
}

@Injectable({ providedIn: 'root' })
export class NotificationService {
  private api = `${environment.apiUrl}/notifications`;
  private refresh$ = new Subject<void>();
  private items = new BehaviorSubject<AppNotification[]>([]);
  private unread = new BehaviorSubject<number>(0);
  items$ = this.items.asObservable();
  unreadCount$ = this.unread.asObservable();
  constructor(private http: HttpClient, auth: AuthService, destroy: DestroyRef) {
    auth.currentUser$.pipe(
      distinctUntilChanged((a, b) => a?.id === b?.id),
      switchMap(user => {
        if (!user) return of<InboxPage>({ data: [], total: 0, unread_count: 0 });
        return merge(timer(0, 60000), this.refresh$).pipe(
          switchMap(() => this.page(1, 8, true).pipe(
            catchError(() => of<InboxPage>({ data: [], total: 0, unread_count: 0 }))
          ))
        );
      }),
      takeUntilDestroyed(destroy)
    ).subscribe(page => { this.items.next(page.data.map(n => this.toMenuItem(n))); this.unread.next(page.unread_count); });
  }
  page(page = 1, perPage = 25, unread = false) {
    const params = new HttpParams().set('page', page).set('per_page', perPage).set('unread', unread ? '1' : '0');
    return this.http.get<InboxPage>(this.api, { params });
  }
  refresh() { this.refresh$.next(); }
  read(id: number) { return this.http.post(`${this.api}/${id}/read`, {}).pipe(tap(() => this.refresh())); }
  readAll() { return this.http.post(`${this.api}/read-all`, {}).pipe(tap(() => this.refresh())); }
  loadNotifications() { return this.items$; }
  icon(kind: string) { return ({ project_invitation: 'group_add', assignment: 'assignment_ind', comment: 'chat_bubble_outline', deadline: 'schedule', status: 'sync_alt', task_created: 'add_task', due_date: 'event' } as Record<string, string>)[kind] ?? 'notifications'; }
  private toMenuItem(n: InboxNotification): AppNotification { return { ...n, icon: this.icon(n.kind), subtitle: n.body, time: n.created_at, overdue: n.kind === 'deadline' && n.title === 'Task overdue' }; }
}
