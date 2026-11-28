# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project

Angular 22 admin frontend (TypeScript 6, `@angular/build` application builder, Node ≥ 22.22) built on the **Vex** dashboard template. Standalone-components app, Tailwind + Angular Material 22 UI, Formly 11 dynamic forms, Laravel Echo + Pusher/Soketi for realtime, `ngx-permissions` for RBAC, `@ngx-translate` (fr / en / pt) for i18n. Talks to a Laravel backend at `http://localhost:8000/api` by default.

This repository is the **starting template** every project of the group is cloned from; its Laravel counterpart is `ressurex-back-init`. The package is still named `vex` in `package.json` (the Vex dashboard theme it is built on) — a clone renames it. The default route prefix for the authenticated app is `/index`.

## Commands

```bash
# Dev server (http://localhost:4200, 8GB node heap for the Vex bundle)
npm start

# Production build (outputs to dist/vex, 8GB heap, 5MB initial budget)
npm run build

# Karma unit tests (@angular/build:karma builder, karma.conf.js, src/test.ts)
npm test                       # full run
ng test --include='**/foo.spec.ts'   # single spec
npm test -- --watch=false --browsers=ChromeHeadless   # one-shot (CI uses ChromeHeadlessCI)

# Type-check without building (CI runs the spec one)
npx tsc --noEmit -p tsconfig.app.json
npx tsc --noEmit -p tsconfig.spec.json

# Lint (angular-eslint 22, ESLint 9 flat config in eslint.config.js, src/@vex excluded).
# Errors fail the run (and CI); legacy debt rules are "warn" — do not add to them:
# the lint target's "maxWarnings" (angular.json) fails the run above the current
# total. Lower it in the same change whenever you remove warnings.
npm run lint

# API proxy: src/proxy.conf.json maps /api → http://localhost:8000.
# Not wired into npm start by default — pass it explicitly:
ng serve --proxy-config src/proxy.conf.json
```

### Runtime modules (no code generation)

There is no scaffolding CLI. A CRUD screen that an administrator can create is a
**runtime module**: its definition lives in the backend `modules` table, an admin
composes it at `/index/settings/modules`, and the app renders it at `/index/m/:slug`
without a build. See "Runtime module engine" below. Nothing is generated on disk,
so there is no npm command to run and no file to commit when a module is added.

`roles` (`src/app/pages/roles/`) is the canonical "reference module" — migrations and new modules should match its shape.

## Architecture

### Bootstrap

- `src/main.ts` → `AppComponent` with `appConfig` from `src/app/app.config.ts`.
- `app.config.ts` composes providers: router (with `appRoutes`), HTTP + interceptors, animations, Material + Moment date adapter, Formly, `ngx-permissions`, `provideVex`/`provideNavigation`/`provideIcons`/`provideLuxon`, Quill toolbar, `MAT_DATE_LOCALE=fr-FR`, and a `LOCALE_ID` factory that derives from `TranslateService.currentLang`.
- `src/@vex/` is the vendor-supplied Vex template (layout, theme engine, config panel, tailwind design tokens). Treat it as a library — path alias `@vex/*` resolves here via `tsconfig.json`. Avoid editing it unless you know what you're doing; app code lives under `src/app/`.

### Routing shell

