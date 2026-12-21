import { Injectable, inject } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { firstValueFrom } from 'rxjs';
import { environment } from '../../../environments/environment';

export interface Page<T> {
  data: T[];
  current_page: number;
  last_page: number;
  total: number;
}
export interface Summary {
  name: string;
  actor: number;
  permissions: string[];
  people: { id: number; name: string }[];
  counts: Record<string, number>;
  total: number;
  cases: number;
  open_bugs: number;
  pending_retest: number;
  pass_rate: number | null;
  progress: number | null;
}
export interface Suite {
  id: number;
  name: string;
  archived_at: string | null;
}
export interface Versioned {
  id: number;
  lock_version: number;
  status: string;
}
export interface CaseStep {
  action: string;
  expected_result: string;
  test_data?: string;
}
export interface QaCase extends Versioned {
  title: string;
  suite_id: number;
  task_id?: number;
  revision: number;
  type: string;
  priority: string;
  steps: CaseStep[];
  preconditions: string;
  review_note?: string;
  tags?: string[];
}
export interface Run extends Versioned {
  source:string;
  external_id?:string;
  name: string;
  build: string;
  environment_label: string;
  selected_case_ids: number[];
  assigned_to: number | null;
}
export interface Attempt {
  duration_ms?:number;
  id: number;
  lock_version: number;
  test_case_id: number;
  attempt_no: number;
  assigned_to: number | null;
  outcome: string;
  case_snapshot: QaCase;
  actual_result: string;
  reason: string;
  retest_of_id?: number;
  run: Run;
  steps: { outcome: string; actual_result: string }[];
  bugs: Bug[];
  suggestions?: Bug[];
  attachments: { id: number; original_name: string }[];
}
export interface Bug extends Versioned {
  task: { id: number; title: string; priority: string; assigned_to: number | null };
  severity: string;
  results: Attempt[];
  affected_build: string;
  environment_label: string;
  fixed_build: string;
  reproduction: string;
  expected_result: string;
  actual_result: string;
}
@Injectable()
export class QaService {
  private http = inject(HttpClient);
  project = 0;
  requestId() {
    // The app can also run on HTTP development hosts without crypto.randomUUID.
    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (character) => {
      const digit = crypto.getRandomValues(new Uint8Array(1))[0] & 15;
      return (character === 'x' ? digit : (digit & 3) | 8).toString(16);
    });
  }
  private url(path: string) {
    return `${environment.apiUrl}/projects/${this.project}/qa/${path}`;
  }
  get<T>(path: string) {
    return firstValueFrom(this.http.get<T>(this.url(path)));
  }
  write<T>(path: string, body: unknown, method = 'POST') {
    return firstValueFrom(this.http.request<T>(method, this.url(path), { body }));
  }
  async download(path: string, name: string) {
    const blob = await firstValueFrom(this.http.get(this.url(path), { responseType: 'blob' }));
    const link = document.createElement('a');
    link.href = URL.createObjectURL(blob);
    link.download = name;
    link.click();
    setTimeout(() => URL.revokeObjectURL(link.href), 1000);
  }
}
