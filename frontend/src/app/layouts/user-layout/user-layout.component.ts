import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { BreakpointObserver } from '@angular/cdk/layout';
import { filter } from 'rxjs';
import { Component, DestroyRef, Injector, OnInit } from '@angular/core';
import { CommonModule } from '@angular/common';
import { NavigationEnd, Router, RouterOutlet, RouterLink, RouterLinkActive } from '@angular/router';
import { MatToolbarModule } from '@angular/material/toolbar';
import { MatSidenavModule } from '@angular/material/sidenav';
import { MatListModule } from '@angular/material/list';
import { MatIconModule } from '@angular/material/icon';
import { MatButtonModule } from '@angular/material/button';
import { MatMenuModule } from '@angular/material/menu';
import { MatBadgeModule } from '@angular/material/badge';
import { MatTooltipModule } from '@angular/material/tooltip';
import { MatDividerModule } from '@angular/material/divider';
import { MatDialog } from '@angular/material/dialog';
import { AuthService } from '../../core/services/auth.service';
import { ThemeService } from '../../core/services/theme.service';
import { NotificationService, AppNotification } from '../../core/services/notification.service';
import { LoginDialogComponent } from '../../features/auth/login-dialog/login-dialog.component';
import { Observable } from 'rxjs';
import { User } from '../../core/models/user.model';
import { BrandingService } from '../../core/services/branding.service';

interface MenuItem {
  icon: string;
  label: string;
  route: string;
}

@Component({
  selector: 'app-user-layout',
  standalone: true,
  imports: [
    CommonModule,
    RouterOutlet,
    RouterLink,
    RouterLinkActive,
    MatToolbarModule,
    MatSidenavModule,
    MatListModule,
    MatIconModule,
    MatButtonModule,
    MatMenuModule,
    MatBadgeModule,
    MatTooltipModule,
    MatDividerModule
  ],
  templateUrl: './user-layout.component.html',
  styleUrls: ['./user-layout.component.scss']
})
export class UserLayoutComponent implements OnInit {
  currentUser$: Observable<User | null>;
  collapsed = false;
  /** Small screens: the sidebar is a slide-over drawer, closed by default. */
  isMobile = false;
  drawerOpen = false;
  /** Set when the avatar URL fails to load, so we fall back to initials. */
  avatarBroken = false;
  brokenLogo = '';

  /** Primary nav only — account pages live in the footer menu. */
  menuItems: MenuItem[] = [
    { icon: 'dashboard', label: 'Dashboard', route: '/dashboard' },
    { icon: 'folder', label: 'Projects', route: '/projects' },
    { icon: 'task_alt', label: 'My Tasks', route: '/tasks' },
    { icon: 'calendar_month', label: 'Calendar', route: '/calendar' },
    { icon: 'insights', label: 'Performance', route: '/performance' },
    { icon: 'history', label: 'Activity Log', route: '/activity' },
    { icon: 'notifications', label: 'Notifications', route: '/notifications' }
  ];

  notifications: AppNotification[] = [];
  showPage = true;

  constructor(
    private authService: AuthService,
    public themeService: ThemeService,
    public notificationService: NotificationService,
    private destroyRef: DestroyRef,
    private injector: Injector,
    private breakpoints: BreakpointObserver,
    private router: Router,
    private dialog: MatDialog,
    public branding: BrandingService
  ) {
    this.currentUser$ = this.authService.currentUser$;
  }

  ngOnInit(): void {
    this.breakpoints.observe('(max-width: 768px)').pipe(takeUntilDestroyed(this.destroyRef)).subscribe(({ matches }) => {
      this.isMobile = matches;
      this.drawerOpen = false;
    });
    this.router.events.pipe(
      filter(event => event instanceof NavigationEnd),
      takeUntilDestroyed(this.destroyRef)
    ).subscribe(() => this.drawerOpen = false);

    this.notificationService.items$.pipe(takeUntilDestroyed(this.destroyRef)).subscribe(items => this.notifications = items);
  }

  openAuthDialog(mode: 'login' | 'register' = 'login'): void {
    this.dialog.open(LoginDialogComponent, {
      width: '420px',
      maxWidth: '95vw',
      restoreFocus: true,
      panelClass: 'auth-dialog',
      data: { initialMode: mode }
    });
  }


  /** Loaded on first use, so it doesn't weigh on the initial page load. */
  async openAssistant(): Promise<void> {
    const { AssistantPanelComponent, ASSISTANT_DRAWER } = await import('../../features/assistant/assistant-panel.component');
    const { AssistantService } = await import('../../core/services/assistant.service');
    const assistant = this.injector.get(AssistantService);
    this.dialog.open(AssistantPanelComponent, ASSISTANT_DRAWER).afterClosed().subscribe(() => {
      if (!assistant.changed) return;
      assistant.changed = false;
      // Rebuild the current page so it shows what the assistant just saved.
      this.showPage = false;
      setTimeout(() => this.showPage = true);
    });
  }

  toggleSidenav(): void {
    if (this.isMobile) {
      this.drawerOpen = !this.drawerOpen;
      return;
    }
    // Collapse to an icon-only rail instead of hiding the sidebar entirely
    this.collapsed = !this.collapsed;
  }

  toggleTheme(): void {
    this.themeService.toggle();
  }

  logout(): void {
    this.authService.logout();
  }
}
