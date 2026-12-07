import { Injectable } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { environment } from '../../../environments/environment';
import { User } from '../models/user.model';
import { Task } from '../models/project.model';

export interface ProjectMember extends User { pivot?: { role: 'member' | 'editor' }; }
export interface MembersResponse {
  owner: User | null;
  members: ProjectMember[];
  can_manage: boolean;
  invitations: { id: number; email: string; role: string; expires_at: string }[];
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
  invite(project: number, email: string, role: string) { return this.http.post(`${this.api}/projects/${project}/invitations`, { email, role }); }
  changeRole(project: number, user: number, role: string) { return this.http.put(`${this.api}/projects/${project}/members/${user}`, { role }); }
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
