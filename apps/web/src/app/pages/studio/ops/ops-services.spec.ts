import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { AUTH_URL } from 'src/app/core/auth-client';
import { DATA_API_URL } from 'src/app/core/data-client';
import { AuthSettingsService, AuthSettingsValues } from './auth-settings/auth-settings.service';
import { CronService, formatInTimezone, looksLikeCronExpression } from './cron/cron.service';
import { JobsService, horizonUrl } from './jobs/jobs.service';
import { LogsService, activityEntry, deliveryEntry, runEntry } from './logs/logs.service';
import { OPS_API_URL } from './ops-http';
import { WebhookDelivery, WebhooksService } from './webhooks/webhooks.service';

const API = 'http://api.test/api';
const AUTH = 'http://api.test/auth/v1';
const REST = 'http://api.test/rest/v1';

const SETTINGS: AuthSettingsValues = {
  signup_enabled: true,
  password_min_length: 12,
  mfa_required_for_admins: false,
  passkeys_enabled: false,
  sms_enabled: false,
  sso_enabled: false,
  captcha_enabled: false,
  captcha_provider: 'pow',
  session_idle_minutes: 120,
  session_max_minutes: null,
  jwt_ttl_seconds: 3600,
  refresh_ttl_minutes: 43200,
  external_providers: []
};

const DELIVERY: WebhookDelivery = {
  id: 7,
  webhook_id: 3,
  event_id: 'evt-1',
  attempt: 1,
  manual: false,
  type: 'INSERT',
  table: 'notes',
  status: 'failed',
  response_status: 500,
  error: 'HTTP 500',
  duration_ms: 42,
  scheduled_at: '2026-11-10T10:00:00.000Z',
  completed_at: '2026-11-10T10:00:01.000Z',
  created_at: '2026-11-10T10:00:00.000Z'
};

