import { Component, DestroyRef, OnInit } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { CommonModule } from '@angular/common';
import { Router } from '@angular/router';
import { MatCardModule } from '@angular/material/card';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { MatPaginatorModule, PageEvent } from '@angular/material/paginator';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatTooltipModule } from '@angular/material/tooltip';
import { Subject, catchError, of, switchMap } from 'rxjs';
import { TaskService } from '../../core/services/task.service';
import { NotificationService } from '../../core/services/notification.service';
import { ToastService } from '../../core/services/toast.service';
import { Task } from '../../core/models/project.model';
import { TASK_STATUS_LABELS } from '../tasks/task-list/task-list.component';

/**
 * Full list behind the header bell. There is no notification backend: the bell
 * shows the newest tasks from the admin dashboard, so this page pages through
 * the same feed — every task, newest first.
 */
@Component({
  selector: 'app-notifications',
  standalone: true,
  imports: [
    CommonModule,
    MatCardModule,
    MatButtonModule,
    MatIconModule,
    MatPaginatorModule,
    MatProgressBarModule,
    MatTooltipModule
  ],
  templateUrl: './notifications.component.html'
})
export class NotificationsComponent implements OnInit {
  items: Task[] = [];
  total = 0;
  pageIndex = 0;
  pageSize = 25;
  loading = false;
  loaded = false;
  statusFilter: '' | Task['status'] = '';

  readonly statusFilters: { value: '' | Task['status']; label: string }[] = [
    { value: '', label: 'All' },
    ...(Object.entries(TASK_STATUS_LABELS) as [Task['status'], string][]).map(([value, label]) => ({ value, label }))
  ];

  private readonly load$ = new Subject<void>();

  constructor(
    private taskService: TaskService,
    private notificationService: NotificationService,
    private toast: ToastService,
    private router: Router,
    private destroyRef: DestroyRef
  ) {}

  ngOnInit(): void {
    this.load$
      .pipe(
        switchMap(() => {
          this.loading = true;
          return this.taskService
            .getTasks({
              status: this.statusFilter || undefined,
              sort: 'created_at',
              direction: 'desc',
              page: this.pageIndex + 1,
              per_page: this.pageSize
            })
            .pipe(
              catchError(() => {
                this.toast.error('Failed to load notifications');
                return of(null);
              })
            );
        }),
        takeUntilDestroyed(this.destroyRef)
      )
      .subscribe(res => {
        this.loading = false;
        if (!res) return;
        this.items = res.data;
        this.total = res.total;
        this.loaded = true;
      });

    this.load$.next();
  }

  setStatus(status: '' | Task['status']): void {
    this.statusFilter = status;
    this.pageIndex = 0;
    this.load$.next();
  }

  onPage(e: PageEvent): void {
    this.pageIndex = e.pageIndex;
    this.pageSize = e.pageSize;
    this.load$.next();
  }

  refresh(): void {
    this.load$.next();
  }

  /** Open the task in the Tasks list (it deep-links on ?search=). */
  open(task: Task): void {
    this.router.navigate(['/tasks'], { queryParams: { search: task.title } });
  }

  icon(status: Task['status']): string {
    return this.notificationService.statusIcon(status);
  }

  statusLabel(status: Task['status']): string {
    return TASK_STATUS_LABELS[status] ?? status;
  }

  relativeTime(iso?: string): string {
    if (!iso) return '';
    const then = new Date(iso).getTime();
    if (isNaN(then)) return '';
    const mins = Math.floor((Date.now() - then) / 60000);
    if (mins < 1) return 'just now';
    if (mins < 60) return `${mins}m ago`;
    const hours = Math.floor(mins / 60);
    if (hours < 24) return `${hours}h ago`;
    const days = Math.floor(hours / 24);
    if (days < 30) return `${days}d ago`;
    const months = Math.floor(days / 30);
    if (months < 12) return `${months}mo ago`;
    return `${Math.floor(months / 12)}y ago`;
  }
}
