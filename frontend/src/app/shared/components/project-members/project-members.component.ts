import { Component, Inject, OnInit } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { MAT_DIALOG_DATA, MatDialogModule } from '@angular/material/dialog';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatCheckboxModule } from '@angular/material/checkbox';
import { Observable, finalize } from 'rxjs';
import { CollaborationService, MembersResponse, ProjectPermission, PROJECT_PERMISSIONS, EDITOR_PERMISSIONS } from '../../../core/services/collaboration.service';
import { ToastService } from '../../../core/services/toast.service';

@Component({
  selector: 'app-project-members', standalone: true,
  imports: [CommonModule, FormsModule, MatDialogModule, MatButtonModule, MatIconModule, MatFormFieldModule, MatInputModule, MatCheckboxModule],
  templateUrl: './project-members.component.html'
})
export class ProjectMembersComponent implements OnInit {
  members?: MembersResponse;
  email = '';
  permissionOptions = PROJECT_PERMISSIONS;
  qaPresets: {name: string; grants: ProjectPermission[]}[] = [
    { name: 'Tester', grants: ['view_qa', 'manage_test_cases', 'execute_tests', 'report_bugs', 'verify_bugs', 'create_tasks', 'edit_tasks'] },
    { name: 'Developer', grants: ['view_qa', 'fix_bugs', 'report_bugs', 'create_tasks', 'edit_tasks'] },
    { name: 'QA lead', grants: ['view_qa', 'manage_test_cases', 'approve_test_cases', 'manage_test_runs', 'execute_tests', 'report_bugs', 'verify_bugs', 'manage_bugs', 'manage_test_plans', 'manage_automation', 'create_tasks', 'edit_tasks'] },
    { name: 'UAT approver', grants: ['view_qa', 'approve_uat'] },
    { name: 'Release manager', grants: ['view_qa', 'manage_releases', 'manage_test_runs'] }
  ];
  canGrant(grants: ProjectPermission[]) {
    return grants.every(key => this.members?.grantable_permissions.includes(key));
  }
  applyPreset(permissions: ProjectPermission[], grants: ProjectPermission[]) {
    if (this.canGrant(grants)) grants.forEach(key => this.toggle(permissions, key, true));
  }
  permissions: ProjectPermission[] = [...EDITOR_PERMISSIONS];
  memberPermissions: Record<number, ProjectPermission[]> = {};
  busy = false;
  error = '';
  constructor(@Inject(MAT_DIALOG_DATA) public data: { projectId: number; name: string }, private api: CollaborationService, private toast: ToastService) {}
  ngOnInit() { this.load(); }
  load() {
    this.error = '';
    this.api.members(this.data.projectId).subscribe({ next: result => {
      this.members = result;
      this.permissions = this.permissions.filter(p => result.grantable_permissions.includes(p));
      for (const member of result.members) {
        this.memberPermissions[member.id] = [...(member.pivot?.permissions ?? (member.pivot?.role === 'editor' ? EDITOR_PERMISSIONS : []))];
      }
    }, error: () => this.error = 'Could not load members. Please try again.' });
  }
  run(request: Observable<unknown>) {
    if (this.busy) return;
    this.busy = true;
    request.pipe(finalize(() => this.busy = false)).subscribe({ next: () => this.load(), error: err => this.toast.error(err) });
  }
  invite() {
    if (!this.email.trim() || this.busy) return;
    this.busy = true;
    this.api.invite(this.data.projectId, this.email.trim(), this.permissions.length ? 'editor' : 'member', this.permissions).pipe(finalize(() => this.busy = false)).subscribe({
      next: () => { this.email = ''; this.toast.success('Invitation sent'); this.load(); }, error: err => this.toast.error(err)
    });
  }
  toggle(permissions: ProjectPermission[], key: ProjectPermission, checked: boolean) {
    const index = permissions.indexOf(key);
    if (checked && index === -1) permissions.push(key);
    if (!checked && index !== -1) permissions.splice(index, 1);
  }
  canChangeMember(user: number): boolean {
    return (this.memberPermissions[user] || []).every(p => this.members?.grantable_permissions.includes(p));
  }
  save(user: number) {
    if (!this.canChangeMember(user)) return;
    const permissions = this.memberPermissions[user];
    this.run(this.api.changeRole(this.data.projectId, user, permissions.length ? 'editor' : 'member', permissions));
  }
  remove(user: number) { this.run(this.api.removeMember(this.data.projectId, user)); }
  cancel(id: number) { this.run(this.api.cancelInvite(this.data.projectId, id)); }
}