describe('studio ops services', () => {
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: OPS_API_URL, useValue: API },
        { provide: AUTH_URL, useValue: AUTH },
        { provide: DATA_API_URL, useValue: REST }
      ]
    });
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  describe('AuthSettingsService', () => {
    it('loads the effective values and their meta', async () => {
      const pending = TestBed.inject(AuthSettingsService).load();
      const meta = {
        defaults: SETTINGS,
        overridden: ['jwt_ttl_seconds'],
        available_providers: ['github'],
        providers: [
          { name: 'github', configured: true, enabled: false, env: ['GITHUB_CLIENT_ID', 'GITHUB_CLIENT_SECRET', 'GITHUB_REDIRECT_URI'] },
          { name: 'google', configured: false, enabled: false, env: ['GOOGLE_CLIENT_ID', 'GOOGLE_CLIENT_SECRET', 'GOOGLE_REDIRECT_URI'] }
        ],
        socialite_installed: false
      };
      http.expectOne({ method: 'GET', url: `${AUTH}/admin/settings` }).flush({ data: SETTINGS, meta });

      const { data, error } = await pending;
      expect(error).toBeNull();
      expect(data?.values.password_min_length).toBe(12);
      expect(data?.meta.overridden).toEqual(['jwt_ttl_seconds']);
    });

    it('sends a partial update and returns the validation messages as a value', async () => {
      const pending = TestBed.inject(AuthSettingsService).update({ password_min_length: 4 });
      const request = http.expectOne({ method: 'PUT', url: `${AUTH}/admin/settings` });
      expect(request.request.body).toEqual({ password_min_length: 4 });
      request.flush(
        { message: 'Invalid.', errors: { password_min_length: ['Must be at least 8.'] } },
        { status: 422, statusText: 'Unprocessable' }
      );

      const { data, error } = await pending;
      expect(data).toBeNull();
      expect(error?.code).toBe('validation_failed');
      expect(error?.details?.['password_min_length']).toEqual(['Must be at least 8.']);
    });
  });

  describe('JobsService', () => {
    it('lists with the filters that are set and reads the page', async () => {
      const pending = TestBed.inject(JobsService).list({ status: 'failed', queue: 'high', type: '', page: 2, per_page: 10 });
      const request = http.expectOne((req) => req.url === `${API}/admin/jobs`);
      expect(request.request.params.keys().sort()).toEqual(['page', 'per_page', 'queue', 'status']);
      expect(request.request.params.get('status')).toBe('failed');
      request.flush({ data: [{ id: 1 }], meta: { total: 11, current_page: 2, per_page: 10 } });

      expect((await pending).data).toEqual(jasmine.objectContaining({ total: 11, page: 2, perPage: 10 }));
    });

    it('retries a failed job and reports the 409 of a job that cannot be retried', async () => {
      const service = TestBed.inject(JobsService);

      const retried = service.retry(5);
      http.expectOne({ method: 'POST', url: `${API}/admin/jobs/5/retry` }).flush({ data: { id: 5, status: 'failed' } });
      expect((await retried).data?.id).toBe(5);

      const refused = service.retry(6);
      http
        .expectOne({ method: 'POST', url: `${API}/admin/jobs/6/retry` })
        .flush({ message: 'Only a failed job can be retried.' }, { status: 409, statusText: 'Conflict' });
      expect((await refused).error?.status).toBe(409);
    });

    it('points to the Horizon dashboard of the API host', () => {
      expect(TestBed.inject(JobsService).horizonUrl).toBe('http://api.test/horizon');
      expect(horizonUrl('https://example.com/api/')).toBe('https://example.com/horizon');
    });
  });

  describe('CronService', () => {
    it('covers the CRUD, run now, runs and the allow list', async () => {
      const service = TestBed.inject(CronService);
      const input = { name: 'prune', schedule: '0 3 * * *', type: 'command' as const, target: 'cron:prune' };

      const created = service.create(input);
      const post = http.expectOne({ method: 'POST', url: `${API}/cron/jobs` });
      expect(post.request.body).toEqual(input);
      post.flush({ data: { id: 1, ...input } }, { status: 201, statusText: 'Created' });
      expect((await created).data?.id).toBe(1);

      const updated = service.update(1, { active: false });
      const put = http.expectOne({ method: 'PUT', url: `${API}/cron/jobs/1` });
      expect(put.request.body).toEqual({ active: false });
      put.flush({ data: { id: 1, active: false } });
      expect((await updated).data?.active).toBeFalse();

      const ran = service.runNow(1);
      http.expectOne({ method: 'POST', url: `${API}/cron/jobs/1/run` }).flush({ data: { id: 1 } }, { status: 202, statusText: 'Accepted' });
      expect((await ran).error).toBeNull();

      const runs = service.runs(1, { status: 'failed', per_page: 10 });
      const list = http.expectOne((req) => req.url === `${API}/cron/jobs/1/runs`);
      expect(list.request.params.get('status')).toBe('failed');
      list.flush({ data: [{ id: 9, status: 'failed' }], meta: { total: 1, current_page: 1, per_page: 10 } });
      expect((await runs).data?.items.length).toBe(1);

      const allow = service.allowList();
      http.expectOne({ method: 'GET', url: `${API}/cron/allow-list` }).flush({ commands: ['cron:prune'], jobs: [] });
      expect((await allow).data?.commands).toEqual(['cron:prune']);

      const removed = service.remove(1);
      http.expectOne({ method: 'DELETE', url: `${API}/cron/jobs/1` }).flush({ message: 'Scheduled job deleted' });
      expect((await removed).data).toBeTrue();
    });

    it('asks the API for the next runs of an expression', async () => {
      const service = TestBed.inject(CronService);

      const pending = service.preview(' 30 2 * * * ', 'Europe/Paris', 3);
      const request = http.expectOne({ method: 'POST', url: `${API}/cron/preview` });
      expect(request.request.body).toEqual({ schedule: '30 2 * * *', count: 3, timezone: 'Europe/Paris' });
      request.flush({ data: { schedule: '30 2 * * *', timezone: 'Europe/Paris', next_runs: ['2026-11-11T01:30:00+00:00'] } });
      expect((await pending).data?.next_runs).toEqual(['2026-11-11T01:30:00+00:00']);

      const refused = service.preview('61 * * * *');
      const bad = http.expectOne({ method: 'POST', url: `${API}/cron/preview` });
      expect(bad.request.body).toEqual({ schedule: '61 * * * *', count: 5 });
      bad.flush({ message: 'Invalid.', errors: { schedule: ['Invalid cron expression.'] } }, { status: 422, statusText: 'x' });
      expect((await refused).error?.details?.['schedule']).toEqual(['Invalid cron expression.']);
    });

    it('checks the shape of an expression on the client', () => {
      expect(looksLikeCronExpression('*/5 * * * *')).toBeTrue();
      expect(looksLikeCronExpression('@daily')).toBeTrue();
      expect(looksLikeCronExpression('* * * *')).toBeFalse();
      expect(looksLikeCronExpression('every day')).toBeFalse();
      expect(looksLikeCronExpression('')).toBeFalse();
    });

    it('writes a run in the timezone of the job', () => {
      expect(formatInTimezone('2026-11-11T01:30:00+00:00', 'Europe/Paris', 'en')).toContain('02:30');
      expect(formatInTimezone('2026-11-11T01:30:00+00:00', 'UTC', 'en')).toContain('01:30');
      expect(formatInTimezone('2026-11-11T01:30:00+00:00', 'Mars/Olympus', 'en')).toContain('2026');
      expect(formatInTimezone('garbage', 'UTC')).toBe('garbage');
    });
  });

  describe('WebhooksService', () => {
    it('creates a webhook and hands the secret of the answer over', async () => {
      const input = { name: 'CRM', table: 'notes', events: ['insert' as const], url: 'https://hooks.example.com/x' };
      const pending = TestBed.inject(WebhooksService).create(input);
      const request = http.expectOne({ method: 'POST', url: `${API}/webhooks` });
      expect(request.request.body).toEqual(input);
      request.flush({ data: { id: 3, ...input, enabled: true, secret: 's'.repeat(64) } }, { status: 201, statusText: 'Created' });

      expect((await pending).data?.secret?.length).toBe(64);
    });

    it('lists webhooks, tables and deliveries; replays and tests', async () => {
      const service = TestBed.inject(WebhooksService);

      const list = service.list();
      http.expectOne({ method: 'GET', url: `${API}/webhooks` }).flush({ data: [{ id: 3, name: 'CRM' }] });
      expect((await list).data?.length).toBe(1);

      const tables = service.tables();
      http.expectOne({ method: 'GET', url: `${API}/webhooks/tables` }).flush({ data: [{ table: 'notes', events: ['insert'] }] });
      expect((await tables).data?.[0].table).toBe('notes');

      const deliveries = service.deliveries(3, { status: 'failed', from: '2026-11-01T00:00:00.000Z' });
      const request = http.expectOne((req) => req.url === `${API}/webhooks/3/deliveries`);
      expect(request.request.params.get('status')).toBe('failed');
      expect(request.request.params.get('from')).toBe('2026-11-01T00:00:00.000Z');
      request.flush({ data: [DELIVERY], meta: { total: 1, current_page: 1, per_page: 50 } });
      expect((await deliveries).data?.items[0].response_status).toBe(500);

      const detail = service.delivery(3, 7);
      http.expectOne({ method: 'GET', url: `${API}/webhooks/3/deliveries/7` }).flush({ data: { ...DELIVERY, payload: { type: 'INSERT' } } });
      expect((await detail).data?.payload).toEqual({ type: 'INSERT' });

      const replay = service.replay(3, 7);
      http
        .expectOne({ method: 'POST', url: `${API}/webhooks/3/deliveries/7/replay` })
        .flush({ data: { ...DELIVERY, id: 8, manual: true, status: 'succeeded' } }, { status: 202, statusText: 'Accepted' });
      expect((await replay).data?.manual).toBeTrue();

      const test = service.test(3);
      http.expectOne({ method: 'POST', url: `${API}/webhooks/3/test` }).flush({ data: { ...DELIVERY, id: 9, manual: true } }, { status: 202, statusText: 'Accepted' });
      expect((await test).data?.id).toBe(9);

      const update = service.update(3, { enabled: false });
      http.expectOne({ method: 'PUT', url: `${API}/webhooks/3` }).flush({ data: { id: 3, enabled: false } });
      expect((await update).data?.enabled).toBeFalse();

      const removed = service.remove(3);
      http.expectOne({ method: 'DELETE', url: `${API}/webhooks/3` }).flush(null, { status: 204, statusText: 'No Content' });
      expect((await removed).data).toBeTrue();
    });
  });

  describe('LogsService', () => {
    it('reads the activity journal with its filters', async () => {
      const pending = TestBed.inject(LogsService).list({
        source: 'activity',
        userId: 4,
        status: 'login',
        from: '2026-11-01T00:00:00.000Z',
        page: 2,
        perPage: 10
      });
      const request = http.expectOne((req) => req.url === `${API}/activity-logs`);
      const params = request.request.params;
      expect(params.get('causer_id')).toBe('4');
      expect(params.get('event')).toBe('login');
      expect(params.get('per_page')).toBe('10');
      expect(params.get('date_debut')).toBe('2026-11-01T00:00:00.000Z');
      // The API needs both bounds: the missing one is filled in.
      expect(params.get('date_fin')).toBeTruthy();
      request.flush({
        data: [{ id: 1, description: 'logged in', event: 'login', causer_type: 'Ada', created_at: '2026-11-10 10:00:00' }],
        pagination: { total: 31, per_page: 10, current_page: 2 }
      });

      const { data } = await pending;
      expect(data?.total).toBe(31);
      expect(data?.items[0]).toEqual(jasmine.objectContaining({ source: 'activity', title: 'logged in', status: 'login', actor: 'Ada' }));
    });

    it('reads the deliveries of a webhook and the runs of a job as journal lines', async () => {
      const service = TestBed.inject(LogsService);

      const deliveries = service.list({ source: 'webhook', parentId: 3, status: 'failed' });
      http
        .expectOne((req) => req.url === `${API}/webhooks/3/deliveries` && req.params.get('status') === 'failed')
        .flush({ data: [DELIVERY], meta: { total: 1, current_page: 1, per_page: 25 } });
      expect((await deliveries).data?.items[0]).toEqual(
        jasmine.objectContaining({ source: 'webhook', title: 'INSERT notes → HTTP 500', status: 'failed', durationMs: 42 })
      );

      const runs = service.list({ source: 'cron', parentId: 2 });
      http.expectOne((req) => req.url === `${API}/cron/jobs/2/runs`).flush({
        data: [{ id: 5, cron_job_id: 2, status: 'succeeded', trigger: 'manual', started_at: '2026-11-10T03:00:00+00:00', duration_ms: 12, error: null }],
        meta: { total: 1, current_page: 1, per_page: 25 }
      });
      expect((await runs).data?.items[0]).toEqual(jasmine.objectContaining({ source: 'cron', title: 'manual', status: 'succeeded' }));
    });

    it('asks nothing while no webhook or job is chosen', async () => {
      const { data, error } = await TestBed.inject(LogsService).list({ source: 'webhook', parentId: null });
      expect(error).toBeNull();
      expect(data?.items).toEqual([]);
    });

    it('lists the accounts of the user filter through the data client', async () => {
      const pending = TestBed.inject(LogsService).users();
      const request = http.expectOne((req) => req.url.startsWith(`${REST}/users`));
      expect(request.request.urlWithParams).toContain('select=id');
      request.flush([{ id: 4, first_name: 'Ada', last_name: 'Lovelace', email: 'ada@example.test' }]);

      expect((await pending).data).toEqual([{ id: 4, name: 'Ada Lovelace', email: 'ada@example.test' }]);
    });

    it('maps each source to one line shape', () => {
      expect(activityEntry({ id: 1, description: 'd', event: null, causer_type: null, created_at: 'x' } as never).status).toBeNull();
      expect(deliveryEntry({ ...DELIVERY, response_status: null }).title).toBe('INSERT notes');
      expect(runEntry({ id: 1, trigger: 'schedule', error: 'boom', status: 'failed', started_at: 'x', duration_ms: null } as never).title).toBe('boom');
    });
  });
});
