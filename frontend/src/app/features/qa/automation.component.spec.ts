import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { AutomationComponent } from './automation.component';
import { QaService, Summary } from '../../core/services/qa.service';

describe('QA automation', () => {
  beforeEach(() =>
    TestBed.configureTestingModule({
      imports: [AutomationComponent],
      providers: [QaService, provideHttpClient(), provideHttpClientTesting()],
    }),
  );

  it('only exposes actions matching project grants', () => {
    const component = TestBed.createComponent(AutomationComponent).componentInstance;
    component.summary = { permissions: ['view_qa'] } as Summary;
    expect(component.panels).toEqual(['Results']);
    component.summary.permissions.push('manage_automation', 'manage_test_cases');
    expect(component.panels).toEqual(['Results', 'Connections', 'AI drafts']);
    component.summary.permissions.push('manage_test_runs', 'execute_tests');
    expect(component.panels).toContain('Import');
  });

  it('rejects malformed report JSON without uploading', async () => {
    const component = TestBed.createComponent(AutomationComponent).componentInstance;
    const write = spyOn(component.api, 'write');
    component.report = 'bad';
    component.upload();
    await Promise.resolve();
    expect(component.error).toContain('valid JSON');
    expect(write).not.toHaveBeenCalled();
  });
});
