import { hasProjectPermission } from '../../../core/utils/project-permissions';
import { ProjectPermission } from '../../../core/services/collaboration.service';
import { ProjectMembersComponent } from '../../../shared/components/project-members/project-members.component';
import { Component, DestroyRef, OnInit } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, Router, RouterModule } from '@angular/router';
import {
  CdkDragDrop, DragDropModule, moveItemInArray, transferArrayItem
} from '@angular/cdk/drag-drop';
import { MatIconModule } from '@angular/material/icon';
import { MatButtonModule } from '@angular/material/button';
import { MatMenuModule } from '@angular/material/menu';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { MatTooltipModule } from '@angular/material/tooltip';
import { MatChipsModule } from '@angular/material/chips';
import { MatDividerModule } from '@angular/material/divider';
import { MatDialog, MatDialogConfig, MatDialogRef } from '@angular/material/dialog';
import { ComponentType } from '@angular/cdk/portal';
import { Observable, Subscription } from 'rxjs';
import { filter, finalize } from 'rxjs/operators';
import { Project, Task } from '../../../core/models/project.model';
import { User } from '../../../core/models/user.model';
import { ActivityLog } from '../../../core/models/activity.model';
import { ProjectService } from '../../../core/services/project.service';
import { ActivityService } from '../../../core/services/activity.service';
import { TaskService, ReorderItem } from '../../../core/services/task.service';
import { TaskListService } from '../../../core/services/task-list.service';
import { AuthService } from '../../../core/services/auth.service';
import { WriteGuardService } from '../../../core/services/write-guard.service';
import { ToastService } from '../../../core/services/toast.service';
import { ProjectFormDialogComponent } from '../project-form-dialog/project-form-dialog.component';
import { TaskFormDialogComponent } from '../../tasks/task-form-dialog/task-form-dialog.component';
import { TaskDetailDialogComponent, TASK_DETAIL_DRAWER } from '../../tasks/task-detail-dialog/task-detail-dialog.component';
import { ActivityDetailDialogComponent, ACTIVITY_DETAIL_DRAWER } from '../../activity/activity-detail-dialog/activity-detail-dialog.component';
import { ConfirmDialogComponent } from '../../../shared/components/confirm-dialog/confirm-dialog.component';
import { columnStatus, statusLabel, priorityLabel, statusColor, priorityColor, projectStatusColor } from '../../../core/utils/task-meta';
import { parseApiDate, isPastDay, daysFromToday } from '../../../core/utils/date-utils';
import { getActivityChanges, FieldChange } from '../../../core/utils/activity-utils';
import { relativeTime } from '../../../core/utils/time-utils';

interface BoardColumn {
  id: number | null; // task list id, or null for the "Unassigned" column
  name: string;
  position: number;
  tasks: Task[];
  isVirtual?: boolean;
}

@Component({
  selector: 'app-project-detail',
  standalone: true,
  imports: [
    CommonModule, FormsModule, RouterModule, DragDropModule, MatIconModule, MatButtonModule,
    MatMenuModule, MatFormFieldModule, MatInputModule, MatSelectModule, MatProgressBarModule,
    MatProgressSpinnerModule, MatTooltipModule, MatChipsModule, MatDividerModule
  ],
  templateUrl: './project-detail.component.html',
  styleUrls: ['./project-detail.component.scss']
})
export class ProjectDetailComponent implements OnInit {
  project: Project | null = null;
  columns: BoardColumn[] = [];
  loading = true;
  loadError = false;
  brokenMemberAvatars = new Set<string>();
  projectId!: number;

  activeTab: 'board' | 'overview' | 'activity' = 'board';
  isDetailsPage = false;
  boardAssignee: 'all' | 'unassigned' | number = 'all';
  reordering = false;
  overviewSearch = '';
  overviewStatusFilter = '';
  overviewPriorityFilter = '';

  activities: ActivityLog[] = [];
  loadingActivities = false;
  activityActionFilter = '';
  activityUser: 'all' | number = 'all';
  private activitiesRequest?: Subscription;
  activityPage = 1;
  activityTotal = 0;
  activityLastPage = 1;

  addingList = false;
  newListName = '';
  editingListId: number | null = null;
  editingListName = '';

  statusLabel = statusLabel;
  priorityLabel = priorityLabel;
  statusColor = statusColor;
  priorityColor = priorityColor;
  projectStatusColor = projectStatusColor;

