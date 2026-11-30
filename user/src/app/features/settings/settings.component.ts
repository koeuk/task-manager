import { Component, DestroyRef, OnInit } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { CommonModule } from '@angular/common';
import { ActivatedRoute, Router } from '@angular/router';
import { FormsModule } from '@angular/forms';
import { MatIconModule } from '@angular/material/icon';
import { MatButtonModule } from '@angular/material/button';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatTooltipModule } from '@angular/material/tooltip';
import { MatDialog, MatDialogModule } from '@angular/material/dialog';
import { ThemeService } from '../../core/services/theme.service';
import { AuthService } from '../../core/services/auth.service';
import { ActivityService, ActivityFilters } from '../../core/services/activity.service';
import { ToastService } from '../../core/services/toast.service';
import { User } from '../../core/models/user.model';
import { ActivityLog } from '../../core/models/activity.model';
import { ActivityDetailDialogComponent } from '../activity/activity-detail-dialog/activity-detail-dialog.component';
import { ConfirmDialogComponent, ConfirmDialogData } from '../../shared/components/confirm-dialog/confirm-dialog.component';
import { ProfileComponent } from '../profile/profile.component';
import { getActivityChanges, FieldChange } from '../../core/utils/activity-utils';
import { environment } from '../../../environments/environment';

export type SettingsSection = 'account' | 'security' | 'appearance' | 'activity' | 'about';

interface SectionDef {
  id: SettingsSection;
  label: string;
  icon: string;
  description: string;
}

/** One activity row, computed once per load rather than per change detection. */
interface ActivityRow {
  act: ActivityLog;
  icon: string;
  badge: { bg: string; text: string; label: string };
  changes: FieldChange[];
}

@Component({
  selector: 'app-settings',
  standalone: true,
  imports: [
    CommonModule,
    FormsModule,
    MatIconModule,
    MatButtonModule,
    MatProgressBarModule,
    MatTooltipModule,
    MatDialogModule,
    ProfileComponent
  ],
  templateUrl: './settings.component.html'
})
export class SettingsComponent implements OnInit {
  readonly sections: SectionDef[] = [
    { id: 'account', label: 'Account', icon: 'person', description: 'Your photo, name, email and phone number.' },
    { id: 'security', label: 'Security', icon: 'lock', description: 'Change your password and sign out of this device.' },
    { id: 'appearance', label: 'Appearance', icon: 'palette', description: 'Choose how Task Manager looks on this device.' },
    { id: 'activity', label: 'Activity', icon: 'history', description: 'A read-only record of actions taken in your workspaces.' },
    { id: 'about', label: 'About', icon: 'info', description: 'Version and app information.' }
  ];

  readonly actionFilters = [
    { value: '', label: 'All' },
    { value: 'created', label: 'Created' },
    { value: 'updated', label: 'Updated' },
    { value: 'completed', label: 'Completed' },
    { value: 'comment_added', label: 'Comments' }
  ];

  readonly appName = environment.appName;
  readonly appVersion = environment.version;

  section: SettingsSection = 'account';
  currentUser: User | null = null;

  // Activity section
  rows: ActivityRow[] = [];
  loadingActivities = false;
  activitiesLoaded = false;
  actionFilter = '';
  searchQuery = '';
  adminScope: 'all' | 'mine' = 'mine';
  activityPage = 1;
  activityTotal = 0;
  activityLastPage = 1;

  constructor(
    public themeService: ThemeService,
    private authService: AuthService,
    private activityService: ActivityService,
    private toast: ToastService,
    private dialog: MatDialog,
    private route: ActivatedRoute,
    private router: Router,
    private destroyRef: DestroyRef
  ) {}

  ngOnInit(): void {
    this.route.queryParamMap
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe(params => {
        const s = params.get('section') as SettingsSection | null;
        this.section = s && this.sections.some(d => d.id === s) ? s : 'account';
        this.loadActivitiesIfNeeded();
      });

    this.authService.currentUser$
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe(user => {
        const firstUser = !this.currentUser && !!user;
        this.currentUser = user;
        if (user && firstUser) {
          // Admins default to everyone's activity, others to their own.
          this.adminScope = user.role === 'admin' ? 'all' : 'mine';
          this.loadActivitiesIfNeeded();
        }
      });
  }

