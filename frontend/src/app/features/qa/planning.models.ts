import { Versioned } from '../../core/services/qa.service';

export interface CaseRef {
  id: number;
  title: string;
  revision: number;
  tags?: string[];
}
export interface Requirement extends Versioned {
  title: string;
  description: string;
  acceptance_criteria: string;
  task_id: number | null;
  priority: string;
  revision: number;
  cases: CaseRef[];
}
export interface Coverage {
  id: number;
  title: string;
  revision: number;
  covered: boolean;
  cases: (CaseRef & { current: boolean; result_id: number | null; outcome: string; bug_ids: number[] })[];
}
export interface Environment {
  id: number;
  name: string;
  base_url: string;
  description: string;
  archived_at: string | null;
  lock_version: number;
}
export interface PlanEntry {
  test_case_id: number;
  case_revision: number;
  required: boolean;
  assigned_to: number | null;
}
export interface Plan extends Versioned {
  name: string;
  scope: string;
  starts_on: string;
  ends_on: string;
  scope_snapshot: { id: number; title: string; revision: number; case_ids: number[] }[];
  entries: PlanEntry[];
}
export interface ReleaseSummary {
  id: number;
  version: string;
  build: string;
  status: string;
  candidate_revision: number;
  test_plan_id: number;
  target_date: string;
}
export interface Release extends ReleaseSummary {
  lock_version: number;
  uat_required: boolean;
  required_environment_ids: number[];
  environment_snapshot: Environment[];
  decisions: {
    id: number;
    candidate_revision: number;
    build: string;
    decided_at: string;
    decided_by: number;
    decision: string;
    comment: string;
  }[];
  runs: {
    id: number;
    candidate_revision: number;
    environment_label: string;
    status: string;
    name: string;
    build: string;
  }[];
  approved_at: string | null;
  approved_by: number | null;
  released_at: string | null;
  cancellation_reason: string | null;
  decision_history: { at: string; by: number; acknowledged: number[]; report: Readiness }[] | null;
}
export interface Readiness {
  state: string;
  uat_id: number | null;
  fingerprint: string;
  uat_required: boolean;
  uat: string;
  ready: boolean;
  plan_name: string;
  version: string;
  build: string;
  candidate_revision: number;
  risks: number[];
  blockers: string[];
  matrix: {
    case_id: number;
    revision: number;
    title: string;
    environment: string;
    required: boolean;
    outcome: string;
    passed: boolean;
    run_id: number | null;
    run_status: string;
    result_id: number | null;
    attachment_ids: number[];
  }[];
  coverage: {
    id: number;
    title: string;
    revision: number;
    criteria: string;
    case_ids: number[];
    covered: boolean;
    verified: boolean;
  }[];
  bugs: {
    id: number;
    title: string;
    severity: string;
    status: string;
    affected_build: string;
    fixed_build: string | null;
    results: { id: number; test_case_id: number; outcome: string }[];
  }[];
}
export interface Detail {
  release: Release;
  report: Readiness;
}
