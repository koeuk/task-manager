import { Component, ElementRef, EventEmitter, Input, NgZone, OnDestroy, OnInit, Output, ViewChild } from '@angular/core';
import { CommonModule } from '@angular/common';
import { AuthService } from '../../../core/services/auth.service';
import { ThemeService } from '../../../core/services/theme.service';

declare const google: any;

/** Loaded once per page, shared by every button. */
let script: Promise<void> | null = null;
let initializedFor: string | null = null;
/** Google calls one global callback, so it goes to whichever button is on screen. */
let onCredential: ((credential: string) => void) | null = null;

function loadScript(): Promise<void> {
  script ??= new Promise((resolve, reject) => {
    const el = document.createElement('script');
    el.src = 'https://accounts.google.com/gsi/client';
    el.async = true;
    el.onload = () => resolve();
    el.onerror = () => { script = null; reject(); };
    document.head.appendChild(el);
  });
  return script;
}

/**
 * Google's own "Sign in with Google" button. Emits the ID token; the server checks it.
 * Shows nothing when Google sign-in is off on the server or Google can't be reached.
 */
@Component({
  selector: 'app-google-button',
  standalone: true,
  imports: [CommonModule],
  template: `
    <div *ngIf="available" class="mb-4">
      <div #host class="flex min-h-10 w-full justify-center" [class.pointer-events-none]="disabled" [class.opacity-60]="disabled"></div>
      <div class="mt-4 flex items-center gap-3 text-xs text-slate-400">
        <span class="h-px flex-1 bg-slate-200 dark:bg-slate-700"></span>or<span class="h-px flex-1 bg-slate-200 dark:bg-slate-700"></span>
      </div>
    </div>`
})
export class GoogleButtonComponent implements OnInit, OnDestroy {
  @Input() set text(value: 'signin_with' | 'signup_with' | 'continue_with') {
    this.label = value;
    if (this.el) this.render(this.el);
  }
  @Input() disabled = false;
  @Output() credential = new EventEmitter<string>();
  @ViewChild('host') set host(el: ElementRef<HTMLElement> | undefined) {
    this.el = el?.nativeElement;
    if (this.el && this.clientId) this.render(this.el);
  }

  available = false;
  private label: 'signin_with' | 'signup_with' | 'continue_with' = 'continue_with';
  private el?: HTMLElement;
  private clientId: string | null = null;
  private handler = (credential: string) => this.zone.run(() => this.credential.emit(credential));

  constructor(private auth: AuthService, private theme: ThemeService, private zone: NgZone) {}

  ngOnInit(): void {
    this.auth.googleClientId().subscribe({
      next: id => {
        if (!id) return;
        loadScript().then(() => {
          this.clientId = id;
          this.available = true; // renders #host, whose setter draws the button
        }, () => {});
      },
      error: () => {}
    });
  }

  ngOnDestroy(): void {
    if (onCredential === this.handler) onCredential = null;
  }

  private render(el: HTMLElement): void {
    onCredential = this.handler;
    if (initializedFor !== this.clientId) {
      google.accounts.id.initialize({ client_id: this.clientId, callback: (r: { credential: string }) => onCredential?.(r.credential) });
      initializedFor = this.clientId;
    }
    google.accounts.id.renderButton(el, {
      type: 'standard',
      shape: 'rectangular',
      size: 'large',
      text: this.label,
      theme: this.theme.isDark ? 'filled_black' : 'outline',
      width: Math.min(400, Math.max(200, el.clientWidth))
    });
  }
}
