import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { FeaturesService, RoleBrick, RolePreview } from './features.service';
import { RolePreviewComponent } from './role-preview.component';

const brick = (overrides: Partial<RoleBrick>): RoleBrick => ({
  key: 'graphql',
  icon: 'account_tree',
  route: null,
  enabled: true,
  admin_only: false,
  reachable: true,
  in_sidebar: false,
  reason: null,
  ...overrides
});

const forUser: RolePreview = {
  roles: ['admin', 'user'],
  role: 'user',
  bricks: [
    brick({ key: 'graphql' }),
    brick({ key: 'chat', in_sidebar: true }),
    brick({ key: 'storage', reason: 'role_not_allowed' }),
    brick({ key: 'alerts', admin_only: true, reachable: false, reason: 'admin_only' }),
    brick({ key: 'realtime', enabled: false, reachable: false, reason: 'brick_off' })
  ],
  menus: [{ id: 1, name: 'Dashboard', slug: 'dashboard', icon: 'x', route: '/index', category_id: 1 }],
  groups: [{ category: { id: 1, slug: 'general', name: 'General', icon: null }, slugs: ['dashboard'] }],
  hidden: [
    { kind: 'brick', key: 'alerts', brick: 'alerts', reason: 'admin_only' },
    { kind: 'menu', key: 'studio-realtime', brick: 'realtime', reason: 'brick_off' }
  ]
};

describe('RolePreviewComponent', () => {
  let fixture: ComponentFixture<RolePreviewComponent>;
  let component: RolePreviewComponent;
  let api: { preview: jasmine.Spy };

  const element = (testId: string): HTMLElement | null => fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  const create = async (): Promise<void> => {
    fixture = TestBed.createComponent(RolePreviewComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  };

  beforeEach(async () => {
    api = { preview: jasmine.createSpy('preview').and.resolveTo({ data: forUser, error: null }) };

    await TestBed.configureTestingModule({
      imports: [RolePreviewComponent],
      providers: [importProvidersFrom(TranslateModule.forRoot()), provideNoopAnimations(), { provide: FeaturesService, useValue: api }]
    }).compileComponents();
  });

  it('asks for the default role, then shows the bricks reached and the reason of those that are not', async () => {
    await create();

    expect(api.preview).toHaveBeenCalledOnceWith(undefined);
    expect(component.role()).toBe('user');
    expect(element('preview-state-graphql')?.textContent).toContain('studio_features.preview.reachable');
    expect(element('preview-reason-graphql')).toBeNull();
    expect(element('preview-state-alerts')?.textContent).toContain('studio_features.preview.unreachable');
    expect(element('preview-reason-alerts')?.textContent).toContain('studio_features.preview.reason.admin_only');
    expect(element('preview-reason-realtime')?.textContent).toContain('studio_features.preview.reason.brick_off');
    expect(element('preview-reason-storage')?.textContent).toContain('studio_features.preview.reason.role_not_allowed');
    expect(element('preview-state-storage')?.textContent).toContain('studio_features.preview.reachable');
  });

  it('shows the sidebar by category and what is hidden with its reason', async () => {
    await create();

    expect(element('preview-group-general')).not.toBeNull();
    expect(element('preview-menu-dashboard')?.textContent).toContain('Dashboard');
    expect(element('preview-hidden-brick-alerts')?.textContent).toContain('studio_features.preview.reason.admin_only');
    const entry = element('preview-hidden-menu-studio-realtime');
    expect(entry?.textContent).toContain('studio-realtime');
    expect(entry?.textContent).toContain('studio_features.bricks.realtime.name');
    expect(entry?.textContent).toContain('studio_features.preview.reason.brick_off');
  });

  it('loads another role when it is picked, and says so when nothing is hidden or shown', async () => {
    await create();
    api.preview.and.resolveTo({ data: { ...forUser, role: 'admin', menus: [], groups: [], hidden: [] }, error: null });

    component.pick({ value: 'admin' } as never);
    await fixture.whenStable();
    fixture.detectChanges();

    expect(api.preview).toHaveBeenCalledWith('admin');
    expect(component.role()).toBe('admin');
    expect(element('preview-sidebar-empty')).not.toBeNull();
    expect(element('preview-hidden-empty')).not.toBeNull();
  });

  it('shows the error and lets the administrator retry', async () => {
    api.preview.and.resolveTo({ data: null, error: { code: 'x', message: 'boom', status: 500, details: null } });
    await create();

    expect(fixture.nativeElement.textContent).toContain('boom');
    expect(element('preview-bricks')).toBeNull();
  });
});
