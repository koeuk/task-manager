import { Component, EventEmitter, Input, OnInit, Output } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { MatCheckboxModule } from '@angular/material/checkbox';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { Observable, finalize } from 'rxjs';
import { Task } from '../../../core/models/project.model';
import { CollaborationService, Attachment, ChecklistItem, TaskToolsData } from '../../../core/services/collaboration.service';
import { TaskService } from '../../../core/services/task.service';
import { ToastService } from '../../../core/services/toast.service';

@Component({
  selector: 'app-task-tools', standalone: true,
  imports: [CommonModule, FormsModule, MatButtonModule, MatIconModule, MatCheckboxModule, MatFormFieldModule, MatInputModule, MatSelectModule, MatProgressBarModule],
  templateUrl: './task-tools.component.html'
})
export class TaskToolsComponent implements OnInit {
  @Input({ required: true }) task!: Task & TaskToolsData;
  @Input() canWrite = false;
  @Output() changed = new EventEmitter<void>();
  busy = false;
  newItem = '';
  search = '';
  candidates: Task[] = [];
  blockerId: number | null = null;
  constructor(private api: CollaborationService, private tasks: TaskService, private toast: ToastService) {}
  ngOnInit() { if (this.canWrite) this.findTasks(); }
  get done() { return (this.task.checklist_items ?? []).filter(i => i.completed).length; }
  get progress() { return this.task.checklist_items?.length ? this.done * 100 / this.task.checklist_items.length : 0; }
  get blocked() { return (this.task.dependencies ?? []).some(t => t.status !== 'completed'); }
  run<T>(request: Observable<T>, next: (value: T) => void, onError?: () => void) {
    if (this.busy) return;
    this.busy = true;
    request.pipe(finalize(() => this.busy = false)).subscribe({ next: result => { next(result); this.changed.emit(); }, error: err => { onError?.(); this.toast.error(err); } });
  }
  addItem() {
    if (!this.newItem.trim()) return;
    this.run(this.api.addItem(this.task.id, this.newItem.trim()), item => { this.task.checklist_items = [...(this.task.checklist_items ?? []), item]; this.newItem = ''; });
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
  repeat(value: Task['recurrence']) {
    const previous = this.task.recurrence;
    this.task.recurrence = value;
    this.run(this.tasks.updateTask(this.task.id, { recurrence: value }), result => { this.task.recurrence = result.task.recurrence; this.toast.success('Repeat setting saved'); }, () => this.task.recurrence = previous);
  }
  findTasks() {
    this.tasks.getTasks({ project_id: this.task.project_id, search: this.search.trim(), per_page: 100 }).subscribe({
      next: result => this.candidates = result.data.filter(t => t.id !== this.task.id && !(this.task.dependencies ?? []).some(d => d.id === t.id)),
      error: err => this.toast.error(err)
    });
  }
  addBlocker() {
    if (!this.blockerId) return;
    this.run(this.api.addDependency(this.task.id, this.blockerId), dependencies => { this.task.dependencies = dependencies; this.blockerId = null; this.findTasks(); });
  }
  removeBlocker(id: number) { this.run(this.api.deleteDependency(this.task.id, id), () => { this.task.dependencies = this.task.dependencies?.filter(d => d.id !== id); this.findTasks(); }); }
}
