import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { provideRouter } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { of } from 'rxjs';
import { WebsocketService } from 'src/app/services/websocket.service';

import { BackupComponent } from './backup.component';

describe('BackupComponent', () => {
  let component: BackupComponent;
  let fixture: ComponentFixture<BackupComponent>;

  beforeEach(async () => {
    // BackupService (real, HttpClient + TranslateService) and the realtime
    // service (stubbed: no Soketi in the test runner).
    const websocket = jasmine.createSpyObj<WebsocketService>('WebsocketService', ['listenForBackupCompletion']);
    websocket.listenForBackupCompletion.and.returnValue(of());

    await TestBed.configureTestingModule({
      imports: [BackupComponent],
      providers: [
        provideRouter([]),
        provideNoopAnimations(),
        provideHttpClient(),
        provideHttpClientTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        { provide: WebsocketService, useValue: websocket }
      ]
    })
    .compileComponents();

    fixture = TestBed.createComponent(BackupComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  });

  it('should create', () => {
    expect(component).toBeTruthy();
  });
});
