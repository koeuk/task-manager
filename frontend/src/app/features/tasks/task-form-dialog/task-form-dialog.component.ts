import { TaskListService } from '../../../core/services/task-list.service';
import { DestroyRef } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { of, startWith, distinctUntilChanged, switchMap, catchError, finalize } from 'rxjs';
import { CollaborationService } from '../../../core/services/collaboration.service';
import { User } from '../../../core/models/user.model';
import { Component, Inject, OnInit } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormBuilder, FormGroup, Validators, ReactiveFormsModule } from '@angular/forms';
import { MatDialogModule, MAT_DIALOG_DATA, MatDialogRef } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { MatButtonModule } from '@angular/material/button';
import { MatDatepickerModule } from '@angular/material/datepicker';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { MatIconModule } from '@angular/material/icon';
import { AssistantService } from '../../../core/services/assistant.service';
import { ToastService } from '../../../core/services/toast.service';
import { Task, Project, TaskList } from '../../../core/models/project.model';
import { TaskService, TaskPayload } from '../../../core/services/task.service';
import { toDateString, parseApiDate } from '../../../core/utils/date-utils';
import {
  taskStatusPatch, STATUS_OPTIONS,
  PRIORITY_OPTIONS,
  statusLabel,
  priorityLabel,
  statusColor,
  priorityColor
} from '../../../core/utils/task-meta';

export interface TaskFormData {
  task?: Task;
  projectId?: number;
  taskListId?: number | null;
  projects?: Project[]; // when present, show a project selector (e.g. My Tasks page)
}

@Component({
  selector: 'app-task-form-dialog',
  standalone: true,
  imports: [
    CommonModule, ReactiveFormsModule, MatDialogModule, MatFormFieldModule,
    MatInputModule, MatSelectModule, MatButtonModule, MatDatepickerModule,
    MatProgressSpinnerModule, MatIconModule
  ],
  templateUrl: './task-form-dialog.component.html',
  styles: [`
    :host {
      display: flex;
      flex-direction: column;
      width: 100%;
      height: 100%;
    }
  `]
})
export class TaskFormDialogComponent implements OnInit {
  form!: FormGroup;
  saving = false;
  describing = false;
  /** What the description was before AI replaced it, for Undo. */
  previousDescription: string | null = null;
  isEdit = false;
  showProjectSelect = false;

  assignees: User[] = [];
  priorities = PRIORITY_OPTIONS;
  columnsReady = false;
  columns: TaskList[] = [];
  statuses = STATUS_OPTIONS;

  priorityColor = priorityColor;
  priorityLabel = priorityLabel;
  statusColor = statusColor;
  statusLabel = statusLabel;

  constructor(
    private lists: TaskListService,
    private fb: FormBuilder,
    private taskService: TaskService,
    private collaboration: CollaborationService,
    private destroyRef: DestroyRef,
    private assistant: AssistantService,
    private toast: ToastService,
    private dialogRef: MatDialogRef<TaskFormDialogComponent>,
    @Inject(MAT_DIALOG_DATA) public data: TaskFormData
  ) {}

  close(): void {
    this.dialogRef.close(null);
  }