`src/app/app.routes.ts` defines the top-level shell:
- Public: `admin`, `''`, `otp`, `access-denied`, `user-blocked` (all load `auth/auth-routes`).
- Authenticated shell: `/index` mounts `LayoutComponent`, runs `authGuard` + `menuGuard`, and resolves `settingsData` + `menusData` once. All feature routes live as children of `/index` (`users`, `document`, `jobs`, `log`, `notifications`, `role`, `permission`, `settings`, `managemenu`, `category`, …).
- Feature routes are lazy (`loadComponent` / `loadChildren`) and typically gated by `permissionGuard` with `Authority` enums from `src/static-data/authority.constants`.
- Platform bricks (`studio/features`, `FeatureFlagsService`, `featureGuard`): each brick has an audience `all` / `admins` / `off` (admin screens: `admins` / `off`); `/api/settings` `features` lists the bricks the CURRENT caller may use (admins also get `feature_states`). The maintenance mode is not there: it lives in Settings (`pages/settings/maintenance/`, admin card on `/index/settings`, screen `/index/settings/maintenance`, linked by the admin banner of `core/maintenance`).
- Studio screens (`src/app/pages/studio/`, admin only, one folder each with `*.routes.ts`, a component and a service returning `OpsResult` through `runOps()` of `ops/ops-http.ts`; i18n under `studio_<screen>.*` in `fr` / `en` / `pt`): `studio/tables`, `studio/storage`, `studio/ops/*` (auth settings, cron, webhooks, logs, jobs) and:
  - `studio/realtime` (`realtime/`, `RealtimeAdminService` → `/realtime/v1/admin`): published tables (those of `config/realtime.php` are read-only; the others are added and removed here), outbox counters, subscribers per table, open rooms. The API refuses secret tables (tokens, sessions, jobs, cache…) with a 422, always hides password / secret / token columns, and refuses the `table` visibility on a table whose RLS policies filter by row: show the 422 messages, do not re-implement those rules.
  - `studio/vector` (`vector/`, `VectorAdminService` → `/vector/v1/admin`): pgvector and embedding provider status, the tables of `config/vector.php` (read-only), re-indexing of a table through the queue, a semantic search try-out.
  - `studio/backups` (`backups/`, `BackupArchivesService` → `/api/backup/archives`): archives of the backup disk, schedule and retention (read-only), "run a backup now" (`BackupService`). A download asks `POST …/{name}/link` and opens the returned URL at once: the link is signed, lives one minute and works a single time, so never store or re-open it. `/index/backup` redirects here. Restoring stays `php artisan backup:restore`.
  The sidebar entries of these screens (`studio-realtime`, `studio-vector`, `studio-backups`) come from the API migration `group_sidebar_menus`: they appear once `php artisan migrate` ran on the installed database.

- Chat (`src/app/pages/chat/`, `/index/chat`, every signed-in account; i18n under `chat.*`): from the Vex chat template, laid out with `sp-page` / `sp-body` (`sp-aside` = conversations, `sp-main` = the open one as a child route, `sp-panel` = thread / pins / search / members). `ChatApiService` → `/api/chat` (`{data, error}`), `ChatStore` (provided by the route) holds the state and listens through the `RealtimeClient` only: `postgres_changes` of `chat_messages` / `chat_members`, rooms `chat-{channel id}` (typing) and `chat-lobby` (who is online). Attachments go through the `StorageClient` (bucket `chat-attachments`, `{channel id}/…`). A message body is plain text: interpolate it, never bind it as HTML. The chat works offline (`core/offline/chat-offline*.ts`, see `docs/conception-hors-ligne.md`, "Chat (D), réalisé"): the store reads and writes through `ChatOfflineService` (a copy of the channels and recent messages, a queue of what was written without a network, a catch-up per channel). A message written on the device gets a CLIENT id (a UUID v7) and is always sent with it (`client_id` of `POST …/messages`, stored in `chat_messages.client_id`): the server only uses it to recognise a replay, and makes the message's own `id` when it receives it (that id orders the history and the read markers, so a device never picks it). A pending message is shown under its client id (`id` = `client_id`); when the server answers (or the realtime copy comes first) it is swapped for the server message, deduped by `id` and by `client_id` (`overlayMessages`, `ChatStore.merge`), and what was queued about it (edit, deletion, read marker, reply, quote) is re-pointed to the server id. A message written offline therefore sorts at its server receive time: the waiting ones are shown after everything the server holds, in the order they were written. `ChatStore.messages` / `replies` are computed (what the server holds with the queue laid over it: `message.local` says pending or not sent): never write the queue into those lists. The styles of `chat.component.scss` are not encapsulated (they dress the child components and the dialogs).

### Guards / interceptors

