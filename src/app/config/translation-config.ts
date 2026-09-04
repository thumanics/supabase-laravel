import { HttpClient } from '@angular/common/http';
import { MissingTranslationHandler, MissingTranslationHandlerParams, TranslateLoader } from '@ngx-translate/core';
import { TranslateHttpLoader } from '@ngx-translate/http-loader';

export const translationNotFoundMessage = 'translation-not-found';

export class MissingTranslationHandlerImpl implements MissingTranslationHandler {
  handle(params: MissingTranslationHandlerParams): string {
    const key = params.key;

    // If the "key" is actually a literal display string (no dot namespace OR
    // already wrapped as translation-not-found), return it as-is. This avoids
    // double-wrapping when a pre-translated label is piped through `| translate`
    // a second time at render time.
    if (!key.includes('.') || key.startsWith(`${translationNotFoundMessage}[`)) {
      return key;
    }

    return `${translationNotFoundMessage}[${key}]`;
  }
}

export function translatePartialLoader(http: HttpClient): TranslateLoader {
    return new TranslateHttpLoader(http, './assets/i18n/', '.json');
}

export function missingTranslationHandler(): MissingTranslationHandler {
  return new MissingTranslationHandlerImpl();
}   