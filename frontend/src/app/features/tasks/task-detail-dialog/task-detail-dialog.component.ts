import { TaskListService } from '../../../core/services/task-list.service';
import { hasProjectPermission } from '../../../core/utils/project-permissions';
import { TaskToolsComponent } from '../../../shared/components/task-tools/task-tools.component';
import { Component, ElementRef, Inject, OnInit, ViewChild } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule, FormControl, ReactiveFormsModule, ValidatorFn, Validators } from '@angular/forms';
import { MatDialog, MatDialogConfig, MatDialogModule, MAT_DIALOG_DATA, MatDialogRef } from '@angular/material/dialog';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatDatepicker, MatDatepickerModule } from '@angular/material/datepicker';
import { MatSelect, MatSelectModule } from '@angular/material/select';
import { MatChipsModule } from '@angular/material/chips';
import { MatDividerModule } from '@angular/material/divider';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { MatTooltipModule } from '@angular/material/tooltip';
import { ToastService } from '../../../core/services/toast.service';
import { Task, TaskList, TaskStatus, Comment } from '../../../core/models/project.model';
import { TaskService, TaskPayload } from '../../../core/services/task.service';
import { CommentService } from '../../../core/services/comment.service';
import { AuthService } from '../../../core/services/auth.service';
import { ConfirmDialogComponent } from '../../../shared/components/confirm-dialog/confirm-dialog.component';
import { taskStatusPatch, STATUS_OPTIONS, PRIORITY_OPTIONS, statusLabel, priorityLabel, statusColor, priorityColor } from '../../../core/utils/task-meta';
import { ActivityService } from '../../../core/services/activity.service';
import { ActivityLog } from '../../../core/models/activity.model';
import { ActivityDetailDialogComponent, ACTIVITY_DETAIL_DRAWER } from '../../activity/activity-detail-dialog/activity-detail-dialog.component';
import { getActivityChanges, FieldChange } from '../../../core/utils/activity-utils';
import { relativeTime } from '../../../core/utils/time-utils';
import { CollaborationService } from '../../../core/services/collaboration.service';
import { User } from '../../../core/models/user.model';
import { parseApiDate, toDateString } from '../../../core/utils/date-utils';

type EditableTaskField = 'title' | 'description' | 'priority' | 'status' | 'assigned_to' | 'due_date' | 'estimated_hours';
interface TaskField { key: EditableTaskField; label: string; type: 'text' | 'textarea' | 'select' | 'date' | 'number'; }

export const TASK_DETAIL_DRAWER: MatDialogConfig<{ task: Task }> = {
  position: { right: '0', top: '0' },
  width: '880px',
  maxWidth: '100vw',
  height: '100dvh',
  maxHeight: '100dvh',
  panelClass: ['drawer-panel', 'task-detail-panel']
};

@Component({
  selector: 'app-task-detail-dialog',
  standalone: true,
  imports: [
    TaskToolsComponent, CommonModule, FormsModule, ReactiveFormsModule, MatDialogModule, MatButtonModule, MatIconModule,
    MatFormFieldModule, MatInputModule, MatDatepickerModule, MatSelectModule, MatChipsModule,
    MatDividerModule, MatProgressSpinnerModule, MatTooltipModule
  ],
  templateUrl: './task-detail-dialog.component.html',
  styleUrls: ['./task-detail-dialog.component.scss']
})
export class TaskDetailDialogComponent implements OnInit {
  task!: Task;
  comments: Comment[] = [];
  activities: ActivityLog[] = [];
  activeTab: 'comments' | 'activity' = 'comments';
  loading = true;
  loadingActivities = false;
  newComment = '';
  postingComment = false;
  editingCommentId: number | null = null;
  editingText = '';
  changed = false;
  editingField: EditableTaskField | null = null;
  savingField = false;
  fieldError = '';
  fieldControl = new FormControl<string | number | Date | null>(null);
  assignees: User[] = [];
  loadingAssignees = false;
  assigneesError = false;
  @ViewChild('inlineInput') set inlineInput(input: ElementRef<HTMLInputElement | HTMLTextAreaElement> | undefined) {
    if (input) queueMicrotask(() => input.nativeElement.focus());
  }
  @ViewChild('inlineSelect') set inlineSelect(select: MatSelect | undefined) {
    if (select) queueMicrotask(() => { if (this.editingField) select.open(); });
  }
  // Clicking "Due date" opens the calendar straight away.
  @ViewChild('duePicker') set duePicker(picker: MatDatepicker<Date> | undefined) {
    if (picker) queueMicrotask(() => { if (this.editingField === 'due_date') picker.open(); });
  }
  /** Shown in the header row, next to the project. */
  readonly assigneeField: TaskField = { key: 'assigned_to', label: 'Assignee', type: 'select' };
  fields: TaskField[] = [
    { key: 'title', label: 'Task title', type: 'text' },
    { key: 'description', label: 'Description', type: 'textarea' },
    { key: 'status', label: 'Status', type: 'select' },
    { key: 'priority', label: 'Priority', type: 'select' },
    { key: 'due_date', label: 'Due date', type: 'date' },
    { key: 'estimated_hours', label: 'Estimated hours', type: 'number' }
  ];

