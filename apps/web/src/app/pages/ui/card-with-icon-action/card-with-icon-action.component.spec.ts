import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';

import { CardWithIconActionComponent } from './card-with-icon-action.component';

describe('CardWithIconActionComponent', () => {
  let component: CardWithIconActionComponent;
  let fixture: ComponentFixture<CardWithIconActionComponent>;

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [CardWithIconActionComponent],
      // The translate pipe needs the TranslateStore of forRoot().
      providers: [provideNoopAnimations(), importProvidersFrom(TranslateModule.forRoot())]
    })
    .compileComponents();

    fixture = TestBed.createComponent(CardWithIconActionComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  });

  it('should create', () => {
    expect(component).toBeTruthy();
  });
});
