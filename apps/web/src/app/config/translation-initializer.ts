import { TranslateService } from '@ngx-translate/core';
import { merge } from 'rxjs';

/** Safety net: never block the bootstrap longer than this if the i18n file is unreachable. */
const TRANSLATIONS_BOOT_TIMEOUT_MS = 10000;

/**
 * APP_INITIALIZER factory: holds the bootstrap until the active language file
 * (assets/i18n/{lang}.json) is loaded.
 *
 * Many screens build their labels with `translate.instant()` in their
 * constructor / ngOnInit (Formly field configs, dialogs, snackbars...). On a cold
 * load (direct URL, F5) the JSON file was not loaded yet at that moment, so
 * they rendered `translation-not-found[...]` while the same screen reached via
 * in-app navigation was fine. Waiting here makes `instant()` safe everywhere.
 *
 * The language itself is selected by TranslationModule (setDefaultLang/use),
 * which runs before the APP_INITIALIZERs.
 */
export function waitForTranslationsFactory(
  translate: TranslateService
): () => Promise<void> {
  return () =>
    new Promise<void>((resolve) => {
      const isLoaded = (): boolean => {
        const lang = translate.currentLang || translate.defaultLang;
        return !!lang && !!translate.translations?.[lang];
      };

      if (isLoaded()) {
        resolve();
        return;
      }

      const timer = setTimeout(finish, TRANSLATIONS_BOOT_TIMEOUT_MS);
      const sub = merge(
        translate.onLangChange,
        translate.onDefaultLangChange,
        translate.onTranslationChange
      ).subscribe(() => {
        if (isLoaded()) {
          finish();
        }
      });

      function finish(): void {
        clearTimeout(timer);
        sub?.unsubscribe();
        resolve();
      }
    });
}
