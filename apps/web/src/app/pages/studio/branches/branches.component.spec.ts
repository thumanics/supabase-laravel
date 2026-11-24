import { HttpClient, provideHttpClient, withInterceptors } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MatDialog, MatDialogRef } from '@angular/material/dialog';
import { MatSnackBar } from '@angular/material/snack-bar';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { Router } from '@angular/router';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { of } from 'rxjs';
import { STUDIO_BRANCH_STORAGE_KEY, StudioBranchService } from 'src/app/core/branches/studio-branch.service';
import { STUDIO_BRANCH_HEADER, followsStudioBranch, studioBranchInterceptor } from 'src/app/interceptors/studio-branch.interceptor';
import { environment } from 'src/environments/environment';
import { providePageToolbarTesting } from '../../../shared/page-toolbar/page-toolbar.testing';
import { OPS_API_URL } from '../ops/ops-http';
import { BranchSwitcherComponent } from './branch-switcher.component';
import { BranchesComponent } from './branches.component';
import { Branch, BranchDiff, BranchesMeta, BranchesService, branchTone, changeLabel } from './branches.service';

const API = 'http://api.test/api';
const URL = `${API}/studio/branches`;

const branch = (overrides: Partial<Branch> = {}): Branch => ({
  name: 'feature-a',
  status: 'ready',
  with_data: false,
  strategy: 'dump',
  created_by: 'admin@example.test',
  error: null,
  expired: false,
  expires_at: '2026-12-01T10:00:00Z',
  merged_at: null,
  created_at: '2026-11-24T10:00:00Z',
  ...overrides
});

const meta = (overrides: Partial<BranchesMeta> = {}): BranchesMeta => ({
  missing: [],
  max: 5,
  ttl_hours: 168,
  mergeable: true,
  writable: true,
  ...overrides
});

const FINGERPRINT = 'a'.repeat(64);

const diff = (overrides: Partial<BranchDiff> = {}): BranchDiff => ({
  branch: branch(),
  changes: [
    {
      kind: 'table',
      action: 'add',
      table: 'notes',
      name: 'notes',
      destructive: false,
      code: false,
      security: false,
      statements: ['create table public."notes" ("id" bigint)']
    },
    {
      kind: 'column',
      action: 'drop',
      table: 'users',
      name: 'legacy',
      destructive: true,
      code: false,
      security: false,
      statements: ['alter table public."users" drop column "legacy"']
    }
  ],
  migration: 'create table public."notes" ("id" bigint);\nalter table public."users" drop column "legacy";\n',
  fingerprint: FINGERPRINT,
  destructive: 1,
  code: 0,
  security: 0,
  source_changed: true,
  ...overrides
});

const flush = async (fixture: ComponentFixture<unknown>): Promise<void> => {
  await new Promise((resolve) => setTimeout(resolve));
  await fixture.whenStable();
  fixture.detectChanges();
};

