import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { BreakpointObserver } from '@angular/cdk/layout';
import { filter } from 'rxjs';
import { Component, DestroyRef, OnInit } from '@angular/core';
import { CommonModule } from '@angular/common';
import { RouterModule } from '@angular/router';
import { MatSidenavModule } from '@angular/material/sidenav';
import { MatToolbarModule } from '@angular/material/toolbar';
import { MatIconModule } from '@angular/material/icon';
import { MatButtonModule } from '@angular/material/button';
import { MatListModule } from '@angular/material/list';
import { MatMenuModule } from '@angular/material/menu';
import { MatBadgeModule } from '@angular/material/badge';
import { MatTooltipModule } from '@angular/material/tooltip';
import { MatDividerModule } from '@angular/material/divider';
import { AuthService } from '../../core/services/auth.service';
import { ThemeService } from '../../core/services/theme.service';
import { NotificationService, AppNotification } from '../../core/services/notification.service';
import { AppSettingsService } from '../../core/services/app-settings.service';
import { NavigationEnd, Router } from '@angular/router';

interface NavItem {
  title: string;
  route: string;
  icon: string;
  badge?: number;
}


@Component({
  selector: 'app-admin-layout',
  standalone: true,
  imports: [
    CommonModule,
    RouterModule,
    MatSidenavModule,
    MatToolbarModule,
    MatIconModule,
    MatButtonModule,
    MatListModule,
    MatMenuModule,
    MatBadgeModule,
    MatTooltipModule,
    MatDividerModule
  ],
  templateUrl: './admin-layout.component.html',
  styleUrls: ['./admin-layout.component.scss']
})
export class AdminLayoutComponent implements OnInit {
  sidenavOpened = true;
  collapsed = false;
  /** Small screens: the sidebar is a slide-over drawer, closed by default. */
  isMobile = false;
  drawerOpen = false;
  currentUser$;

  notifications: AppNotification[] = [];
  
  navItems: NavItem[] = [
    { title: 'Dashboard', route: '/admin/dashboard', icon: 'dashboard' },
    { title: 'Users', route: '/admin/users', icon: 'people' },
    { title: 'Projects', route: '/admin/projects', icon: 'folder' },
    { title: 'Tasks', route: '/admin/tasks', icon: 'assignment' },
    { title: 'Reports', route: '/admin/reports', icon: 'analytics' },
    { title: 'Audit Logs', route: '/admin/audit-logs', icon: 'history' }
  ];

  constructor(
    private authService: AuthService,
    private router: Router,
    public themeService: ThemeService,
    public notificationService: NotificationService,
    private destroyRef: DestroyRef,
    private breakpoints: BreakpointObserver,
    public appSettings: AppSettingsService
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