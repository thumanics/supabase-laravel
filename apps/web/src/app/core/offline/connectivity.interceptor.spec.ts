import { HttpClient, provideHttpClient, withInterceptors } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { firstValueFrom } from 'rxjs';
import { environment } from 'src/environments/environment';
import { connectivityInterceptor } from './connectivity.interceptor';
import { ConnectivityService } from './connectivity.service';

describe('connectivityInterceptor', () => {
  let http: HttpClient;
  let controller: HttpTestingController;
  let connectivity: ConnectivityService;
  const api = `${environment.apiUrl}/ping`;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [provideHttpClient(withInterceptors([connectivityInterceptor])), provideHttpClientTesting()]
    });
    http = TestBed.inject(HttpClient);
    controller = TestBed.inject(HttpTestingController);
    connectivity = TestBed.inject(ConnectivityService);
  });

  afterEach(() => controller.verify());

  it('marks the server unreachable on a network failure (status 0) and rethrows the error', async () => {
    const result = firstValueFrom(http.get(api)).catch((error: { status: number }) => error.status);
    controller.expectOne(api).error(new ProgressEvent('error'));

    expect(await result).toBe(0);
    expect(connectivity.offline()).toBeTrue();
  });

  it('marks it reachable again on any answer, an error status included', async () => {
    connectivity.reportFailure();
    const result = firstValueFrom(http.get(api)).catch(() => 'failed');
    controller.expectOne(api).flush({}, { status: 403, statusText: 'Forbidden' });

    expect(await result).toBe('failed');
    expect(connectivity.online()).toBeTrue();
  });

  it('marks it reachable on a success', async () => {
    connectivity.reportFailure();
    const result = firstValueFrom(http.get(api));
    controller.expectOne(api).flush({ ok: true });
    await result;
    expect(connectivity.online()).toBeTrue();
  });

  it('ignores the failures of other origins (fonts, CDNs)', async () => {
    const other = 'https://cdn.example.test/lib.js';
    const result = firstValueFrom(http.get(other)).catch(() => 'failed');
    controller.expectOne(other).error(new ProgressEvent('error'));
    await result;
    expect(connectivity.online()).toBeTrue();
  });
});
