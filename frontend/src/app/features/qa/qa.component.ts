import { AutomationComponent } from './automation.component';
import { PlanningComponent } from './planning.component';
import { ReleaseSummary } from './planning.models';
import { Component, HostListener, inject, OnInit } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { priorityColor, STATUS_COLORS, PRIORITY_COLORS } from '../../core/utils/task-meta';
import { ActivatedRoute, RouterLink } from '@angular/router';

import {
  Attempt,
  Bug,
  Page,
  QaCase,
  QaService,
  Run,
  Suite,
  Summary,
  Versioned,
} from '../../core/services/qa.service';

@Component({
  standalone: true,
  imports: [
    CommonModule, FormsModule, RouterLink, PlanningComponent, AutomationComponent,
    MatButtonModule, MatIconModule, MatInputModule, MatSelectModule,
  ],
  providers: [QaService],
  templateUrl: './qa.component.html',
  styleUrls: ['./qa.component.scss', './qa-controls.scss', './qa-overview.scss', './qa-list.scss'],
})
export class QaComponent implements OnInit {
  api = inject(QaService);
  route = inject(ActivatedRoute);
  summary?: Summary;
  readonly tabs = [
    { name: 'Overview', icon: 'dashboard' },
    { name: 'Test library', icon: 'library_books' },
    { name: 'Test runs', icon: 'play_circle_outline' },
    { name: 'Bugs', icon: 'bug_report' },
    { name: 'Planning', icon: 'event_note' },
    { name: 'Releases', icon: 'rocket_launch' },
    { name: 'Automation', icon: 'settings_suggest' },
  ];
  readonly priorityColor = priorityColor;
  readonly severityPriority: Record<string, string> = {
    trivial: 'low', minor: 'medium', major: 'high', critical: 'critical', blocker: 'critical',
  };
  readonly statusColors: Partial<Record<string, string>> = {
    approved: STATUS_COLORS['completed'],
    completed: STATUS_COLORS['completed'],
    verified: STATUS_COLORS['completed'],
    active: STATUS_COLORS['in_progress'],
    in_progress: STATUS_COLORS['in_progress'],
    confirmed: STATUS_COLORS['in_progress'],
    in_review: STATUS_COLORS['review'],
    ready_for_retest: STATUS_COLORS['review'],
    new: PRIORITY_COLORS['critical'],
    reopened: PRIORITY_COLORS['critical'],
  };
  releaseOptions: ReleaseSummary[] = [];
  planningBusy = false;

  tab = 0;
  busy = false;
  error = '';
  notice = '';
  dirty = false;
  suites: Suite[] = [];
  suiteName = '';
  suite = 0;
  query = '';
  status = '';
  cases?: Page<QaCase>;
  editor?: QaCase;
  tags = '';
  runs?: Page<Run>;
  run?: Run;
  results?: Page<Attempt>;
  result?: Attempt;
  bugs?: Page<Bug>;
  bug?: Bug;
  priorities = ['low', 'medium', 'high', 'critical'];
  severities = ['trivial', 'minor', 'major', 'critical', 'blocker'];
  outcomes = ['passed', 'failed', 'blocked', 'skipped', 'in_progress', 'not_run'];
  selected = new Set<number>();
  runDraft = { name: '', build: '', environment_label: 'Staging', assigned_to: null, request_id: '' };
  report?: ReturnType<QaComponent['draftBug']>;
  linkId?: number;
  verificationId?: number;
  duplicateId?: number;
  reason = '';
  build = '';
  transitions: Partial<Record<string, string[]>> = {
    new: ['confirmed', 'duplicate', 'rejected'],
    confirmed: ['in_progress', 'duplicate', 'rejected'],
    in_progress: ['ready_for_retest'],
    ready_for_retest: ['verified', 'reopened'],
    verified: ['closed', 'reopened'],
    closed: ['reopened'],
    reopened: ['in_progress', 'duplicate', 'rejected'],
  };