- Guards (`src/app/guards/`): `auth.guard` (also exports `saveReturnUrl`/`getAndClearRedirectUrl` for post-login redirect via `sessionStorage.returnUrl`, kept per tab), `otp.guard`, `menu.guard`, `permission.guard`, `module-enabled.guard`, `no-auth.guard`. All are functional `CanActivateFn`s using `inject()` — match this pattern when adding new guards.
- HTTP interceptors are functional (`HttpInterceptorFn`), listed in order in `src/app/interceptors/index.ts` (`httpInterceptors`) and registered with `provideHttpClient(withXhr(), withInterceptors(httpInterceptors))` in `app.config.ts` (the specs that need them do the same):
  - `jwtInterceptor` — on first request, primes Sanctum CSRF via `AuthService.getCsrfToken()` (`CsrfCookiePrimer`, root service holding the shared call), then stamps every request with `withCredentials: true`, `Accept-Language`, and `X-XSRF-TOKEN` read from the `XSRF-TOKEN` cookie.
  - `errorInterceptor` — routes every failed response through `SessionErrorHandler` (root service: blocked account, OTP pending, expired session; its "handle once" flags live for the whole app).

### Data layer

- `environment.apiUrl` (`src/environments/environment.ts`) is the API base. Production replacement wired in `angular.json` via `fileReplacements`.
- `GenericApiService` (`src/app/services/generic-api.service.ts`) is the standard CRUD client. It targets **Laravel Orion** endpoints — `/search` takes an `orionFilters` array in the body, batch updates go to `/batch/` with `PATCH`. Use it unless you have a concrete reason to hand-roll a service.
- Realtime: `WebsocketService` wraps Laravel Echo over Pusher protocol, connecting to the Soketi host from `environment.pusher_host`. It exposes `BehaviorSubject`s for online users, notifications, unread counts, active jobs, menu updates, and block-status. Persists job state to `localStorage` under `resurex_active_jobs` / `resurex_jobs_timestamp` with a 30-minute max age.
- Forms: Formly is used broadly. Custom field types are registered in `src/app/interfaces/ValidationFormly.ts` and implemented under `src/app/formly-components/`. `registerTranslateExtension` (`src/app/config/translate.extension.ts`) wires `@ngx-translate` into Formly labels/validation messages.

### Runtime module engine

The biggest non-obvious piece of architecture — read it before adding a CRUD screen,
because most of them should not be written by hand at all.

- **Contract**: `src/app/core/modules/module.model.ts` mirrors the backend `modules`
  table field for field (`ModuleDefinition`, `ModuleField`, `ModuleActions`, the slug and
  field-key patterns, `moduleRecordsResource()`). Change one side, change the other.
- **Registry**: `ModuleRegistryService` (`core/modules/module-registry.service.ts`) fetches
  `GET /api/modules-manifest` once per session, caches it with `shareReplay(1)`, exposes
  `load()`, `reload()`, `getBySlug()`, `snapshot()`, `modules$`/`modules`. It clears itself
  by subscribing to `AuthService.user$`, so logout needs no wiring. Failure is soft: an
  error resolves to `[]` and never blocks navigation. The admin UI calls `reload()` after
  every write so the sidebar updates without a page reload.
- **Routing**: ONE route, `m/:slug` in `app.routes.ts`, guarded by `moduleGuard` and
  loading `ModulePageComponent`. The manifest is warmed by `modulesResolver` in the
  `/index` resolve chain. There is no per-module import, hence no build-time coupling.
- **Rendering**: `module-field.mapper.ts` turns the schema into Formly fields and table
  columns; `module-record.mapper.ts` is the ONLY place that translates between the API
  shape (`{id, data:{…}}`) and the flat rows the shared table and Formly want — it also
  restricts writes to declared keys, so a stale form cannot smuggle extra columns.
- **Backend side**: definitions are an Orion resource (`/api/modules`, reads open to any
  authenticated user, writes admin-only); records live in a generic `module_records` table
  behind `/api/modules/{slug}/records`, validated from the module schema. Filtering and
  sorting only ever accept keys the schema declares.
- **Watch out**: a module slug may not collide with the values the shared table
  special-cases (`users`, `roles`, `menus`, `documents`, …) — the backend rejects those,
  see `config/modules.php` `reserved_slugs`.

Hand-write a page only when the screen needs behaviour the engine cannot express
(custom workflows, bespoke widgets). Then mirror the `roles` module.

### Design tokens

