import { QaDateComponent } from './qa-date.component';
import { CommonModule } from '@angular/common';
import { Component, inject, Input, Output, EventEmitter, OnChanges, SimpleChanges } from '@angular/core';
import { QaService, Summary, Run } from '../../core/services/qa.service';
import { FormsModule } from '@angular/forms';
import {
  CaseRef,
  Coverage,
  Detail,
  Environment,
  Plan,
  Release,
  ReleaseSummary,
  Requirement,
  Readiness,
} from './planning.models';
import { exportMatrix, printReport, exportRelease } from './report-export';

@Component({
  standalone: true,
  selector: 'app-qa-planning',
  imports: [FormsModule, CommonModule, QaDateComponent],
  templateUrl: './planning.component.html',
  styleUrls: ['./qa.component.scss', './qa-controls.scss', './planning.component.scss'],
})
export class PlanningComponent implements OnChanges {
  @Input({ required: true }) summary!: Summary;
  @Input({ required: true }) releasesOnly = false;
  @Output() busyChange = new EventEmitter<boolean>();
  @Output() dirtyChange = new EventEmitter<boolean>();
  @Output() runOpened = new EventEmitter<number>();
  @Output() resultOpened = new EventEmitter<number>();
  @Output() bugOpened = new EventEmitter<number>();
  api = inject(QaService);
  panel = 'Requirements';
  sections = ['Requirements', 'Plans', 'Environments', 'Coverage'];
  requirements: Requirement[] = [];
  plans: Plan[] = [];
  envs: Environment[] = [];
  catalog: CaseRef[] = [];
  coverage: Coverage[] = [];
  releases: ReleaseSummary[] = [];
  detail?: Detail;
  editing = '';
  error = '';
  notice = '';
  busy = false;
  requirement = this.newReq();
  plan = this.newPlan();
  env = this.newEnv();
  candidate = this.newCandidate();
  reqCases: number[] = [];
  scopeIds: number[] = [];
  confirmLinks = false;
  caseSearch = '';
  comment = '';
  acknowledge = false;
  chosenEnv = 0;
  tester: number | null = null;
  runKey = '';
  exportRelease = exportRelease;
  printPrior(d: Detail, item: NonNullable<Release['decision_history']>[number]) {
    printReport(this.summary, { release: d.release, report: item.report }, item);
  }
  exportMatrix = exportMatrix;
  printReport = printReport;
  ngOnChanges(changes: SimpleChanges) {
    if (changes['releasesOnly'] || changes['summary']) {
      this.detail = undefined;
      this.editing = '';
      this.panel = 'Requirements';
      this.work(() => this.reload());
    }
  }
  can(key: string) {
    return this.summary.permissions.includes(key);
  }
  person(id: number | null) {
    return this.summary.people.find((p) => p.id === id)?.name ?? (id ? 'Member #' + id : 'Unassigned');
  }
  async work(action: () => Promise<void>, message = '') {
    if (this.busy) return;
    this.busy = true;
    this.busyChange.emit(true);
    this.error = this.notice = '';
    try {
      await action();
      this.notice = message;
    } catch (e: unknown) {
      this.error =
        (e as { error?: { message?: string } }).error?.message || 'Unable to load QA data. Please retry.';
    } finally {
      this.busy = false;
      this.busyChange.emit(false);
    }
  }
  async reload() {
    [this.plans, this.envs] = await Promise.all([
      this.api.get<Plan[]>('plans'),
      this.api.get<Environment[]>('environments'),
    ]);
    if (this.releasesOnly) this.releases = await this.api.get<ReleaseSummary[]>('releases');
    else
      [this.requirements, this.catalog, this.coverage] = await Promise.all([
        this.api.get<Requirement[]>('requirements'),
        this.api.get<CaseRef[]>('plans/catalog'),
        this.api.get<Coverage[]>('reports/coverage'),
      ]);
  }
  section(name: string) {
    this.panel = name;
    this.error = this.notice = '';
  }
  newReq(): Requirement {
    return {
      id: 0,
      title: '',
      status: 'active',
      description: '',
      acceptance_criteria: '',
      priority: 'medium',
      task_id: null,
      revision: 1,
      cases: [],
      lock_version: 0,
    };
  }
  newPlan(): Plan {
    return {
      id: 0,
      name: '',
      scope: '',
      starts_on: '',
      ends_on: '',
      entries: [],
      scope_snapshot: [],
      status: 'draft',
      lock_version: 0,
    };
  }
  newEnv(): Environment {
    return { id: 0, name: '', description: '', base_url: '', archived_at: null, lock_version: 0 };
  }
  newCandidate() {
    return {
      id: 0,
      version: '',
      build: '',
      target_date: '',
      test_plan_id: 0,
      required_environment_ids: [] as number[],
      uat_required: true,
      lock_version: 0,
    };
  }
  edit(name: string) {
    this.editing = name;
    this.dirtyChange.emit(!!name);
    this.error = this.notice = this.caseSearch = '';
  }
  editRequirement(req = this.newReq()) {
    this.requirement = { ...req };
    this.reqCases = req.cases.map((c) => c.id);
    this.confirmLinks = !req.id;
    this.edit('Requirement');
  }
  editEnv(env = this.newEnv()) {
    this.env = { ...env };
    this.edit('Environment');
  }
  editPlan(plan = this.newPlan(), clone = false) {
    this.plan = structuredClone(plan);
    this.plan.entries = this.plan.entries.filter((e) => this.available(e.test_case_id));
    this.scopeIds = plan.scope_snapshot
      .map((r) => r.id)
      .filter((id) => this.activeRequirements.some((req) => req.id === id));
    if (clone) {
      this.plan.id = 0;
      this.plan.name += ' (copy)';
    }
    this.edit('Test plan');
    if (this.plan.entries.length !== plan.entries.length || this.scopeIds.length !== plan.scope_snapshot.length) {
      this.notice =
        'Archived requirements and unavailable cases were excluded. Review the selected scope before saving.';
    }
  }
  editCandidate(r?: Release) {
    this.candidate = r
      ? {
          id: r.id,
          version: r.version,
          build: r.build,
          test_plan_id: r.test_plan_id,
          target_date: r.target_date,
          required_environment_ids: r.required_environment_ids.filter((id) =>
            this.activeEnvs.some((e) => e.id === id),
          ),
          uat_required: r.uat_required,
          lock_version: r.lock_version,
        }
      : this.newCandidate();
    this.edit('Release');
    if (r && this.candidate.required_environment_ids.length !== r.required_environment_ids.length) {
      this.notice = 'Archived environments were excluded. Review the selection before saving.';
    }
  }
  toggle(list: number[], id: number) {
    const i = list.indexOf(id);
    if (i < 0) list.push(id);
    else list.splice(i, 1);
  }
  entry(id: number) {
    return this.plan.entries.find((c) => c.test_case_id === id);
  }
  selectCase(c: CaseRef) {
    if (this.entry(c.id)) this.plan.entries = this.plan.entries.filter((e) => e.test_case_id !== c.id);
    else
      this.plan.entries.push({ test_case_id: c.id, case_revision: c.revision, assigned_to: null, required: true });
  }
  selectMatches() {
    for (const c of this.matches) if (!this.entry(c.id)) this.selectCase(c);
  }
  available(id: number) {
    return this.catalog.some((c) => c.id === id);
  }
  get matches() {
    const term = this.caseSearch.toLowerCase().trim();
    return this.catalog.filter((c) =>
      [c.title, 'TC-' + c.id, ...(c.tags || [])].join(' ').toLowerCase().includes(term),
    );
  }
  get covered() {
    return this.coverage.filter((r) => r.covered).length;
  }
  get approvedPlans() {
    return this.plans.filter((p) => p.status === 'approved');
  }
  get activeEnvs() {
    return this.envs.filter((e) => !e.archived_at);
  }
  get activeRequirements() {
    return this.requirements.filter((r) => r.status === 'active');
  }
  async save(path: string, body: { id: number }) {
    const saved = await this.api.write<{ id: number }>(
      path + (body.id ? '/' + body.id : ''),
      body,
      body.id ? 'PATCH' : 'POST',
    );
    this.edit('');
    await this.reload();
    if (path === 'releases') await this.loadRelease(saved.id);
  }
  saveEditor() {
    this.work(async () => {
      switch (this.editing) {
        case 'Requirement': {
          const body = { ...this.requirement, case_ids: this.confirmLinks ? this.reqCases : undefined };
          await this.save('requirements', body);
          break;
        }
        case 'Environment':
          await this.save('environments', this.env);
          break;
        case 'Test plan': {
          const cases = this.plan.entries.map((e) => ({
            id: e.test_case_id,
            required: e.required,
            assigned_to: e.assigned_to,
          }));
          const body = { ...this.plan, requirement_ids: this.scopeIds, cases };
          await this.save('plans', body);
          break;
        }
        case 'Release':
          await this.save('releases', this.candidate);
          break;
      }
    }, 'Saved');
  }
  toggleEnv(e: Environment) {
    this.work(async () => {
      await this.save('environments', { ...e, archived: !e.archived_at } as Environment);
    }, 'Environment updated');
  }
  planAction(p: Plan, action: string) {
    if (
      action === 'archive' &&
      !confirm('Archive this plan? Unreleased candidates using it will need another plan.')
    )
      return;
    this.work(async () => {
      await this.api.write('plans/' + p.id + '/' + action, { lock_version: p.lock_version });
      await this.reload();
    }, 'Plan updated');
  }
  async loadRelease(id: number) {
    this.detail = await this.api.get<Detail>('releases/' + id);
    this.chosenEnv = this.detail.release.required_environment_ids[0];
    this.tester = null;
    this.comment = this.runKey = '';
    this.acknowledge = false;
  }
  openRelease(id: number) {
    this.work(() => this.loadRelease(id));
  }
  back() {
    this.detail = undefined;
    this.work(() => this.reload());
  }
  startRun(r: Release) {
    this.work(async () => {
      const plan = this.plans.find((p) => p.id === r.test_plan_id)!;
      const env = r.environment_snapshot.find((e) => e.id === this.chosenEnv)!;
      this.runKey ||= this.api.requestId();
      const run = await this.api.write<Run>('runs', {
        name: r.version + ' · ' + env.name,
        environment_label: env.name,
        environment_id: env.id,
        build: r.build,
        selected_case_ids: plan.entries.map((e) => e.test_case_id),
        assigned_to: this.tester,
        request_id: this.runKey,
        release_id: r.id,
        candidate_revision: r.candidate_revision,
      });
      this.runKey = '';
      this.runOpened.emit(run.id);
    });
  }
  action(d: Detail, status: string, uat = false) {
    this.work(
      async () => {
        const data = { lock_version: d.release.lock_version, fingerprint: d.report.fingerprint };
        await this.api.write(
          'releases/' + d.release.id + (uat ? '/uat' : '/transition'),
          uat
            ? { ...data, decision: status, comment: this.comment }
            : { ...data, status, reason: this.comment, acknowledge_risks: this.acknowledge },
        );
        await this.loadRelease(d.release.id);
      },
      uat ? 'UAT decision recorded' : 'Release updated',
    );
  }
  verified(report: Readiness) {
    return report.coverage.filter((c) => c.verified).length;
  }
}