  /** Current authenticated user ID. */
  get currentUserId(): number | null {
    return this.authService.currentUserValue?.id ?? null;
  }

  get canWrite(): boolean {
    return hasProjectPermission(this.task?.project, this.authService.currentUserValue, 'edit_tasks');
  }

  get canDelete(): boolean {
    return hasProjectPermission(this.task?.project, this.authService.currentUserValue, 'delete_tasks');
  }

  columnsReady = false;
  columns: TaskList[] = [];
  statusOptions = STATUS_OPTIONS;
  priorityOptions = PRIORITY_OPTIONS;
  statusLabel = statusLabel;
  priorityLabel = priorityLabel;
  statusColor = statusColor;
  priorityColor = priorityColor;

  constructor(
    private lists: TaskListService,
    private taskService: TaskService,
    private collaboration: CollaborationService,
    private commentService: CommentService,
    private activityService: ActivityService,
    private authService: AuthService,
    private dialog: MatDialog,
    private toast: ToastService,
    private dialogRef: MatDialogRef<TaskDetailDialogComponent>,
    @Inject(MAT_DIALOG_DATA) public data: { task: Task }
  ) {}

  ngOnInit(): void {
    this.loadTask();
    this.lists.getColumnOptions(this.data.task.project_id).subscribe({
      next: columns => { this.columns = columns; this.columnsReady = true; },
      error: err => this.toast.error(err)
    });
  }

  loadTask(): void {
    this.loading = true;
    this.taskService.getTask(this.data.task.id).subscribe({
      next: (task) => {
        this.task = task;
        this.comments = task.comments ?? [];
        this.loading = false;
        if (this.canWrite) this.loadAssignees();
        this.loadActivities();
      },
      error: () => {
        this.toast.error('Failed to load task');
        this.loading = false;
      }
    });
  }

  setTab(tab: 'comments' | 'activity'): void {
    this.activeTab = tab;
    if (tab === 'activity' && this.activities.length === 0) {
      this.loadActivities();
    }
  }

  loadActivities(): void {
    if (!this.data?.task?.id && !this.task?.id) return;
    const taskId = this.task?.id || this.data.task.id;
    this.loadingActivities = true;
    this.activityService.getTaskActivities(taskId).subscribe({
      next: (res) => {
        this.activities = res.data ?? [];
        this.loadingActivities = false;
      },
      error: () => {
        this.loadingActivities = false;
      }
    });
  }

  reloadComments(): void {
    this.commentService.getByTask(this.task.id).subscribe({
      next: (comments) => (this.comments = comments)
    });
  }

  loadAssignees(): void {
    this.loadingAssignees = true;
    this.assigneesError = false;
    this.collaboration.members(this.task.project_id).subscribe({
      next: result => {
        this.assignees = result.assignees ?? [...new Map([...(result.owner ? [result.owner] : []), ...result.members].map(user => [user.id, user])).values()];
        this.loadingAssignees = false;
      },
      error: () => { this.assigneesError = true; this.loadingAssignees = false; }
    });
  }

  isEmptyField(field: TaskField): boolean {
    const value = this.task[field.key];
    return value == null || value === '';
  }

  fieldValue(field: TaskField): string {
    const value = this.task[field.key];
    switch (field.key) {
      case 'status': return this.task.task_list?.name || (this.columns.length ? 'Unassigned' : statusLabel(this.task.status));
      case 'priority': return priorityLabel(this.task.priority);
      case 'assigned_to': return this.task.assignee?.name || this.assignees.find(user => user.id === value)?.name || 'Unassigned';
      case 'due_date': return value ? parseApiDate(String(value))?.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' }) || 'Not set' : 'Not set';
      case 'estimated_hours': return value !== null && value !== undefined && value !== '' ? `${Number(value)} hours` : 'Not set';
      default: return value == null || value === '' ? (field.key === 'description' ? 'Add a description' : 'Not set') : String(value);
    }
  }

