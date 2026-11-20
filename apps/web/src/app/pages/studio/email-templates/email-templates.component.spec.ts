import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { Component, importProvidersFrom, input } from '@angular/core';
import { ComponentFixture, TestBed, fakeAsync, flushMicrotasks, tick } from '@angular/core/testing';
import { MatDialog } from '@angular/material/dialog';
import { MatSnackBar } from '@angular/material/snack-bar';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { ActivatedRoute, convertToParamMap, provideRouter } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { of } from 'rxjs';
import { PageToolbarComponent } from 'src/app/shared/page-toolbar/page-toolbar.component';
import { OPS_API_URL } from '../ops/ops-http';
import { EmailTemplateEditorComponent, withScheme } from './email-template-editor.component';
import { EmailTemplatesComponent } from './email-templates.component';
import {
  EmailLayout,
  EmailTemplateDetail,
  EmailTemplatesOverview,
  EmailTemplatesService,
  isEmailLocale,
  templateI18nKey
} from './email-templates.service';
import { unsavedChangesGuard } from './unsaved-changes.guard';

/** The real toolbar needs the Vex shell (config, navigation): the screens are tested without it. */
@Component({ selector: 'vex-page-toolbar', template: '<ng-content />' })
class PageToolbarStub {
  readonly title = input<string>();
  readonly trail = input<string[]>();
}

const withoutShell = <T>(component: new (...args: never[]) => T): void => {
  TestBed.overrideComponent(component, { remove: { imports: [PageToolbarComponent] }, add: { imports: [PageToolbarStub] } });
};

const layout = (): EmailLayout => ({ accent_color: '#4f46e5', show_logo: true, footer_text: { fr: '', en: '', pt: '' } });

const overview = (): EmailTemplatesOverview => ({
  groups: [
    {
      key: 'auth',
      templates: [
        {
          key: 'auth.magic_link',
          locales: {
            fr: { custom: false, updated_at: null },
            en: { custom: true, updated_at: '2026-11-20T10:00:00Z' },
            pt: { custom: false, updated_at: null }
          }
        }
      ]
    },
    { key: 'account', templates: [] },
    { key: 'ops', templates: [] }
  ],
  locales: ['fr', 'en', 'pt'],
  layout: layout()
});

const detail = (overrides: Partial<EmailTemplateDetail> = {}): EmailTemplateDetail => ({
  key: 'auth.magic_link',
  locale: 'fr',
  custom: false,
  subject: 'Votre lien',
  preheader: 'Pré',
  body: 'Bonjour {{ user.name }}',
  default: { subject: 'Votre lien', preheader: 'Pré', body: 'Bonjour {{ user.name }}' },
  updated_at: null,
  variables: [
    { name: 'user.name', type: 'text', sample: 'Awa Diallo' },
    { name: 'action_url', type: 'url', sample: 'https://app.example.com/cb' }
  ],
  ...overrides
});

