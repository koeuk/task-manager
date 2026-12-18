import { TaskDetailDialogComponent, TASK_DETAIL_DRAWER } from '../../../../features/tasks/task-detail-dialog/task-detail-dialog.component';
import { Task as UserTask } from '../../../../core/models/project.model';
import { Component, DestroyRef, OnInit } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { CommonModule } from '@angular/common';
import { FormBuilder, FormGroup, ReactiveFormsModule } from '@angular/forms';
import { MatTableModule, MatTableDataSource } from '@angular/material/table';
import { MatPaginatorModule, PageEvent } from '@angular/material/paginator';
import { MatSortModule, Sort } from '@angular/material/sort';
import { MatCardModule } from '@angular/material/card';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { MatMenuModule } from '@angular/material/menu';
import { MatDialog, MatDialogModule } from '@angular/material/dialog';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatChipsModule } from '@angular/material/chips';
import { MatDividerModule } from '@angular/material/divider';
import { EMPTY, Subject, catchError, debounceTime, expand, of, reduce, switchMap } from 'rxjs';
import { TaskFilters, TaskService } from '../../../core/services/task.service';
import { ToastService } from '../../../core/services/toast.service';
import { Task } from '../../../core/models/project.model';
import { TaskDialogComponent } from '../task-dialog/task-dialog.component';
import { ConfirmDialogComponent } from '../../../shared/components/confirm-dialog/confirm-dialog.component';
import { exportToCsv } from '../../../core/utils/csv-export';
import { isPastDay } from '../../../core/utils/date-utils';
import { TASK_PRIORITY_LABELS, TASK_STATUS_LABELS } from '../../../core/utils/task-meta';
import { ActivatedRoute } from '@angular/router';

/** How long to wait after the last keystroke before re-querying. */
const SEARCH_DEBOUNCE_MS = 300;

/** Page size used when pulling every matching row for CSV export (API max is 500). */
const EXPORT_PAGE_SIZE = 500;

type SortColumn = NonNullable<TaskFilters['sort']>;

@Component({
  selector: 'app-task-list',
  standalone: true,
  imports: [
    CommonModule,
    ReactiveFormsModule,
    MatTableModule,
    MatPaginatorModule,
    MatSortModule,
    MatCardModule,
    MatButtonModule,
    MatIconModule,
    MatFormFieldModule,
    MatInputModule,
    MatSelectModule,
    MatMenuModule,
    MatDialogModule,
    MatProgressBarModule,
    MatChipsModule,
    MatDividerModule
  ],
  templateUrl: './task-list.component.html',
  styleUrls: ['./task-list.component.scss']
})
export class TaskListComponent implements OnInit {
  displayedColumns: string[] = ['title', 'project', 'status', 'priority', 'assignee', 'due_date', 'actions'];
  dataSource = new MatTableDataSource<Task>();
  loading = false;
  /** False until the first response lands, so "No tasks found" never flashes on open. */
  loaded = false;
  exporting = false;
  filterForm!: FormGroup;
  total = 0;
  pageIndex = 0;
  pageSize = 10;

  // Server-side sort. Default: soonest due first, so overdue work surfaces.
  sortActive: SortColumn = 'due_date';
  sortDirection: 'asc' | 'desc' = 'asc';

  readonly statusOptions = Object.entries(TASK_STATUS_LABELS);
  readonly priorityOptions = Object.entries(TASK_PRIORITY_LABELS);

  /** Every load goes through here; switchMap drops stale in-flight responses. */
  private readonly load$ = new Subject<void>();

  constructor(
    private taskService: TaskService,
    private fb: FormBuilder,
    private dialog: MatDialog,
    private toast: ToastService,
    private route: ActivatedRoute,
    private destroyRef: DestroyRef
  ) {}

  clearFilters(): void {
    this.filterForm.reset({ search: '', status: '', priority: '' }, { emitEvent: false });
    this.reloadFromFirstPage();
  }

  ngOnInit(): void {
    // Allow deep-linking with a search term (e.g. from a notification)
    const initialSearch = this.route.snapshot.queryParamMap.get('search') || '';
    this.filterForm = this.fb.group({ search: [initialSearch], status: [''], priority: [''] });

    this.load$
      .pipe(
        switchMap(() => {
          this.loading = true;
          return this.taskService
            .getTasks({ ...this.query(), page: this.pageIndex + 1, per_page: this.pageSize })
            .pipe(
              catchError(() => {
                this.toast.error('Failed to load tasks');
                return of(null);
              })
            );
        }),
        takeUntilDestroyed(this.destroyRef)
      )
      .subscribe(res => {
        this.loading = false;
        if (!res) return;

        // The page we asked for can be past the end (e.g. after deleting the
        // last row of the last page). Step back to the real last page.
        if (!res.data.length && res.total > 0 && this.pageIndex > 0) {
          this.pageIndex = Math.max(0, Math.ceil(res.total / this.pageSize) - 1);
          this.loadTasks();
          return;
        }

        this.dataSource.data = res.data;
        this.total = res.total;
        this.loaded = true;
      });

    this.filterForm.get('search')?.valueChanges
      .pipe(
        debounceTime(SEARCH_DEBOUNCE_MS),
        takeUntilDestroyed(this.destroyRef)
      )
      .subscribe(() => this.reloadFromFirstPage());

    this.filterForm.get('status')?.valueChanges
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe(() => this.reloadFromFirstPage());

    this.filterForm.get('priority')?.valueChanges
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe(() => this.reloadFromFirstPage());

    this.loadTasks();
  }