  /** Earliest selectable due date. */
  minDueDate: Date | null = null;

  beginEdit(field: TaskField): void {
    if (!this.canWrite || this.savingField || this.editingField) return;
    this.editingField = field.key;
    this.fieldError = '';
    let value: string | number | Date | null = this.task[field.key] ?? null;
    if (field.key === 'status') value = this.task.task_list_id ?? this.task.status;
    if (field.key === 'due_date') value = parseApiDate(this.task.due_date);
    if (field.key === 'estimated_hours') value = value === null || value === '' ? null : Number(value);
    this.minDueDate = parseApiDate(this.task.start_date);
    const validators: ValidatorFn[] = [];
    if (field.key === 'title') validators.push(Validators.required, Validators.maxLength(255), control => String(control.value ?? '').trim() ? null : { required: true });
    if (field.key === 'priority' || field.key === 'status') validators.push(Validators.required);
    if (field.key === 'estimated_hours') validators.push(Validators.min(0));
    if (field.key === 'due_date') validators.push(control => {
      const date = toDateString(control.value);
      if (!date) return null;
      return this.task.start_date && date < this.task.start_date.substring(0, 10) ? { startDate: true } : null;
    });
    this.fieldControl.setValidators(validators);
    this.fieldControl.reset(value);
  }

  cancelField(): void {
    if (this.savingField) return;
    this.editingField = null;
    this.fieldError = '';
  }

  saveField(): void {
    const field = this.editingField;
    if (!field || !this.canWrite || this.savingField || this.fieldControl.invalid) return;
    if (field === 'assigned_to' && (this.loadingAssignees || this.assigneesError)) return;
    let value = this.fieldControl.value;
    if (field === 'title') value = String(value).trim();
    if (field === 'description') value = value === '' ? null : value;
    if (value instanceof Date) value = toDateString(value);
    if (field === 'estimated_hours') value = value === '' || value === null ? null : Number(value);
    const original = field === 'status' ? this.task.task_list_id ?? this.task.status : this.task[field];
    if (value === (original ?? null)) { this.cancelField(); return; }
    const patch = field === 'status'
      ? taskStatusPatch(value as TaskStatus | number, this.columns, this.task.status)
      : { [field]: value } as Partial<TaskPayload>;
    this.savingField = true;
    this.fieldError = '';
    this.fieldControl.disable();
    this.taskService.updateTask(this.task.id, patch).subscribe({
      next: response => {
        this.task = { ...this.task, ...response.task };
        this.changed = true;
        this.savingField = false;
        this.fieldControl.enable();
        this.cancelField();
        this.loadActivities();
      },
      error: error => {
        this.savingField = false;
        this.fieldControl.enable();
        this.fieldError = error.error?.errors?.[field]?.[0] || error.error?.message || 'Could not save this field. Please try again.';
      }
    });
  }

  deleteTask(): void {
    if (!this.canDelete || this.savingField) return;
    const ref = this.dialog.open(ConfirmDialogComponent, {
      width: '420px',
      data: {
        title: 'Delete task',
        message: `Delete "${this.task.title}"? This cannot be undone.`,
        confirmText: 'Delete',
        danger: true
      }
    });
    ref.afterClosed().subscribe((confirmed) => {
      if (confirmed) {
        this.taskService.deleteTask(this.task.id).subscribe({
          next: () => {
            this.toast.success('Task deleted');
            this.dialogRef.close({ deleted: true });
          },
          error: () => this.toast.error('Failed to delete task')
        });
      }
    });
  }

  addComment(): void {
    const text = this.newComment.trim();
    if (!text) return;
    this.postingComment = true;
    this.commentService.createComment(this.task.id, text).subscribe({
      next: () => {
        this.newComment = '';
        this.postingComment = false;
        this.changed = true;
        this.reloadComments();
        this.loadActivities();
      },
      error: () => {
        this.postingComment = false;
        this.toast.error('Failed to add comment');
      }
    });
  }

  startEditComment(c: Comment): void {
    this.editingCommentId = c.id;
    this.editingText = c.comment;
  }

  cancelEditComment(): void {
    this.editingCommentId = null;
    this.editingText = '';
  }

