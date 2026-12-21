import { formatDate } from '@angular/common';
import { Component, computed, Input, model } from '@angular/core';
import { MatDatepickerModule } from '@angular/material/datepicker';

@Component({
  selector: 'app-qa-date',
  standalone: true,
  imports: [MatDatepickerModule],
  template: `
    <span>{{ label }}</span>
    <div>
      <input readonly [attr.aria-label]="label" placeholder="Choose date"
        [matDatepicker]="calendar" [value]="localDate()"
        (click)="calendar.open()" (keydown.enter)="calendar.open()"
        (dateChange)="choose($event.value)" />
      @if (value()) {
        <button type="button" [attr.aria-label]="'Clear ' + label" (click)="value.set('')">
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M6 18L18 6" /></svg>
        </button>
      }
      <button type="button" [attr.aria-label]="'Open calendar for ' + label" (click)="calendar.open()">
        <svg viewBox="0 0 24 24" aria-hidden="true">
          <rect x="3" y="5" width="18" height="16" rx="3" />
          <path d="M7 3v4M17 3v4M3 10h18" />
        </svg>
      </button>
      <mat-datepicker #calendar />
    </div>
  `,
  styles: `
    :host { display: grid; gap: 5px; margin: 8px 0; flex: 1 1 156px; min-width: 0; }
    div { display: flex; background: var(--box); border: 1px solid var(--line); border-radius: 9px; padding-right: 4px; }
    div:focus-within { border-color: var(--accent); box-shadow: 0 0 0 3px var(--tint); }
    input, button { background: transparent; color: inherit; border: 0; cursor: pointer; }
    input { font: inherit; flex: 1; min-width: 0; padding: 0 12px; outline: none; }
    button { width: 34px; height: 40px; display: grid; place-items: center; color: var(--accent); }
    svg { fill: none; stroke: currentColor; stroke-width: 1.8; stroke-linecap: round; width: 18px; height: 18px; }
    @media (max-width: 580px) { :host { flex-basis: 100%; } }
  `,
})
export class QaDateComponent {
  @Input({ required: true }) label!: string;
  value = model.required<string>();

  // Calendar days are local to the user. Keep the API value free of a UTC offset.
  readonly localDate = computed(() => {
    const day = this.value();
    return day ? new Date(day.slice(0, 10) + 'T00:00:00') : null;
  });

  choose(date: Date | null) {
    this.value.set(date ? formatDate(date, 'yyyy-MM-dd', 'en-US') : '');
  }
}