  ngOnInit() {
    this.api.project = Number(this.route.snapshot.paramMap.get('id'));
    this.go(0);
  }
  @HostListener('window:beforeunload', ['$event'])
  guard(e: BeforeUnloadEvent) {
    if (this.dirty) e.preventDefault();
  }
  canLeave() {
    return !this.dirty || confirm('Discard unsaved QA changes?');
  }
  can(...keys: string[]) {
    return keys.every((k) => this.summary?.permissions.includes(k));
  }
  label(value: string) {
    return value.replaceAll('_', ' ');
  }
  person(id: number | null) {
    return this.summary?.people.find((p) => p.id === id)?.name ?? 'Unassigned';
  }
  async perform(work: () => Promise<void>, message = '') {
    if (this.busy) return;
    this.busy = true;
    this.notice = this.error = '';
    try {
      await work();
      this.notice = message;
    } catch (e: unknown) {
      const failure = e as { status: number; error?: { message?: string } };
      if ([403, 404].includes(failure.status)) this.summary = undefined;
      this.error =
        failure.error?.message || 'Could not complete the request. Check your connection and try again.';
    } finally {
      this.busy = false;
    }
  }
  async refresh() {
    this.summary = await this.api.get<Summary>('dashboard' + (this.run ? '?run_id=' + this.run.id : ''));
  }
  go(tab: number) {
    if (this.busy || this.planningBusy || !this.canLeave()) return;
    this.dirty = false;
    this.tab = tab;
    this.query = this.status = '';
    this.editor = this.run = this.result = this.bug = this.report = undefined;
    this.perform(async () => {
      await this.refresh();
      if (tab === 1) {
        this.suites = await this.api.get<Suite[]>('suites');
        await this.loadCases();
      }
      if (tab === 2) this.runs = await this.api.get<Page<Run>>('runs');
      if (tab === 3) {
        this.bugs = await this.api.get<Page<Bug>>('bugs');
        this.releaseOptions = await this.api.get<ReleaseSummary[]>('releases');
      }
    });
  }
  download(path: string, name: string) {
    this.perform(() => this.api.download(path, name));
  }
  page(n = 1) {
    this.perform(async () => {
      if (this.tab === 1) await this.loadCases(n);
      if (this.tab === 2) {
        if (this.run) await this.loadRun(this.run.id, n);
        else this.runs = await this.api.get<Page<Run>>('runs?page=' + n);
      }
      if (this.tab === 3)
        this.bugs = await this.api.get<Page<Bug>>(
          'bugs?page=' + n + '&q=' + encodeURIComponent(this.query) + '&severity=' + this.status,
        );
    });
  }
  async loadCases(page = 1) {
    this.cases = await this.api.get<Page<QaCase>>(
      'cases?page=' +
        page +
        '&q=' +
        encodeURIComponent(this.query) +
        '&status=' +
        this.status +
        '&suite_id=' +
        (this.suite || ''),
    );
  }
  addSuite() {
    this.perform(async () => {
      const s = await this.api.write<Suite>('suites', { name: this.suiteName });
      this.suites.push(s);
      this.suite = s.id;
      this.suiteName = '';
      await this.loadCases();
    }, 'Suite created');
  }
  changeSuite(archive = false) {
    const suite = this.suites.find((item) => item.id === this.suite);
    if (!suite) return;
    const name = archive ? suite.name : prompt('Suite name', suite.name);
    if (!name) return;
    this.perform(async () => {
      await this.api.write(
        'suites/' + suite.id,
        { name, archived: archive ? !suite.archived_at : !!suite.archived_at },
        'PATCH',
      );
      this.suites = await this.api.get<Suite[]>('suites');
      this.selected.clear();
    }, 'Suite updated');
  }
  archived(id: number) {
    return !!this.suites.find((item) => item.id === id)?.archived_at;
  }
  duplicate(c: QaCase) {
    this.editor = {
      ...c,
      steps: structuredClone(c.steps),
      id: 0,
      title: c.title + ' (copy)',
      revision: 1,
      status: 'draft',
      review_note: undefined,
    };
    this.dirty = true;
  }
  reviewSuggestion(draft: Partial<QaCase>) {
    this.perform(async () => {
      this.suites = await this.api.get<Suite[]>('suites');
      const suite = this.suites.find((s) => !s.archived_at);
      if (!suite) {
        this.error = 'Create an active test suite before generating a draft.';
        return;
      }
      this.suite = suite.id;
      this.tags = 'ai-assisted';
      this.editor = {
        id: 0,
        lock_version: 0,
        status: 'draft',
        revision: 1,
        suite_id: suite.id,
        type: 'Functional',
        title: draft.title!,
        priority: draft.priority!,
        preconditions: draft.preconditions ?? '',
        steps: draft.steps!,
      };
      this.tab = 1;
      this.dirty = true;
    });
  }
  openCase(id = 0) {
    this.perform(async () => {
      this.editor = id
        ? await this.api.get<QaCase>('cases/' + id)
        : {
            id: 0,
            lock_version: 0,
            status: 'draft',
            title: '',
            suite_id: this.suite || this.suites[0].id,
            priority: 'medium',
            type: 'Functional',
            revision: 1,
            preconditions: '',
            steps: [{ action: '', expected_result: '' }],
          };
      this.tags = this.editor.tags?.join(', ') ?? '';
    });
  }
  move(c: QaCase, i: number) {
    c.steps.splice(i - 1, 0, ...c.steps.splice(i, 1));
    this.dirty = true;
  }
  saveCase(c: QaCase) {
    this.perform(async () => {
      const steps = c.steps.map(({ action, test_data, expected_result }) => ({
        action,
        test_data,
        expected_result,
      }));
      await this.api.write(
        'cases' + (c.id ? '/' + c.id : ''),
        {
          ...c,
          steps,
          tags: this.tags
            .split(',')
            .map((t) => t.trim())
            .filter(Boolean),
        },
        c.id ? 'PATCH' : 'POST',
      );
      this.dirty = false;
      this.editor = undefined;
      this.status = this.query = '';
      await this.loadCases();
    }, 'Draft saved');
  }
  review(c: QaCase, action: string) {
    const note = action === 'return' ? prompt('What needs changing?') : null;
    if (action === 'return' && !note) return;
    this.perform(async () => {
      await this.api.write('cases/' + c.id + '/' + action, { lock_version: c.lock_version, review_note: note });
      this.editor = undefined;
      await this.loadCases();
    }, 'Case updated');
  }
  select(id: number) {
    this.selected.has(id) ? this.selected.delete(id) : this.selected.add(id);
  }
  createRun() {
    this.perform(async () => {
      this.runDraft.request_id ||= this.api.requestId();
      const r = await this.api.write<Run>('runs', { ...this.runDraft, selected_case_ids: [...this.selected] });
      this.selected.clear();
      this.runDraft.request_id = '';
      this.tab = 2;
      await this.loadRun(r.id);
    }, 'Run planned');
  }
  async loadRun(id: number, page = 1) {
    const data = await this.api.get<{ run: Run; results: Page<Attempt> }>('runs/' + id + '?page=' + page);
    this.tab = 2;
    this.run = data.run;
    this.results = data.results;
    this.result = undefined;
    await this.refresh();
  }
  openRun(id: number) {
    this.perform(() => this.loadRun(id));
  }
  changeRun(run: Run, action: string) {
    const reason = action === 'cancel' ? prompt('Why cancel this run?') : null;
    if (action === 'cancel' && !reason) return;
    this.perform(async () => {
      await this.api.write('runs/' + run.id + '/' + action, { lock_version: run.lock_version, reason });
      await this.loadRun(run.id);
    }, 'Run updated');
  }
  async loadResult(id: number) {
    const r = await this.api.get<Attempt>('results/' + id);
    r.steps = r.case_snapshot.steps.map((_, i) => ({
      outcome: r.steps[i]?.outcome ?? 'not_run',
      actual_result: r.steps[i]?.actual_result ?? '',
    }));
    this.tab = 2;
    this.result = r;
    this.run = r.run;
    this.dirty = false;
    this.report = undefined;
  }
  openResult(id: number) {
    if (this.canLeave()) this.perform(() => this.loadResult(id));
  }
  editable(r: Attempt) {
    return (
      this.can('execute_tests') &&
      r.run.status === 'active' &&
      ['not_run', 'in_progress'].includes(r.outcome) &&
      (!r.assigned_to || r.assigned_to === this.summary?.actor)
    );
  }
  record(r: Attempt, outcome?: string) {
    this.perform(
      async () => {
        await this.api.write(
          'results/' + r.id + (outcome ? '/finish' : ''),
          {
            lock_version: r.lock_version,
            steps: r.steps,
            reason: r.reason,
            actual_result: r.actual_result,
            outcome,
          },
          outcome ? 'POST' : 'PATCH',
        );
        this.dirty = false;
        await this.loadResult(r.id);
      },
      outcome ? 'Result recorded' : 'Progress saved',
    );
  }
  assign(r: Attempt, id: number | null) {
    this.perform(async () => {
      await this.api.write('results/' + r.id, { assigned_to: id, lock_version: r.lock_version }, 'PATCH');
      await this.loadRun(r.run?.id ?? this.run!.id, this.results?.current_page);
    });
  }
  retry(r: Attempt) {
    this.perform(async () => {
      const next = await this.api.write<Attempt>('results/' + r.id + '/retry', { lock_version: r.lock_version });
      await this.loadResult(next.id);
    });
  }
  upload(r: Attempt, input: HTMLInputElement) {
    const file = input.files?.[0];
    if (!file) return;
    const body = new FormData();
    body.append('file', file);
    this.perform(async () => {
      r.attachments.push(
        await this.api.write<Attempt['attachments'][number]>('results/' + r.id + '/attachments', body),
      );
      input.value = '';
    }, 'Evidence attached');
  }
  remove(r: Attempt, id: number) {
    this.perform(async () => {
      await this.api.write('attachments/' + id, null, 'DELETE');
      r.attachments = r.attachments.filter((a) => a.id !== id);
    });
  }
  draftBug(r?: Attempt) {
    return {
      request_id: this.api.requestId(),
      title: r?.case_snapshot.title ?? '',
      test_result_id: r?.id,
      release_id: null as number | null,
      assigned_to: null,
      affected_build: r?.run.build ?? '',
      environment_label: r?.run.environment_label ?? 'Staging',
      priority: 'high',
      severity: 'major',
      reproduction: r?.case_snapshot.steps.map((s) => s.action).join('\n') ?? '',
      expected_result: r?.case_snapshot.steps.map((s) => s.expected_result).join('\n') ?? '',
      actual_result: r?.actual_result ?? '',
    };
  }
  createBug() {
    this.perform(async () => {
      const { bug } = await this.api.write<{ bug: Bug }>('bugs', this.report);
      this.report = undefined;
      this.dirty = false;
      await this.loadBug(bug.id);
    }, 'Bug and developer task created');
  }
  link(r: Attempt) {
    this.perform(async () => {
      await this.api.write('bugs/' + this.linkId + '/results', { test_result_id: r.id });
      await this.loadResult(r.id);
    }, 'Failure linked');
  }
  async loadBug(id: number) {
    this.bug = await this.api.get<Bug>('bugs/' + id);
    this.tab = 3;
    this.verificationId = this.duplicateId = undefined;
    this.reason = this.build = '';
  }
  openBug(id: number) {
    this.perform(() => this.loadBug(id));
  }
  allowed(b: Bug, to: string) {
    const fix = ['in_progress', 'ready_for_retest'].includes(to);
    return (
      this.can(
        'edit_tasks',
        fix ? 'fix_bugs' : ['verified', 'closed', 'reopened'].includes(to) ? 'verify_bugs' : 'manage_bugs',
      ) &&
      (!fix || b.task.assigned_to === this.summary?.actor)
    );
  }
  updateBug(b: Bug, status?: string) {
    this.perform(async () => {
      const body = status
        ? {
            status,
            fixed_build: this.build,
            resolution_note: this.reason,
            test_result_id: this.verificationId,
            duplicate_of_id: this.duplicateId,
          }
        : { severity: b.severity, priority: b.task.priority, assigned_to: b.task.assigned_to };
      await this.api.write(
        'bugs/' + b.id + (status ? '/transition' : ''),
        { ...body, lock_version: b.lock_version },
        status ? 'POST' : 'PATCH',
      );
      await this.loadBug(b.id);
    }, 'Bug updated');
  }
}
