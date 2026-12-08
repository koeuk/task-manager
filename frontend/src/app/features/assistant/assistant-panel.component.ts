import { TextFieldModule } from '@angular/cdk/text-field';
import { CommonModule } from '@angular/common';
import { AfterViewChecked, Component, ElementRef, ViewChild } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatDialogConfig, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatIconModule } from '@angular/material/icon';
import { MatTooltipModule } from '@angular/material/tooltip';
import { AssistantService } from '../../core/services/assistant.service';

export const ASSISTANT_DRAWER: MatDialogConfig = {
  position: { right: '0', top: '0' },
  width: '720px',
  maxWidth: '100vw',
  height: '100dvh',
  maxHeight: '100dvh',
  panelClass: ['drawer-panel', 'task-detail-panel'],
  disableClose: false,
  ariaLabelledBy: 'assistant-title'
};

@Component({
  selector: 'app-assistant-panel',
  standalone: true,
  imports: [CommonModule, FormsModule, MatButtonModule, MatDialogModule, MatIconModule, MatTooltipModule, TextFieldModule],
  templateUrl: './assistant-panel.component.html'
})
export class AssistantPanelComponent implements AfterViewChecked {
  @ViewChild('feed') private feed?: ElementRef<HTMLElement>;
  private seen = '';
  question = '';
  readonly examples = ["What's overdue?", 'What should I work on today?', 'Summarize my projects', 'Create a task'];

  constructor(public assistant: AssistantService, private dialogRef: MatDialogRef<AssistantPanelComponent>) {}

  /** Keep the newest message in view, without fighting the user's own scrolling. */
  ngAfterViewChecked(): void {
    const state = `${this.assistant.messages.length}|${this.assistant.thinking}|${this.assistant.error}`;
    if (state === this.seen || !this.feed) return;
    this.seen = state;
    this.feed.nativeElement.scrollTop = this.feed.nativeElement.scrollHeight;
  }

  ask(text: string): void {
    if (this.assistant.thinking || !text.trim()) return;
    this.assistant.ask(text);
    this.question = '';
  }

  onEnter(event: Event): void {
    const key = event as KeyboardEvent;
    // Shift+Enter is a new line; isComposing is an IME (e.g. Khmer) confirming a word.
    if (key.shiftKey || key.isComposing) return;
    key.preventDefault();
    this.ask(this.question);
  }

  close(): void {
    this.dialogRef.close();
  }
}