  saveEditComment(c: Comment): void {
    const text = this.editingText.trim();
    if (!text) return;
    this.commentService.updateComment(c.id, text).subscribe({
      next: () => {
        this.cancelEditComment();
        this.reloadComments();
        this.loadActivities();
      },
      error: () => this.toast.error('Failed to update comment')
    });
  }

  deleteComment(c: Comment): void {
    const ref = this.dialog.open(ConfirmDialogComponent, {
      width: '400px',
      data: { title: 'Delete comment', message: 'Delete this comment?', confirmText: 'Delete', danger: true }
    });
    ref.afterClosed().subscribe((confirmed) => {
      if (confirmed) {
        this.commentService.deleteComment(c.id).subscribe({
          next: () => {
            this.reloadComments();
            this.loadActivities();
          },
          error: () => this.toast.error('Failed to delete comment')
        });
      }
    });
  }

  canEditComment(c: Comment): boolean {
    return this.currentUserId != null && c.user_id === this.currentUserId;
  }

  getActionIcon(action: string): string {
    const act = (action || '').toLowerCase();
    if (act.includes('comment')) return 'chat_bubble';
    if (act.includes('complete')) return 'check_circle';
    if (act.includes('login')) return 'login';
    if (act.includes('logout')) return 'logout';
    if (act.includes('create')) return 'add_circle';
    if (act.includes('delete')) return 'delete';
    if (act.includes('status')) return 'sync_alt';
    if (act.includes('priority')) return 'flag';
    if (act.includes('update')) return 'edit';
    return 'history';
  }

  getActionBadge(action: string): { bg: string; text: string; label: string } {
    const act = (action || '').toLowerCase();
    if (act.includes('comment')) {
      return { bg: 'bg-purple-50 dark:bg-purple-950/40 border-purple-200 dark:border-purple-800', text: 'text-purple-700 dark:text-purple-400', label: 'Comment' };
    }
    if (act.includes('complete')) {
      return { bg: 'bg-green-50 dark:bg-green-950/40 border-green-200 dark:border-green-800', text: 'text-green-700 dark:text-green-400', label: 'Completed' };
    }
    if (act.includes('login')) {
      return { bg: 'bg-teal-50 dark:bg-teal-950/40 border-teal-200 dark:border-teal-800', text: 'text-teal-700 dark:text-teal-400', label: 'Login' };
    }
    if (act.includes('logout')) {
      return { bg: 'bg-slate-100 dark:bg-slate-800 border-slate-200 dark:border-slate-700', text: 'text-slate-700 dark:text-slate-300', label: 'Logout' };
    }
    if (act.includes('create')) {
      return { bg: 'bg-emerald-50 dark:bg-emerald-950/40 border-emerald-200 dark:border-emerald-800', text: 'text-emerald-700 dark:text-emerald-400', label: 'Created' };
    }
    if (act.includes('delete')) {
      return { bg: 'bg-rose-50 dark:bg-rose-950/40 border-rose-200 dark:border-rose-800', text: 'text-rose-700 dark:text-rose-400', label: 'Deleted' };
    }
    if (act.includes('status')) {
      return { bg: 'bg-indigo-50 dark:bg-indigo-950/40 border-indigo-200 dark:border-indigo-800', text: 'text-indigo-700 dark:text-indigo-400', label: 'Status' };
    }
    if (act.includes('priority')) {
      return { bg: 'bg-amber-50 dark:bg-amber-950/40 border-amber-200 dark:border-amber-800', text: 'text-amber-700 dark:text-amber-400', label: 'Priority' };
    }
    if (act.includes('update')) {
      return { bg: 'bg-blue-50 dark:bg-blue-950/40 border-blue-200 dark:border-blue-800', text: 'text-blue-700 dark:text-blue-400', label: 'Updated' };
    }
    return { bg: 'bg-slate-100 dark:bg-slate-800 border-slate-200 dark:border-slate-700', text: 'text-slate-700 dark:text-slate-300', label: action || 'Activity' };
  }

  readonly relativeTime = relativeTime;

  getChanges(properties?: Record<string, any> | null): FieldChange[] {
    return getActivityChanges(properties);
  }

  openActivityDetails(act: ActivityLog): void {
    this.dialog.open(ActivityDetailDialogComponent, {
      ...ACTIVITY_DETAIL_DRAWER,
      data: { activity: act }
    });
  }

  close(): void {
    if (this.savingField) return;
    this.dialogRef.close(this.changed ? { changed: true } : null);
  }
}
