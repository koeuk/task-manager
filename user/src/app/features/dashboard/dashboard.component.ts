import { Component, ElementRef, OnDestroy, OnInit, ViewChild } from '@angular/core';
import { CommonModule } from '@angular/common';
import { RouterLink, Router } from '@angular/router';
import { MatCardModule } from '@angular/material/card';
import { MatIconModule } from '@angular/material/icon';
import { MatButtonModule } from '@angular/material/button';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { MatCheckboxModule } from '@angular/material/checkbox';
import { MatTooltipModule } from '@angular/material/tooltip';
import { MatDatepickerModule } from '@angular/material/datepicker';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { FormsModule } from '@angular/forms';
import { MatDialog, MatDialogConfig, MatDialogRef } from '@angular/material/dialog';
import { ComponentType } from '@angular/cdk/portal';
import { Observable, Subscription } from 'rxjs';
import { Chart, registerables } from 'chart.js';
import { filter } from 'rxjs/operators';
import { HttpClient, HttpParams } from '@angular/common/http';
import { AuthService } from '../../core/services/auth.service';
import { WriteGuardService } from '../../core/services/write-guard.service';
import { ToastService } from '../../core/services/toast.service';
import { ThemeService } from '../../core/services/theme.service';
import { TaskService } from '../../core/services/task.service';
import { ProjectService } from '../../core/services/project.service';
import { Task, Project } from '../../core/models/project.model';
import { TaskFormDialogComponent } from '../tasks/task-form-dialog/task-form-dialog.component';
import { TaskDetailDialogComponent } from '../tasks/task-detail-dialog/task-detail-dialog.component';
import { ProjectFormDialogComponent } from '../projects/project-form-dialog/project-form-dialog.component';
import {
  priorityColor, priorityLabel, projectStatusColor, statusColor, statusLabel,
  STATUS_OPTIONS, PRIORITY_OPTIONS
} from '../../core/utils/task-meta';
import { daysFromToday, startOfToday, toDateString } from '../../core/utils/date-utils';
import { environment } from '../../../environments/environment';

Chart.register(...registerables);

/** Chart data over every task in the user's visible projects. */
interface DashboardInsights {
  totals: {
    total: number;
    open: number;
    completed: number;
    overdue: number;
    due_this_week: number;
    unassigned_open: number;
    completed_last_7_days: number;
    created_in_range: number;
    completed_in_range: number;
  };
  range: { from: string; to: string };
  by_status: Record<string, number>;
  open_by_priority: Record<string, number>;
  trend: { date: string; created: number; completed: number }[];
  projects: { id: number; name: string; color: string | null; status: string; total: number; completed: number }[];
}

interface DashboardStats {
  insights: DashboardInsights;
  total_projects: number;
  active_projects: number;
  total_tasks: number;
  pending_tasks: number;
  in_progress_tasks: number;
  completed_tasks: number;
  overdue_tasks: number;
  recent_projects: Project[];
  recent_tasks: Task[];
  upcoming_tasks: Task[];
}

@Component({
  selector: 'app-dashboard',
  standalone: true,
  imports: [
    CommonModule,
    RouterLink,
    MatCardModule,
    MatIconModule,
    MatButtonModule,
    MatProgressBarModule,
    MatProgressSpinnerModule,
    MatCheckboxModule,
    MatTooltipModule,
    MatDatepickerModule,
    MatFormFieldModule,
    MatInputModule,
    FormsModule
  ],
  templateUrl: './dashboard.component.html',
  styleUrls: ['./dashboard.component.scss']
})
export class DashboardComponent implements OnInit, OnDestroy {
  // Canvases live inside *ngIf blocks, so charts are drawn from the setters
  // once both the element and the data exist.
  @ViewChild('trendCanvas') set trendCanvas(el: ElementRef<HTMLCanvasElement> | undefined) {
    this.trendEl = el; this.renderCharts();
  }
  @ViewChild('priorityCanvas') set priorityCanvas(el: ElementRef<HTMLCanvasElement> | undefined) {
    this.priorityEl = el; this.renderCharts();
  }
  @ViewChild('statusCanvas') set statusCanvas(el: ElementRef<HTMLCanvasElement> | undefined) {
    this.statusEl = el; this.renderCharts();
  }
  private trendEl?: ElementRef<HTMLCanvasElement>;
  private priorityEl?: ElementRef<HTMLCanvasElement>;
  private statusEl?: ElementRef<HTMLCanvasElement>;
  private charts: Chart[] = [];
  private isDark = false;
  private themeSub?: Subscription;

