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

# Lint
npm run lint

# API proxy: src/proxy.conf.json maps /api → http://localhost:8000.
# Not wired into npm start by default — pass it explicitly:
ng serve --proxy-config src/proxy.conf.json
```

### Module auto-generator (code-gen CLI)

The project ships a bespoke scaffolding system under `src/app/core/auto-generator/` and `scripts/`. Prefer these over hand-writing a new CRUD page:

```bash
npm run module:generate    # interactive: creates pages/<name>/, model, interface, routes, i18n, and optionally a menu row via the backend API
npm run module:delete      # removes a module and cleans route imports + i18n + menu row
npm run module:update      # mutate an existing module's config
npm run module:toggle-module  # enable/disable a module without deleting it
npm run module:list        # list registered modules
npm run module:migrate <name>  # migrate a legacy hand-written module to the config-driven pattern
npm run module:validate    # ts-node script that validates all ModuleConfigs

# Optional auth for the menu-API step of generate/delete
npm run token:setup                # guided
npm run token:extract              # pull a JWT out of a Postman export
# Or drop a raw JWT at repo root:  .temp-auth-token  (gitignored)
```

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

### Module auto-generator system

This is the biggest non-obvious piece of architecture — read before adding CRUD features.

- **Config contract**: every feature module exports a `ModuleConfig` (see `src/app/core/auto-generator/interfaces/module-config.interface.ts`). It declares identity, identifier field/type, route + permissions, Formly `form.fields`, toggleable `actions` (create/edit/delete/deleteAll/show/search/export + `custom` actions), a `data` block (`useFormData`, `optimisticUpdate/Delete`, `autoRefresh`, `useGenericApi` or a `customService`, plus `transformBeforeSend`/`transformAfterReceive`), a `table` block, `notifications`, and optional `dialogs` components.
- **Registry**: `ModuleRegistry` (`core/auto-generator/utils/module-scanner.ts`) is a singleton — modules must call `moduleRegistry.register(CONFIG)` for routes/menus to pick them up. Re-registering the same `moduleName` warns and overwrites.
- **Route generation**: `createModuleRoutes` builds lazy-loaded route objects from a `ModuleConfig` + `GenericModuleComponent`, so a feature route file becomes a single-line export.
- **CLI (`scripts/*.js`)**: Node scripts that write the config, component, resolver, routes, model, interface, and i18n entries; they also call the backend menu API (requires a token at `.temp-auth-token` or in localStorage) to create/remove the menu row. `scripts/menu-api-manager.js` is the shared HTTP client for that. On delete, they also strip unused imports from `app.routes.ts`.
- **FilePond + Spatie Media**: if a config contains a `File` field, the generator sets `useFormData: true` and emits a FilePond Formly control; file fields are auto-excluded from table columns. See `FILE_UPLOAD_SYSTEM.md`.

### UI shell

`LayoutComponent` (`src/app/layouts/layout/`) composes Vex's `BaseLayoutComponent` with `SidenavComponent`, `ToolbarComponent`, `FooterComponent`, `QuickpanelComponent`, `ConfigPanelComponent`, and `SearchComponent`. Navigation items are provided by `provideNavigation()` (`src/app/core/navigation/`) and can be mutated at runtime after the menu resolver loads. Themes available in the config panel are listed in `app.config.ts` under `provideVex({ availableThemes })` and must also exist in `tailwind.config.ts`.

### i18n

Translation JSON lives at `src/assets/i18n/{en,fr,pt}.json`. The module generator appends keys to all three automatically. Register new locales in `app.config.ts` (`registerLocaleData` + the `LOCALE_ID` factory switch) if you add one.

## Conventions worth knowing

- **Functional guards only** — class-based guards have been migrated. Use `CanActivateFn` + `inject()`.
- **`readonly` on injected deps** — the refactoring effort (`REFACTORING_PLAN.md`) has made this the house style for services.
- **Prefer the auto-generator** over copying an existing CRUD page. If you must hand-roll, mirror the `roles` module.
- **TypeScript is strict** (`strict: true`, `strictTemplates: true`, `noPropertyAccessFromIndexSignature: true`). Index access on dynamic objects needs bracket notation with explicit typing.
- **Path alias**: `@vex/*` → `src/@vex/*`. App code imports from `src/app/...` relatively.
- **Legacy peer deps required** — `Dockerfile` installs with `--legacy-peer-deps`; do the same locally if `npm install` complains.
- **Production bundle budget** is 5MB (warn at 4MB) — be deliberate about new heavy dependencies.
- Most in-repo markdown (`REFACTORING_PLAN.md`, `AUTO-GENERATOR-SUMMARY.md`, `FORMLY_MIGRATION_SUMMARY.md`, `FILE_UPLOAD_SYSTEM.md`, `REGISTER_STEP_VALIDATION.md`, `scripts/*.md`, `src/app/core/auto-generator/*.md`) is in French and is the authoritative source for the auto-generator and refactoring status.
