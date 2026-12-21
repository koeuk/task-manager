import { matrixCsv } from './report-export';

describe('QA traceability export', () => {
  it('keeps uncovered rows and quotes spreadsheet formulas and delimiters', () => {
    const csv = matrixCsv([{ id: 9, title: '=1+2, "sensitive"', revision: 1, covered: false, cases: [] }]);
    expect(csv).toContain('REQ-9');
    expect(csv).toContain('Missing');
    expect(csv).toContain(`"'=1+2, ""sensitive"""`);
  });
  it('retains stale links and unresolved defects', () => {
    const csv = matrixCsv([
      {
        id: 2,
        title: 'Search',
        revision: 3,
        covered: false,
        cases: [
          {
            id: 12,
            title: 'Find item',
            revision: 2,
            current: false,
            result_id: 8,
            outcome: 'failed',
            bug_ids: [7, 8],
          },
        ],
      },
    ]);
    expect(csv).toContain('Stale');
    expect(csv).toContain('TC-12');
    expect(csv).toContain('"7, 8"');
  });
});
