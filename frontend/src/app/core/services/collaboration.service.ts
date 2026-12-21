import { Injectable } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { environment } from '../../../environments/environment';
import { User } from '../models/user.model';
import { Task } from '../models/project.model';

export type ProjectPermission = 'create_tasks' | 'edit_tasks' | 'delete_tasks' | 'manage_columns' | 'edit_project' | 'manage_members' | 'view_qa' | 'manage_test_cases' | 'approve_test_cases' | 'manage_test_runs' | 'execute_tests' | 'report_bugs' | 'manage_bugs' | 'fix_bugs' | 'verify_bugs' | 'manage_test_plans' | 'approve_uat' | 'manage_releases' | 'manage_automation';
export const PROJECT_PERMISSIONS: { key: ProjectPermission; label: string }[] = [
  { key: 'create_tasks', label: 'Create tasks' },
  { key: 'edit_tasks', label: 'Edit tasks and change status' },
  { key: 'delete_tasks', label: 'Delete tasks' },
  { key: 'manage_columns', label: 'Create, rename, and delete board columns' },
  { key: 'edit_project', label: 'Edit project details' },
  { key: 'manage_members', label: 'Invite and manage members' },
  { key: 'view_qa', label: 'View QA and evidence' },
  { key: 'manage_test_cases', label: 'Manage suites and cases' },
  { key: 'approve_test_cases', label: 'Review test cases' },
  { key: 'manage_test_runs', label: 'Manage runs and assignments' },
  { key: 'execute_tests', label: 'Execute tests and upload evidence' },
  { key: 'report_bugs', label: 'Report bugs (creation requires Create tasks)' },
  { key: 'manage_bugs', label: 'Triage bugs (requires Edit tasks)' },
  { key: 'fix_bugs', label: 'Submit fixes (requires Edit tasks)' },
  { key: 'verify_bugs', label: 'Verify bugs (requires Edit tasks)' },
  { key: 'manage_test_plans', label: 'Manage requirements, plans and environments' },
  { key: 'approve_uat', label: 'Accept or reject release candidates' },
  { key: 'manage_releases', label: 'Manage and approve releases' },
  { key: 'manage_automation', label: 'Manage CI connections (requires run and execution access)' }
];
export const EDITOR_PERMISSIONS: ProjectPermission[] = ['create_tasks', 'edit_tasks', 'delete_tasks', 'manage_columns', 'edit_project'];
export interface ProjectMember extends User { pivot?: { role: 'member' | 'editor'; permissions?: ProjectPermission[] | null }; }
export interface MembersResponse {
  owner: User | null;
  assignees?: User[];
  members: ProjectMember[];
  can_manage: boolean;
  grantable_permissions: ProjectPermission[];
  invitations: { id: number; email: string; role: string; permissions?: ProjectPermission[] | null; expires_at: string }[];
}
export interface ChecklistItem { id: number; title: string; completed: boolean; }
export interface Attachment { id: number; name: string; size: number; mime_type: string; }
export interface Blocker { id: number; title: string; status: Task['status']; }
export interface TaskToolsData {
  checklist_items?: ChecklistItem[];
  attachments?: Attachment[];
  dependencies?: Blocker[];
}

@Injectable({ providedIn: 'root' })
export class CollaborationService {
  private api = environment.apiUrl;
  constructor(private http: HttpClient) {}
  members(project: number) { return this.http.get<MembersResponse>(`${this.api}/projects/${project}/members`); }
  invite(project: number, email: string, role: string, permissions?: ProjectPermission[]) { return this.http.post(`${this.api}/projects/${project}/invitations`, { email, role, permissions }); }
  changeRole(project: number, user: number, role: string, permissions?: ProjectPermission[]) { return this.http.put(`${this.api}/projects/${project}/members/${user}`, { role, permissions }); }
  removeMember(project: number, user: number) { return this.http.delete(`${this.api}/projects/${project}/members/${user}`); }
  cancelInvite(project: number, invitation: number) { return this.http.delete(`${this.api}/projects/${project}/invitations/${invitation}`); }
  respond(invitation: number, accept: boolean) { return this.http.post<{ project_id: number }>(`${this.api}/invitations/${invitation}/respond`, { accept }); }
  addItem(task: number, title: string) { return this.http.post<ChecklistItem>(`${this.api}/tasks/${task}/checklist`, { title }); }
  toggleItem(task: number, item: number, completed: boolean) { return this.http.patch<ChecklistItem>(`${this.api}/tasks/${task}/checklist/${item}`, { completed }); }
  deleteItem(task: number, item: number) { return this.http.delete(`${this.api}/tasks/${task}/checklist/${item}`); }
  upload(task: number, file: File) {
    const body = new FormData(); body.append('file', file);
    return this.http.post<Attachment>(`${this.api}/tasks/${task}/attachments`, body);
  }
  download(task: number, attachment: number) { return this.http.get(`${this.api}/tasks/${task}/attachments/${attachment}`, { responseType: 'blob' }); }
  deleteAttachment(task: number, attachment: number) { return this.http.delete(`${this.api}/tasks/${task}/attachments/${attachment}`); }
  addDependency(task: number, blocker: number) { return this.http.post<Blocker[]>(`${this.api}/tasks/${task}/dependencies`, { depends_on_id: blocker }); }
  deleteDependency(task: number, blocker: number) { return this.http.delete(`${this.api}/tasks/${task}/dependencies/${blocker}`); }
}