  loadTasks(): void {
    this.load$.next();
  }

  viewTask(task: Task): void {
    this.taskService.getTask(task.id).subscribe({ next: details => {
      this.dialog.open(TaskDetailDialogComponent, {
        ...TASK_DETAIL_DRAWER, data: { task: details as UserTask }
      }).afterClosed().subscribe(result => { if (result) this.loadTasks(); });
    }, error: error => this.toast.error(error) });
  }

  openDialog(task?: Task): void {
    this.dialog.open(TaskDialogComponent, { width: '720px', maxWidth: '95vw', data: task || null })
      .afterClosed().subscribe(result => { if (result) this.loadTasks(); });
  }

  deleteTask(task: Task): void {
    this.dialog.open(ConfirmDialogComponent, {
      width: '420px',
      autoFocus: 'first-tabbable', // honour cdkFocusInitial on Confirm
      data: {
        title: 'Delete task?',
        message: `"${task.title}" will be permanently removed. This cannot be undone.`,
        confirmText: 'Delete',
        danger: true,
        icon: 'delete'
      }
    }).afterClosed().subscribe(confirmed => {
      if (!confirmed) return;

      this.taskService.deleteTask(task.id).subscribe({
        next: () => {
          this.toast.success('Task deleted');
          // Removing the only row on a later page: go back one page.
          if (this.dataSource.data.length === 1 && this.pageIndex > 0) {
            this.pageIndex--;
          }
          this.loadTasks();
        },
        error: (error) => this.toast.error(error)
      });
    });
  }

  onPageChange(event: PageEvent): void {
    this.pageIndex = event.pageIndex;
    this.pageSize = event.pageSize;
    this.loadTasks();
  }

  onSortChange(sort: Sort): void {
    // Clearing a sort (third click) falls back to the default ordering.
    if (sort.direction) {
      this.sortActive = sort.active as SortColumn;
      this.sortDirection = sort.direction;
    } else {
      this.sortActive = 'due_date';
      this.sortDirection = 'asc';
    }
    this.reloadFromFirstPage();
  }

  statusLabel(status: Task['status']): string {
    return TASK_STATUS_LABELS[status] ?? status;
  }

  priorityLabel(priority: Task['priority']): string {
    return TASK_PRIORITY_LABELS[priority] ?? priority;
  }

  /** Past its due day and not finished. */
  isOverdue(task: Task): boolean {
    return task.status !== 'completed' && isPastDay(task.due_date);
  }

  exportCsv(): void {
    if (!this.total) {
      this.toast.info('No tasks to export');
      return;
    }

    // Pagination is server-side, so walk every page matching the current
    // filters and sort — this.dataSource.data is only the page on screen.
    this.exporting = true;
    const fetchPage = (page: number) =>
      this.taskService.getTasks({ ...this.query(), page, per_page: EXPORT_PAGE_SIZE });

    fetchPage(1)
      .pipe(
        expand(res => (res.current_page < res.last_page ? fetchPage(res.current_page + 1) : EMPTY)),
        reduce((all, res) => all.concat(res.data), [] as Task[])
      )
      .subscribe({
        next: (tasks) => {
          this.exporting = false;
          exportToCsv('tasks', tasks, [
            { header: 'Title', value: t => t.title },
            { header: 'Status', value: t => this.statusLabel(t.status) },
            { header: 'Priority', value: t => this.priorityLabel(t.priority) },
            { header: 'Assignee', value: t => t.assignee?.name ?? 'Unassigned' },
            { header: 'Project', value: t => t.project?.name ?? '' },
            { header: 'Due Date', value: t => t.due_date ?? '' },
            { header: 'Overdue', value: t => (this.isOverdue(t) ? 'Yes' : '') },
            { header: 'Created', value: t => t.created_at ?? '' }
          ]);
        },
        error: () => {
          this.exporting = false;
          this.toast.error('Failed to export tasks');
        }
      });
  }

  private reloadFromFirstPage(): void {
    this.pageIndex = 0;
    this.loadTasks();
  }

  /** Current filters + sort, shared by the table load and the export. */
  private query(): TaskFilters {
    return {
      search: this.filterForm.get('search')?.value,
      status: this.filterForm.get('status')?.value,
      priority: this.filterForm.get('priority')?.value,
      sort: this.sortActive,
      direction: this.sortDirection
    };
  }
}
