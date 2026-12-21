import { Summary } from '../../core/services/qa.service';
import { Coverage, Detail } from './planning.models';

export function matrixCsv(rows: Coverage[]): string {
  const cells: (string | number)[][] = [
    [
      'Requirement',
      'Revision',
      'Title',
      'Coverage',
      'Case',
      'Title',
      'Link',
      'Latest result',
      'Outcome',
      'Open bugs',
    ],
  ];
  for (const r of rows) {
    const base = ['REQ-' + r.id, r.revision, r.title, r.covered ? 'Covered' : 'Missing'];
    if (!r.cases.length) cells.push([...base, '', '', '', '', '', '']);
    for (const c of r.cases)
      cells.push([
        ...base,
        'TC-' + c.id,
        c.title,
        c.current ? 'Current' : 'Stale',
        c.result_id ?? '',
        c.outcome,
        c.bug_ids.join(', '),
      ]);
  }
  return csv(cells);
}
function csv(cells: (string | number)[][]) {
  return (
    '\ufeff' +
    cells
      .map((row) =>
        row
          .map((value) => {
            const text = String(value);
            return '"' + (/^\s*[=+@-]/.test(text) ? "'" : '') + text.replaceAll('"', '""') + '"';
          })
          .join(','),
      )
      .join('\r\n')
  );
}
export function exportMatrix(rows: Coverage[]) {
  saveCsv(matrixCsv(rows), 'requirement-coverage.csv');
}

export function releaseCsv(summary: Summary, { report }: Detail) {
  const rows: (string | number)[][] = [
    [
      'Project',
      'Version',
      'Build',
      'Candidate',
      'Exported UTC',
      'Requirement',
      'Acceptance criteria',
      'Case',
      'Environment',
      'Required',
      'Run',
      'Result',
      'Outcome',
      'Verified',
      'Defects',
    ],
  ];
  const at = new Date().toISOString();
  const base = [summary.name, report.version, report.build, report.candidate_revision, at];
  for (const req of report.coverage) {
    const matches = report.matrix.filter((m) => req.case_ids.includes(m.case_id));
    const columns = [...base, 'REQ-' + req.id, req.criteria];
    if (!matches.length) rows.push([...columns, '', '', '', '', '', 'Uncovered', 'No', '']);
    for (const m of matches) {
      const bugs = report.bugs
        .filter((b) => b.results.some((result) => result.test_case_id === m.case_id))
        .map((b) => 'BUG-' + b.id);
      rows.push([
        ...columns,
        'TC-' + m.case_id,
        m.environment,
        m.required ? 'Yes' : 'No',
        m.run_id ?? '',
        m.result_id ?? '',
        m.outcome,
        req.verified ? 'Yes' : 'No',
        bugs.join(', '),
      ]);
    }
  }
  return csv(rows);
}
export function exportRelease(summary: Summary, detail: Detail) {
  saveCsv(releaseCsv(summary, detail), 'release-traceability.csv');
}
function saveCsv(text: string, name: string) {
  const a = document.createElement('a');
  a.href = URL.createObjectURL(new Blob([text], { type: 'text/csv;charset=utf-8' }));
  a.download = name;
  a.click();
  setTimeout(() => URL.revokeObjectURL(a.href), 1000);
}

export function printReport(
  summary: Summary,
  { release: r, report }: Detail,
  prior?: NonNullable<Detail['release']['decision_history']>[number],
) {
  const win = window.open('', '_blank');
  if (!win) {
    window.alert('Allow pop-ups to print the release summary.');
    return;
  }
  win.opener = null;
  const doc = win.document;
  doc.title = summary.name + ' · ' + report.version;
  function add(tag: string, text: string) {
    const el = doc.createElement(tag);
    el.textContent = text;
    doc.body.append(el);
  }
  const person = (id: number) => summary.people.find((p) => p.id === id)?.name ?? 'Member #' + id;
  add(
    'style',
    'body{font:14px/1.5 sans-serif;margin:32px;color:#142b43}h2{break-after:avoid;border-bottom:1px solid #bbb}p{break-inside:avoid;white-space:pre-line}',
  );
  add('h1', doc.title);
  add(
    'p',
    report.plan_name +
      ' · ' +
      report.build +
      ' · Candidate ' +
      report.candidate_revision +
      ' · ' +
      (prior ? 'Approval snapshot' : r.status) +
      ' · ' +
      new Date().toISOString(),
  );
  add('h2', 'Release checks');
  add('p', report.blockers.join('\n') || 'All required checks passed.');
  add('p', 'UAT ' + (report.uat_required ? report.uat : 'waived') + ' · ' + report.risks.length + ' open risks');
  for (const b of report.bugs) {
    add(
      'p',
      'BUG-' +
        b.id +
        ' · ' +
        b.title +
        ' · ' +
        b.severity +
        ' · ' +
        b.status +
        ' · Found on ' +
        b.affected_build +
        (b.fixed_build ? ' · Fixed on ' + b.fixed_build : ''),
    );
    for (const link of b.results)
      add('p', 'TC-' + link.test_case_id + ' · Result #' + link.id + ' · ' + link.outcome);
  }
  add('h2', 'Requirements');
  for (const req of report.coverage)
    add(
      'p',
      'REQ-' +
        req.id +
        ' · ' +
        req.title +
        ' · ' +
        (req.verified ? 'Verified' : 'Pending') +
        ' · Cases ' +
        req.case_ids.join(', ') +
        '\n' +
        req.criteria,
    );
  add(
    'h2',
    'Test evidence · ' +
      report.matrix.filter((row) => row.passed).length +
      ' / ' +
      report.matrix.length +
      ' passed in completed runs',
  );
  for (const row of report.matrix)
    add(
      'p',
      row.environment +
        ' · TC-' +
        row.case_id +
        ' v' +
        row.revision +
        ' · ' +
        row.title +
        ' · ' +
        row.outcome +
        ' · Result ' +
        (row.result_id ?? '—') +
        ' · ' +
        (row.run_status ?? '—'),
    );
  add('h2', 'Decision history');
  for (const decision of r.decisions.filter((item) => !prior || item.id === report.uat_id))
    add(
      'p',
      decision.decided_at +
        ' · ' +
        person(decision.decided_by) +
        ' · ' +
        decision.build +
        ' · ' +
        decision.decision +
        ' · ' +
        (decision.comment ?? ''),
    );
  for (const sign of prior ? [prior] : (r.decision_history ?? []))
    add(
      'p',
      sign.at +
        ' · ' +
        person(sign.by) +
        ' approved ' +
        sign.report.build +
        ' · Risks accepted ' +
        (sign.acknowledged.join(', ') || 'None'),
    );
  if (!prior && r.released_at) add('p', 'Deployment recorded ' + r.released_at);
  if (!prior && r.cancellation_reason) add('p', r.cancellation_reason);
  win.print();
}
