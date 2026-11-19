import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MatSnackBar } from '@angular/material/snack-bar';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { ReauthService } from 'src/app/auth/sign-in/reauth.service';
import { MaintenanceService } from 'src/app/core/maintenance/maintenance.service';
import { FeaturesService, MaintenanceSettings } from '../../studio/features/features.service';
import { MaintenanceCardComponent, fromLocalInput, toLocalInput } from './maintenance-card.component';

const off: MaintenanceSettings = {
  enabled: false,
  active: false,
  pending: false,
  message: null,
  messages: { fr: null, en: null, pt: null },
  until: null,
  scheduled_at: null
};

describe('maintenance date inputs', () => {
  it('round-trips an instant through the datetime-local value, in local time', () => {
    const iso = new Date(2026, 10, 20, 14, 30).toISOString();

    expect(toLocalInput(iso)).toBe('2026-11-20T14:30');
    expect(fromLocalInput('2026-11-20T14:30')).toBe(iso);
  });

  it('reads an empty or broken value as none', () => {
    expect(toLocalInput(null)).toBe('');
    expect(toLocalInput('not a date')).toBe('');
    expect(fromLocalInput('')).toBeNull();
    expect(fromLocalInput(null)).toBeNull();
    expect(fromLocalInput('nope')).toBeNull();
  });
});

describe('MaintenanceCardComponent', () => {
  let fixture: ComponentFixture<MaintenanceCardComponent>;
  let component: MaintenanceCardComponent;
  let api: { loadMaintenance: jasmine.Spy; saveMaintenance: jasmine.Spy };
  let refresh: jasmine.Spy;
  let snackbar: jasmine.Spy;

  const element = (testId: string): HTMLElement | null => fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  const create = async (): Promise<void> => {
    fixture = TestBed.createComponent(MaintenanceCardComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  };

  beforeEach(async () => {
    refresh = jasmine.createSpy('refresh').and.resolveTo();
    snackbar = jasmine.createSpy('open');
    api = {
      loadMaintenance: jasmine.createSpy('loadMaintenance').and.resolveTo({ data: off, error: null }),
      saveMaintenance: jasmine.createSpy('saveMaintenance').and.callFake(async (update: { enabled: boolean }) => ({
        data: { ...off, enabled: update.enabled, active: update.enabled },
        error: null
      }))
    };

    await TestBed.configureTestingModule({
      imports: [MaintenanceCardComponent],
      providers: [
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        { provide: FeaturesService, useValue: api },
        { provide: ReauthService, useValue: { run: (call: () => Promise<unknown>) => call() } },
        { provide: MaintenanceService, useValue: { refresh } },
        { provide: MatSnackBar, useValue: { open: snackbar } }
      ]
    }).compileComponents();
  });

  it('loads the stored state into the form and tells what is in force', async () => {
    api.loadMaintenance.and.resolveTo({
      data: {
        enabled: false,
        active: false,
        pending: true,
        message: 'Free',
        messages: { fr: 'Bientôt', en: null, pt: null },
        until: new Date(2026, 10, 21, 8, 0).toISOString(),
        scheduled_at: new Date(2026, 10, 20, 22, 0).toISOString()
      },
      error: null
    });
    await create();

    expect(component.form.getRawValue()).toEqual({
      enabled: false,
      message: 'Free',
      fr: 'Bientôt',
      en: '',
      pt: '',
      until: '2026-11-21T08:00',
      scheduled_at: '2026-11-20T22:00'
    });
    expect(element('maintenance-state')?.textContent).toContain('studio_features.maintenance.state_planned');
  });

  it('saves the whole state, empty fields as null, and tells the rest of the application', async () => {
    await create();
    component.form.patchValue({ enabled: true, message: ' Back soon ', fr: 'Bientôt', until: '2026-11-21T08:00' });

    element('maintenance-save')?.click();
    await fixture.whenStable();
    fixture.detectChanges();

    expect(api.saveMaintenance).toHaveBeenCalledOnceWith({
      enabled: true,
      message: 'Back soon',
      messages: { fr: 'Bientôt', en: null, pt: null },
      until: new Date(2026, 10, 21, 8, 0).toISOString(),
      scheduled_at: null
    });
    expect(refresh).toHaveBeenCalled();
    expect(element('maintenance-state')?.textContent).toContain('studio_features.maintenance.state_on');
    expect(snackbar.calls.mostRecent().args[0]).toBe('studio_features.maintenance.saved_on');
  });

  it('shows the refusal of the API and keeps the form', async () => {
    api.saveMaintenance.and.resolveTo({ data: null, error: { code: 'validation', message: 'The planned end must be after now.', status: 422, details: { until: ['The planned end must be after now.'] } } });
    await create();
    component.form.patchValue({ enabled: true, until: '2020-01-01T00:00' });

    await component.save();
    fixture.detectChanges();

    expect(element('maintenance-error')?.textContent).toContain('The planned end must be after now.');
    expect(component.form.getRawValue().enabled).toBeTrue();
    expect(refresh).not.toHaveBeenCalled();
  });
});
