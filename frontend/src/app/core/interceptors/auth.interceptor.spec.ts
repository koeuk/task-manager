import { TestBed } from '@angular/core/testing';
import { HttpClient, provideHttpClient, withInterceptors } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { provideRouter } from '@angular/router';
import { environment } from '../../../environments/environment';
import { authInterceptor } from './auth.interceptor';

describe('API credential scope', () => {
  let client: HttpClient;
  let requests: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [provideRouter([]), provideHttpClient(withInterceptors([authInterceptor])), provideHttpClientTesting()]
    });
    client = TestBed.inject(HttpClient);
    requests = TestBed.inject(HttpTestingController);
    spyOn(Storage.prototype, 'getItem').and.returnValue('test-session');
  });

  afterEach(() => requests.verify());

  it('attaches the session to the configured API', () => {
    const url = environment.apiUrl + '/tasks';
    client.get(url).subscribe();
    const request = requests.expectOne(url);
    expect(request.request.headers.get('Authorization')).toBe('Bearer test-session');
    request.flush([]);
  });

  it('keeps credentials out of external and non-API requests', () => {
    for (const url of ['https://example.test/api/tasks', environment.apiUrl + '-assets/icon.svg']) {
      client.get(url).subscribe();
      const request = requests.expectOne(url);
      expect(request.request.headers.has('Authorization')).toBeFalse();
      request.flush({});
    }
  });
});
