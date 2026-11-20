import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { provideRouter } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';

import { ShowNotificationComponent } from './show-notification.component';
import { providePageToolbarTesting } from '../../../shared/page-toolbar/page-toolbar.testing';

describe('ShowNotificationComponent', () => {
  let component: ShowNotificationComponent;
  let fixture: ComponentFixture<ShowNotificationComponent>;

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [ShowNotificationComponent],
      providers: [
        ...providePageToolbarTesting(),provideRouter([]), provideNoopAnimations(), importProvidersFrom(TranslateModule.forRoot())]
    })
    .compileComponents();

    fixture = TestBed.createComponent(ShowNotificationComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  });

  it('should create', () => {
    expect(component).toBeTruthy();
  });
});
