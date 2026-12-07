import { Component, DestroyRef, OnInit } from '@angular/core';
import { CommonModule } from '@angular/common';
import { Router } from '@angular/router';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { MatCardModule } from '@angular/material/card';
import { MatPaginatorModule, PageEvent } from '@angular/material/paginator';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatDialog } from '@angular/material/dialog';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { Subject, catchError, finalize, of, switchMap } from 'rxjs';
import { InboxNotification, NotificationService } from '../../../core/services/notification.service';
import { CollaborationService } from '../../../core/services/collaboration.service';
import { TaskService } from '../../../core/services/task.service';
import { ToastService } from '../../../core/services/toast.service';
import { TaskDetailDialogComponent } from '../../../features/tasks/task-detail-dialog/task-detail-dialog.component';

@Component({
  selector: 'app-notification-inbox', standalone: true,
  imports: [CommonModule, MatButtonModule, MatIconModule, MatCardModule, MatPaginatorModule, MatProgressBarModule],
  templateUrl: './notification-inbox.component.html'
})
export class NotificationInboxComponent implements OnInit {
  items: InboxNotification[] = [];
  unread = 0; total = 0; pageIndex = 0; pageSize = 25;
  loading = false; unreadOnly = false; busy = false; error = false;
  private reload$ = new Subject<void>();
  constructor(public notifications: NotificationService, private collaboration: CollaborationService, private tasks: TaskService, private dialog: MatDialog, private toast: ToastService, private router: Router, private destroy: DestroyRef) {}
  ngOnInit() {
    this.reload$.pipe(switchMap(() => {
      this.loading = true; this.error = false;
      return this.notifications.page(this.pageIndex + 1, this.pageSize, this.unreadOnly).pipe(catchError(() => { this.error = true; return of(null); }));
    }), takeUntilDestroyed(this.destroy)).subscribe(result => {
      this.loading = false;
      if (result) { this.items = result.data; this.total = result.total; this.unread = result.unread_count; }
    });
    this.refresh();
  }
  refresh() { this.reload$.next(); this.notifications.refresh(); }
  filter(unread: boolean) { this.unreadOnly = unread; this.pageIndex = 0; this.refresh(); }
  page(event: PageEvent) { this.pageIndex = event.pageIndex; this.pageSize = event.pageSize; this.refresh(); }
  read(item: InboxNotification) { this.notifications.read(item.id).subscribe({ next: () => this.refresh(), error: err => this.toast.error(err) }); }
  readAll() { this.notifications.readAll().subscribe({ next: () => this.refresh(), error: err => this.toast.error(err) }); }
  respond(item: InboxNotification, accept: boolean) {
    if (!item.invitation_id || this.busy) return;
    this.busy = true;
    this.collaboration.respond(item.invitation_id, accept).pipe(finalize(() => this.busy = false)).subscribe({
      next: () => { this.toast.success(accept ? 'You joined the project' : 'Invitation declined'); this.refresh(); }, error: err => this.toast.error(err)
    });
  }
  open(item: InboxNotification) {
    if (item.kind === 'project_invitation' && item.invitation?.status === 'pending') return;
    if (!item.read_at) this.read(item);
    if (item.task_id) {
      this.tasks.getTask(item.task_id).subscribe({ next: task => this.dialog.open(TaskDetailDialogComponent, {
        data: { task }, width: '620px', maxWidth: '100vw', height: '100vh', maxHeight: '100vh', position: { right: '0', top: '0' }, panelClass: 'drawer-panel'
      }), error: () => this.toast.error('This task is no longer available.') });
    } else if (item.project_id) {
      this.router.navigate([this.router.url.startsWith('/admin') ? '/admin/projects' : '/projects', item.project_id]);
    }
  }
}
