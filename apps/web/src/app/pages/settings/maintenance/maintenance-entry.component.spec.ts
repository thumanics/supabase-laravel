import { importProvidersFrom } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { MaintenanceEntryComponent } from './maintenance-entry.component';

describe('MaintenanceEntryComponent', () => {
  it('links to the maintenance screen of the settings', async () => {
    await TestBed.configureTestingModule({
      imports: [MaintenanceEntryComponent],
      providers: [importProvidersFrom(TranslateModule.forRoot()), provideRouter([])]
    }).compileComponents();
    const fixture = TestBed.createComponent(MaintenanceEntryComponent);
    fixture.detectChanges();

    const link = fixture.nativeElement.querySelector('[data-testid="maintenance-entry-link"]') as HTMLAnchorElement;
    expect(link.getAttribute('href')).toBe('/index/settings/maintenance');
  });
});