The look (white surfaces, `#E5E5E5` hairlines, `#171717` text, `#6B6B6B` secondary text, one indigo accent `#4F46E5`, Inter 13px, 36px controls with a 6px radius, no shadow, no gradient) is set in ONE place per kind; change it there, never with per-screen overrides:

- **Colours**: `tokens` in `tailwind.config.ts` (light and dark). They feed the Tailwind utilities (`bg-base`, `bg-foreground`, `bg-app-bar`, `border`, `text-default`, `text-secondary`), the `--vex-background-*` / `--vex-foreground-*` variables and the Material M2 theme (`src/@vex/styles/_generated-themes.scss`, regenerated by the build: commit it). `shadow` / `shadow-sm` / `shadow-md` are a hairline, not a drop shadow.
- **Sizes**: `src/@vex/styles/partials/_css-vars.scss` (`--vex-control-height`, `--vex-control-radius`, `--vex-font-size`, sidenav and toolbar sizes). The radius is also the `style.borderRadius` of `vexConfigs` (applied inline on `body`).
- **Shell colours** (sidenav, toolbar): `partials/styles/_tokens.scss`, included for `body` and `.dark`.
- **Material**: typography and density in `src/@vex/styles/_themes.scss` (density -2, buttons and icon buttons 36px, fields 36px through `.vex-mat-dense-default`), per-component tweaks in `partials/plugins/@angular/material/`. Form fields default to `outline` (`MAT_FORM_FIELD_DEFAULT_OPTIONS` in `app.config.ts`).

- **Page blocks**: `src/@vex/styles/partials/_page.scss` holds the `.sp-*` classes every screen is built from, with no colour of their own: `sp-page` + `sp-header` (title 15px, actions on the right, hairline), `sp-body` / `sp-aside` / `sp-main` / `sp-panel` (side list, content, right detail panel), `sp-bar` (slim action bar), `sp-table` (dense grid, native or `mat-table`), `sp-pill` (written status), `sp-settings` / `sp-section` (titled sections, a single Save in the header), `sp-fields` (the form grid of the template: Material fields with their floating label, 1 column, 2 from 768px, 3 from 1280px; `sp-field--full` spans it), `sp-row` (a switch or a read-only value: label and help on the left, control on the right) and the dialog title size. Rhythm, set there and nowhere else: content over the whole width on the right of the menu (no boxed / centred column, `.container` is neutralised inside the shell), 24px gutters, 24px between blocks (`sp-stack`), 56px page header, 44px table rows, 20px around a settings section. A page with an `sp-body` (tables, storage, users) is exactly as tall as the visible area from 960px up (`--sp-page-height` = 100vh minus the top bar, the navigation bar of the layouts that show one, and the footer): its columns scroll, not the page. The settings page (`pages/settings`) renders its Formly fields through `toSettingFields()`: text fields keep their standard Material rendering in the grid, booleans become a switch on a full-width `sp-row` (`SettingRowWrapperComponent`). No bare `<input>` / `<select>` in a screen: always a `mat-form-field` (outline, floating `mat-label`), `mat-select`, `mat-slide-toggle` or `mat-checkbox`. `vex-page-header` and the shared `vex-generic-resource-list` use them, so a CRUD page inherits the look; `shadow-lg` / `xl` / `2xl` are a hairline as well.

The sidebar only shows what `/api/user-menus` returns (groups = categories, labels `menu.<slug>` / `menu_category.<slug>` in the i18n files, falling back to the stored name). The top bar carries no title: each page has ONE header (`sp-header`: `h1.sp-title` 15px + its actions); the bar only holds the menu toggle (mobile: open, desktop: fold to icons), search, notifications, language and account.

### UI shell

`LayoutComponent` (`src/app/layouts/layout/`) composes Vex's `BaseLayoutComponent` with `SidenavComponent`, `ToolbarComponent`, `FooterComponent`, `QuickpanelComponent`, `ConfigPanelComponent`, and `SearchComponent`. Navigation items are provided by `provideNavigation()` (`src/app/core/navigation/`) and can be mutated at runtime after the menu resolver loads. Themes available in the config panel are listed in `app.config.ts` under `provideVex({ availableThemes })` and must also exist in `tailwind.config.ts`.