  constructor(
    private route: ActivatedRoute,
    private router: Router,
    private projectService: ProjectService,
    private activityService: ActivityService,
    private taskService: TaskService,
    private taskListService: TaskListService,
    private authService: AuthService,
    private dialog: MatDialog,
    private toast: ToastService,
    private writeGuard: WriteGuardService,
    private destroyRef: DestroyRef
  ) {}

  get joinedMembers(): User[] {
    const people = [this.project?.owner, ...(this.project?.members ?? [])];
    return [...new Map(people.filter((person): person is User => !!person).map(person => [person.id, person])).values()];
  }

  get currentUserId(): number | null { return this.authService.currentUserValue?.id ?? null; }

  get currentUserName(): string { return this.authService.currentUserValue?.name ?? ''; }

  get otherBoardMembers(): User[] { return this.joinedMembers.filter(member => member.id !== this.currentUserId); }

  memberInitials(name: string): string {
    return name.trim().split(/\s+/).slice(0, 2).map(part => part.charAt(0)).join('').toUpperCase() || '?';
  }

  can(permission: ProjectPermission): boolean {
    return hasProjectPermission(this.project ?? undefined, this.authService.currentUserValue, permission);
  }

  get canWriteProject(): boolean { return this.can('edit_tasks'); }

  get canDeleteProject(): boolean {
    const user = this.authService.currentUserValue;
    return !!user && (user.role === 'admin' || this.project?.owner_id === user.id);
  }

  manageMembers(): void {
    if (!this.project) return;
    this.dialog.open(ProjectMembersComponent, { width: '720px', maxWidth: '95vw', data: { projectId: this.project.id, name: this.project.name } }).afterClosed().subscribe(() => this.loadProject());
  }

  ngOnInit(): void {
    this.projectId = Number(this.route.snapshot.paramMap.get('id'));
    this.isDetailsPage = this.route.snapshot.data['projectView'] === 'overview';
    const initialTab = this.route.snapshot.queryParamMap.get('tab');
    if (!this.isDetailsPage && (initialTab === 'overview' || initialTab === 'details')) {
      this.router.navigate(['/projects', this.projectId, 'details'], { replaceUrl: true });
      return;
    }
    if (this.isDetailsPage) {
      this.activeTab = 'overview';
    } else if (initialTab === 'activity' || initialTab === 'logs') {
      this.activeTab = 'activity';
    }
    this.authService.currentUser$.pipe(takeUntilDestroyed(this.destroyRef)).subscribe(user => {
      if (user) {
        this.loadProject();
        if (this.activeTab === 'activity') {
          this.loadActivities();
        }
      } else {
        this.project = null;
        this.loading = false;
      }
    });
  }

  setTab(tab: 'board' | 'activity'): void {
    this.activeTab = tab;
    this.router.navigate([], {
      relativeTo: this.route,
      queryParams: { tab },
      queryParamsHandling: 'merge'
    });
    if (tab === 'activity' && this.activities.length === 0) {
      this.loadActivities();
    }
  }