  // ---- Date filter: drives the activity trend and the in-range totals ----
  readonly rangePresets = [7, 14, 30, 90];
  preset: number | null = 14;
  rangeStart: Date | null = null;
  rangeEnd: Date | null = null;
  readonly maxDate = startOfToday();

  readonly statusOptions = STATUS_OPTIONS;
  readonly priorityOptions = PRIORITY_OPTIONS;
  statusColor = statusColor;
  statusLabel = statusLabel;

  stats: DashboardStats | null = null;
  loading = true;
  loadingTasks = true;
  userName = '';
  today = new Date();

  projects: Project[] = [];

  // Task buckets — what the user actually needs to act on
  overdueTasks: Task[] = [];

  /** Each bucket shows this many rows until the user expands it. */
  readonly rowLimit = 10;
  expanded: Record<string, boolean> = {};
  todayTasks: Task[] = [];
  upcomingTasks: Task[] = [];

  priorityColor = priorityColor;
  priorityLabel = priorityLabel;
  projectStatusColor = projectStatusColor;

  constructor(
    private http: HttpClient,
    private authService: AuthService,
    private router: Router,
    private writeGuard: WriteGuardService,
    private taskService: TaskService,
    private projectService: ProjectService,
    private dialog: MatDialog,
    private toast: ToastService,
    private theme: ThemeService
  ) {}

  ngOnInit(): void {
    this.applyPreset(14, false);
    this.themeSub = this.theme.isDark$.subscribe(dark => {
      this.isDark = dark;
      this.renderCharts();
    });

    this.authService.currentUser$.subscribe(user => {
      this.userName = user?.name ?? '';
      if (user) {
        this.loadDashboardData();
        this.loadTasks();
        this.loadProjects();
      } else {
        this.stats = null;
        this.projects = [];
        this.overdueTasks = [];
        this.todayTasks = [];
        this.upcomingTasks = [];
        this.loading = false;
        this.loadingTasks = false;
      }
    });
  }

  /** Pick a "last N days" window (today inclusive). */
  applyPreset(days: number, reload = true): void {
    const end = startOfToday();
    const start = new Date(end);
    start.setDate(start.getDate() - (days - 1));
    this.preset = days;
    this.rangeStart = start;
    this.rangeEnd = end;
    if (reload) this.loadDashboardData();
  }

  /** Custom range from the date picker; reloads once both ends are set. */
  onCustomRange(): void {
    if (!this.rangeStart || !this.rangeEnd) return;
    this.preset = null;
    this.loadDashboardData();
  }

  /** Human label for the active window, e.g. "last 30 days" or "Nov 1 – Nov 30". */
  get rangeLabel(): string {
    if (this.preset) return `last ${this.preset} days`;
    const fmt = (d: Date | null) => d?.toLocaleDateString(undefined, { month: 'short', day: 'numeric' }) ?? '';
    return `${fmt(this.rangeStart)} – ${fmt(this.rangeEnd)}`;
  }

  /** Dates shown on the range button, e.g. "Sep 2 – Nov 30, 2026". */
  get rangeButtonLabel(): string {
    const s = this.rangeStart;
    const e = this.rangeEnd;
    if (!s || !e) return 'Custom range';
    const short: Intl.DateTimeFormatOptions = { month: 'short', day: 'numeric' };
    const long: Intl.DateTimeFormatOptions = { ...short, year: 'numeric' };
    // Year once at the end, unless the range straddles two years.
    const startFmt = s.getFullYear() === e.getFullYear() ? short : long;
    return `${s.toLocaleDateString(undefined, startFmt)} – ${e.toLocaleDateString(undefined, long)}`;
  }

  ngOnDestroy(): void {
    this.themeSub?.unsubscribe();
    this.destroyCharts();
  }

  get insights(): DashboardInsights | null {
    return this.stats?.insights ?? null;
  }

  /** Share of all tasks in visible projects that are completed. */
  get completionRate(): number {
    const t = this.insights?.totals;
    return t && t.total ? Math.round((t.completed / t.total) * 100) : 0;
  }

  get hasTrendData(): boolean {
    return !!this.insights?.trend.some(d => d.created || d.completed);
  }

  get hasOpenTasks(): boolean {
    return !!this.insights && this.insights.totals.open > 0;
  }

  statusShare(count: number): number {
    const total = this.insights?.totals.total ?? 0;
    return total ? Math.round((count / total) * 100) : 0;
  }

  projectPercent(p: { total: number; completed: number }): number {
    return p.total ? Math.round((p.completed / p.total) * 100) : 0;
  }