describe('EmailTemplatesService', () => {
  const setup = (): { http: HttpTestingController; service: EmailTemplatesService } => {
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting(), { provide: OPS_API_URL, useValue: 'http://api.test/api' }]
    });
    return { http: TestBed.inject(HttpTestingController), service: TestBed.inject(EmailTemplatesService) };
  };

  it('reads the list and one template', async () => {
    const { http, service } = setup();

    const list = service.overview();
    http.expectOne({ method: 'GET', url: 'http://api.test/api/studio/email-templates' }).flush({ data: overview() });
    expect((await list).data?.groups.length).toBe(3);

    const one = service.detail('auth.magic_link', 'pt');
    http.expectOne({ method: 'GET', url: 'http://api.test/api/studio/email-templates/auth.magic_link/pt' }).flush({ data: detail({ locale: 'pt' }) });
    expect((await one).data?.locale).toBe('pt');
    http.verify();
  });

  it('saves, previews, tests, resets and saves the layout on the right addresses', async () => {
    const { http, service } = setup();
    const draft = { subject: 'S', preheader: '', body: 'B' };

    const save = service.save('auth.magic_link', 'fr', draft);
    const put = http.expectOne({ method: 'PUT', url: 'http://api.test/api/studio/email-templates/auth.magic_link/fr' });
    expect(put.request.body).toEqual(draft);
    put.flush({ data: detail({ custom: true }) });
    expect((await save).data?.custom).toBeTrue();

    const preview = service.preview('auth.magic_link', 'fr', draft);
    http.expectOne({ method: 'POST', url: 'http://api.test/api/studio/email-templates/auth.magic_link/fr/preview' }).flush({ data: { subject: 'S', html: '<p>B</p>', text: 'B' } });
    expect((await preview).data?.html).toBe('<p>B</p>');

    const test = service.sendTest('auth.magic_link', 'fr', draft, 'a@b.test');
    const post = http.expectOne({ method: 'POST', url: 'http://api.test/api/studio/email-templates/auth.magic_link/fr/test' });
    expect(post.request.body).toEqual({ ...draft, to: 'a@b.test' });
    post.flush({ data: { ok: true, error: null } });
    expect((await test).data?.ok).toBeTrue();

    const reset = service.reset('auth.magic_link', 'fr');
    http.expectOne({ method: 'DELETE', url: 'http://api.test/api/studio/email-templates/auth.magic_link/fr' }).flush({ data: detail() });
    expect((await reset).data?.custom).toBeFalse();

    const saved = service.saveLayout(layout());
    http.expectOne({ method: 'PUT', url: 'http://api.test/api/studio/email-templates/layout' }).flush({ data: { layout: layout() } });
    expect((await saved).data?.accent_color).toBe('#4f46e5');
    http.verify();
  });

  it('keeps the validation messages of a refused template', async () => {
    const { http, service } = setup();

    const save = service.save('auth.magic_link', 'fr', { subject: 'S', preheader: '', body: '{{ nope }}' });
    http
      .expectOne({ method: 'PUT', url: 'http://api.test/api/studio/email-templates/auth.magic_link/fr' })
      .flush({ message: 'The given data was invalid.', errors: { body: ['Unknown variable "nope".'] } }, { status: 422, statusText: 'Unprocessable' });

    expect((await save).error?.details?.['body']).toEqual(['Unknown variable "nope".']);
  });
});

describe('email template helpers', () => {
  it('knows the locales and the i18n key of a template', () => {
    expect(isEmailLocale('pt')).toBeTrue();
    expect(isEmailLocale('de')).toBeFalse();
    expect(isEmailLocale(null)).toBeFalse();
    expect(templateI18nKey('auth.magic_link')).toBe('auth_magic_link');
  });

  it('makes the dark rules of the preview always or never true', () => {
    const html = '<style>@media (prefers-color-scheme: dark) { a { color: red } }</style>';
    expect(withScheme(html, 'dark')).toContain('@media all {');
    expect(withScheme(html, 'light')).toContain('@media not all {');
  });

  it('asks before leaving unsaved changes only', async () => {
    const dialog = jasmine.createSpyObj<MatDialog>('MatDialog', ['open']);
    dialog.open.and.returnValue({ afterClosed: () => of(false) } as never);
    TestBed.configureTestingModule({ providers: [importProvidersFrom(TranslateModule.forRoot()), { provide: MatDialog, useValue: dialog }] });
    const run = (dirty: boolean): Promise<unknown> =>
      TestBed.runInInjectionContext(() => unsavedChangesGuard({ hasUnsavedChanges: () => dirty }, null as never, null as never, null as never) as Promise<unknown>);

    expect(await run(false)).toBeTrue();
    expect(dialog.open).not.toHaveBeenCalled();
    expect(await run(true)).toBeFalse();
    expect(dialog.open).toHaveBeenCalledTimes(1);
  });
});

