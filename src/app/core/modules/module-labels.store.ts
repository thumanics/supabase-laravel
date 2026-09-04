/**
 * Labels of the runtime modules, kept outside Angular's DI graph on purpose.
 *
 * A module has no key in `assets/i18n/*.json` — its label is only known once the
 * manifest has been fetched — yet several screens render `menu.<slug>` and
 * `global.types.<slug>` through the plain `translate` pipe.
 *
 * Two earlier attempts failed and are worth remembering:
 *  - `TranslateService.set('menu.x', …)` stores a FLAT key named "menu.x", while
 *    the parser walks the existing `menu` object and stops: it is never found.
 *  - `setTranslation(lang, {menu:{x:…}}, true)` does merge correctly, but the
 *    next `translate.use(lang)` reloads the JSON file and replaces the language
 *    wholesale, silently dropping the merged labels.
 *
 * So the labels live here instead, and `MissingTranslationHandlerImpl` reads
 * them as a last resort. That is order-independent, survives every language
 * reload, and needs no injector (which would be circular: the handler is a
 * dependency of TranslateService, which the registry itself depends on).
 */

/** `menu.<slug>` -> plural label, `global.types.<slug>` -> singular label. */
const labels = new Map<string, string>();

const NAMESPACES = ['menu.', 'global.types.'] as const;

export function setModuleLabels(
  entries: ReadonlyArray<{ slug: string; label: string; labelSingular?: string }>
): void {
  labels.clear();

  entries.forEach(({ slug, label, labelSingular }) => {
    if (!slug) {
      return;
    }
    labels.set(`menu.${slug}`, label ?? slug);
    labels.set(`global.types.${slug}`, labelSingular || label || slug);
  });
}

export function clearModuleLabels(): void {
  labels.clear();
}

/** Returns the label for a module translation key, or undefined. */
export function resolveModuleLabel(key: string): string | undefined {
  if (!key || !NAMESPACES.some((namespace) => key.startsWith(namespace))) {
    return undefined;
  }

  return labels.get(key);
}
