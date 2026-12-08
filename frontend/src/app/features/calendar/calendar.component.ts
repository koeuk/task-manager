import { Component, OnInit } from '@angular/core';
import { CommonModule } from '@angular/common';
import { MatCardModule } from '@angular/material/card';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { MatTooltipModule } from '@angular/material/tooltip';
import { MatDialog, MatDialogModule } from '@angular/material/dialog';
import { TaskService } from '../../core/services/task.service';
import { AuthService } from '../../core/services/auth.service';
import { Task } from '../../core/models/project.model';
import { TaskDetailDialogComponent, TASK_DETAIL_DRAWER } from '../tasks/task-detail-dialog/task-detail-dialog.component';
import { statusLabel, statusColor, priorityColor, priorityLabel } from '../../core/utils/task-meta';

/** Tasks shown per day before the rest collapse behind "Show more". */
const MAX_VISIBLE_TASKS = 5;

interface CalendarDay {
  date: Date;
  key: string;
  inMonth: boolean;
  isToday: boolean;
  tasks: Task[];
}

@Component({
  selector: 'app-calendar',
  standalone: true,
  imports: [
    CommonModule,
    MatCardModule,
    MatButtonModule,
    MatIconModule,
    MatProgressSpinnerModule,
    MatTooltipModule,
    MatDialogModule
  ],
  templateUrl: './calendar.component.html'
})
export class CalendarComponent implements OnInit {
  weekdays = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
  days: CalendarDay[] = [];
  monthLabel = '';
  loading = true;
  statusLabel = statusLabel;
  statusColor = statusColor;
  priorityColor = priorityColor;
  priorityLabel = priorityLabel;
  brokenAvatars = new Set<string>();

  initials(name: string): string {
    return name.trim().split(/\s+/).slice(0, 2).map(part => part.charAt(0)).join('').toUpperCase() || '?';
  }

  readonly maxVisible = MAX_VISIBLE_TASKS;
  /** Keys of days showing all their tasks; survives a task reload. */
  expandedDays = new Set<string>();

  toggleDay(key: string): void {
    if (!this.expandedDays.delete(key)) this.expandedDays.add(key);
  }

  private viewDate = new Date();
  private tasksByDay = new Map<string, Task[]>();

  constructor(
    private taskService: TaskService,
    private dialog: MatDialog,
    private authService: AuthService
  ) {}

  ngOnInit(): void {
    this.viewDate.setDate(1);
    this.authService.currentUser$.subscribe(user => {
      if (user) {
        this.loadTasks();
      } else {
        this.tasksByDay.clear();
        this.buildGrid();
        this.loading = false;
      }
    });
  }

  get isAuthenticated(): boolean {
    return this.authService.isAuthenticated();
  }

  loadTasks(): void {
    if (!this.authService.isAuthenticated()) {
      this.tasksByDay.clear();
      this.buildGrid();
      this.loading = false;
      return;
    }

    this.loading = true;
    this.taskService.getTasks({ per_page: 500 }).subscribe({
      next: (res) => {
        this.tasksByDay.clear();
        for (const task of res.data) {
          if (!task.due_date) continue;
          const key = task.due_date.substring(0, 10);
          const list = this.tasksByDay.get(key) ?? [];
          list.push(task);
          this.tasksByDay.set(key, list);
        }
        this.buildGrid();
        this.loading = false;
      },
      error: () => {
        this.buildGrid();
        this.loading = false;
      }
    });
  }

  private buildGrid(): void {
    const year = this.viewDate.getFullYear();
    const month = this.viewDate.getMonth();
    this.monthLabel = this.viewDate.toLocaleDateString(undefined, { month: 'long', year: 'numeric' });

    const first = new Date(year, month, 1);
    const start = new Date(first);
    start.setDate(first.getDate() - first.getDay()); // back to Sunday

    const today = new Date();
    const todayKey = this.dateKey(today);

    const days: CalendarDay[] = [];
    for (let i = 0; i < 42; i++) {
      const date = new Date(start);
      date.setDate(start.getDate() + i);
      const key = this.dateKey(date);
      days.push({
        date,
        key,
        inMonth: date.getMonth() === month,
        isToday: key === todayKey,
        tasks: this.tasksByDay.get(key) ?? []
      });
    }
    this.days = days;
    // Keep the chosen day while it's in this month, otherwise pick today or the 1st.
    const inMonth = days.filter(d => d.inMonth);
    if (!inMonth.some(d => d.key === this.selectedKey)) {
      this.selectedKey = (inMonth.find(d => d.isToday) ?? inMonth[0]).key;
    }
  }

  /** The day whose tasks are listed under the grid on phones. */
  selectedKey = '';

  get selectedDay(): CalendarDay | undefined {
    return this.days.find(d => d.key === this.selectedKey);
  }

  private dateKey(d: Date): string {
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${d.getFullYear()}-${m}-${day}`;
  }

  prevMonth(): void {
    this.viewDate = new Date(this.viewDate.getFullYear(), this.viewDate.getMonth() - 1, 1);
    this.buildGrid();
  }

  nextMonth(): void {
    this.viewDate = new Date(this.viewDate.getFullYear(), this.viewDate.getMonth() + 1, 1);
    this.buildGrid();
  }

  today(): void {
    this.viewDate = new Date();
    this.viewDate.setDate(1);
    this.buildGrid();
  }

  openTask(task: Task): void {
    this.dialog.open(TaskDetailDialogComponent, {
      ...TASK_DETAIL_DRAWER,
      data: { task }
    })
      .afterClosed().subscribe(result => { if (result) this.loadTasks(); });
  }
}
