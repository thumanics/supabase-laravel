import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { OPS_API_URL } from '../studio/ops/ops-http';
import { OAuthService } from './oauth.service';

describe('OAuthService', () => {
  it('asks the consent context with the request, posts the decision and manages the applications', async () => {
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting(), { provide: OPS_API_URL, useValue: 'http://api.test/api' }]
    });
    const http = TestBed.inject(HttpTestingController);
    const service = TestBed.inject(OAuthService);

    const context = service.context({ client_id: 'c1', scope: 'mcp' });
    const request = http.expectOne((req) => req.url === 'http://api.test/api/oauth/authorization');
    expect(request.request.params.get('client_id')).toBe('c1');
    request.flush({ data: { client: { id: 'c1', name: 'A', dynamic: false, confidential: false }, scopes: ['mcp'], redirect_host: 'a.test' } });
    expect((await context).data?.client.name).toBe('A');

    const decision = service.decide({ client_id: 'c1' }, 'allow');
    const post = http.expectOne({ method: 'POST', url: 'http://api.test/api/oauth/authorize/decision' });
    expect(post.request.body).toEqual({ client_id: 'c1', decision: 'allow' });
    post.flush({ data: { redirect: 'https://a.test/cb?code=1' } });
    expect((await decision).data).toBe('https://a.test/cb?code=1');

    const apps = service.applications();
    http.expectOne({ method: 'GET', url: 'http://api.test/api/oauth/applications' }).flush({ data: [] });
    expect((await apps).data).toEqual([]);

    const revoked = service.revokeApplication('c1');
    http.expectOne({ method: 'DELETE', url: 'http://api.test/api/oauth/applications/c1' }).flush({ data: { revoked: 2 } });
    expect((await revoked).data?.revoked).toBe(2);
    http.verify();
  });
});
