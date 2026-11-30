import { Component, ElementRef, OnDestroy, OnInit, ViewChild } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { HttpClient, HttpParams } from '@angular/common/http';
import { Subscription } from 'rxjs';
import { Chart, registerables } from 'chart.js';
import { MatCardModule } from '@angular/material/card';
import { MatIconModule } from '@angular/material/icon';
import { MatButtonModule } from '@angular/material/button';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { MatTooltipModule } from '@angular/material/tooltip';
import { MatDatepickerModule } from '@angular/material/datepicker';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { ThemeService } from '../../core/services/theme.service';
import { ProjectService } from '../../core/services/project.service';
import { Project } from '../../core/models/project.model';
import { startOfToday, toDateString } from '../../core/utils/date-utils';
import { environment } from '../../../environments/environment';

Chart.register(...registerables);

interface KpiMetrics {
  completed: number;
  on_time: number;
  late: number;
  /** null when nothing completed in the window had a due date */
  on_time_rate: number | null;
  avg_cycle_days: number | null;
  hours_completed: number;
  open: number;
  overdue: number;
}

interface KpiMember extends KpiMetrics {
  user: { id: number; name: string; email: string; avatar: string | null };
  in_progress: number;
  assigned_in_range: number;
}

interface KpiResponse {
  range: { from: string; to: string };
  team: KpiMetrics & { members: number; unassigned_open: number };
  members: KpiMember[];
}

type SortKey = 'name' | 'completed' | 'on_time_rate' | 'late' | 'avg_cycle_days' | 'hours_completed' | 'open' | 'overdue';

@Component({
  selector: 'app-performance',
  standalone: true,
  imports: [
    CommonModule, FormsModule,
    MatCardModule, MatIconModule, MatButtonModule, MatProgressSpinnerModule, MatTooltipModule,
    MatDatepickerModule, MatFormFieldModule, MatInputModule, MatSelectModule
  ],
  templateUrl: './performance.component.html',
  styleUrls: ['./performance.component.scss']
})
export class PerformanceComponent implements OnInit, OnDestroy {
  @ViewChild('memberCanvas') set memberCanvas(el: ElementRef<HTMLCanvasElement> | undefined) {
    this.memberEl = el; this.renderChart();
  }
  private memberEl?: ElementRef<HTMLCanvasElement>;
  private chart?: Chart;
  private isDark = false;
  private themeSub?: Subscription;

  data: KpiResponse | null = null;
  loading = true;
  error = false;

  projects: Project[] = [];
  projectId: number | null = null;

  // ---- Date filter (same behaviour as the dashboard) ----
  readonly rangePresets = [7, 30, 90];
  preset: number | null = 30;
  rangeStart: Date | null = null;
  rangeEnd: Date | null = null;
  readonly maxDate = startOfToday();

  sortKey: SortKey = 'completed';
  sortDesc = true;

  readonly columns: { key: SortKey; label: string; hint: string }[] = [
    { key: 'completed', label: 'Completed', hint: 'Tasks completed in the period' },
    { key: 'on_time_rate', label: 'On time', hint: 'Share of completed tasks (with a due date) finished on or before the due date' },
    { key: 'late', label: 'Late', hint: 'Completed after the due date' },
    { key: 'avg_cycle_days', label: 'Avg. cycle', hint: 'Average days from task creation to completion' },
    { key: 'hours_completed', label: 'Hours', hint: 'Estimated hours of the completed tasks' },
    { key: 'open', label: 'Open', hint: 'Open tasks assigned right now' },
    { key: 'overdue', label: 'Overdue', hint: 'Open tasks past their due date right now' },
  ];

  constructor(
    private http: HttpClient,
    private theme: ThemeService,
    private projectService: ProjectService
  ) {}

  ngOnInit(): void {
    this.applyPreset(30, false);
    this.themeSub = this.theme.isDark$.subscribe(dark => {
      this.isDark = dark;
      this.renderChart();
    });
    this.projectService.getProjects({ per_page: 100 }).subscribe({
      next: res => (this.projects = res.data ?? [])
    });
    this.load();
  }

  ngOnDestroy(): void {
    this.themeSub?.unsubscribe();
    this.chart?.destroy();
  }

  load(): void {
    this.loading = true;
    this.error = false;
    let params = new HttpParams();
    const from = toDateString(this.rangeStart);
    const to = toDateString(this.rangeEnd);
    if (from && to) params = params.set('from', from).set('to', to);
    if (this.projectId) params = params.set('project_id', this.projectId);

    this.http.get<KpiResponse>(`${environment.apiUrl}/kpi`, { params }).subscribe({
      next: res => {
        this.data = res;
        this.loading = false;
        this.renderChart();
      },
      error: () => {
        this.loading = false;
        this.error = true;
      }
    });
  }

  // ------------------------------------------------------------ date filter

  applyPreset(days: number, reload = true): void {
    const end = startOfToday();
    const start = new Date(end);
    start.setDate(start.getDate() - (days - 1));
    this.preset = days;
    this.rangeStart = start;
    this.rangeEnd = end;
    if (reload) this.load();
  }

