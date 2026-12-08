import { HttpClient } from '@angular/common/http';
import { Injectable } from '@angular/core';
import { Observable, distinctUntilChanged, finalize, map } from 'rxjs';
import { environment } from '../../../environments/environment';
import { toDateString } from '../utils/date-utils';
import { AuthService } from './auth.service';
import { TaskPayload, TaskService } from './task.service';
import { ToastService } from './toast.service';

/** A change the AI suggests. Nothing happens until the user confirms it. */
export interface AssistantProposal {
  type: 'create_task' | 'assign_task';
  task_id?: number;
  payload: Partial<TaskPayload>;
  title: string;
  project: string;
  column?: string | null;
  assignee: string | null;
  previous_assignee?: string | null;
  state: 'pending' | 'saving' | 'done' | 'cancelled';
  error?: string;
}

export interface AssistantMessage { role: 'user' | 'assistant'; text: string; proposals?: AssistantProposal[]; }

/** How much of the conversation is sent back with each question. */
const HISTORY = 10;

/** AI assistant. The conversation lives in memory, so it survives closing the panel. */
@Injectable({ providedIn: 'root' })
export class AssistantService {
  messages: AssistantMessage[] = [];
  thinking = false;
  error = '';
  /** Set once a change was saved, so the page behind can be refreshed. */
  changed = false;
  /** Bumped on reset, so a late reply can't land in a newer conversation. */
  private session = 0;

  constructor(private http: HttpClient, private tasks: TaskService, auth: AuthService) {
    // Never show one person's conversation to the next one to sign in.
    auth.currentUser$.pipe(map(user => user?.id), distinctUntilChanged()).subscribe(() => this.reset());
  }

  reset(): void {
    this.session++;
    this.messages = [];
    this.thinking = false;
    this.error = '';
  }

  ask(text: string): void {
    if (this.thinking || !text.trim()) return;
    this.messages.push({ role: 'user', text: text.trim() });
    this.send();
  }

  /** Re-send the last question after a failure. */
  retry(): void {
    if (!this.thinking && this.messages.at(-1)?.role === 'user') this.send();
  }

  /** Save a proposal through the normal task API, which checks permissions again. */
  confirm(p: AssistantProposal): void {
    if (p.state !== 'pending') return;
    p.state = 'saving';
    p.error = '';
    const request = p.type === 'create_task'
      ? this.tasks.createTask(p.payload as TaskPayload)
      : this.tasks.updateTask(p.task_id!, p.payload);
    request.subscribe({
      next: () => { p.state = 'done'; this.changed = true; },
      error: err => { p.state = 'pending'; p.error = ToastService.extractError(err) || 'Could not save this. Please try again.'; }
    });
  }

  cancel(p: AssistantProposal): void {
    if (p.state === 'pending') p.state = 'cancelled';
  }

  /** What the AI is told about a past message, including what became of its proposals. */
  private asHistory(m: AssistantMessage): { role: string; text: string } {
    const outcome = { pending: 'not confirmed yet', saving: 'being saved', done: 'confirmed by the user and saved', cancelled: 'cancelled by the user' };
    const notes = (m.proposals ?? []).map(p => `(Proposed ${p.type === 'create_task' ? 'creating' : 'assigning'} "${p.title}"${p.assignee ? ' for ' + p.assignee : ''}: ${outcome[p.state]})`);
    return { role: m.role, text: [m.text, ...notes].join('\n').slice(0, 8000) };
  }

  suggestChecklist(taskId: number): Observable<string[]> {
    return this.http.post<{ items: string[] }>(`${environment.apiUrl}/tasks/${taskId}/suggest-checklist`, {})
      .pipe(map(response => response.items));
  }

  /** Write a task description from its title. Saves nothing. */
  describeTask(task: { title: string; description: string | null; project_id: number | null }): Observable<string> {
    return this.http.post<{ description: string }>(`${environment.apiUrl}/assistant/describe-task`, task)
      .pipe(map(response => response.description));
  }

  private send(): void {
    const session = this.session;
    const recent = this.messages.slice(-HISTORY);
    const messages = recent.slice(recent.findIndex(m => m.role === 'user')).map(m => this.asHistory(m));
    this.thinking = true;
    this.error = '';
    this.http.post<{ reply: string; proposals: Omit<AssistantProposal, 'state'>[] }>(`${environment.apiUrl}/assistant`, { messages, today: toDateString(new Date()) })
      .pipe(finalize(() => { if (session === this.session) this.thinking = false; }))
      .subscribe({
        next: ({ reply, proposals }) => {
          if (session === this.session) this.messages.push({ role: 'assistant', text: reply, proposals: proposals.map(p => ({ ...p, state: 'pending' })) });
        },
        error: err => {
          if (session !== this.session) return;
          this.error = err.status === 429
            ? "You've asked a lot of questions. Please wait a bit and try again."
            : ToastService.extractError(err) || 'Something went wrong. Please try again.';
        }
      });
  }
}