  loadActivities(page: number = 1): void {
    if (!this.projectId) return;
    this.activitiesRequest?.unsubscribe();
    this.loadingActivities = true;
    this.activityPage = page;
    this.activitiesRequest = this.activityService.getProjectActivities(this.projectId, {
      action: this.activityActionFilter || undefined,
      user_id: this.activityUser === 'all' ? undefined : this.activityUser,
      page: this.activityPage,
      per_page: 20
    }).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: (res) => {
        this.activities = res.data;
        this.activityTotal = res.total;
        this.activityLastPage = res.last_page;
        this.loadingActivities = false;
      },
      error: () => {
        this.toast.error('Failed to load project activity logs');
        this.loadingActivities = false;
      }
    });
  }

  filterActivitiesByAction(action: string): void {
    this.activityActionFilter = action;
    this.loadActivities(1);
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
    return { bg: 'bg-slate-100 dark:bg-slate-800 border-slate-200 dark:border-slate-700', text: 'text-slate-700 dark:text-slate-300', label: action };
  }

  getChanges(properties?: Record<string, any> | null): FieldChange[] {
    return getActivityChanges(properties);
  }

  readonly relativeTime = relativeTime;

  openActivityDetails(act: ActivityLog): void {
    this.dialog.open(ActivityDetailDialogComponent, {
      ...ACTIVITY_DETAIL_DRAWER,
      data: { activity: act }
    });
  }

  get inProgressTasks(): number {
    return this.project?.tasks?.filter(t => t.status === 'in_progress').length ?? 0;
  }

  get todoTasks(): number {
    return this.project?.tasks?.filter(t => t.status === 'todo').length ?? 0;
  }

  get reviewTasks(): number {
    return this.project?.tasks?.filter(t => t.status === 'review').length ?? 0;
  }

  get overdueTasks(): number {
    return this.project?.tasks?.filter(t => this.isOverdue(t)).length ?? 0;
  }

  get isProjectOverdue(): boolean {
    if (!this.project?.due_date) return false;
    if (this.project.status === 'completed' || this.project.status === 'archived') return false;
    return isPastDay(this.project.due_date);
  }

  get dueStatusText(): string {
    if (!this.project?.due_date) return 'No due date set';
    const days = daysFromToday(this.project.due_date);
    if (days === null) return '';
    if (days < 0) return `Overdue by ${Math.abs(days)} day${Math.abs(days) === 1 ? '' : 's'}`;
    if (days === 0) return 'Due today';
    if (days === 1) return 'Due tomorrow';
    return `${days} days remaining`;
  }

  get statusBreakdown() {
    const total = this.totalTasks;
    const items = [
      { key: 'todo', label: 'To Do', count: this.todoTasks, color: statusColor('todo') },
      { key: 'in_progress', label: 'In Progress', count: this.inProgressTasks, color: statusColor('in_progress') },
      { key: 'review', label: 'In Review', count: this.reviewTasks, color: statusColor('review') },
      { key: 'completed', label: 'Completed', count: this.completedTasks, color: statusColor('completed') },
    ];
    return items.map(item => ({
      ...item,
      pct: total ? Math.round((item.count / total) * 100) : 0
    }));
  }

  get priorityBreakdown() {
    const total = this.totalTasks;
    const tasks = this.project?.tasks ?? [];
    const counts = {
      critical: tasks.filter(t => t.priority === 'critical').length,
      high: tasks.filter(t => t.priority === 'high').length,
      medium: tasks.filter(t => t.priority === 'medium').length,
      low: tasks.filter(t => t.priority === 'low').length,
    };
    const items = [
      { key: 'critical', label: 'Critical', count: counts.critical, color: priorityColor('critical') },
      { key: 'high', label: 'High', count: counts.high, color: priorityColor('high') },
      { key: 'medium', label: 'Medium', count: counts.medium, color: priorityColor('medium') },
      { key: 'low', label: 'Low', count: counts.low, color: priorityColor('low') },
    ];
    return items.map(item => ({
      ...item,
      pct: total ? Math.round((item.count / total) * 100) : 0
    }));
  }

  get filteredOverviewTasks(): Task[] {
    let list = this.project?.tasks ?? [];
    if (this.overviewSearch.trim()) {
      const q = this.overviewSearch.toLowerCase();
      list = list.filter(t => t.title.toLowerCase().includes(q) || (t.description && t.description.toLowerCase().includes(q)));
    }
    if (this.overviewStatusFilter) {
      list = list.filter(t => t.status === this.overviewStatusFilter);
    }
    if (this.overviewPriorityFilter) {
      list = list.filter(t => t.priority === this.overviewPriorityFilter);
    }
    return list;
  }

  get isAuthenticated(): boolean {
    return this.authService.isAuthenticated();
  }

  loadProject(): void {
    this.loadError = false;
    if (!this.authService.isAuthenticated()) {
      this.project = null;
      this.loading = false;
      return;
    }

    this.loading = true;
    this.projectService.getProject(this.projectId).subscribe({
      next: (project) => {
        this.project = project;
        this.buildColumns(project);
        this.loading = false;
      },
      error: (error) => {
        this.project = null;
        this.columns = [];
        this.loadError = error.status !== 404 && error.status !== 403 && error.status !== 401;
        this.loading = false;
      }
    });
  }

  private byPosition = (a: Task, b: Task) => (a.position ?? 0) - (b.position ?? 0);

  clearOverviewFilters(): void {
    this.overviewSearch = '';
    this.overviewStatusFilter = '';
    this.overviewPriorityFilter = '';
  }

  filterBoard(): void {
    if (this.project) this.buildColumns(this.project);
  }

  columnNames = new Map<number, string>();

  buildColumns(project: Project): void {
    const lists = (project.task_lists ?? []).slice().sort((a, b) => a.position - b.position);
    this.columnNames = new Map(lists.map(list => [list.id, list.name]));
    const tasks = (project.tasks ?? lists.flatMap(list => list.tasks ?? [])).filter(task =>
      this.boardAssignee === 'all' || (this.boardAssignee === 'unassigned'
        ? task.assigned_to == null : task.assigned_to === this.boardAssignee));
    const cols: BoardColumn[] = lists.map(l => ({
      id: l.id,
      name: l.name,
      position: l.position,
      tasks: tasks.filter(task => task.task_list_id === l.id).sort(this.byPosition)
    }));
    const unassigned = tasks.filter(t => !t.task_list_id).sort(this.byPosition);
    cols.push({ id: null, name: 'Unassigned', position: 9999, tasks: unassigned, isVirtual: true });
    this.columns = cols;
  }

  get dropListIds(): string[] {
    return this.columns.map(c => 'col-' + (c.id ?? 'none'));
  }

  get totalTasks(): number {
    return this.project?.tasks?.length ?? 0;
  }

  get completedTasks(): number {
    return this.project?.tasks?.filter(t => t.status === 'completed').length ?? 0;
  }

  get progress(): number {
    return this.totalTasks ? Math.round((this.completedTasks / this.totalTasks) * 100) : 0;
  }

  /** Past its due date and still open — surfaced in red on the task card. */
  isOverdue(task: Task): boolean {
    return task.status !== 'completed' && isPastDay(task.due_date);
  }

  /** Include the year for dates outside the current year so they aren't ambiguous. */
  dueFormat(task: Task): string {
    const due = parseApiDate(task.due_date);
    return due && due.getFullYear() !== new Date().getFullYear() ? 'MMM d, y' : 'MMM d';
  }

  // ---- Drag & drop ----
  drop(event: CdkDragDrop<Task[]>, targetColumn: BoardColumn): void {
    if (!this.canWriteProject || this.reordering) return;
    if (event.previousContainer === event.container) {
      if (event.previousIndex === event.currentIndex) return;
      moveItemInArray(event.container.data, event.previousIndex, event.currentIndex);
      this.persistColumns([targetColumn]);
    } else {
      transferArrayItem(event.previousContainer.data, event.container.data, event.previousIndex, event.currentIndex);
      const moved = event.container.data[event.currentIndex];
      moved.task_list_id = targetColumn.id;
      const sourceColumn = this.columns.find(c => c.tasks === event.previousContainer.data);
      const columns = sourceColumn ? [targetColumn, sourceColumn] : [targetColumn];
      const status = columnStatus(targetColumn.name);
      if (!status || status === moved.status) {
        this.persistColumns(columns);
        return;
      }
      // Save the status first: the API may refuse it (e.g. a blocking task isn't
      // done), and then the card must go back instead of sitting in the new column.
      moved.status = status;
      this.reordering = true;
      this.taskService.updateStatus(moved.id, status).pipe(finalize(() => this.reordering = false)).subscribe({
        next: () => {
          this.persistColumns(columns, true);
        },
        error: err => {
          this.toast.error(err);
          this.loadProject();
        }
      });
    }
  }

  private persistColumns(cols: BoardColumn[], reload = false): void {
    const payload: ReorderItem[] = [];
    const allTasks = this.project?.tasks ?? this.project?.task_lists?.flatMap(list => list.tasks ?? []) ?? [];
    cols.forEach(col => {
      // Replace visible task slots in the complete column. Hidden tasks keep
      // their relative order and receive distinct positions in the payload.
      const visibleIds = new Set(col.tasks.map(task => task.id));
      let visibleIndex = 0;
      const ordered = allTasks
        .filter(task => (task.task_list_id ?? null) === col.id)
        .sort(this.byPosition)
        .map(task => visibleIds.has(task.id) ? col.tasks[visibleIndex++] : task);
      ordered.forEach((task, index) => {
        task.position = index;
        payload.push({ id: task.id, position: index, task_list_id: col.id });
      });
    });
    if (payload.length === 0) return;
    this.reordering = true;
    this.taskService.reorderTasks(payload).pipe(finalize(() => this.reordering = false)).subscribe({
      next: () => { if (reload) this.loadProject(); },
      error: () => {
        this.toast.error('Failed to save order — refreshing');
        this.loadProject();
      }
    });
  }

  // ---- Tasks ----
  openTask(task: Task): void {
    // Read-only view — no write guard; the dialog guards its own actions.
    this.openDialog(TaskDetailDialogComponent, {
      ...TASK_DETAIL_DRAWER,
      data: { task }
    }).subscribe(() => this.loadProject());
  }

  addTask(column: BoardColumn): void {
    if (!this.can('create_tasks')) return;
    this.ifWritable(() => {
      this.openDialog(TaskFormDialogComponent, {
        position: { right: '0', top: '0' },
        height: '100vh',
        maxHeight: '100vh',
        width: '880px',
        maxWidth: '100vw',
        panelClass: 'drawer-panel',
        data: { projectId: this.projectId, taskListId: column.id }
      }).subscribe(() => this.loadProject());
    });
  }

  // ---- Task lists ----
  startAddList(): void {
    if (!this.can('manage_columns')) return;
    this.writeGuard.requireWrite().subscribe(ok => {
      if (!ok) return;
      this.addingList = true;
      this.newListName = '';
    });
  }

  cancelAddList(): void {
    this.addingList = false;
    this.newListName = '';
  }

  saveNewList(): void {
    if (!this.can('manage_columns')) return;
    const name = this.newListName.trim();
    if (!name) return;
    this.taskListService.createTaskList({ project_id: this.projectId, name }).subscribe({
      next: () => {
        this.cancelAddList();
        this.loadProject();
      },
      error: () => this.toast.error('Failed to create list')
    });
  }

  startRenameList(column: BoardColumn): void {
    if (!this.can('manage_columns')) return;
    this.editingListId = column.id;
    this.editingListName = column.name;
  }

  cancelRenameList(): void {
    this.editingListId = null;
    this.editingListName = '';
  }

  saveRenameList(column: BoardColumn): void {
    if (!this.can('manage_columns')) return;
    const name = this.editingListName.trim();
    if (!name || column.id == null) { this.cancelRenameList(); return; }
    this.taskListService.updateTaskList(column.id, { name }).subscribe({
      next: () => {
        column.name = name;
        this.cancelRenameList();
        this.loadProject();
      },
      error: () => this.toast.error('Failed to rename list')
    });
  }

  deleteList(column: BoardColumn): void {
    if (!this.can('manage_columns')) return;
    if (column.id == null) return;
    this.openDialog(ConfirmDialogComponent, {
      width: '420px',
      data: {
        title: 'Delete list',
        message: `Delete the "${column.name}" list? Its tasks will be affected.`,
        confirmText: 'Delete',
        danger: true
      }
    }).subscribe(() => {
      if (column.id == null) return;
      this.taskListService.deleteTaskList(column.id).subscribe({
        next: () => this.loadProject(),
        error: () => this.toast.error('Failed to delete list')
      });
    });
  }

  // ---- Project ----
  editProject(): void {
    if (!this.can('edit_project')) return;
    if (!this.project) return;
    this.openDialog(ProjectFormDialogComponent, { width: '720px', maxWidth: '95vw', data: { project: this.project } })
      .subscribe(() => this.loadProject());
  }

  deleteProject(): void {
    if (!this.project) return;
    this.openDialog(ConfirmDialogComponent, {
      width: '420px',
      data: {
        title: 'Delete project',
        message: `Delete "${this.project.name}" and all its tasks? This cannot be undone.`,
        confirmText: 'Delete',
        danger: true
      }
    }).subscribe(() => {
      if (!this.project) return;
      this.projectService.deleteProject(this.project.id).subscribe({
        next: () => {
          this.toast.success('Project deleted');
          this.router.navigate(['/projects']);
        },
        error: () => this.toast.error('Failed to delete project')
      });
    });
  }

  goBack(): void {
    this.router.navigate(['/projects']);
  }

  // -------------------------------------------------------------- internals

  /** Run `action` when write access is confirmed. */
  private ifWritable(action: () => void): void {
    this.writeGuard.requireWrite().subscribe(allowed => {
      if (allowed) action();
    });
  }

  /** Open a dialog and emit only when it closes with a truthy result. */
  private openDialog<T>(component: ComponentType<T>, config: MatDialogConfig): Observable<unknown> {
    const ref: MatDialogRef<T> = this.dialog.open(component, config);
    return ref.afterClosed().pipe(filter(Boolean));
  }
}