  onCustomRange(): void {
    if (!this.rangeStart || !this.rangeEnd) return;
    this.preset = null;
    this.load();
  }

  get rangeLabel(): string {
    if (this.preset) return `last ${this.preset} days`;
    const fmt = (d: Date | null) => d?.toLocaleDateString(undefined, { month: 'short', day: 'numeric' }) ?? '';
    return `${fmt(this.rangeStart)} – ${fmt(this.rangeEnd)}`;
  }

  get rangeButtonLabel(): string {
    const s = this.rangeStart;
    const e = this.rangeEnd;
    if (!s || !e) return 'Custom range';
    const short: Intl.DateTimeFormatOptions = { month: 'short', day: 'numeric' };
    const long: Intl.DateTimeFormatOptions = { ...short, year: 'numeric' };
    const startFmt = s.getFullYear() === e.getFullYear() ? short : long;
    return `${s.toLocaleDateString(undefined, startFmt)} – ${e.toLocaleDateString(undefined, long)}`;
  }

  // ------------------------------------------------------------------ table

  sortBy(key: SortKey): void {
    if (this.sortKey === key) {
      this.sortDesc = !this.sortDesc;
    } else {
      this.sortKey = key;
      this.sortDesc = key !== 'name';
    }
  }

  get sortedMembers(): KpiMember[] {
    const rows = [...(this.data?.members ?? [])];
    const val = (m: KpiMember): number | string =>
      this.sortKey === 'name' ? m.user.name.toLowerCase() : (m[this.sortKey] ?? -1);
    rows.sort((a, b) => {
      const x = val(a), y = val(b);
      const cmp = x < y ? -1 : x > y ? 1 : 0;
      return this.sortDesc ? -cmp : cmp;
    });
    return rows;
  }

  /** Tasks completed without a due date (neither on time nor late). */
  noDue(m: KpiMetrics): number {
    return m.completed - m.on_time - m.late;
  }

  initial(name: string): string {
    return (name || '?').charAt(0).toUpperCase();
  }

  /** Text colour band for an on-time rate. */
  rateClass(rate: number | null): string {
    if (rate === null) return 'text-slate-400';
    if (rate >= 80) return 'text-emerald-600 dark:text-emerald-400';
    if (rate >= 50) return 'text-amber-600 dark:text-amber-400';
    return 'text-red-600 dark:text-red-400';
  }

  // ------------------------------------------------------------------ chart

  get chartHeight(): number {
    return Math.max(160, (this.data?.members.length ?? 0) * 34 + 56);
  }

  /** Completed per member, split on time / late / no due date. */
  private renderChart(): void {
    this.chart?.destroy();
    this.chart = undefined;
    const members = this.data?.members.filter(m => m.completed > 0) ?? [];
    if (!this.memberEl || !members.length) return;

    const ink = this.isDark ? '#9ca3af' : '#6b7280';
    const grid = this.isDark ? 'rgba(255,255,255,0.06)' : 'rgba(15,23,42,0.06)';
    const surface = this.isDark ? '#171d2e' : '#ffffff';
    // Validated pair (CVD-safe in both themes); "no due date" is a neutral remainder.
    const onTime = this.isDark ? '#3b82f6' : '#2563eb';
    const late = '#ea580c';
    const none = this.isDark ? '#475569' : '#cbd5e1';

    const segment = (label: string, color: string, values: number[]) => ({
      label, data: values, backgroundColor: color,
      borderColor: surface, borderWidth: { left: 0, right: 2, top: 0, bottom: 0 },
      borderSkipped: false as const, borderRadius: 0, barPercentage: 0.7,
    });

    Chart.defaults.font.family = 'Roboto, "Helvetica Neue", sans-serif';
    Chart.defaults.color = ink;
    this.chart = new Chart(this.memberEl.nativeElement, {
      type: 'bar',
      data: {
        labels: members.map(m => m.user.name),
        datasets: [
          segment('On time', onTime, members.map(m => m.on_time)),
          segment('Late', late, members.map(m => m.late)),
          segment('No due date', none, members.map(m => this.noDue(m))),
        ],
      },
      options: {
        indexAxis: 'y',
        responsive: true,
        maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false, axis: 'y' },
        plugins: {
          legend: { position: 'top', align: 'end', labels: { usePointStyle: true, pointStyle: 'rectRounded', boxWidth: 10 } },
          tooltip: {
            backgroundColor: this.isDark ? '#0f1422' : '#1e293b',
            padding: 10, cornerRadius: 8, boxPadding: 4, usePointStyle: true,
            filter: item => (item.raw as number) > 0,
          },
        },
        scales: {
          x: { stacked: true, beginAtZero: true, grid: { color: grid }, border: { display: false }, ticks: { precision: 0 } },
          y: { stacked: true, grid: { display: false }, border: { display: false } },
        },
      },
    });
  }
}