describe('EmailTemplatesComponent', () => {
  let fixture: ComponentFixture<EmailTemplatesComponent>;
  let api: jasmine.SpyObj<EmailTemplatesService>;
  let snackbar: jasmine.SpyObj<MatSnackBar>;

  const element = (testId: string): HTMLElement | null => fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  beforeEach(async () => {
    api = jasmine.createSpyObj<EmailTemplatesService>('EmailTemplatesService', ['overview', 'saveLayout']);
    snackbar = jasmine.createSpyObj<MatSnackBar>('MatSnackBar', ['open']);
    api.overview.and.resolveTo({ data: overview(), error: null });
    api.saveLayout.and.resolveTo({ data: { ...layout(), accent_color: '#e11d48' }, error: null });

    withoutShell(EmailTemplatesComponent);
    await TestBed.configureTestingModule({
      imports: [EmailTemplatesComponent],
      providers: [
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        provideRouter([]),
        { provide: EmailTemplatesService, useValue: api },
        { provide: MatSnackBar, useValue: snackbar }
      ]
    }).compileComponents();
  });

  const create = (): EmailTemplatesComponent => {
    fixture = TestBed.createComponent(EmailTemplatesComponent);
    fixture.detectChanges();
    flushMicrotasks();
    fixture.detectChanges();
    return fixture.componentInstance;
  };

  it('lists the templates by group and tells the default from the customised', fakeAsync(() => {
    create();

    expect(element('et-group-auth')).not.toBeNull();
    expect(element('et-row-auth.magic_link')).not.toBeNull();
    expect(element('et-edit-auth.magic_link-fr')?.classList).not.toContain('sp-pill--info');
    expect(element('et-edit-auth.magic_link-en')?.classList).toContain('sp-pill--info');
    expect(element('et-edit-auth.magic_link-pt')?.getAttribute('href')).toContain('/auth.magic_link/pt');
  }));

  it('saves the layout options and refuses an invalid colour', fakeAsync(() => {
    const component = create();
    component.tabs.selectId('layout');
    fixture.detectChanges();

    const accent = element('et-accent') as HTMLInputElement;
    accent.value = 'red';
    accent.dispatchEvent(new Event('input'));
    fixture.detectChanges();
    expect(element('et-accent-invalid')).not.toBeNull();
    expect((element('et-layout-save') as HTMLButtonElement).disabled).toBeTrue();

    accent.value = '#e11d48';
    accent.dispatchEvent(new Event('input'));
    fixture.detectChanges();
    expect((element('et-layout-save') as HTMLButtonElement).disabled).toBeFalse();

    void component.saveLayout();
    flushMicrotasks();
    expect(api.saveLayout).toHaveBeenCalledWith(jasmine.objectContaining({ accent_color: '#e11d48', show_logo: true }));
    expect(snackbar.open).toHaveBeenCalled();
  }));
});

