// ESLint flat config (ESLint 9, angular-eslint 22). Same rule set as the
// former .eslintrc.json of angular-eslint 17: the eslintrc format is no longer
// supported by angular-eslint >= 22.
//
// src/@vex is the vendor Vex template, treated as a library (see CLAUDE.md).
//
// No parserOptions.project: the recommended presets need no type information,
// and a type-aware program would make the lint much slower.
const js = require('@eslint/js');
const tseslint = require('typescript-eslint');
const angular = require('angular-eslint');

module.exports = tseslint.config(
  {
    ignores: ['projects/**/*', 'dist/**/*', 'src/@vex/**/*']
  },
  {
    files: ['**/*.ts'],
    extends: [
      js.configs.recommended,
      ...tseslint.configs.recommended,
      ...angular.configs.tsRecommended
    ],
    processor: angular.processInlineTemplates,
    rules: {
      // Rules downgraded to "warn" below are debt inherited from the
      // ressurex-init / Vex code base (about 300 occurrences when ESLint was
      // introduced). They stay visible in every run; new code should not add
      // to them, and each one can go back to "error" once its count is zero.
      // Ratchet: "maxWarnings" in the angular.json lint target fails the run
      // above the current total; lower it whenever the debt shrinks.

      // ~105 occurrences in 40 files: typing them is a refactor of its own
      // (API payloads, Formly configs, Echo callbacks), not a lint fix.
      '@typescript-eslint/no-explicit-any': 'warn',

      // ~90 occurrences in 50 files, mostly unused imports and callback
      // parameters. "_"-prefixed names are an explicit "unused on purpose";
      // rest siblings are how a key is dropped from an object copy.
      '@typescript-eslint/no-unused-vars': [
        'warn',
        {
          argsIgnorePattern: '^_',
          varsIgnorePattern: '^_',
          caughtErrorsIgnorePattern: '^_',
          ignoreRestSiblings: true
        }
      ],

      // ~20 empty ngOnInit/constructor-era stubs: harmless, cleaned when
      // their component is next touched.
      '@angular-eslint/no-empty-lifecycle-method': 'warn',

      // 95 components carry `ChangeDetectionStrategy.Eager`, written by the
      // Angular 22 migration to keep the pre-v22 (Default) behaviour. Moving
      // one to OnPush is a per-component review (mutations, Observables,
      // markForCheck), done when the component is next touched; new
      // components must not opt out.
      '@angular-eslint/prefer-on-push-component-change-detection': 'warn',

      // 13 legacy selectors (app-*, formly-*, [rxTranslate]). Renaming one means
      // editing every template that uses it, so it is done component by
      // component; new components and directives must use the "vex" prefix.
      '@angular-eslint/directive-selector': [
        'warn',
        { type: 'attribute', prefix: 'vex', style: 'camelCase' }
      ],
      '@angular-eslint/component-selector': [
        'warn',
        { type: 'element', prefix: 'vex', style: 'kebab-case' }
      ]
    }
  },
  {
    files: ['**/*.html'],
    extends: [
      ...angular.configs.templateRecommended,
      ...angular.configs.templateAccessibility
    ],
    rules: {
      // Accessibility debt (~70 occurrences in 30 templates): clickable divs
      // and icons without keyboard handlers or tabindex, images without alt.
      // Fixing them needs UX decisions (real buttons, translated alt texts),
      // so they are reported as warnings rather than blocking the build.
      '@angular-eslint/template/click-events-have-key-events': 'warn',
      '@angular-eslint/template/interactive-supports-focus': 'warn',
      '@angular-eslint/template/alt-text': 'warn',
      '@angular-eslint/template/label-has-associated-control': 'warn'
    }
  }
);