  ngOnInit(): void {
    const t = this.data?.task;
    this.isEdit = !!t;
    // Project selector only for new tasks created from a context without a fixed project.
    this.showProjectSelect = !this.isEdit && !!this.data?.projects && !this.data?.projectId;

    this.form = this.fb.group({
      title: [t?.title ?? '', [Validators.required, Validators.maxLength(255)]],
      description: [t?.description ?? ''],
      assigned_to: [t?.assigned_to ?? null],
      recurrence: [t?.recurrence ?? null],
      project_id: [t?.project_id ?? this.data?.projectId ?? null],
      priority: [t?.priority ?? 'medium', Validators.required],
      status: [t?.task_list_id ?? this.data.taskListId ?? t?.status ?? 'todo', Validators.required],
      due_date: [parseApiDate(t?.due_date)],
      estimated_hours: [t?.estimated_hours ?? null]
    });

    const projectControl = this.form.get('project_id')!;
    projectControl.valueChanges.pipe(
      startWith(projectControl.value), distinctUntilChanged(),
      switchMap(id => {
        this.columnsReady = false;
        this.columns = [];
        if (typeof this.form.value.status === 'number' && id !== (t?.project_id ?? this.data.projectId)) {
          this.form.patchValue({ status: 'todo' });
        }
        return id ? this.lists.getColumnOptions(id).pipe(catchError(err => {
          this.toast.error(err);
          return of(null);
        })) : of([]);
      }),
      takeUntilDestroyed(this.destroyRef)
    ).subscribe(columns => {
      if (!columns) return;
      this.columns = columns;
      this.columnsReady = !!projectControl.value;
      const selected = this.form.value.status;
      if (columns.length && !columns.some(column => column.id === selected)) {
        this.form.patchValue({ status: t ? null : columns[0].id });
        // An older task may still be outside the board. Editing its title
        // should preserve that assignment until the user chooses a column.
        if (t && !t.task_list_id) this.form.get('status')!.clearValidators();
        this.form.get('status')!.updateValueAndValidity();
      }
    });

    projectControl.valueChanges.pipe(startWith(projectControl.value), distinctUntilChanged(),
      switchMap(id => id ? this.collaboration.members(id).pipe(catchError(() => of(null))) : of(null)),
      takeUntilDestroyed(this.destroyRef)
    ).subscribe(result => {
      this.assignees = result ? (result.assignees ?? [...new Map([...(result.owner ? [result.owner] : []), ...result.members].map(u => [u.id, u])).values()]) : [];
      if (result && !this.assignees.some(u => u.id === this.form.value.assigned_to)) this.form.patchValue({ assigned_to: null });
    });

    if (this.showProjectSelect) {
      this.form.get('project_id')!.addValidators(Validators.required);
    }
  }

  /** Draft the description from the title, improving any notes already there. */
  describe(): void {
    const { title, description, project_id } = this.form.value;
    if (this.describing || !title?.trim()) return;
    this.describing = true;
    this.assistant.describeTask({ title: title.trim(), description: description || null, project_id })
      .pipe(finalize(() => this.describing = false), takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: text => {
          this.previousDescription = description ?? '';
          this.form.patchValue({ description: text });
        },
        error: err => this.toast.error(err)
      });
  }

  undoDescribe(): void {
    this.form.patchValue({ description: this.previousDescription });
    this.previousDescription = null;
  }

  save(): void {
    if (this.describing || !this.columnsReady) return;
    if (this.form.invalid) {
      this.form.markAllAsTouched();
      return;
    }
    const v = this.form.value;
    const projectId = this.isEdit ? this.data.task!.project_id : (v.project_id ?? this.data.projectId);
    if (!projectId) {
      this.toast.info('Please choose a project');
      return;
    }

    this.saving = true;
    const base: Partial<TaskPayload> = {
      title: v.title,
      assigned_to: v.assigned_to,
      recurrence: v.recurrence,
      description: v.description || null,
      priority: v.priority,
      ...(this.isEdit && (v.status == null || v.status === (this.data.task!.task_list_id ?? this.data.task!.status))
        ? {} : taskStatusPatch(v.status, this.columns, this.data.task?.status)),
      due_date: toDateString(v.due_date),
      estimated_hours: v.estimated_hours != null && v.estimated_hours !== '' ? Number(v.estimated_hours) : null
    };

    const request$ = this.isEdit && this.data.task
      ? this.taskService.updateTask(this.data.task.id, base)
      : this.taskService.createTask({
          ...base,
          project_id: projectId
        } as TaskPayload);

    request$.subscribe({
      next: (res) => {
        this.toast.success(res.message || 'Saved');
        this.dialogRef.close(res.task);
      },
      error: (err) => {
        this.saving = false;
        this.toast.error(err);
      }
    });
  }
}