  get greeting(): string {
    const h = new Date().getHours();
    if (h < 12) return 'Good morning';
    if (h < 18) return 'Good afternoon';
    return 'Good evening';
  }

  /** Nothing due, nothing late — used for the all-clear state. */
  get hasNothingDue(): boolean {
    return !this.overdueTasks.length && !this.todayTasks.length && !this.upcomingTasks.length;
  }

  /** Check if user is authenticated (has an account) */
  get isAuthenticated(): boolean {
    return this.authService.isAuthenticated();
  }

  loadDashboardData(): void {
    if (!this.authService.isAuthenticated()) {
      this.stats = null;
      this.loading = false;
      return;
    }
    let params = new HttpParams();
    const from = toDateString(this.rangeStart);
    const to = toDateString(this.rangeEnd);
    if (from && to) params = params.set('from', from).set('to', to);

    this.http.get<DashboardStats>(`${environment.apiUrl}/dashboard`, { params }).subscribe({
      next: (data) => {
        this.stats = data;
        this.loading = false;
        this.renderCharts();
      },
      error: () => (this.loading = false)
    });
  }

  loadProjects(): void {
    if (!this.authService.isAuthenticated()) {
      this.projects = [];
      return;
    }
    this.projectService.getProjects({ per_page: 100 }).subscribe({
      next: (res) => (this.projects = res.data ?? [])
    });
  }

  loadTasks(): void {
    if (!this.authService.isAuthenticated()) {
      this.bucketTasks([]);
      this.loadingTasks = false;
      return;
    }
    this.loadingTasks = true;
    this.taskService.getTasks({ per_page: 100 }).subscribe({
      next: (res) => {
        this.bucketTasks(res.data ?? []);
        this.loadingTasks = false;
      },
      error: () => (this.loadingTasks = false)
    });
  }

  /** Split open tasks into overdue / due today / due in the next 7 days. */
  private bucketTasks(tasks: Task[]): void {
    const dated = tasks
      .filter(t => t.status !== 'completed' && !!t.due_date)
      .map(t => ({ task: t, days: daysFromToday(t.due_date) }))
      .filter((x): x is { task: Task; days: number } => x.days !== null)
      .sort((a, b) => a.days - b.days);

    this.overdueTasks = dated.filter(x => x.days < 0).map(x => x.task);
    this.todayTasks = dated.filter(x => x.days === 0).map(x => x.task);
    this.upcomingTasks = dated.filter(x => x.days >= 1 && x.days <= 7).map(x => x.task);
  }

  /** Inline check-off straight from the dashboard. */
  completeTask(task: Task, event?: Event): void {
    event?.stopPropagation();
    this.ifWritable(() => {
      this.taskService.updateStatus(task.id, 'completed').subscribe({
        next: () => {
          this.toast.success(`"${task.title}" completed`);
          this.refresh();
        },
        error: () => this.toast.error('Failed to update task')
      });
    });
  }

  openTask(task: Task): void {
    // Read-only view — no write guard; the dialog guards its own actions.
    this.openDialog(TaskDetailDialogComponent, {
      position: { right: '0', top: '0' },
      height: '100vh',
      maxHeight: '100vh',
      width: '560px',
      maxWidth: '100vw',
      panelClass: 'drawer-panel',
      data: { task }
    }).subscribe(() => this.refresh());
  }

  /** Quick-add a task without leaving the dashboard. */
  quickAddTask(): void {
    this.ifWritable(() => {
      this.projectService.getProjects({ per_page: 100 }).subscribe({
        next: (res) => {
          this.projects = res.data ?? [];
          if (!this.projects.length) {
            this.toast.info('Create a project first before adding tasks');
            return;
          }
          this.openDialog(TaskFormDialogComponent, {
            position: { right: '0', top: '0' },
            height: '100vh',
            maxHeight: '100vh',
            width: '520px',
            maxWidth: '100vw',
            panelClass: 'drawer-panel',
            data: { projects: this.projects }
          }).subscribe(() => this.refresh());
        },
        error: () => this.toast.error('Failed to load projects')
      });
    });
  }

  createProject(): void {
    this.ifWritable(() => {
      this.openDialog(ProjectFormDialogComponent, { width: '520px', maxWidth: '95vw', data: {} })
        .subscribe(() => this.refresh());
    });
  }

  /** "3 days ago" / "in 2 days" style hint. Dashboard only lists tasks within
   *  the next 7 days, so any positive count is shown as "in N days". */
  dueHint(task: Task): string {
    const days = daysFromToday(task.due_date);
    if (days === null) return '';

    if (days === 0) return 'Today';
    if (days === 1) return 'Tomorrow';
    if (days === -1) return 'Yesterday';
    return days < 0 ? `${Math.abs(days)} days ago` : `in ${days} days`;
  }