describe('EmailTemplateEditorComponent', () => {
  let fixture: ComponentFixture<EmailTemplateEditorComponent>;
  let component: EmailTemplateEditorComponent;
  let api: jasmine.SpyObj<EmailTemplatesService>;
  let snackbar: jasmine.SpyObj<MatSnackBar>;

  const element = (testId: string): HTMLElement | null => fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);
  const type = (testId: string, value: string): void => {
    const input = element(testId) as HTMLInputElement;
    input.value = value;
    input.dispatchEvent(new Event('input'));
    fixture.detectChanges();
  };

  beforeEach(async () => {
    api = jasmine.createSpyObj<EmailTemplatesService>('EmailTemplatesService', ['detail', 'save', 'reset', 'preview', 'sendTest']);
    snackbar = jasmine.createSpyObj<MatSnackBar>('MatSnackBar', ['open']);
    api.detail.and.resolveTo({ data: detail(), error: null });
    api.preview.and.resolveTo({ data: { subject: 'Votre lien', html: '<html><body>x</body></html>', text: 'x' }, error: null });
    api.save.and.callFake(async (_key, _locale, draft) => ({ data: detail({ ...draft, custom: true }), error: null }));
    api.sendTest.and.resolveTo({ data: { ok: true, error: null }, error: null });

    withoutShell(EmailTemplateEditorComponent);
    await TestBed.configureTestingModule({
      imports: [EmailTemplateEditorComponent],
      providers: [
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        provideRouter([]),
        { provide: EmailTemplatesService, useValue: api },
        { provide: MatSnackBar, useValue: snackbar },
        { provide: ActivatedRoute, useValue: { paramMap: of(convertToParamMap({ key: 'auth.magic_link', locale: 'fr' })) } }
      ]
    }).compileComponents();
  });

  const create = (): void => {
    fixture = TestBed.createComponent(EmailTemplateEditorComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
    flushMicrotasks();
    fixture.detectChanges();
  };

  it('loads the template and its preview, with nothing to save at first', fakeAsync(() => {
    create();

    expect(api.detail).toHaveBeenCalledWith('auth.magic_link', 'fr');
    expect(api.preview).toHaveBeenCalled();
    expect((element('et-subject') as HTMLInputElement).value).toBe('Votre lien');
    expect(component.hasUnsavedChanges()).toBeFalse();
    expect((element('et-save') as HTMLButtonElement).disabled).toBeTrue();
    expect((element('et-reset') as HTMLButtonElement).disabled).toBeTrue();
    expect(element('et-frame')?.getAttribute('sandbox')).toBe('');
  }));

  it('flags unsaved changes, refreshes the preview after a pause and saves', fakeAsync(() => {
    create();
    api.preview.calls.reset();

    type('et-body', 'Salut {{ user.name }}');
    expect(component.hasUnsavedChanges()).toBeTrue();
    expect(element('et-dirty')).not.toBeNull();
    expect(api.preview).not.toHaveBeenCalled();
    tick(500);
    expect(api.preview).toHaveBeenCalledTimes(1);
    expect(api.preview.calls.mostRecent().args[2].body).toBe('Salut {{ user.name }}');

    void component.save();
    flushMicrotasks();
    fixture.detectChanges();
    expect(api.save).toHaveBeenCalledWith('auth.magic_link', 'fr', jasmine.objectContaining({ body: 'Salut {{ user.name }}' }));
    expect(component.hasUnsavedChanges()).toBeFalse();
    expect((element('et-reset') as HTMLButtonElement).disabled).toBeFalse();
  }));

  it('inserts a variable at the cursor, and a URL one as a link', fakeAsync(() => {
    create();
    const field = element('et-body') as HTMLTextAreaElement;
    field.setSelectionRange(8, 8);

    (element('et-var-action_url') as HTMLButtonElement).click();
    expect(component.body()).toBe('Bonjour {{ action_url }}{{ user.name }}');

    (element('et-link-action_url') as HTMLButtonElement).click();
    expect(component.body()).toContain('[]({{{ action_url }}})');
    expect(element('et-link-user.name')).toBeNull();
  }));

  it('shows the errors of a refused template under the field and keeps the draft', fakeAsync(() => {
    create();
    api.save.and.resolveTo({ data: null, error: { message: 'invalid', status: 422, code: 'validation', details: { body: ['Unknown variable "nope".'] } } as never });

    type('et-body', '{{ nope }}');
    void component.save();
    flushMicrotasks();
    fixture.detectChanges();

    expect(element('et-body-error')?.textContent).toContain('Unknown variable "nope".');
    expect(component.hasUnsavedChanges()).toBeTrue();
  }));

  it('sends the test only to a valid address', fakeAsync(() => {
    create();

    type('et-test-address', 'nope');
    expect(element('et-test-invalid')).not.toBeNull();
    expect((element('et-test-send') as HTMLButtonElement).disabled).toBeTrue();

    type('et-test-address', 'dest@example.com');
    void component.sendTest();
    flushMicrotasks();
    fixture.detectChanges();
    expect(api.sendTest).toHaveBeenCalledWith('auth.magic_link', 'fr', jasmine.objectContaining({ subject: 'Votre lien' }), 'dest@example.com');
    expect(element('et-test-result')).not.toBeNull();
  }));

  it('switches the preview width and scheme', fakeAsync(() => {
    create();

    component.setWidth('mobile');
    component.setScheme('dark');
    fixture.detectChanges();
    expect((element('et-frame') as HTMLIFrameElement).style.width).toBe('375px');
    expect(component.scheme()).toBe('dark');
  }));
});