  get active(): SectionDef {
    return this.sections.find(s => s.id === this.section) ?? this.sections[0];
  }

  get isAdmin(): boolean {
    return this.currentUser?.role === 'admin';
  }

  select(section: SettingsSection): void {
    this.router.navigate([], {
      relativeTo: this.route,
      queryParams: { section },
      replaceUrl: true
    });
  }

  // ---- Appearance ----

  setTheme(dark: boolean): void {
    this.themeService.setDark(dark);
  }

  // ---- Security ----

  signOut(): void {
    const data: ConfirmDialogData = {
      title: 'Sign out?',
      message: 'You will need to sign in again to use Task Manager on this device.',
      confirmText: 'Sign out'
    };
    this.dialog.open(ConfirmDialogComponent, { width: '420px', data })
      .afterClosed()
      .subscribe(ok => {
        if (ok) this.authService.logout();
      });
  }

  // ---- Activity ----

  /** Activity is only fetched once its section is first opened. */
  private loadActivitiesIfNeeded(): void {
    if (this.section === 'activity' && this.currentUser && !this.activitiesLoaded && !this.loadingActivities) {
      this.loadActivities(1);
    }
  }

  loadActivities(page: number = 1): void {
    if (!this.currentUser) return;
    this.loadingActivities = true;
    this.activityPage = page;

    const filters: ActivityFilters = {
      action: this.actionFilter || undefined,
      search: this.searchQuery?.trim() || undefined,
      page: this.activityPage,
      per_page: 15
    };

    if (!this.isAdmin || this.adminScope === 'mine') {
      filters.user_id = this.currentUser.id;
    }

    this.activityService.getActivities(filters).subscribe({
      next: (res) => {
        this.rows = res.data.map(act => ({
          act,
          icon: this.getActionIcon(act.action),
          badge: this.getActionBadge(act.action),
          changes: getActivityChanges(act.properties)
        }));
        this.activityTotal = res.total;
        this.activityLastPage = res.last_page;
        this.loadingActivities = false;
        this.activitiesLoaded = true;
      },
      error: () => {
        this.toast.error('Failed to load activity records');
        this.loadingActivities = false;
      }
    });
  }

  setAdminScope(scope: 'all' | 'mine'): void {
    this.adminScope = scope;
    this.loadActivities(1);
  }

  setActionFilter(action: string): void {
    this.actionFilter = action;
    this.loadActivities(1);
  }

  onSearch(): void {
    this.loadActivities(1);
  }

  clearFilters(): void {
    this.actionFilter = '';
    this.searchQuery = '';
    this.loadActivities(1);
  }

  openActivityDetails(act: ActivityLog): void {
    this.dialog.open(ActivityDetailDialogComponent, {
      width: '640px',
      maxWidth: '95vw',
      data: { activity: act }
    });
  }

  trackRow(_: number, r: ActivityRow): number {
    return r.act.id;
  }

  relativeTime(isoString: string): string {
    if (!isoString) return '';
    const then = new Date(isoString).getTime();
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

  private getActionIcon(action: string): string {
    const act = (action || '').toLowerCase();
    if (act.includes('complete')) return 'check_circle';
    if (act.includes('comment')) return 'chat_bubble';
    if (act.includes('login')) return 'login';
    if (act.includes('logout')) return 'logout';
    if (act.includes('create')) return 'add_circle';
    if (act.includes('delete')) return 'delete';
    if (act.includes('update')) return 'edit';
    return 'history';
  }

  private getActionBadge(action: string): { bg: string; text: string; label: string } {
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
    if (act.includes('update')) {
      return { bg: 'bg-blue-50 dark:bg-blue-950/40 border-blue-200 dark:border-blue-800', text: 'text-blue-700 dark:text-blue-400', label: 'Updated' };
    }
    return { bg: 'bg-slate-100 dark:bg-slate-800 border-slate-200 dark:border-slate-700', text: 'text-slate-700 dark:text-slate-300', label: action };
  }
}