describe('Studio branches', () => {
  let http: HttpTestingController;
  let snackbar: jasmine.SpyObj<MatSnackBar>;

  beforeEach(() => {
    sessionStorage.removeItem(STUDIO_BRANCH_STORAGE_KEY);
    snackbar = jasmine.createSpyObj<MatSnackBar>('MatSnackBar', ['open']);

    TestBed.configureTestingModule({
      imports: [BranchesComponent, BranchSwitcherComponent],
      providers: [
        ...providePageToolbarTesting(),
        provideHttpClient(withInterceptors([studioBranchInterceptor])),
        provideHttpClientTesting(),
        provideNoopAnimations(),
        importProvidersFrom(TranslateModule.forRoot()),
        { provide: OPS_API_URL, useValue: API },
        { provide: MatSnackBar, useValue: snackbar }
      ]
    });
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => {
    http.verify();
    sessionStorage.removeItem(STUDIO_BRANCH_STORAGE_KEY);
  });

  const element = (fixture: ComponentFixture<unknown>, testId: string): HTMLElement | null =>
    (fixture.nativeElement as HTMLElement).querySelector(`[data-testid="${testId}"]`);

  const open = async (branches: Branch[] = [branch()], info: BranchesMeta = meta()): Promise<ComponentFixture<BranchesComponent>> => {
    const fixture = TestBed.createComponent(BranchesComponent);
    fixture.detectChanges();
    http.expectOne(URL).flush({ data: branches, meta: info });
    await flush(fixture);
    return fixture;
  };

  describe('helpers', () => {
    it('gives a tone to a status and a label to a change', () => {
      expect(branchTone(branch())).toBe('sp-pill--ok');
      expect(branchTone(branch({ expired: true }))).toBe('sp-pill--danger');
      expect(branchTone(branch({ status: 'failed' }))).toBe('sp-pill--danger');
      expect(branchTone(branch({ status: 'creating' }))).toBe('sp-pill--warn');
      expect(changeLabel({ table: 'users', name: 'legacy' })).toBe('users.legacy');
      expect(changeLabel({ table: 'notes', name: 'notes' })).toBe('notes');
      expect(changeLabel({ table: null, name: 'public.hello()' })).toBe('public.hello()');
    });
  });

  describe('StudioBranchService and the X-Branch interceptor', () => {
    it('remembers a valid branch for the tab and refuses anything else', () => {
      const service = TestBed.inject(StudioBranchService);
      expect(service.current()).toBeNull();

      service.select('feature-a');
      expect(service.current()).toBe('feature-a');
      expect(sessionStorage.getItem(STUDIO_BRANCH_STORAGE_KEY)).toBe('feature-a');

      service.select('Not A Name');
      expect(service.current()).toBeNull();
      expect(sessionStorage.getItem(STUDIO_BRANCH_STORAGE_KEY)).toBeNull();
    });

    it('sends the header to the SQL editor, the schema designer and the row policies only', () => {
      const base = environment.apiUrl.replace(/\/+$/, '');
      expect(followsStudioBranch(`${base}/studio/sql`)).toBeTrue();
      expect(followsStudioBranch(`${base}/studio/schema/tables/notes/columns`)).toBeTrue();
      expect(followsStudioBranch(`${base}/studio/policies?table=a`)).toBeTrue();
      expect(followsStudioBranch(`${base}/studio/branches`)).toBeFalse();
      expect(followsStudioBranch(`${base}/studio/sqlx`)).toBeFalse();
      expect(followsStudioBranch(`${base}/users`)).toBeFalse();
      expect(followsStudioBranch('https://elsewhere.test/api/studio/sql')).toBeFalse();
      expect(followsStudioBranch(`${base.replace(/\/api$/, '')}/rest/v1/notes`)).toBeFalse();

      const client = TestBed.inject(HttpClient);
      const service = TestBed.inject(StudioBranchService);

      client.post(`${base}/studio/sql`, {}).subscribe();
      expect(http.expectOne(`${base}/studio/sql`).request.headers.has(STUDIO_BRANCH_HEADER)).toBeFalse();

      service.select('feature-a');
      client.post(`${base}/studio/sql`, {}).subscribe();
      const sql = http.expectOne(`${base}/studio/sql`);
      expect(sql.request.headers.get(STUDIO_BRANCH_HEADER)).toBe('feature-a');
      sql.flush({});

      client.get(`${base}/users`).subscribe();
      expect(http.expectOne(`${base}/users`).request.headers.has(STUDIO_BRANCH_HEADER)).toBeFalse();
    });

    it('goes back to the main database when the API no longer knows the branch', () => {
      const base = environment.apiUrl.replace(/\/+$/, '');
      const service = TestBed.inject(StudioBranchService);
      service.select('feature-a');

      TestBed.inject(HttpClient).get(`${base}/studio/schema`).subscribe({ error: () => undefined });
      http.expectOne(`${base}/studio/schema`).flush({ code: 'branch_not_found' }, { status: 404, statusText: 'Not Found' });

      expect(service.current()).toBeNull();
    });
  });

  describe('BranchesService', () => {
    it('creates, compares, merges and deletes through the API', async () => {
      const service = TestBed.inject(BranchesService);

      const created = service.create('feature-a', true);
      const post = http.expectOne(URL);
      expect(post.request.method).toBe('POST');
      expect(post.request.body).toEqual({ name: 'feature-a', with_data: true });
      post.flush({ data: branch({ with_data: true }) });
      expect((await created).data?.with_data).toBeTrue();

      const compared = service.diff('feature-a');
      http.expectOne(`${URL}/feature-a/diff`).flush({ data: diff() });
      expect((await compared).data?.destructive).toBe(1);

      const options = {
        confirm: 'feature-a',
        expected: FINGERPRINT,
        accept_source_changes: true,
        allow_destructive: false,
        allow_code: false,
        allow_security_changes: false
      };
      const merged = service.merge('feature-a', options);
      const merge = http.expectOne(`${URL}/feature-a/merge`);
      expect(merge.request.body).toEqual(options);
      merge.flush({ code: 'destructive_changes', message: 'needs a confirmation' }, { status: 409, statusText: 'Conflict' });
      expect((await merged).error?.code).toBe('destructive_changes');

      const removed = service.remove('feature-a');
      const request = http.expectOne(`${URL}/feature-a`);
      expect(request.request.method).toBe('DELETE');
      request.flush(null, { status: 204, statusText: 'No Content' });
      expect((await removed).error).toBeNull();
    });

    it('asks for the password once when the API wants a recent authentication, then retries', async () => {
      const dialog = TestBed.inject(MatDialog);
      spyOn(dialog, 'open').and.returnValue({ afterClosed: () => of(true) } as unknown as MatDialogRef<unknown>);

      const created = TestBed.inject(BranchesService).create('feature-a', false);
      http.expectOne(URL).flush({ reauthentication_required: true, message: 'again' }, { status: 403, statusText: 'Forbidden' });
      await Promise.resolve();
      await Promise.resolve();
      await new Promise((resolve) => setTimeout(resolve));
      http.expectOne(URL).flush({ data: branch() });

      expect((await created).data?.name).toBe('feature-a');
      expect(dialog.open).toHaveBeenCalledTimes(1);
    });
  });

  describe('BranchesComponent', () => {
    it('lists the branches with their status, content and actions', async () => {
      const fixture = await open([branch(), branch({ name: 'old-one', expired: true }), branch({ name: 'broken', status: 'failed', error: 'pg_restore failed' })]);

      const rows = (fixture.nativeElement as HTMLElement).querySelectorAll('tbody tr');
      expect(rows.length).toBe(3);
      expect(rows[0]?.querySelector('[data-testid="branch-status"]')?.textContent).toContain('studio_branches.status.ready');
      expect(rows[0]?.textContent).toContain('studio_branches.content.schema_only');
      expect(rows[0]?.querySelector('[data-testid="branch-use"]')).not.toBeNull();
      expect(rows[0]?.querySelector('[data-testid="branch-diff"]')).not.toBeNull();
      // An expired or failed branch can only be deleted.
      expect(rows[1]?.querySelector('[data-testid="branch-status"]')?.textContent).toContain('studio_branches.status.expired');
      expect(rows[1]?.querySelector('[data-testid="branch-use"]')).toBeNull();
      expect(rows[2]?.querySelector('[data-testid="branch-error"]')?.textContent).toContain('pg_restore failed');
      expect(rows[2]?.querySelector('[data-testid="branch-diff"]')).toBeNull();
      expect(rows[2]?.querySelector('[data-testid="branch-delete"]')).not.toBeNull();
      expect(element(fixture, 'branches-current')?.textContent).toContain('studio_branches.switcher.main');
    });

    it('says what is missing and does not let a branch be created then', async () => {
      const fixture = await open([], meta({ missing: ['admin_role', 'pg_dump'] }));

      expect(element(fixture, 'branches-missing-admin_role')).not.toBeNull();
      expect(element(fixture, 'branches-missing-pg_dump')).not.toBeNull();
      expect(element(fixture, 'branches-empty')).not.toBeNull();

      fixture.componentInstance.name.setValue('feature-a');
      fixture.detectChanges();
      expect((element(fixture, 'branch-create') as HTMLButtonElement).disabled).toBeTrue();
    });

    it('creates a schema only branch by default and warns before copying data', async () => {
      const fixture = await open([]);
      const component = fixture.componentInstance;

      expect(element(fixture, 'branch-data-warning')).toBeNull();
      component.name.setValue('Bad Name');
      await component.create();
      http.expectNone(URL);

      component.name.setValue('feature-a');
      component.withData.setValue(true);
      fixture.detectChanges();
      expect(element(fixture, 'branch-data-warning')).not.toBeNull();
      component.withData.setValue(false);

      const done = component.create();
      const post = http.expectOne((request) => request.method === 'POST' && request.url === URL);
      expect(post.request.body).toEqual({ name: 'feature-a', with_data: false });
      post.flush({ data: branch() });
      await Promise.resolve();
      await new Promise((resolve) => setTimeout(resolve));
      http.expectOne(URL).flush({ data: [branch()], meta: meta() });
      await done;
      await flush(fixture);

      expect(component.name.value).toBe('');
      expect(element(fixture, 'branch-feature-a')).not.toBeNull();
      expect(snackbar.open).toHaveBeenCalled();
    });

    it('creates from the button of the screen and shows a refusal in the language of the screen', async () => {
      const translate = TestBed.inject(TranslateService);
      translate.setTranslation('en', { studio_branches: { errors: { source_open: 'The main database is open to every role.' } } });
      translate.use('en');
      const fixture = await open([]);
      fixture.componentInstance.name.setValue('feature-a');
      fixture.detectChanges();

      (element(fixture, 'branch-create') as HTMLButtonElement).click();
      http
        .expectOne((request) => request.method === 'POST' && request.url === URL)
        .flush({ code: 'source_open', message: 'Database app accepts connections from every role' }, { status: 409, statusText: 'Conflict' });
      await new Promise((resolve) => setTimeout(resolve));
      http.expectOne(URL).flush({ data: [], meta: meta() });
      await flush(fixture);

      // A known code is translated, never shown in the words of the API.
      expect(snackbar.open.calls.mostRecent().args[0]).toBe('The main database is open to every role.');
    });

    it('adds the detail of the API to a failure, and falls back to its message for an unknown code', async () => {
      const translate = TestBed.inject(TranslateService);
      translate.setTranslation('en', { studio_branches: { errors: { create_failed: 'Could not create.' } } });
      translate.use('en');
      const fixture = await open([]);
      const component = fixture.componentInstance;

      for (const [code, expected] of [
        ['create_failed', 'Could not create. pg_restore failed'],
        ['something_new', 'studio_ops.common.error pg_restore failed']
      ]) {
        component.name.setValue('feature-a');
        const done = component.create();
        http.expectOne((request) => request.method === 'POST').flush({ code, message: 'pg_restore failed' }, { status: 422, statusText: 'Unprocessable' });
        await new Promise((resolve) => setTimeout(resolve));
        http.expectOne(URL).flush({ data: [], meta: meta() });
        await done;
        expect(snackbar.open.calls.mostRecent().args[0]).toBe(expected);
      }
    });

    it('switches the Studio to a branch and back, and forgets a branch that is gone', async () => {
      const selection = TestBed.inject(StudioBranchService);
      const fixture = await open();

      (element(fixture, 'branch-use') as HTMLButtonElement).click();
      fixture.detectChanges();
      expect(selection.current()).toBe('feature-a');
      expect(element(fixture, 'branch-active')).not.toBeNull();
      expect(element(fixture, 'branch-use')).toBeNull();

      (element(fixture, 'branches-use-main') as HTMLButtonElement).click();
      fixture.detectChanges();
      expect(selection.current()).toBeNull();

      selection.select('feature-a');
      const reload = fixture.componentInstance.load();
      http.expectOne(URL).flush({ data: [branch({ expired: true })], meta: meta() });
      await reload;
      expect(selection.current()).toBeNull();
    });

    it('shows the differences readably and merges only once everything is confirmed', async () => {
      const fixture = await open();
      const component = fixture.componentInstance;

      (element(fixture, 'branch-diff') as HTMLButtonElement).click();
      http.expectOne(`${URL}/feature-a/diff`).flush({ data: diff() });
      await flush(fixture);

      const panel = element(fixture, 'branch-diff-panel') as HTMLElement;
      expect(panel.querySelectorAll('[data-testid="diff-change"]').length).toBe(2);
      expect(panel.textContent).toContain('studio_branches.diff.kinds.table');
      expect(panel.textContent).toContain('users.legacy');
      expect(panel.querySelectorAll('[data-testid="diff-destructive"]').length).toBe(1);
      expect(element(fixture, 'diff-migration')?.textContent).toContain('create table public."notes"');
      expect(element(fixture, 'diff-source-changed')).not.toBeNull();

      const submit = (): HTMLButtonElement => element(fixture, 'merge-submit') as HTMLButtonElement;
      expect(submit().disabled).toBeTrue();

      component.confirmName.setValue('feature-a');
      fixture.detectChanges();
      expect(submit().disabled).toBeTrue();
      component.acceptSourceChanges.setValue(true);
      fixture.detectChanges();
      expect(submit().disabled).toBeTrue();
      component.allowDestructive.setValue(true);
      fixture.detectChanges();
      expect(submit().disabled).toBeFalse();
      component.confirmName.setValue('feature-b');
      fixture.detectChanges();
      expect(submit().disabled).toBeTrue();
      await component.merge(diff());
      http.expectNone(`${URL}/feature-a/merge`);

      component.confirmName.setValue('feature-a');
      const done = component.merge(diff());
      const merge = http.expectOne(`${URL}/feature-a/merge`);
      // The fingerprint of the diff on the screen goes with the merge.
      expect(merge.request.body).toEqual({
        confirm: 'feature-a',
        expected: FINGERPRINT,
        accept_source_changes: true,
        allow_destructive: true,
        allow_code: false,
        allow_security_changes: false
      });
      merge.flush({ data: { statements: ['a', 'b'], backup: 'archive.zip', branch: branch({ merged_at: '2026-11-24T11:00:00Z' }) } });
      await new Promise((resolve) => setTimeout(resolve));
      http.expectOne(URL).flush({ data: [branch()], meta: meta() });
      await done;
      await flush(fixture);

      expect(element(fixture, 'branch-diff-panel')).toBeNull();
      expect(snackbar.open).toHaveBeenCalled();
    });

    it('asks for an agreement of its own before code runs on the main database or an access rule is weakened', async () => {
      const translate = TestBed.inject(TranslateService);
      translate.setTranslation('en', { studio_branches: { errors: { diff_changed: 'The branch changed: compare it again.' } } });
      translate.use('en');
      const fixture = await open();
      const component = fixture.componentInstance;
      const risky = diff({
        changes: [
          {
            kind: 'function',
            action: 'add',
            table: null,
            name: 'public.audit()',
            destructive: false,
            code: true,
            security: false,
            statements: ['create or replace function public.audit() ...']
          },
          {
            kind: 'rls',
            action: 'drop',
            table: 'notes',
            name: 'notes',
            destructive: false,
            code: false,
            security: true,
            statements: ['alter table public."notes" disable row level security']
          }
        ],
        fingerprint: 'b'.repeat(64),
        destructive: 0,
        code: 1,
        security: 1,
        source_changed: false
      });

      (element(fixture, 'branch-diff') as HTMLButtonElement).click();
      http.expectOne(`${URL}/feature-a/diff`).flush({ data: risky });
      await flush(fixture);

      const panel = element(fixture, 'branch-diff-panel') as HTMLElement;
      expect(panel.querySelectorAll('[data-testid="diff-code"]').length).toBe(1);
      expect(panel.querySelectorAll('[data-testid="diff-security"]').length).toBe(1);
      expect(element(fixture, 'diff-code-warning')).not.toBeNull();
      expect(element(fixture, 'diff-security-warning')).not.toBeNull();
      expect(element(fixture, 'merge-allow-code')).not.toBeNull();
      expect(element(fixture, 'merge-allow-security')).not.toBeNull();
      expect(element(fixture, 'merge-allow-destructive')).toBeNull();

      const submit = (): HTMLButtonElement => element(fixture, 'merge-submit') as HTMLButtonElement;
      component.confirmName.setValue('feature-a');
      fixture.detectChanges();
      expect(submit().disabled).toBeTrue();
      component.allowCode.setValue(true);
      fixture.detectChanges();
      expect(submit().disabled).toBeTrue();
      await component.merge(risky);
      http.expectNone(`${URL}/feature-a/merge`);
      component.allowSecurity.setValue(true);
      fixture.detectChanges();
      expect(submit().disabled).toBeFalse();

      // The branch changed meanwhile: the API refuses the fingerprint, the screen says so and keeps the panel.
      const done = component.merge(risky);
      const merge = http.expectOne(`${URL}/feature-a/merge`);
      expect(merge.request.body).toEqual({
        confirm: 'feature-a',
        expected: 'b'.repeat(64),
        accept_source_changes: false,
        allow_destructive: false,
        allow_code: true,
        allow_security_changes: true
      });
      merge.flush({ code: 'diff_changed', message: 'The branch changed' }, { status: 409, statusText: 'Conflict' });
      await done;
      await flush(fixture);

      expect(snackbar.open).toHaveBeenCalledWith('The branch changed: compare it again.', undefined, jasmine.anything());
      expect(element(fixture, 'branch-diff-panel')).not.toBeNull();

      // Comparing again forgets the agreements given to the diff before.
      (element(fixture, 'branch-diff') as HTMLButtonElement).click();
      http.expectOne(`${URL}/feature-a/diff`).flush({ data: risky });
      await flush(fixture);
      expect(component.allowCode.value).toBeFalse();
      expect(component.allowSecurity.value).toBeFalse();
    });

    it('offers no merge when the installation switched it off, and says so', async () => {
      const fixture = await open([branch()], meta({ mergeable: false }));

      (element(fixture, 'branch-diff') as HTMLButtonElement).click();
      http.expectOne(`${URL}/feature-a/diff`).flush({ data: diff({ source_changed: false, destructive: 0 }) });
      await flush(fixture);

      expect(element(fixture, 'merge-submit')).toBeNull();
      expect(element(fixture, 'merge-disabled')).not.toBeNull();

      (element(fixture, 'diff-close') as HTMLButtonElement).click();
      fixture.detectChanges();
      expect(element(fixture, 'branch-diff-panel')).toBeNull();
    });

    it('says when a branch changed nothing', async () => {
      const fixture = await open();

      (element(fixture, 'branch-diff') as HTMLButtonElement).click();
      http.expectOne(`${URL}/feature-a/diff`).flush({ data: diff({ changes: [], migration: '', destructive: 0, source_changed: false }) });
      await flush(fixture);

      expect(element(fixture, 'diff-empty')).not.toBeNull();
      expect(element(fixture, 'merge-submit')).toBeNull();
    });

    it('deletes a branch only after a confirmation', async () => {
      const fixture = await open();

      (element(fixture, 'branch-delete') as HTMLButtonElement).click();
      fixture.detectChanges();
      http.expectNone(`${URL}/feature-a`);

      (element(fixture, 'branch-delete-cancel') as HTMLButtonElement).click();
      fixture.detectChanges();
      expect(element(fixture, 'branch-delete-confirm')).toBeNull();

      (element(fixture, 'branch-delete') as HTMLButtonElement).click();
      fixture.detectChanges();
      (element(fixture, 'branch-delete-confirm') as HTMLButtonElement).click();
      const request = http.expectOne(`${URL}/feature-a`);
      expect(request.request.method).toBe('DELETE');
      request.flush(null, { status: 204, statusText: 'No Content' });
      await new Promise((resolve) => setTimeout(resolve));
      http.expectOne(URL).flush({ data: [], meta: meta() });
      await flush(fixture);
      await flush(fixture);

      expect(element(fixture, 'branches-empty')).not.toBeNull();
    });

    it('shows a load error and keeps the screen', async () => {
      const fixture = TestBed.createComponent(BranchesComponent);
      fixture.detectChanges();
      http.expectOne(URL).flush({ message: 'boom' }, { status: 500, statusText: 'Server Error' });
      await flush(fixture);

      expect(element(fixture, 'branches-error')?.textContent).toContain('boom');
    });
  });

  describe('BranchSwitcherComponent', () => {
    it('shows the database the Studio works on and switches by reloading the page', async () => {
      const selection = TestBed.inject(StudioBranchService);
      const router = TestBed.inject(Router);
      const navigate = spyOn(router, 'navigateByUrl').and.resolveTo(true);
      const fixture = TestBed.createComponent(BranchSwitcherComponent);
      const reload = spyOn(fixture.componentInstance as unknown as { reload: () => void }, 'reload');
      fixture.detectChanges();

      // Nothing is asked of the API until the menu opens.
      http.expectNone(URL);
      expect(element(fixture, 'branch-switcher')?.textContent).toContain('studio_branches.switcher.main');

      const loaded = fixture.componentInstance.load();
      http.expectOne(URL).flush({ data: [branch(), branch({ name: 'old-one', expired: true }), branch({ name: 'broken', status: 'failed' })], meta: meta() });
      await loaded;

      fixture.componentInstance.choose('feature-a');
      fixture.detectChanges();
      expect(selection.current()).toBe('feature-a');
      expect(sessionStorage.getItem(STUDIO_BRANCH_STORAGE_KEY)).toBe('feature-a');
      expect(element(fixture, 'branch-switcher')?.textContent).toContain('feature-a');
      expect(reload).toHaveBeenCalledTimes(1);

      // The same choice again does nothing.
      fixture.componentInstance.choose('feature-a');
      expect(reload).toHaveBeenCalledTimes(1);

      fixture.componentInstance.choose(null);
      expect(selection.current()).toBeNull();
      expect(reload).toHaveBeenCalledTimes(2);

      fixture.componentInstance.manage();
      expect(navigate.calls.mostRecent().args[0]).toBe('/index/studio/branches');
    });
  });
});