### i18n

Translation JSON lives at `src/assets/i18n/{en,fr,pt}.json`. The module generator appends keys to all three automatically. Register new locales in `app.config.ts` (`registerLocaleData` + the `LOCALE_ID` factory switch) if you add one.

## Conventions worth knowing

- **Functional guards and interceptors only** — class-based ones have been migrated. Use `CanActivateFn` / `HttpInterceptorFn` + `inject()`.
- **`inject()` everywhere, `readonly` on injected deps** — constructor injection was migrated with `ng generate @angular/core:inject`; angular-eslint's `prefer-inject` is an error.
- **Built-in control flow only** (`@if` / `@for` / `@switch`): `*ngIf` / `*ngFor` / `*ngSwitch` are gone from `src/app` and `src/@vex`; do not import `NgIf` / `NgFor` (Angular 19+ reports unused standalone imports, NG8113).
- **Signals where the official schematics could do it**: `input()` (72 inputs migrated; the ~25 `@Input` left are written to from the class or used in two-way bindings), `viewChild()` / `viewChildren()` / `contentChild()` queries, `output()`. New code uses them. RxJS services are untouched on purpose.
- **Change detection**: Angular 22 defaults to `OnPush`; the migration stamped the ~100 existing components with `ChangeDetectionStrategy.Eager` (the former Default). angular-eslint's `prefer-on-push-component-change-detection` reports each as a warning (part of the `maxWarnings` ratchet): move a component to `OnPush` only after checking its mutations / `markForCheck`, and never add `Eager` to a new component.
- **Deprecated but kept** (no replacement without a refactor): `@angular/animations` / `provideAnimations()` (Vex triggers `fadeInUp`, `stagger`, …; deprecated since Angular 20.2, no removal planned), the Sass `@import` rules of the Vex styles (Dart Sass 3 will drop them), the CommonJS modules listed in `allowedCommonJsDependencies` (moment, filepond, apexcharts, luxon, quill, simplebar).
- **Builders**: `@angular/build:application` (esbuild; output kept at `dist/vex` through `outputPath.browser: ""`, which the `Dockerfile` copies) and `@angular/build:karma`. The webpack builders of `@angular-devkit/build-angular` are deprecated and no longer installed.
- **TypeScript 6**: `baseUrl` is gone (deprecated), the non-relative imports `src/...` and `@vex/...` are `paths` in `tsconfig.json`; `skipLibCheck` is on (apexcharts 3 types do not parse under TS 6).
- **Prefer a runtime module** over a new hand-written CRUD page. If you must hand-roll, mirror the `roles` module.
- **TypeScript is strict** (`strict: true`, `strictTemplates: true`, `noPropertyAccessFromIndexSignature: true`). Index access on dynamic objects needs bracket notation with explicit typing.
- **Template diagnostics debt**: `tsconfig.app.json` and `tsconfig.spec.json` suppress the extended checks `nullishCoalescingNotNullable` and `optionalChainNotNullable` (useless `??` / `?.` in templates, inherited from the Vex era). Fix them and remove the `extendedDiagnostics` block when you touch those templates.
- **Path alias**: `@vex/*` → `src/@vex/*`. App code imports from `src/app/...` relatively.
- **Legacy peer deps required** — `Dockerfile` and CI install with `--legacy-peer-deps`: `mat-select-search` (peer `@angular/core ^14`), `ngx-filepond`, `bn-ng-idle`, `ngx-otp-input` 1.x (peers `>=14`) are unmaintained but work; `ngx-permissions` 19 and `@ngx-translate` 16 declare open ranges. Do the same locally if `npm install` complains. `@typescript-eslint/*` is pulled by `typescript-eslint`/`angular-eslint`.
- **Phone field** (`SelectOptionsComponent`, Formly type `selecte`, key `phone`): a dial-code select + tel input parsed by `libphonenumber-js`; it replaced `ngx-mat-intl-tel-input`, which died with Material 19.
- **Production bundle budget** is 5MB (warn at 4MB); the initial JS+CSS already weighs ~3.8MB, so be deliberate about new heavy dependencies.
