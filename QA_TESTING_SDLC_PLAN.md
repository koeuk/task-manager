# QA Testing and SDLC Implementation Plan

**Status** — Phases 1, 2 and 3 implemented locally. External runners require project configuration.<br>
**Scope** — 9 tables for manual QA, 7 for release management and 1 for automation, 17 total<br>
**Stack** — Laravel 13, Sanctum, Angular 21, Angular Material, Chart.js

Build a project-level **QA & Testing** area. A tester should be able to open a case, record a failure, create a developer task, verify the fix, and show exactly which build passed. A release manager should be able to answer “What remains untested, who accepted the build, and what prevents release?”

[Delivery checklist](#1-delivery-checklist) · [Workflow](#2-workflow-and-ownership) · [Schema](#3-database-design) · [Permissions](#4-access-control) · [API](#5-laravel-api) · [Screens](#6-angular-experience) · [Readiness](#7-reporting-and-release-decisions) · [Tests](#8-verification-plan) · [Rollout](#9-rollout-and-recovery)

## Phase 1 quick start

1. Open a project and choose **QA & Testing**. Owners and admins have access. For another member, open the project member dialog and add the **Tester**, **Developer** or **QA lead** preset. Review the existing grants too. Presets add task creation and editing across the whole project.
2. In **Test library**, create a suite, save a case with a step, open it again and submit it. A reviewer opens the case and approves it.
3. Select approved cases in the library. Enter a run name, build, environment and optional tester. Choose **Plan run**, then **Start run**.
4. Open a result. Record the step outcomes, attach evidence before finishing and choose the final outcome. Use **Save progress** to pause. A failure needs a failed step and an actual result.
5. From a failure, report a new bug or enter an existing open bug ID. In **Bugs**, assign the developer and confirm the defect. The assigned developer moves it into progress and supplies a fixed build.
6. For a new build, plan another run for the affected case in the same environment. Copy its result number into **Retest result ID** on the bug. Verify and close after a pass or reopen after a new failure.
7. Complete the run once every case has an outcome. Use **Overview** for project totals and CSV downloads. A run also has its own execution CSV.

### Implementation notes

- [Migration](backend/database/migrations/2026_12_21_000001_create_qa_tables.php) · [API routes](backend/routes/qa.php) · [Angular workspace](frontend/src/app/features/qa/qa.component.ts) · [Feature tests](backend/tests/Feature/QaTest.php)
- Existing deployments need the new migration before serving this version. Run the Angular production build from `frontend` to update the Laravel-served app.
- In addition to the schema below, a result and its attachments carry a project key. Runs and bugs store a request hash. A bug references its verified result so a retry or cancellation cannot invalidate the evidence. Use a separate run for further testing.
- Each attempt accepts up to ten files. Project removal schedules private evidence cleanup. Removing a user who created a linked bug task is blocked to preserve the task. Ownership transfer currently requires administrative maintenance.
- Phase 1 uses project permissions for access. A project allowlist and large-scale performance validation remain future rollout work.

## Phase 2 quick start

1. Under **QA & Testing → Planning → Requirements**, create a requirement with acceptance criteria and link approved cases. Include a delivery task ID when relevant. **Coverage** shows missing and stale links alongside the latest results and open bugs.
2. Add an environment under **Environments**. Under **Plans**, select active requirements and cases. Search by tag to select a regression suite. Mark required cases, assign testers and save. Approve the reviewed draft to freeze the criteria, links and test steps. Clone an approved plan to change scope.
3. Under **Releases**, select **New release**, enter the version and build, choose an approved plan and select the required environments. UAT is enabled by default. Save and choose **Start testing**.
4. Select an environment and choose **Plan candidate run**. Start the run, execute the cases and complete the run. Repeat for every required environment. Standalone Phase 1 runs do not count toward a release.
5. Open the candidate to review missing evidence and defects. Report a bug from a failed result or choose a release when reporting a standalone bug. Open critical and blocker bugs prevent approval. Acknowledge any lower-severity risks before signing off.
6. Select **Request UAT** when checks pass. A member with UAT permission can accept the build or reject it with feedback. Rejection returns it to testing. A new version, build, plan, environment selection or UAT policy starts a new candidate with fresh runs.
7. Select **Approve release** after acceptance. Use **Record deployment** after the build has actually shipped. This records the event and preserves its approval snapshot. Deployment is performed separately.
8. Use **Export traceability CSV** for a spreadsheet of the candidate evidence. **Print / PDF** opens a printable report. Choose Save as PDF in the browser. Use **Print approval snapshot** to reproduce a previous sign-off after the candidate changes.

**Permissions** — The QA lead preset adds planning access. The UAT approver and release manager presets add their respective project grants. Presets retain previous grants, including existing project-wide task permissions. Review the final selection before saving. Existing members are not automatically upgraded.

**Implementation** — [Phase 2 migration](backend/database/migrations/2026_12_21_000002_create_qa_planning_and_releases.php) · [Planning API](backend/app/Http/Controllers/Api/Qa/PlanningController.php) · [Release API](backend/app/Http/Controllers/Api/Qa/ReleaseController.php) · [Readiness checks](backend/app/Services/Qa/ReleaseReadiness.php) · [Angular planning and releases](frontend/src/app/features/qa/planning.component.ts)

## Phase 3 quick start

1. Open **QA & Testing → Automation → Connections**. Bind an approved plan and active environment. Enable release evidence only for a trusted runner. Choose a schedule or queue a regression on demand.
2. Store the displayed token in the runner’s secret store. Follow the [CI and regression guide](QA_AUTOMATION.md) to tag cases, configure the runner and submit Playwright JSON or JUnit XML through the provided adapter. For a local trial, import normalized JSON through **Automation → Import**.
3. Use **Results** to review recent imports, daily trends and potential flaky cases. A failed result suggests existing open bugs from previous failures of that case.
4. Under **AI drafts**, choose an active requirement. Generating sends its title and acceptance criteria to Gemini. Edit the returned suggestion before saving it as a draft. Existing review and approval rules apply.

**Implementation** — [Migration](backend/database/migrations/2026_12_21_000003_create_qa_automations.php) · [Import service](backend/app/Services/Qa/AutomationImport.php) · [Scheduler](backend/app/Services/Qa/RegressionSchedule.php) · [CI client](tools/qa_ci.py) · [Regression helper](tools/qa_regression.sh)

## 1. Delivery checklist

Each milestone includes migrations where applicable, authorization, API documentation, Angular screens, automated tests and a demonstrable outcome. The suggested defaults below are product decisions for review.

| Milestone | Work to deliver | Exit demonstration |
|---|---|---|
| [x] 1A · Case library | Project navigation, permission editor, suites, cases, ordered steps, review and approval | A tester drafts a login case. A reviewer approves it. Another project cannot access it. |
| [x] 1B · Manual execution | Run selection, snapshots, assignment, step results, evidence, retests | Two testers can resume separate cases. Revisions leave previous attempts intact. |
| [x] 1C · Defects and dashboard | Failed result to bug to task, verification, notifications, charts and CSV | One failure produces one linked task. A passing retest closes it and both attempts remain visible. |
| [x] 2A · Planning and coverage | Requirements, acceptance criteria, traceability, plans, regression selection | A lead finds an uncovered requirement, adds a case and freezes the approved plan. |
| [x] 2B · Releases and UAT | Environments, build selection, release checks, user acceptance testing (UAT), sign-off, exports | A failed required test blocks release. A replacement build requires fresh evidence and approval. |
| [x] 3 · Optional automation | CI result imports, browser test integration, scheduled regression and trend analysis | Replaying an import creates no duplicate results. Manual and automated results have clear origins. |

**First production milestone** — Deliver 1A through 1C together. Projects can use manual QA without a requirement, formal plan, release or environment record. Size CI imports and confirm runner capacity before a production rollout.

## 2. Workflow and ownership

| SDLC stage | Responsible person | Action and record |
|---|---|---|
| Requirements | Product owner | Define acceptance criteria and link the delivery task. |
| Planning | QA lead | Select requirements, risks, environments, cases, testers and target dates. |
| Development and review | Developer | Implement the task, complete review and provide a build identifier. |
| Testing | Tester | Execute approved cases on that build. Record actual behavior and evidence. |
| Triage | QA lead | Check for existing defects, assess impact, set priority and assign work. |
| Fix and retest | Developer and tester | Submit a fixed build, rerun affected cases and verify the outcome. |
| Regression | QA lead | Run the approved regression selection on the release candidate. |
| UAT and release | Business approver and release manager | Review coverage and risks, sign off, then record deployment. |
| Maintenance | Project team | Link production defects to affected cases and add regression coverage. |

### Example acceptance scenario

1. Create suite **Authentication** and case **TC-42 · Sign in with a valid account**. Use an active test account. Steps cover opening the page, entering valid credentials and submitting. Expect the dashboard to appear.
2. Approve revision 1. Start **RUN-18** on staging build **1.2.0-rc1**. The dashboard fails to open. Record the actual response on step 3 and attach a redacted screenshot.
3. Search existing bugs. Create **BUG-9** with critical severity and high priority. The transaction creates a dedicated task and links the failed result. A repeated submission returns the same bug.
4. The developer submits **1.2.0-rc2** for verification. Start a new run for the new build, link its result to BUG-9 and keep the rc1 failure unchanged.
5. Verify the passing result and close the bug. Run remaining required cases on rc2. The release view still lists any missing tests or approvals.
6. In phase 2, capture UAT approval for rc2. Recheck the release rules at approval and deployment. The release report includes the original failure, fix, retest and decision history.

### State transitions

| Record | Allowed path | Rules |
|---|---|---|
| Case | `draft → in_review → approved → deprecated` | Reviewers may return a case to draft with feedback. Editing approved content increments the revision and requires review again. |
| Run | `planned → active → completed` | Start with at least one approved case. Complete when every selected case has a terminal outcome. Cancellation requires a reason and preserves results. |
| Attempt | `not_run → in_progress → passed / failed / blocked / skipped` | One active attempt per run and case. Require reasons for blocked or skipped outcomes and actual behavior for failures. Passing requires all steps to pass. |
| Bug | `new → confirmed → in_progress → ready_for_retest → verified → closed` | Require an assignee before work starts, a build when submitting a fix and linked passing evidence for verification. Failed verification reopens the bug. |
| Bug exceptions | `reopened → in_progress`, or triage to `duplicate / rejected` | Require a reason. A duplicate references a different canonical bug in the same project. Prevent cycles. A closed bug can reopen on a new failure. |
| Plan | `draft → approved → archived` | Freeze approved membership and case revisions. Clone a plan for scope changes. |
| Release | `draft → testing → awaiting_uat → approved → released` | Return to testing after material changes. Cancel unreleased candidates with a reason. Preserve released records. |

**Retest policy** — In an active run, retrying the same build and environment creates the next numbered attempt. Preserve all finalized outcomes. A changed build, environment or completed run requires a new run with a link to the earlier result. A blocked retest keeps the bug open. A pass never closes a bug automatically.

### Existing task board integration

Use one dedicated, non-recurring task per bug. Keep title, assignment, due date, priority, discussion and developer attachments on the task. Keep severity, reproduction, verification and test links on the bug. A feature task linked to a case is separate from its defect tasks.

| Bug state | Task status |
|---|---|
| New, confirmed, reopened | `todo` |
| In progress | `in_progress` |
| Ready for retest, verified | `review` |
| Closed, duplicate, rejected | `completed` |

Apply both updates in one transaction using existing column and completion timestamp rules. Route board moves, bulk edits and ordinary task updates through the same validation. Reject incompatible changes with a useful action link. Prevent moving linked tasks across projects, enabling recurrence or deleting the task while linked. Keep ordinary tasks unchanged.

[Project.php](backend/app/Models/Project.php) derives project completion from task statuses except for held and archived projects. Keep this calculation. An open bug task can return the project to active. Show **QA readiness** separately so completed development can coexist with pending tests.

## 3. Database design

Use Laravel IDs, foreign keys, UTC timestamps and project-scoped queries. Fields below are the minimum proposed business fields. A trailing `?` denotes a nullable field. Use the existing user and task key types. Give mutable records a `lock_version` for concurrent edits. Derive display keys such as TC-42 from IDs.

### Phase 1 · 9 tables

| # | Table | Main fields | Integrity and indexes |
|---|---|---|---|
| 1 | `test_suites` | project_id, name, description?, created_by, archived_at? | Unique project and name |
| 2 | `test_cases` | project_id, suite_id, task_id?, title, preconditions?, type, tags?, priority, status, revision, created_by, reviewed_by?, reviewed_at?, review_note? | Index project, suite and status. Index task_id. |
| 3 | `test_case_steps` | test_case_id, position, action, test_data?, expected_result | Unique case and position. Require at least one step for approval. |
| 4 | `test_runs` | project_id, name, build, environment_label, status, created_by, selected_case_ids, started_at?, ended_at?, cancellation_reason?, request_id | Unique project and request_id. Index project, status and build. |
| 5 | `test_results` | test_run_id, test_case_id, attempt_no, case_revision, case_snapshot, assigned_to?, executed_by?, outcome, actual_result?, reason?, retest_of_id?, started_at?, finished_at? | Unique run, case and attempt number. Index run and outcome, assignee and outcome. Self-reference earlier attempts. |
| 6 | `test_step_results` | test_result_id, position, outcome, actual_result?, executed_at? | Unique result and step position. Match the frozen step list. |
| 7 | `bugs` | project_id, task_id, reported_by, severity, status, reproduction, expected_result, actual_result, affected_build, environment_label, fixed_build?, duplicate_of_id?, resolution_note?, verified_by?, verified_at?, request_id | Unique task. Unique project and request_id. Index project, status and severity. |
| 8 | `bug_test_results` | bug_id, test_result_id, relation, linked_by | Unique bug and result pair. Relation is discovery or verification. Index result for reverse lookup. |
| 9 | `test_attachments` | test_result_id, test_step_result_id?, uploaded_by, disk, path, original_name, mime, size_bytes, removed_at? | Unique disk and path. Optional step must belong to the same result. |

**How run membership works** — Starting a run creates attempt 1 in `not_run` for each selected case in one transaction. Store planned selection as `selected_case_ids` JSON on the run until start. Validate selection again at start. Each snapshot contains the title, revision, preconditions, type, priority, ordered steps, expected results and any requirement links. Read historical runs from snapshots. This avoids a separate run membership table.

**Classification** — Support functional, integration, system, API, UI, compatibility, performance, security and acceptance cases. Use optional JSON tags on cases for overlapping selections such as smoke, sanity and regression. Use task priorities low, medium, high and critical. Severity describes impact and ranges from trivial through minor, major, critical and blocker.

### Phase 2 · 7 tables

| # | Table | Main fields | Integrity and indexes |
|---|---|---|---|
| 10 | `requirements` | project_id, task_id?, title, description, acceptance_criteria, priority, status, revision, created_by | Index project and status. Keep acceptance criteria versioned in frozen scope. |
| 11 | `test_case_requirements` | test_case_id, requirement_id, requirement_revision, case_revision | Unique case and requirement. Index requirement. Flag links to stale revisions. |
| 12 | `test_plans` | project_id, name, scope, owner_id, starts_on?, ends_on?, status, approved_by?, approved_at?, scope_snapshot | Freeze required requirements and revisions, including uncovered requirements. Check date order. |
| 13 | `test_plan_cases` | test_plan_id, test_case_id, case_revision, required, assigned_to?, case_snapshot | Unique plan and case. Freeze the approved definition and links. |
| 14 | `test_environments` | project_id, name, base_url?, description?, archived_at? | Unique project and name. Store no passwords, tokens or private keys. |
| 15 | `releases` | project_id, test_plan_id, version, build, status, candidate_revision, required_environment_ids, environment_snapshot, uat_required, target_date?, approved_by?, approved_at?, released_at?, decision_snapshot?, decision_history?, cancellation_reason? | Unique project and version. Validate environment IDs as a nonempty project-local set. |
| 16 | `uat_approvals` | release_id, candidate_revision, build, decided_by, decision, comment?, decided_at, evidence_snapshot | Append decisions. Index release, candidate revision and decision time. Require rejection feedback. |

Add nullable `test_plan_id`, `release_id`, `environment_id` and `candidate_revision` to runs. Add nullable `release_id` to bugs for direct reporting. A bug linked through any included run also counts against that release. Keep historical labels and build numbers. Prior runs remain standalone until explicitly reviewed. Never infer release acceptance from old data.

### Phase 3 · 1 table and extensions

The `qa_automations` table stores the connection owner, plan, environment revision, hashed token, release permission, schedule, pending job, last import and revocation time. A connection holds at most one pending job. The Laravel scheduler queues work for an external runner.

`test_runs` adds `qa_automation_id`, `source` and `external_id`. The connection and external ID pair is unique. Existing runs default to manual. `test_results.duration_ms` is nullable. Retries use the existing numbered attempts and links. A changed report with an existing ID is rejected.

### Data integrity and retention

- Scope every lookup through the authorized project, including indirect children and every submitted ID. Use foreign keys, unique constraints and composite project keys where practical. Reject cross-project links before any writes.
- Serialize run starts, attempts and transitions with transactions and row locks. Lock the project first for QA writes, including operations affecting release readiness. Reject stale versions. Allocate attempt numbers under the run lock. Test locking on the deployment database.
- Archive suites, cases, plans and environments in use. Preserve finalized results and approval history. Record corrections as new attempts or decisions. Allow hard deletion only for unused drafts or authorized project removal.
- Keep optional user references nullable on account removal and retain an audit reference according to retention policy. Existing tasks cascade on creator deletion. Cover that path explicitly by reassigning retained bug tasks before account removal or blocking deletion until reassigned.
- Before project deletion, collect evidence paths and remove dependent records in foreign-key order. Schedule storage deletion through [FileCleanup](backend/app/Services/FileCleanup.php) inside the transaction. Include account-driven project deletion. Retry failed storage cleanup and clean up orphaned uploads after failed writes.
- Keep test evidence private. Validate actual file type, size and quota. Start with PNG, JPEG, PDF and plain text up to 10 MiB each. Add video only after storage limits are agreed. Require authorization on every download. Log removals and retain metadata. Use synthetic test data and redact secrets.

## 4. Access control

Extend `Project::PERMISSIONS` and the Angular permission picker. Keep the existing `member` and `editor` roles and `project_user.permissions`. Offer the following as editable presets. Existing members receive no automatic QA write grants. Project owners and administrators retain existing full access.

| Permission | Suggested recipients | Actions |
|---|---|---|
| `view_qa` | All QA participants | View cases, runs, evidence, summaries and reports. |
| `manage_test_cases` | Tester, QA lead | Draft, edit, submit and archive suites and cases. |
| `approve_test_cases` | QA lead | Approve or return cases. |
| `manage_test_runs` | QA lead | Plan, assign, start, complete and cancel runs. |
| `execute_tests` | Tester, QA lead, designated developer | Execute assigned cases, attach evidence and retry. |
| `report_bugs` | Tester, developer, QA lead | Report or link a defect. Creating its task also requires `create_tasks`. |
| `manage_bugs` | QA lead, project manager | Triage, prioritize, assign and resolve duplicates. Task edits require `edit_tasks`. |
| `fix_bugs` | Developer | Start assigned fixes and submit builds with `edit_tasks`. |
| `verify_bugs` | Tester, QA lead | Verify, reopen and close with linked results and `edit_tasks` for board changes. |
| `manage_test_plans` | QA lead, project manager | Manage requirements, plans and environments. |
| `approve_uat` | Business approver | Accept or reject a candidate. |
| `manage_automation` | QA lead | Revoke tokens. Creating connections, queuing jobs and uploading results also require run management and execution. |
| `manage_releases` | Release manager | Prepare, approve and record releases. |

Require `view_qa` for all QA operations. Include prerequisite grants in presets and show the scope of task permissions before saving. Task permissions apply project-wide. A business approver must be a trusted project member because project membership exposes existing project content. A restricted external portal is separate work.

- Enforce authorization through Laravel policies and project visibility. Apply the same checks to downloads, exports, dashboards, notifications and activity feeds. Keep task descriptions safe for all project members. Exclude private QA evidence from task responses.
- Preserve the grant restrictions and invitation acceptance checks in [ProjectMemberController](backend/app/Http/Controllers/Api/ProjectMemberController.php). Recheck membership on every write. Revocation must take effect even for assigned work.
- Use server-derived actor IDs. Audit changes with `ActivityLog::record`, including project, entity, task, previous and new status, reason and build. Exclude sensitive payloads. Notify assignees and reviewers after commit through the existing collaboration notification service. Deduplicate events and recheck recipient access.

## 5. Laravel API

Register authenticated endpoints under `/api/projects/{project}/qa` in [routes/api.php](backend/routes/api.php). Use scoped bindings, Form Requests, policies, API Resources and small transactional services. Document examples and error responses using the installed Scribe tooling. The routes for both phases are registered in [qa.php](backend/routes/qa.php).

| Resource | Relative endpoints | Behavior |
|---|---|---|
| Library | `GET/POST /suites`, `GET/POST /cases`, `GET/PATCH /cases/{case}` | Filter by suite, status, text, type, tag, task and priority. Save ordered steps atomically. |
| Review | `POST /cases/{case}/submit`, `/approve`, `/return`, `/archive` under the same case | Validate revision, reviewer and reason. |
| Runs | `GET/POST /runs`, `GET/PATCH /runs/{run}`, `POST /runs/{run}/{action}` | Allow start, complete and cancel actions. Paginate results and show outcome counts. |
| Execution | `GET/PATCH /results/{result}`, `POST /results/{result}/finish`, `POST /results/{result}/retry` | Save draft steps, finalize atomically and create attempts. |
| Evidence | `POST /results/{result}/attachments`, `GET/DELETE /attachments/{attachment}` | Multipart upload, authorized download and audited removal. |
| Bugs | `GET/POST /bugs`, `GET/PATCH /bugs/{bug}`, `POST /bugs/{bug}/results`, `POST /bugs/{bug}/transition` | Create a task, link existing failures or verification results and enforce transitions. |
| Analytics | `GET /dashboard`, `GET /reports/execution`, `GET /reports/defects` | Share filter definitions between charts, drill-downs and exports. |
| Planning | `GET/POST /requirements`, `/plans`, `/environments` with PATCH updates, `GET /plans/catalog` and `GET /plans/{plan}` | Manage resources, replace links through validated ID lists and approve plans using `POST /plans/{plan}/approve`. |
| Coverage | `GET /reports/coverage` | Return each requirement, linked cases, latest results and unresolved bugs. Include uncovered rows. |
| Releases | `GET/POST /releases`, `GET/PATCH /releases/{release}`, `GET /releases/{release}/readiness` | Manage candidates and return individual blocking reasons with links. |
| Decisions | `POST /releases/{release}/uat`, `POST /releases/{release}/transition` | Record acceptance or rejection and enforce release checks on the server. |

### Automation API

Project routes include `GET /automation`, `GET /automation/trends`, `POST /automation`, `POST /automation/{id}/queue`, `POST /automation/{id}/revoke`, `POST /automation/{id}/import` and `POST /requirements/{id}/suggest-case`. AI suggestions require `manage_test_cases` and never save directly. The two runner endpoints use a separate connection token. See the [runner API contract](QA_AUTOMATION.md#api-contract).

### Candidate API conventions

- Requirement updates can include `case_ids` to confirm the links against current revisions. Omitting that field retains existing links and exposes stale revisions in the coverage report.
- Submit `requirement_ids` and a `cases` array of objects with `id`, `required` and optional `assigned_to` when saving a plan. Read `lock_version` from the current resource before edits and transitions.
- For a release run, submit `release_id`, `candidate_revision` and `environment_id` with matching build, environment label and selected plan case IDs. The server retrieves frozen case snapshots.
- Read the current release detail before a decision. Send `release.lock_version` as `lock_version` and `report.fingerprint` as `fingerprint`. The UAT endpoint accepts a `decision` of `approved` or `rejected` plus a comment. Release transitions use `status`. Approval with outstanding lower-severity defects requires `acknowledge_risks` set to true. A conflict requires a fresh review.

### Failure to bug example

Send `POST /api/projects/7/qa/bugs` after finalizing failed result 314.

```json
{
  "request_id": "44fca72d-c8b6-40b0-8673-3a72d231823a",
  "test_result_id": 314,
  "title": "Valid login remains on sign-in page",
  "severity": "critical",
  "priority": "high",
  "assigned_to": 23,
  "reproduction": "Submit the valid test account on staging.",
  "expected_result": "The dashboard opens.",
  "actual_result": "The sign-in page remains visible."
}
```

Return HTTP 201 with the new identifiers.

```json
{
  "bug": { "id": 9, "task_id": 102, "status": "new" },
  "linked_result_ids": [314]
}
```

Resolve the build and environment from the result. For a standalone report require both values. Validate the assignee using the project's existing assignee rules. A failed transaction must leave no orphan task, link, notification or activity record.

### Shared API rules

- Return 401 for unauthenticated requests, 404 for invisible projects or mismatched child resources, 403 for missing permissions, 422 for field validation and 409 for stale edits or invalid transitions.
- Accept a client-generated request ID for run and bug creation. Replays by the same actor with identical content return the existing resource. Reject conflicting reuse. Match step updates by frozen position and check `lock_version` before saving.
- Default lists to 25 rows, cap pages at 100 and allowlist filters and sort keys. Use eager loading and indexed aggregates. Stream large CSV exports with spreadsheet formula protection. Recheck authorization when serving generated files.
- Suggested services under `backend/app/Services/Qa` include `RunService`, `ResultService`, `BugWorkflow` and `ReleaseReadiness`. Share task mutation logic with existing controllers so board and API operations obey the same rules.

## 6. Angular experience

Add lazy-loaded routes in [app.routes.ts](frontend/src/app/app.routes.ts) under `/projects/:id/qa`. Add a QA entry to the existing project detail view. Keep feature components in `frontend/src/app/features/qa`, typed DTOs in `core/models` and HTTP clients in `core/services`. Update [collaboration.service.ts](frontend/src/app/core/services/collaboration.service.ts) and member controls together.

| Screen | Primary interaction | Important details |
|---|---|---|
| Overview | Filter by build, run, environment or release | Click a count to open the matching records. Show last refresh and separate QA readiness. |
| Test library | Navigate suites and search cases | Reorder steps with buttons or drag, duplicate a draft, preview revisions and submit review. |
| Run setup | Select cases, tester, environment and build | Preview total, unapproved cases and unassigned work before starting. |
| Test runner | Select a case and record each outcome | Show expected and actual side by side. Display save state, retry failed saves and warn before leaving unsaved changes. |
| Failure panel | Find or report a bug without leaving execution | Prefill reproduction, link evidence, show related bugs and offer a direct task link. |
| Defects | Filter by severity, state, developer and build | Display fix history, linked attempts and the next permitted action. |
| Requirements and plans | Inspect a requirement-to-case matrix | Highlight stale links, missing coverage and differences from the approved plan. |
| Releases and UAT | Review blockers and record decisions | Show exact build, environment, evidence, outstanding risks, signer and decision time. |

Use labelled controls, keyboard navigation, text alongside status colors and accessible data tables for charts. Support narrow screens by stacking expected and actual results. Include empty, loading, forbidden, stale and retry states. Keep filters in the URL and use server permissions to control actions.

## 7. Reporting and release decisions

### Metric definitions

Count the latest attempt per selected case in a run. For a candidate, count one result per case revision and required environment on the exact candidate build. Select the newest matching non-cancelled started run by start time then ID, then its highest attempt number. A new pending attempt supersedes an old pass. Show historical attempts separately.

| Metric | Calculation |
|---|---|
| Progress | (Passed + failed + blocked + skipped) / selected cases |
| Pass rate | Passed / (passed + failed) |
| Requirement coverage | In-scope requirements linked to at least one approved, current case / all in-scope requirements |
| Verified coverage | In-scope requirements with at least one required case and all required linked cases passing in every required environment / all in-scope requirements |
| Open defects | Distinct bugs excluding closed, duplicate and rejected. Include verified bugs awaiting closure. |
| Pending retest | Distinct bugs in ready_for_retest |
| Reopen rate | Distinct bugs reopened at least once / distinct bugs submitted for retest in the same report cohort |

Show **N/A** for zero denominators. Display counts with percentages. Example with 150 selected, 120 passed, 15 failed, 5 blocked, 0 skipped and 10 pending gives **93.3% progress** and **88.9% pass rate**. Neither figure alone establishes release readiness.

### Default release policy

1. Require an approved plan, a candidate build, at least one required case and at least one required environment. Freeze the required case and environment combinations. List missing combinations even when no run exists.
2. Require every scoped requirement to have current required coverage. Check frozen revisions against the candidate scope. Flag changed requirements for replanning.
3. Require a pass for every required combination in completed runs. Missing, blocked, skipped, failed and unfinished work prevents release.
4. Block on unresolved critical or blocker defects, including directly reported release bugs. List lower-severity open defects for explicit acknowledgement in the release decision.
5. When UAT is required, require the latest decision for the current candidate to be approved. Show the rejection reason when returned. Record who approved, when, the scope, build and evidence.
6. Recompute these rules under lock at approval and deployment. Save an immutable decision snapshot. Record actual deployment separately from approval. Keep released history intact when later defects arrive.

**Invalidation** — Increment the candidate revision when build, approved scope or required environments change. Clear current sign-off and require new runs. For a new attempt, relevant defect or evidence change on the same candidate, invalidate prior approval and UAT by comparing the current evidence snapshot with the signed snapshot. Preserve prior decisions. Require fresh review before release.

**Dashboard states** — Show No scope, Testing, Blocked, Awaiting UAT, Ready for approval, Approved or Released. Prefer actionable blockers over summary percentages. Phase 1 shows run progress only.

### Export package

Offer filtered CSV for results and bugs in phase 1. In phase 2, add a printable release summary and spreadsheet traceability matrix. Include project, build, environment, report time, filters, counts, unresolved risks and decisions. Link to authorized evidence. The current implementation uses spreadsheet-compatible UTF-8 CSV and the browser print dialog for PDF output.

## 8. Verification plan

Use Laravel feature tests with Sanctum and isolated fixtures following [UserPermissionsTest.php](backend/tests/Feature/UserPermissionsTest.php). Add Angular service and component tests plus a browser walkthrough of the example above.

| Test area | Required checks |
|---|---|
| Isolation | A nonmember receives 404. A member lacking a grant receives 403. Foreign suite, case, result, task and evidence IDs cannot be linked or read. Revocation blocks further access. |
| Grant management | Existing editor defaults remain unchanged. Invitations cannot grant rights the inviter lacks. Test owners, admins and restricted members. |
| Case history | Reject empty steps and duplicate positions. Editing revision 2 cannot alter revision 1 in a started run. |
| Execution | Double start creates one selection. Two concurrent retries produce one next attempt. Reject incomplete passes, missing reasons, stale writes and edits to finalized results. |
| Defect workflow | Replay bug creation, simulate task failure, test multiple linked failures, duplicate cycles, failed retest, verification on the wrong build and closure without evidence. |
| Existing behavior | Exercise board moves, task deletion, project status, account deletion, file cleanup and existing permissions. Ordinary tasks continue working. |
| Storage | Verify file limits, unauthorized downloads, rolled-back deletion, cleanup retry and evidence removal audit on local and cloud disks. |
| Analytics | Test zero cases, all blocked, repeated attempts, cancelled runs and the 150-case fixture. Compare chart totals to filtered lists and CSV. |
| Release | Missing environment, outdated coverage, open critical defect, skipped required test, rejection, changed build and simultaneous approval and failure must all prevent an invalid release. |
| Usability and scale | Complete the workflow by keyboard and on a narrow screen. Seed 1,000 cases and 10,000 attempts. Inspect query counts, pagination and export memory before rollout. |

Run the following checks from the repository root during implementation using an isolated test environment.

```bash
(cd backend && php artisan test)
(cd frontend && npm test -- --watch=false --browsers=ChromeHeadless)
(cd frontend && npm run build)
```

The backend test configuration uses in-memory SQLite. Repeat migration, foreign-key, concurrency and rollback scenarios on a disposable instance of the deployment database. Record the tested build, browser, database version and failures in the release report.

## 9. Rollout and recovery

- [ ] **Before development** — Confirm evidence limits and retention, who can approve UAT, acceptable open risks and whether testers should receive project-wide task edit rights. Use the proposed defaults for a pilot.
- [ ] **Prepare** — Add a server-side project allowlist for QA and a separate release feature switch. Keep both off initially. Back up the database and evidence store. Rehearse restoration on staging.
- [ ] **Migrate** — Apply tables in dependency order. Create runs before results, bugs before result links and plans before releases. Add phase 2 nullable links last. Verify existing project, task and membership counts.
- [ ] **Pilot** — Enable one internal project. Seed synthetic examples in staging only. Run the acceptance scenario and permission matrix. Verify project completion and QA readiness independently.
- [ ] **Observe** — Monitor failed uploads, cleanup backlog, duplicate requests, stale edits, query time, export failures and notification delivery. Assign the QA lead to review incorrect counts and the engineering owner to resolve operational failures.
- [ ] **Expand** — Enable additional projects after pilot sign-off. Publish a tester guide, developer retest instructions and a release manager checklist.
- [ ] **Recover** — If defects appear, disable affected writes and pause background jobs. Keep linked-task safeguards active. Preserve evidence and audit history. Roll back application changes only to a compatible version. Avoid dropping populated tables. Reconcile affected records and retest before re-enabling.

### Definition of done

**Phase 1** is complete when a project can run the example through verified closure, inspect every attempt, export matching totals and demonstrate access isolation without breaking existing task workflows.

**Phase 2** is complete when a release manager can trace every scoped requirement to a tested build, identify missing evidence, demonstrate that an invalid release is blocked and reproduce a prior approval from its saved snapshot.

**Phase 3** supports repeatable imports, regression queueing, attempt history, detection of inconsistent outcomes, duplicate suggestions and human-reviewed AI drafts. External runner deployment and live provider validation are operational steps.
