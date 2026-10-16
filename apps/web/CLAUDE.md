# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project

Angular 17 admin frontend built on the **Vex** dashboard template. Standalone-components app, Tailwind + Angular Material UI, Formly-driven dynamic forms, Laravel Echo + Pusher/Soketi for realtime, `ngx-permissions` for RBAC, `@ngx-translate` (fr / en / pt) for i18n. Talks to a Laravel backend at `http://localhost:8000/api` by default.

This repository is the **starting template** every project of the group is cloned from; its Laravel counterpart is `ressurex-back-init`. The package is still named `vex` in `package.json` (the Vex dashboard theme it is built on) — a clone renames it. The default route prefix for the authenticated app is `/index`.

## Commands

```bash
# Dev server (http://localhost:4200, 8GB node heap for the Vex bundle)
npm start

# Production build (outputs to dist/vex, 8GB heap, 5MB initial budget)
npm run build

# Karma unit tests
npm test                       # full run
ng test --include='**/foo.spec.ts'   # single spec

# Lint (angular-eslint 17, config in .eslintrc.json, src/@vex excluded).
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

### Guards / interceptors

- Guards (`src/app/guards/`): `auth.guard` (also exports `saveReturnUrl`/`getAndClearRedirectUrl` for post-login redirect via `localStorage.returnUrl`), `otp.guard`, `menu.guard`, `permission.guard`, `module-enabled.guard`, `no-auth.guard`. All are functional `CanActivateFn`s using `inject()` — match this pattern when adding new guards.
- HTTP interceptors (`src/app/interceptors/index.ts`, registered as `HTTP_INTERCEPTORS` multi-providers):
  - `JwtInterceptor` — on first request, primes Sanctum CSRF via `AuthService.getCsrfToken()`, then stamps every request with `withCredentials: true`, `Accept-Language`, and `X-XSRF-TOKEN` read from the `XSRF-TOKEN` cookie.
  - `ErrorInterceptor` — centralised error handling.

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

### UI shell

`LayoutComponent` (`src/app/layouts/layout/`) composes Vex's `BaseLayoutComponent` with `SidenavComponent`, `ToolbarComponent`, `FooterComponent`, `QuickpanelComponent`, `ConfigPanelComponent`, and `SearchComponent`. Navigation items are provided by `provideNavigation()` (`src/app/core/navigation/`) and can be mutated at runtime after the menu resolver loads. Themes available in the config panel are listed in `app.config.ts` under `provideVex({ availableThemes })` and must also exist in `tailwind.config.ts`.

### i18n

Translation JSON lives at `src/assets/i18n/{en,fr,pt}.json`. The module generator appends keys to all three automatically. Register new locales in `app.config.ts` (`registerLocaleData` + the `LOCALE_ID` factory switch) if you add one.

## Conventions worth knowing

- **Functional guards only** — class-based guards have been migrated. Use `CanActivateFn` + `inject()`.
- **`readonly` on injected deps** — house style for services.
- **Prefer a runtime module** over a new hand-written CRUD page. If you must hand-roll, mirror the `roles` module.
- **TypeScript is strict** (`strict: true`, `strictTemplates: true`, `noPropertyAccessFromIndexSignature: true`). Index access on dynamic objects needs bracket notation with explicit typing.
- **Path alias**: `@vex/*` → `src/@vex/*`. App code imports from `src/app/...` relatively.
- **Legacy peer deps required** — `Dockerfile` installs with `--legacy-peer-deps`; do the same locally if `npm install` complains.
- **`overrides.engine.io-client` is pinned to 6.6.6** — 6.6.7 types use `MapIterator`, which needs TypeScript ≥ 5.6; the project is on 5.2, so `tsc` and the production build fail without the pin. Remove the override when TypeScript moves to ≥ 5.6 (Angular upgrade).
- **Production bundle budget** is 5MB (warn at 4MB) — be deliberate about new heavy dependencies.
