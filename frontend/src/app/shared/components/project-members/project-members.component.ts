import { Component, Inject, OnInit } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { MAT_DIALOG_DATA, MatDialogModule } from '@angular/material/dialog';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { Observable, finalize } from 'rxjs';
import { CollaborationService, MembersResponse } from '../../../core/services/collaboration.service';
import { ToastService } from '../../../core/services/toast.service';

@Component({
  selector: 'app-project-members', standalone: true,
  imports: [CommonModule, FormsModule, MatDialogModule, MatButtonModule, MatIconModule, MatFormFieldModule, MatInputModule, MatSelectModule],
  templateUrl: './project-members.component.html'
})
export class ProjectMembersComponent implements OnInit {
  members?: MembersResponse;
  email = '';
  role = 'member';
  busy = false;
  error = '';
  constructor(@Inject(MAT_DIALOG_DATA) public data: { projectId: number; name: string }, private api: CollaborationService, private toast: ToastService) {}
  ngOnInit() { this.load(); }
  load() {
    this.error = '';
    this.api.members(this.data.projectId).subscribe({ next: result => this.members = result, error: () => this.error = 'Could not load members. Please try again.' });
  }
  run(request: Observable<unknown>) {
    if (this.busy) return;
    this.busy = true;
    request.pipe(finalize(() => this.busy = false)).subscribe({ next: () => this.load(), error: err => this.toast.error(err) });
  }
  invite() {
    if (!this.email.trim() || this.busy) return;
    this.busy = true;
    this.api.invite(this.data.projectId, this.email.trim(), this.role).pipe(finalize(() => this.busy = false)).subscribe({
      next: () => { this.email = ''; this.toast.success('Invitation sent'); this.load(); }, error: err => this.toast.error(err)
    });
  }
  change(user: number, role: string) { this.run(this.api.changeRole(this.data.projectId, user, role)); }
  remove(user: number) { this.run(this.api.removeMember(this.data.projectId, user)); }
  cancel(id: number) { this.run(this.api.cancelInvite(this.data.projectId, id)); }
}
