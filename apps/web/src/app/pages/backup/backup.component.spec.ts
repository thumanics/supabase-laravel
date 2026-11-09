import { provideHttpClient, withXhr } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { provideRouter } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { of } from 'rxjs';
import { IconsService } from 'src/app/core/icons/icons.service';
import { RealtimeClient } from 'src/app/core/realtime-client/realtime-client.service';

import { BackupComponent } from './backup.component';

describe('BackupComponent', () => {
  let component: BackupComponent;
  let fixture: ComponentFixture<BackupComponent>;

  beforeEach(async () => {
    // BackupService (real, HttpClient + TranslateService) and the realtime
    // client (stubbed: no Soketi in the test runner): channel().on() never emits.
    const realtime = jasmine.createSpyObj<RealtimeClient>('RealtimeClient', [
      'channel'
    ]);
    realtime.channel.and.returnValue({
      on: () => of()
    } as unknown as ReturnType<RealtimeClient['channel']>);

    await TestBed.configureTestingModule({
      imports: [BackupComponent],
      providers: [
        provideRouter([]),
        provideNoopAnimations(),
        provideHttpClient(withXhr()),
        provideHttpClientTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        { provide: RealtimeClient, useValue: realtime }
      ]
    }).compileComponents();

    // Registers the `mat:` svgIcon resolver as the app does at bootstrap: the
    // icon requests land in the HTTP testing backend instead of logging errors.
    TestBed.inject(IconsService);

    fixture = TestBed.createComponent(BackupComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  });

  it('should create', () => {
    expect(component).toBeTruthy();
  });
});
