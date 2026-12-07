import { DestroyRef } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { of, startWith, distinctUntilChanged, switchMap, catchError } from 'rxjs';
import { CollaborationService } from '../../../../core/services/collaboration.service';
import { User as ProjectUser } from '../../../../core/models/user.model';
import { Component, Inject, OnInit } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormBuilder, FormGroup, Validators, ReactiveFormsModule } from '@angular/forms';
import { MatDialogRef, MAT_DIALOG_DATA, MatDialogModule } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { MatDatepickerModule } from '@angular/material/datepicker';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { TaskService } from '../../../core/services/task.service';
import { ToastService } from '../../../core/services/toast.service';
import { ProjectService } from '../../../core/services/project.service';
import { Task, Project } from '../../../core/models/project.model';
import { toDateString } from '../../../core/utils/date-utils';

@Component({
  selector: 'app-task-dialog',
  standalone: true,
  imports: [
    CommonModule,
    ReactiveFormsModule,
    MatDialogModule,
    MatFormFieldModule,
    MatInputModule,
    MatSelectModule,
    MatButtonModule,
    MatIconModule,
    MatDatepickerModule,
    MatProgressSpinnerModule,
  ],
  templateUrl: './task-dialog.component.html'
})
export class TaskDialogComponent implements OnInit {
  form!: FormGroup;
  loading = false;
  isEditMode = false;
  projects: Project[] = [];
  users: ProjectUser[] = [];

  constructor(
    private fb: FormBuilder,
    private taskService: TaskService,
    private projectService: ProjectService,
    private collaboration: CollaborationService,
    private destroy: DestroyRef,
    private toast: ToastService,
    public dialogRef: MatDialogRef<TaskDialogComponent>,
    @Inject(MAT_DIALOG_DATA) public data: Task | null
  ) {
    this.isEditMode = !!data;
  }

  ngOnInit(): void {
    this.form = this.fb.group({
      title: [this.data?.title || '', [Validators.required]],
      description: [this.data?.description || ''],
      status: [this.data?.status || 'todo'],
      priority: [this.data?.priority || 'medium'],
      assigned_to: [this.data?.assigned_to ?? null],
      recurrence: [this.data?.recurrence ?? null],
      due_date: [this.data?.due_date || null]
    });

    // A task's project is fixed once created: the update endpoint ignores
    // project_id, and moving a task across projects would strand it in a
    // task list belonging to the old project.
    if (!this.isEditMode) {
      this.form.addControl('project_id', this.fb.control(null, [Validators.required]));

      this.projectService.getProjects({ per_page: 100 }).subscribe({
        next: (res) => (this.projects = res.data)
      });
    }

    const projectControl = this.form.get('project_id');
    (projectControl ? projectControl.valueChanges.pipe(startWith(projectControl.value)) : of(this.data!.project_id)).pipe(
      distinctUntilChanged(), switchMap(id => id ? this.collaboration.members(id).pipe(catchError(() => of(null))) : of(null)),
      takeUntilDestroyed(this.destroy)
    ).subscribe(result => {
      this.users = result ? [...new Map([...(result.owner ? [result.owner] : []), ...result.members].map(u => [u.id, u])).values()] : [];
      if (result && !this.users.some(u => u.id === this.form.value.assigned_to)) this.form.patchValue({ assigned_to: null });
    });
  }

  onSubmit(): void {
    if (this.form.invalid) return;
    this.loading = true;

    const value = { ...this.form.value };
    if (value.due_date) {
      value.due_date = toDateString(value.due_date);
    }

    const request = this.isEditMode
      ? this.taskService.updateTask(this.data!.id, value)
      : this.taskService.createTask(value);

    request.subscribe({
      next: () => {
        this.toast.success(`Task ${this.isEditMode ? 'updated' : 'created'}`);
        this.dialogRef.close(true);
      },
      error: (error) => {
        this.loading = false;
        this.toast.error(error);
      }
    });
  }


  onCancel(): void {
    this.dialogRef.close();
  }
}
