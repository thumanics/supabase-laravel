import { HttpErrorResponse } from '@angular/common/http';
import { EmptyError, of, throwError } from 'rxjs';
import { Route } from '@angular/router';
import { appRoutes } from 'src/app/app.routes';
import { permissionGuard } from 'src/app/guards/permission.guard';
import { Authority } from 'src/static-data/authority.constants';
import { blockText } from './ops-detail-dialog.component';
import {
  OpsError,
  dayBoundary,
  formatDuration,
  runOps,
  shortClass,
  statusTone,
  toOpsError,
  toPage,
  toParams
} from './ops-http';
import { opsRoutes } from './ops.routes';
import { OPS_TABS } from './ops-shell.component';

describe('studio ops plumbing', () => {
  describe('toOpsError', () => {
    it('reads the code of packages/auth and of packages/cron', () => {
      const auth = toOpsError(
        new HttpErrorResponse({ status: 403, error: { message: 'Sign-ups are disabled.', code: 'signup_disabled' } })
      );
      expect(auth.code).toBe('signup_disabled');
      expect(auth.message).toBe('Sign-ups are disabled.');
      expect(auth.status).toBe(403);

      const cron = toOpsError(new HttpErrorResponse({ status: 403, error: { error: 'forbidden', message: 'No.' } }));
      expect(cron.code).toBe('forbidden');

      // The `auth.reauth` gate of packages/auth: a flag, no code.
      const reauth = toOpsError(
        new HttpErrorResponse({ status: 403, error: { message: 'No.', reauthentication_required: true } })
      );
      expect(reauth.code).toBe('reauthentication_required');
    });

    it('keeps the field messages of a validation failure', () => {
      const error = toOpsError(
        new HttpErrorResponse({ status: 422, error: { message: 'Invalid.', errors: { schedule: ['Bad expression.'] } } })
      );
      expect(error.code).toBe('validation_failed');
      expect(error.details).toEqual({ schedule: ['Bad expression.'] });
    });

    it('maps the bare statuses and what is not an HTTP error', () => {
      expect(toOpsError(new HttpErrorResponse({ status: 409, error: null })).code).toBe('conflict');
      expect(toOpsError(new HttpErrorResponse({ status: 403, error: 'nope' })).code).toBe('forbidden');
      expect(toOpsError(new HttpErrorResponse({ status: 0 })).code).toBe('network_error');
      expect(toOpsError(new HttpErrorResponse({ status: 500 })).code).toBe('http_error');
      expect(toOpsError(new EmptyError()).code).toBe('session_expired');
      expect(toOpsError('boom').code).toBe('unknown');

      const same = new OpsError('x', 1, 'y');
      expect(toOpsError(same)).toBe(same);
    });
  });

  it('runOps resolves to {data, error} and never rejects', async () => {
    expect(await runOps(of({ data: 2 }), (body) => body.data * 2)).toEqual({ data: 4, error: null });

    const failed = await runOps(throwError(() => new HttpErrorResponse({ status: 409 })));
    expect(failed.data).toBeNull();
    expect(failed.error?.status).toBe(409);
  });

  it('toParams leaves the empty filters out and writes booleans as 1 / 0', () => {
    const params = toParams({ status: 'failed', queue: '', type: null, from: undefined, page: 2, active: false });
    expect(params.keys().sort()).toEqual(['active', 'page', 'status']);
    expect(params.get('active')).toBe('0');
    expect(params.get('page')).toBe('2');
  });

  it('toPage reads the meta block of a Laravel resource collection', () => {
    expect(toPage({ data: [1, 2], meta: { total: 40, current_page: 3, per_page: 2 } })).toEqual({
      items: [1, 2],
      total: 40,
      page: 3,
      perPage: 2
    });
    expect(toPage({ data: [1] })).toEqual({ items: [1], total: 1, page: 1, perPage: 1 });
  });

  it('dayBoundary widens a picked day to its start or its end', () => {
    const day = new Date(2026, 10, 10, 15, 30);
    expect(new Date(dayBoundary(day) as string).getHours()).toBe(0);
    expect(new Date(dayBoundary(day, true) as string).getHours()).toBe(23);
    // A Moment-like value (the app's date adapter) goes through toDate().
    expect(dayBoundary({ toDate: () => day })).toBe(dayBoundary(day));
    expect(dayBoundary(null)).toBeNull();
    expect(dayBoundary('not a date')).toBeNull();
  });

  it('formats durations, class names, status tones and detail blocks', () => {
    expect(formatDuration(null)).toBe('—');
    expect(formatDuration(340)).toBe('340 ms');
    expect(formatDuration(1234)).toBe('1.2 s');
    expect(formatDuration(125_000)).toBe('2 min 5 s');
    expect(shortClass('App\\Jobs\\SendReport')).toBe('SendReport');
    expect(shortClass(null)).toBe('—');
    expect(statusTone('failed')).toContain('red');
    expect(statusTone('whatever')).toContain('gray');
    expect(blockText('plain')).toBe('plain');
    expect(blockText({ a: 1 })).toBe('{\n  "a": 1\n}');
  });
});

describe('studio ops routing', () => {
  const index = appRoutes.find((route) => route.path === 'index') as Route;
  const ops = (index.children ?? []).find((route) => route.path === 'studio/ops') as Route;

  it('is reserved to administrators', () => {
    expect(ops).toBeDefined();
    expect(ops.canActivate).toContain(permissionGuard);
    expect(ops.data?.['permissions'].only).toEqual([Authority.ADMIN]);
  });

  it('declares one lazy child per tab and opens on the auth settings', () => {
    const children = opsRoutes[0].children ?? [];
    const paths = children.map((route) => route.path);

    for (const tab of OPS_TABS) {
      expect(paths).toContain(tab.path);
    }
    expect(children.find((route) => route.path === '')?.redirectTo).toBe('auth-settings');
    expect(children.filter((route) => route.path !== '').every((route) => !!route.loadComponent)).toBeTrue();
  });
});
