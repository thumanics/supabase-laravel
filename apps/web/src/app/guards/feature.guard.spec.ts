import { TestBed } from '@angular/core/testing';
import { ActivatedRouteSnapshot, Router, RouterStateSnapshot, UrlTree } from '@angular/router';
import { Setting } from '../interfaces/setting';
import { SettingsService } from '../services/settings.service';
import { featureGuard } from './feature.guard';

describe('featureGuard', () => {
  let settings: { setting: Setting | null };
  let router: Router;

  const run = (feature?: string): boolean | UrlTree =>
    TestBed.runInInjectionContext(
      () => featureGuard({ data: feature ? { feature } : {} } as unknown as ActivatedRouteSnapshot, {} as RouterStateSnapshot)
    ) as boolean | UrlTree;

  beforeEach(() => {
    settings = { setting: null };
    TestBed.configureTestingModule({ providers: [{ provide: SettingsService, useValue: settings }] });
    router = TestBed.inject(Router);
  });

  it('opens a route that belongs to no brick', () => {
    settings.setting = { features: [] } as unknown as Setting;
    expect(run()).toBeTrue();
  });

  it('opens the route of a brick that is on', () => {
    settings.setting = { features: ['chat'] } as unknown as Setting;
    expect(run('chat')).toBeTrue();
  });

  it('sends the visitor to the dashboard when the brick is off', () => {
    settings.setting = { features: ['storage'] } as unknown as Setting;
    const result = run('chat');
    expect(result instanceof UrlTree).toBeTrue();
    expect(router.serializeUrl(result as UrlTree)).toBe('/index');
  });

  it('opens everything while the settings are unknown or have no list (older API)', () => {
    expect(run('chat')).toBeTrue();
    settings.setting = {} as Setting;
    expect(run('chat')).toBeTrue();
  });
});
