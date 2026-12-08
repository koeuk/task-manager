import { Component, EventEmitter, Input, Output } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { MatCheckboxModule } from '@angular/material/checkbox';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { Observable, finalize } from 'rxjs';
import { Task } from '../../../core/models/project.model';
import { CollaborationService, Attachment, ChecklistItem, TaskToolsData } from '../../../core/services/collaboration.service';
import { AssistantService } from '../../../core/services/assistant.service';
import { ToastService } from '../../../core/services/toast.service';

@Component({
  selector: 'app-task-tools', standalone: true,
  imports: [CommonModule, FormsModule, MatButtonModule, MatIconModule, MatCheckboxModule, MatFormFieldModule, MatInputModule, MatProgressBarModule],
  templateUrl: './task-tools.component.html'
})
export class TaskToolsComponent {
  @Input({ required: true }) task!: Task & TaskToolsData;
  @Input() canWrite = false;
  @Output() changed = new EventEmitter<void>();
  busy = false;
  newItem = '';
  suggestions: string[] = [];
  suggesting = false;
  constructor(private api: CollaborationService, private assistant: AssistantService, private toast: ToastService) {}
  get done() { return (this.task.checklist_items ?? []).filter(i => i.completed).length; }
  get progress() { return this.task.checklist_items?.length ? this.done * 100 / this.task.checklist_items.length : 0; }
  run<T>(request: Observable<T>, next: (value: T) => void, onError?: () => void) {
    if (this.busy) return;
    this.busy = true;
    request.pipe(finalize(() => this.busy = false)).subscribe({ next: result => { next(result); this.changed.emit(); }, error: err => { onError?.(); this.toast.error(err); } });
  }
  addItem() {
    if (!this.newItem.trim()) return;
    this.run(this.api.addItem(this.task.id, this.newItem.trim()), item => { this.task.checklist_items = [...(this.task.checklist_items ?? []), item]; this.newItem = ''; });
  }
  /** Ask AI for steps. Nothing is saved until the user adds one. */
  suggest() {
    if (this.suggesting) return;
    this.suggesting = true;
    this.assistant.suggestChecklist(this.task.id).pipe(finalize(() => this.suggesting = false))
      .subscribe({ next: items => this.suggestions = items, error: err => this.toast.error(err) });
  }
  acceptSuggestion(title: string) {
    this.run(this.api.addItem(this.task.id, title), item => {
      this.task.checklist_items = [...(this.task.checklist_items ?? []), item];
      this.suggestions = this.suggestions.filter(s => s !== title);
    });
  }
  toggle(item: ChecklistItem, completed: boolean) {
    const previous = item.completed;
    item.completed = completed;
    this.run(this.api.toggleItem(this.task.id, item.id, completed), result => Object.assign(item, result), () => item.completed = previous);
  }
  removeItem(item: ChecklistItem) { this.run(this.api.deleteItem(this.task.id, item.id), () => this.task.checklist_items = this.task.checklist_items?.filter(i => i.id !== item.id)); }
  upload(input: HTMLInputElement) {
    const file = input.files?.[0];
    if (!file) return;
    if (file.size > 10 * 1024 * 1024) { this.toast.error('Choose a file smaller than 10 MB.'); input.value = ''; return; }
    this.run(this.api.upload(this.task.id, file), attachment => this.task.attachments = [...(this.task.attachments ?? []), attachment]);
    input.value = '';
  }
  download(file: Attachment) {
    this.api.download(this.task.id, file.id).subscribe({ next: blob => {
      const url = URL.createObjectURL(blob);
      const link = document.createElement('a'); link.href = url; link.download = file.name; link.click();
      setTimeout(() => URL.revokeObjectURL(url), 1000);
    }, error: () => this.toast.error('Could not download attachment.') });
  }
  removeFile(file: Attachment) { this.run(this.api.deleteAttachment(this.task.id, file.id), () => this.task.attachments = this.task.attachments?.filter(f => f.id !== file.id)); }
}
