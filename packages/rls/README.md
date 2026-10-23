# supabase-laravel/rls

Row Level Security « à la Supabase » pour Laravel sur PostgreSQL : la base est la barrière
de sécurité, le rôle Postgres et les claims JWT de l'utilisateur sont posés **par requête,
dans une transaction**, et les politiques RLS filtrent les lignes quelle que soit la voie
d'accès (Eloquent, Orion, SQL direct, futurs packages rest/storage).

## Ce que fournit le package

| Élément | Détail |
| --- | --- |
| Migration `create_rls_foundations` | schéma `auth`, fonctions `auth.uid()`, `auth.jwt()`, `auth.role()`, `auth.email()`, `auth.aal()`, `auth.session_id()`, `auth.has_permission(text)`, `auth.has_role(text)` ; rôles NOLOGIN `anon`, `authenticated`, `service_role` (BYPASSRLS) accordés au rôle de connexion ; privilèges « refus par défaut » |
| Middleware `rls` | `BEGIN` → `SET LOCAL ROLE` (`authenticated` ou `anon`) → `set_config('request.jwt.claims', …, true)` → requête → `COMMIT` (ou `ROLLBACK` sur exception / statut ≥ 400) |
| `Rls::asUser($user, fn)`, `Rls::asAnonymous(fn)`, `Rls::asService(fn)`, `Rls::as($role, $claims, fn)` | même mécanique pour les jobs, commandes et tests |
| `SupabaseLaravel\Rls\Contracts\ClaimsProvider` | claims construits depuis l'utilisateur (`sub`, `role`, `email`, `aal`, `session_id`, `app_metadata.roles/permissions` via spatie/permission) |
| Helpers de migration | `Rls::enable()`, `Rls::expose()`, `Rls::policy()->…->create()`, `Rls::assertConnectionRoleKeepsEveryRow()`, macros Blueprint `enableRowLevelSecurity()`, `grantTo()`, `policy()` |
| `php artisan rls:sync-grants` | réapplique les GRANT listés dans `config/rls.php` |

## Installation (monorepo)

Sans accès à Packagist, le package est chargé en PSR-4 depuis `apps/api/composer.json`
(`"SupabaseLaravel\\Rls\\": "../../packages/rls/src/"`) et le provider est listé dans
`bootstrap/providers.php`. Avec un dépôt `path`, l'auto-discovery suffit.

```bash
php artisan migrate              # crée les rôles, le schéma auth et les GRANT
php artisan vendor:publish --tag=rls-config
```

La première exécution sur un cluster demande `CREATEROLE` (superutilisateur pour poser
`BYPASSRLS` sur `service_role`, sinon le rôle est créé sans et un avertissement est émis).
Les rôles sont globaux au cluster : créés s'ils manquent, jamais supprimés par `down()`.

## Décisions

- **`auth.uid()` renvoie un `bigint`** : `users.id` est un bigint dans cette application. Le claim
  `sub` reste une chaîne (convention JWT) et est casté en SQL ; une valeur non numérique donne
  `NULL`. `rls.uid_type` accepte aussi `uuid` ou `text` (relancer la migration après changement).
- **Refus par défaut** : `anon` et `authenticated` n'ont aucun privilège sur les tables de
  `public` sauf celles listées dans `rls.grants.exposed` (données métier, protégées par RLS) et
  `rls.grants.internal` (tables que Laravel écrit pendant une requête : sessions, cache, jobs,
  `personal_access_tokens`, `otps`, telescope, tables spatie/permission,
  settings, traductions, media…). Les tables internes ne sont **pas** filtrées par RLS : n'y
  mettez pas de données métier (notifications, journal d'activité, statuts de jobs… vont dans
  `exposed`, derrière des politiques de lignes ; l'application peut aussi sortir
  `personal_access_tokens` et `otps` de la liste interne pour n'en laisser lire que les
  lignes du propriétaire, puisque Sanctum et le flux de connexion les écrivent hors contexte
  RLS). `service_role` a tout, y compris sur les tables futures.
  `USAGE` sur les séquences est accordé aux trois rôles (insertions dans des `bigserial`).
- **Transaction par requête** : `SET LOCAL` et `set_config(..., true)` meurent avec la
  transaction, donc rien ne fuit vers la requête suivante même si la connexion PDO (ou un
  pooler en mode transaction) est réutilisée. En contexte imbriqué (savepoint, p. ex. tests
  avec `RefreshDatabase`), le package réinitialise explicitement rôle et claims à la sortie
  et restaure le contexte englobant s'il y en a un.
- **Pilotes non PostgreSQL** : `rls.non_pgsql = noop` (défaut) exécute la requête ou le
  callback sans contexte ; `fail` lève `UnsupportedDriverException`.

## Utilisation

### Protéger une table depuis une migration

```php
Schema::create('notes', function (Blueprint $table) {
    $table->id();
    $table->foreignId('user_id')->constrained();
    $table->string('title');

    $table->enableRowLevelSecurity();           // alter table … enable row level security
    $table->grantTo('authenticated');           // select/insert/update/delete
    $table->policy('notes_owner')->for('all')->to('authenticated')
          ->usingAndCheck('(select auth.uid()) = user_id');
    $table->policy('notes_admin')->for('select')->to('authenticated')
          ->using("auth.has_permission('notes.read-all')");
});

// Forme statique, après Schema::create (terminer par ->create()) :
Rls::enable('notes');
Rls::expose('notes', ['authenticated', 'anon']);
Rls::policy('notes', 'notes_public')->for('select')->to('anon')->using('is_public')->create();
Rls::policy('notes', 'notes_mfa')->restrictive()->for('all')->to('authenticated')
    ->using("auth.aal() = 'aal2'")->create();
Rls::dropPolicy('notes', 'notes_public');
```

