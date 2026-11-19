import { TestBed } from '@angular/core/testing';
import { TranslateService } from '@ngx-translate/core';
import { FeatureFlagsService } from 'src/app/core/features/feature-flags.service';
import { AuthService } from 'src/app/services/auth-service';
import { MaintenanceEntryComponent } from '../maintenance/maintenance-entry.component';
import { SettingsCardsService } from './settings-cards.service';

describe('SettingsCardsService', () => {
  const create = (roles: string[]): SettingsCardsService => {
    TestBed.configureTestingModule({
      providers: [
        { provide: AuthService, useValue: { user: { roles: roles.map((name) => ({ name })) } } },
        { provide: TranslateService, useValue: { instant: (key: string) => key } },
        { provide: FeatureFlagsService, useValue: { isEnabled: () => true } }
      ]
    });
    return TestBed.inject(SettingsCardsService);
  };

  it('lists the Maintenance card for an administrator, in the administration section', () => {
    const cards = create(['admin']).getCardsForCurrentUser();
    const card = cards.find((item) => item.component === MaintenanceEntryComponent);

    expect(card).toBeDefined();
    expect(card?.section).toBe('administration');
    expect(card?.title).toBe('maintenance_settings.entry.title');
  });

  it('never lists the Maintenance card for a regular user', () => {
    const service = create(['user']);

    expect(service.getCardsForCurrentUser().some((item) => item.component === MaintenanceEntryComponent)).toBeFalse();
    expect(service.getUserCards().some((item) => item.component === MaintenanceEntryComponent)).toBeFalse();
  });
});