  // ------------------------------------------------------------------ charts

  /** (Re)draw every chart whose canvas is on screen. Cheap enough to call on
   *  any change: data load, theme toggle, or a canvas appearing. */
  private renderCharts(): void {
    this.destroyCharts();
    const data = this.insights;
    if (!data) return;

    const ink = this.isDark ? '#9ca3af' : '#6b7280';
    const grid = this.isDark ? 'rgba(255,255,255,0.06)' : 'rgba(15,23,42,0.06)';
    const surface = this.isDark ? '#171d2e' : '#ffffff';
    const tooltip = {
      backgroundColor: this.isDark ? '#0f1422' : '#1e293b',
      padding: 10,
      cornerRadius: 8,
      boxPadding: 4,
      usePointStyle: true,
    };
    Chart.defaults.font.family = 'Roboto, "Helvetica Neue", sans-serif';
    Chart.defaults.color = ink;

    if (this.trendEl && this.hasTrendData) {
      const created = this.isDark ? '#3b82f6' : '#2563eb';
      const completed = '#16a34a';
      const line = (label: string, color: string, values: number[]) => ({
        label, data: values,
        borderColor: color, backgroundColor: color,
        borderWidth: 2, cubicInterpolationMode: 'monotone' as const,
        pointRadius: 0, pointHoverRadius: 5,
        pointHoverBorderColor: surface, pointHoverBorderWidth: 2,
      });
      this.charts.push(new Chart(this.trendEl.nativeElement, {
        type: 'line',
        data: {
          labels: data.trend.map(d => this.shortDate(d.date)),
          datasets: [
            line('Created', created, data.trend.map(d => d.created)),
            line('Completed', completed, data.trend.map(d => d.completed)),
          ],
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          interaction: { mode: 'index', intersect: false },
          plugins: {
            legend: { position: 'top', align: 'end', labels: { usePointStyle: true, pointStyle: 'line', boxWidth: 18 } },
            tooltip,
          },
          scales: {
            x: { grid: { display: false }, border: { display: false }, ticks: { maxRotation: 0, autoSkipPadding: 12 } },
            y: { beginAtZero: true, grid: { color: grid }, border: { display: false }, ticks: { precision: 0 } },
          },
        },
      }));
    }

    if (this.priorityEl && this.hasOpenTasks) {
      const keys = this.priorityOptions.map(o => o.value);
      this.charts.push(new Chart(this.priorityEl.nativeElement, {
        type: 'bar',
        data: {
          labels: this.priorityOptions.map(o => o.label),
          datasets: [{
            label: 'Open tasks',
            data: keys.map(k => data.open_by_priority[k] ?? 0),
            backgroundColor: keys.map(k => priorityColor(k)),
            borderRadius: 4,
            borderSkipped: 'start',
            barPercentage: 0.7,
          }],
        },
        options: {
          indexAxis: 'y',
          responsive: true,
          maintainAspectRatio: false,
          plugins: { legend: { display: false }, tooltip },
          scales: {
            x: { beginAtZero: true, grid: { color: grid }, border: { display: false }, ticks: { precision: 0 } },
            y: { grid: { display: false }, border: { display: false } },
          },
        },
      }));
    }

    if (this.statusEl && data.totals.total) {
      const keys = this.statusOptions.map(o => o.value);
      this.charts.push(new Chart(this.statusEl.nativeElement, {
        type: 'doughnut',
        data: {
          labels: this.statusOptions.map(o => o.label),
          datasets: [{
            data: keys.map(k => data.by_status[k] ?? 0),
            backgroundColor: keys.map(k => statusColor(k)),
            borderColor: surface,
            borderWidth: 2,
            hoverOffset: 4,
          }],
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          cutout: '72%',
          plugins: { legend: { display: false }, tooltip },
        },
      }));
    }
  }

  private destroyCharts(): void {
    this.charts.forEach(c => c.destroy());
    this.charts = [];
  }

  /** "2026-11-30" -> "Nov 30", built from parts so no timezone shift. */
  private shortDate(iso: string): string {
    const [y, m, d] = iso.split('-').map(Number);
    return new Date(y, m - 1, d).toLocaleDateString(undefined, { month: 'short', day: 'numeric' });
  }

  // -------------------------------------------------------------- internals

  /** The two panels that share a data source; reloaded together after a change. */
  private refresh(): void {
    this.loadTasks();
    this.loadDashboardData();
  }

  /** Run `action` only once the write guard grants access. */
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
