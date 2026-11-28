import {
  ApplicationConfig,
  importProvidersFrom,
  inject,
  LOCALE_ID,
  provideAppInitializer
} from '@angular/core';
import { BrowserModule } from '@angular/platform-browser';
import { appRoutes } from './app.routes';
import { provideAnimations } from '@angular/platform-browser/animations';
import {
  provideHttpClient,
  withInterceptors,
  withXhr
} from '@angular/common/http';
import {
  provideRouter,
  withDebugTracing,
  withInMemoryScrolling,
  withRouterConfig
} from '@angular/router';
import { MatDialogModule } from '@angular/material/dialog';
import { MatBottomSheetModule } from '@angular/material/bottom-sheet';
import { MAT_DATE_LOCALE, MatNativeDateModule } from '@angular/material/core';
import { provideIcons } from './core/icons/icons.provider';
import { provideLuxon } from './core/luxon/luxon.provider';
import { provideVex } from '@vex/vex.provider';
import { provideNavigation } from './core/navigation/navigation.provider';
import { vexConfigs } from '@vex/config/vex-configs';
import { VexTheme } from '@vex/config/vex-config.interface';
import { provideQuillConfig } from 'ngx-quill';
import { httpInterceptors } from './interceptors';
import { FORMLY_CONFIG, FormlyModule } from '@ngx-formly/core';
import { FormlyMaterialModule } from '@ngx-formly/material';
import { FormlyMatDatepickerModule } from '@ngx-formly/material/datepicker';
import { ValidationFormly } from './interfaces/ValidationFormly';
import { NgxPermissionsModule } from 'ngx-permissions';
import { TranslateService } from '@ngx-translate/core';
import { TranslationModule } from './shared/language/translation.module';
import { registerTranslateExtension } from './config/translate.extension';
import { waitForTranslationsFactory } from './config/translation-initializer';
import { MatInputModule } from '@angular/material/input';
import { MatFormFieldModule } from '@angular/material/form-field';
import { SharedModule } from './shared/shared.module';
import { MatMomentDateModule } from '@angular/material-moment-adapter';
import { registerLocaleData } from '@angular/common';
import localeFr from '@angular/common/locales/fr';
import localeEn from '@angular/common/locales/en';
import localePt from '@angular/common/locales/pt';
import { MatPaginatorIntl } from '@angular/material/paginator';
import { CustomPaginatorIntl } from './services/CustomPaginatorIntl';
import { provideAuthTabSync } from './services/auth-tab-sync';
import { provideOfflineSupport } from './core/offline/offline.provider';

registerLocaleData(localeFr);
registerLocaleData(localeEn);
registerLocaleData(localePt);

export const appConfig: ApplicationConfig = {
  providers: [
    importProvidersFrom(
      BrowserModule,
      MatDialogModule,
      MatBottomSheetModule,
      MatNativeDateModule,
      NgxPermissionsModule.forRoot(),
      FormlyModule.forChild(ValidationFormly),
      // The Material field types (input, select, checkbox, radio, textarea,
      // toggle, datepicker) for every form, dialogs included: a standalone component
      // importing FormlyMat*Module did not register them for a MatDialog.
      FormlyMaterialModule,
      FormlyMatDatepickerModule,
      MatFormFieldModule,
      MatInputModule,
      TranslationModule,
      SharedModule.forRoot(),
      MatMomentDateModule
    ),

    provideRouter(
      appRoutes,

      // TODO: Add preloading withPreloading(),
      withInMemoryScrolling({
        anchorScrolling: 'enabled',
        scrollPositionRestoration: 'enabled'
      }),
      withRouterConfig({
        onSameUrlNavigation: 'reload' // Options: 'reload' ou 'ignore' (défaut)
      })
    ),
    // @angular/animations is deprecated since Angular 20.2 (no removal
    // planned): the Vex triggers (fadeInUp, stagger, …) still rely on it.
    provideAnimations(),
    provideHttpClient(withXhr(), withInterceptors(httpInterceptors)),
    // Sign-out in one tab = sign-out in every tab (AuthClient BroadcastChannel).
    provideAuthTabSync(),
    // Local copy of the reference tables for offline reading, and the shell cache.
    provideOfflineSupport(),
    // Load the active i18n file before the first route renders, so that
    // translate.instant() works on a cold load (direct URL / refresh).
    provideAppInitializer(() =>
      waitForTranslationsFactory(inject(TranslateService))()
    ),
    {
      provide: FORMLY_CONFIG,
      multi: true,
      useFactory: registerTranslateExtension,
      deps: [TranslateService]
    },
    { provide: MAT_DATE_LOCALE, useValue: 'fr-FR' },
    // Every paginator (notifications, widgets...), not only the lists that
    // provide it themselves: the others showed "Items per page".
    { provide: MatPaginatorIntl, useClass: CustomPaginatorIntl },

    {
      provide: LOCALE_ID,
      deps: [TranslateService],
      useFactory: (translateService: TranslateService) => {
        const currentLang =
          translateService.currentLang ||
          translateService.getDefaultLang() ||
          'fr';
        switch (currentLang) {
          case 'fr':
            return 'fr-FR';
          case 'pt':
            return 'pt-PT';
          case 'en':
            return 'en-US';
          default:
            return 'fr-FR';
        }
      }
    },

    provideVex({
      /**
       * The config that will be used by default.
       * This can be changed at runtime via the config panel or using the VexConfigService.
       */
      config: {
        ...vexConfigs.ares,
        style: { ...vexConfigs.ares.style, themeClassName: VexTheme.APPLE }
      },
      /**
       * Only themes that are available in the config in tailwind.config.ts should be listed here.
       * Any theme not listed here will not be available in the config panel.
       */
      availableThemes: [
        {
          name: 'Apple',
          className: VexTheme.APPLE
        },
        {
          name: 'Default',
          className: 'vex-theme-default'
        },
        {
          name: 'Teal',
          className: 'vex-theme-teal'
        },
        {
          name: 'Green',
          className: 'vex-theme-green'
        },
        {
          name: 'Purple',
          className: 'vex-theme-purple'
        },
        {
          name: 'Red',
          className: 'vex-theme-red'
        },
        {
          name: 'Orange',
          className: 'vex-theme-orange'
        }
      ]
    }),
    provideNavigation(),
    provideIcons(),
    provideLuxon(),
    provideQuillConfig({
      modules: {
        toolbar: [
          ['bold', 'italic', 'underline', 'strike'],
          ['blockquote', 'code-block'],
          [{ list: 'ordered' }, { list: 'bullet' }],
          [{ header: [1, 2, 3, 4, 5, 6, false] }],
          ['clean'],
          ['link', 'image']
        ]
      }
    })
  ]
};
