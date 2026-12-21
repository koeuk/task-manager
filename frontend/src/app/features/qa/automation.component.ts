import { CommonModule } from '@angular/common';
import { Component, EventEmitter, Input, OnChanges, Output, inject } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { QaCase, QaService, Summary } from '../../core/services/qa.service';
import { Environment, Plan, Requirement } from './planning.models';

interface Connection {
  id: number;
  name: string;
  test_plan_id: number;
  plan_name: string;
  environment: string;
  available: boolean;
  allow_releases: boolean;
  cadence: string | null;
  next_due_at: string | null;
  pending_job: string | null;
  revoked_at: string | null;
  last_import_at: string | null;
}
interface Overview {
  ai_enabled: boolean;
  connections: Connection[];
  runs: {
    id: number;
    name: string;
    external_id: string;
    source: string;
    passed: number;
    total: number;
    environment_label: string;
    ended_at: string;
  }[];
}
interface Trends {
  daily: { day: string; passed: number; failed: number; total: number }[];
  flaky: {
    test_case_id: number;
    case_revision: number;
    build: string;
    environment_label: string;
    passes: number;
    failures: number;
    run_id: number;
  }[];
}

@Component({
  standalone: true,
  selector: 'app-qa-automation',
  imports: [CommonModule, FormsModule],
  templateUrl: './automation.component.html',
  styleUrls: ['./qa.component.scss', './qa-controls.scss', './automation.component.scss'],
})
export class AutomationComponent implements OnChanges {
  @Input({ required: true }) summary!: Summary;
  @Output() openRun = new EventEmitter<number>();
  @Output() review = new EventEmitter<Partial<QaCase>>();
  @Output() busyChange = new EventEmitter<boolean>();
  api = inject(QaService);
  busy = false;
  error = '';
  notice = '';
  token = '';
  panel = 'Results';
  overview?: Overview;
  trends?: Trends;
  plans: Plan[] = [];
  envs: Environment[] = [];
  requirements: Requirement[] = [];
  selectedRequirement = 0;
  selectedConnection = 0;
  report = '';
  start = '';
  draft = this.blank();
  blank() {
    return { name: '', environment_id: 0, test_plan_id: 0, allow_releases: false, cadence: '' };
  }
  get manage() {
    return this.summary.permissions.includes('manage_automation');
  }
  get submit() {
    return this.manage && ['manage_test_runs', 'execute_tests'].every((p) => this.summary.permissions.includes(p));
  }
  get selected() {
    return this.overview?.connections.find((c) => c.id === this.selectedConnection);
  }
  get active() {
    return this.overview?.connections.filter((c) => c.available) ?? [];
  }
  get requirement() {
    return this.requirements.find((r) => r.id === this.selectedRequirement);
  }
  get canDraft() {
    return this.summary.permissions.includes('manage_test_cases');
  }
  get panels() {
    return [
      'Results',
      ...(this.manage ? ['Connections'] : []),
      ...(this.submit ? ['Import'] : []),
      ...(this.canDraft ? ['AI drafts'] : []),
    ];
  }
  ngOnChanges() {
    if (!this.panels.includes(this.panel)) this.panel = 'Results';
    this.work(async () => {
      await this.load();
      if (this.submit) {
        const [plans, envs] = await Promise.all([
          this.api.get<Plan[]>('plans'),
          this.api.get<Environment[]>('environments'),
        ]);
        this.plans = plans.filter((p) => p.status === 'approved');
        this.envs = envs.filter((e) => !e.archived_at);
      }
      if (this.canDraft)
        this.requirements = (await this.api.get<Requirement[]>('requirements')).filter(
          (r) => r.status === 'active',
        );
    });
  }
  async load() {
    [this.overview, this.trends] = await Promise.all([
      this.api.get<Overview>('automation'),
      this.api.get<Trends>('automation/trends'),
    ]);
  }
  async work(action: () => Promise<void>) {
    if (this.busy) return;
    this.busy = true;
    this.busyChange.emit(true);
    this.error = this.notice = '';
    try {
      await action();
    } catch (error: unknown) {
      this.error =
        error instanceof SyntaxError
          ? 'Enter a valid JSON report.'
          : ((error as { error?: { message?: string } }).error?.message ?? 'Unable to complete this action.');
    } finally {
      this.busy = false;
      this.busyChange.emit(false);
    }
  }
  select(panel: string) {
    this.panel = panel;
    this.error = this.notice = '';
  }
  create() {
    this.work(async () => {
      const body = {
        ...this.draft,
        cadence: this.draft.cadence || null,
        next_due_at: this.draft.cadence && this.start ? new Date(this.start).toISOString() : null,
      };
      const result = await this.api.write<{ token: string }>('automation', body);
      this.token = result.token;
      this.draft = this.blank();
      this.start = '';
      await this.load();
    });
  }
  change(connection: Connection, action: string) {
    if (action === 'revoke' && !confirm('Revoke this token and cancel its pending regression job?')) return;
    this.work(async () => {
      await this.api.write('automation/' + connection.id + '/' + action, {});
      await this.load();
      this.notice = action === 'queue' ? 'Queued for the external runner.' : 'Connection revoked.';
    });
  }
  cases(id: number) {
    return this.plans
      .find((p) => p.id === id)
      ?.entries.map((e) => '[TC-' + e.test_case_id + ']')
      .join(' ');
  }
  upload() {
    this.work(async () => {
      const data = JSON.parse(this.report);
      const response = await this.api.write<{ run_id: number; replayed: boolean }>(
        'automation/' + this.selectedConnection + '/import',
        data,
      );
      this.report = '';
      await this.load();
      this.panel = 'Results';
      this.notice = response.replayed
        ? 'Report already recorded in run #' + response.run_id
        : 'Imported run #' + response.run_id;
    });
  }
  suggest() {
    this.work(async () => {
      const draft = await this.api.write<Partial<QaCase>>(
        'requirements/' + this.selectedRequirement + '/suggest-case',
        {},
      );
      this.review.emit(draft);
    });
  }
}
