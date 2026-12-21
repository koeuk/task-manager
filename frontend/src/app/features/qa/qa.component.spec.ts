import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { QaComponent } from './qa.component';

describe('QA workspace', () => {
  beforeEach(() =>
    TestBed.configureTestingModule({
      imports: [QaComponent],
      providers: [provideRouter([]), provideHttpClient(), provideHttpClientTesting()],
    }),
  );

  it('shows progress and keeps a zero pass rate distinct from an empty run', async () => {
    const fixture = TestBed.createComponent(QaComponent);
    fixture.detectChanges();
    const http = TestBed.inject(HttpTestingController);
    http
      .expectOne((req) => req.url.endsWith('/qa/dashboard'))
      .flush({
        name: 'Pilot',
        permissions: ['view_qa'],
        counts: { failed: 1 },
        total: 1,
        cases: 1,
        pass_rate: 0,
        progress: 100,
        open_bugs: 1,
        pending_retest: 0,
      });
    await fixture.whenStable();
    fixture.detectChanges();
    const metrics = fixture.nativeElement.querySelectorAll('.metrics strong');
    expect(metrics[1].textContent).toBe('100%');
    expect(metrics[2].textContent).toBe('0%');
    http.verify();
  });

  it('keeps selected cases unique and removes unchecked cases', () => {
    const qa = TestBed.createComponent(QaComponent).componentInstance;
    qa.select(2);
    qa.select(5);
    qa.select(2);
    expect([...qa.selected]).toEqual([5]);
  });
});