Un privilège indexé par son nom est limité à des colonnes (une politique de lignes ne
connaît pas les colonnes) : `Rls::expose('users', 'authenticated', ['select', 'update' => ['first_name', 'email']])`
produit `grant select, update ("first_name", "email")`, et `Rls::revoke('users', 'authenticated', ['update'])`
retire un seul privilège. La même syntaxe vaut dans `rls.grants.exposed` /
`rls.grants.internal`, que `php artisan rls:sync-grants` réapplique telle quelle.

Une migration qui active la RLS (sans `FORCE`) sur des tables que l'application continue de
lire comme rôle de connexion, hors contexte (routes classiques, jobs, commandes), doit vérifier
que ce rôle garde toutes les lignes : propriétaire (ou membre du propriétaire) de chaque
table, superutilisateur ou `BYPASSRLS`. `Rls::assertConnectionRoleKeepsEveryRow(['notes'], 'les routes /api')`
lève une `RuntimeException` explicite (table, propriétaire, correctif) dans le cas contraire,
avant que les politiques ne rendent ces chemins aveugles ; une table absente est ignorée.

Les expressions `using()` / `withCheck()` sont du SQL brut : uniquement dans les migrations,
jamais depuis une entrée utilisateur. Entourez les appels d'un sous-select
(`(select auth.uid()) = user_id`) pour qu'ils soient évalués une fois par requête, et
indexez les colonnes utilisées. Évitez l'opérateur `?` de jsonb dans les politiques
exécutées via PDO (placeholder) : utilisez `auth.has_permission()` / `jsonb_exists()`.

### Appliquer le middleware

```php
Route::middleware(['auth:sanctum', 'rls'])->group(function () { /* … */ });
Route::middleware(['rls:web'])  // garde explicite pour résoudre l'utilisateur
```

Placez `rls` **après** l'authentification. Sans utilisateur, la requête tourne en `anon`.
Les écritures Laravel qui ont lieu après la réponse (sauvegarde de session, `afterCommit`,
`terminate`) s'exécutent hors contexte, sous le rôle de connexion.

### Jobs, commandes, tests

```php
Rls::asUser($user, fn () => Note::all());          // authenticated + claims de $user
Rls::asService(fn () => Note::query()->delete());   // service_role, contourne la RLS
Rls::as('authenticated', ['sub' => '42', 'app_metadata' => ['permissions' => ['x']]], fn () => …);
Rls::current()?->role; Rls::claims();               // contexte courant (null hors contexte)
```

Les jobs en file ne voient pas la requête : enveloppez leur `handle()` dans `Rls::asUser()`
ou `Rls::asService()` selon le besoin. Un job `dispatch()` sans `afterCommit()` est poussé
dans la transaction de la requête ; en file `sync` il s'exécute sous le rôle de l'utilisateur.

### Claims

`DefaultClaimsProvider` produit :

```json
{"iss": "…", "role": "authenticated", "sub": "42", "email": "…", "aal": "aal2",
 "session_id": "…", "is_anonymous": false, "iat": 1760000000,
 "app_metadata": {"provider": "email", "roles": ["admin"], "permissions": ["notes.read-all"]},
 "user_metadata": {}}
```

`session_id` et `aal` viennent des attributs de requête `auth.session_id` / `auth.aal`
posés par le package auth. Pour ajouter des claims : `DefaultClaimsProvider::extend(fn (array $claims, ?Authenticatable $user, ?Request $request) => $claims + ['tenant_id' => …])`
ou remplacez `rls.claims.provider` par votre implémentation de `ClaimsProvider`.

## Intégration pour les packages rest et storage

1. Ajouter l'alias `rls` au groupe de routes (après `auth:*`). Toute requête Eloquent / Query
   Builder du contrôleur tourne alors sous le rôle de l'utilisateur sur la connexion par
   défaut ; aucun code du package rls n'est nécessaire dans le contrôleur.
2. Les tables servies doivent être exposées (`Rls::expose('table')` dans leur migration ou
   `rls.grants.exposed`) et protégées par des politiques ; sans GRANT la base répond
   `42501 permission denied`, sans politique elle ne renvoie aucune ligne.
3. Pour une table interne au package (p. ex. `storage_objects`), écrire les politiques
   dans la migration du package (`$table->policy(...)`) et convertir `42501` / violation de
   politique (`QueryException` SQLSTATE 42501) en 401/403.
4. Hors requête HTTP (URL signée consommée sans session, job de nettoyage) : `Rls::asService()`
   ou `Rls::asUser($owner, …)`.
5. Les claims actifs sont lisibles côté PHP avec `Rls::claims()` et côté SQL avec `auth.jwt()`.

## Tests

`apps/api/tests/Feature/Rls` (base `app_test_rls`) : isolation entre utilisateurs via
Eloquent sous le middleware et en SQL direct, `anon` sans politique, `service_role`,
`auth.has_permission()` alimentée par spatie, contexte limité à la transaction, macros de
migration, no-op hors PostgreSQL, ressource Orion existante sous le middleware.

Les politiques des tables servies par `/rest/v1` (migration applicative
`add_rls_policies_to_rest_tables`, transcription des politiques Orion) sont prouvées par
`RestTablePoliciesTest` (SQL direct sous `SET LOCAL ROLE authenticated` + claims, `anon`,
`service_role`, routes `/api` classiques, UPDATE limité aux colonnes de profil sur `users`,
garde de propriété de la migration, réversibilité) et `RestRowLevelSecurityTest`
(table `directory` = `users` avec une politique Orion permissive : seule la RLS filtre).
