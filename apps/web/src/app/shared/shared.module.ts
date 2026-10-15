import { ModuleWithProviders, NgModule } from '@angular/core';
import { CommonModule } from '@angular/common';
import { TranslateDirective } from './language';
import { TranslateModule } from '@ngx-translate/core';
import { GenericApiService } from '../services/generic-api.service';

/**
 * Application wide Module
 */
@NgModule({
  declarations: [],
  imports: [TranslateDirective, TranslateModule],
  // Not TranslationModule: it carries TranslateModule.forRoot(), and every
  // standalone component importing SharedModule then got its OWN, still
  // empty TranslateService (translate.instant() -> translation-not-found on
  // a cold load). The root one is provided once in app.config.ts.
  exports: [
    CommonModule,
    TranslateDirective,
    TranslateModule
  ]
})
export class SharedModule {
  static forRoot(): ModuleWithProviders<SharedModule> {
    return {
      ngModule: SharedModule,
      providers: [
        GenericApiService
      ]
    };
  }
}
