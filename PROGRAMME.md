# Programme de construction — Supabase-Laravel

15 octobre 2026 · Jesus Ekie

Document de référence en ligne : https://claude.ai/code/artifact/37b5a508-b41c-45c6-acb3-cd3820149c11

## Résumé

Le socle « Supabase-Laravel » se construit à partir de ressurex-init, et non de zéro. Environ la moitié des briques sont à garder, le reste à améliorer ou à refaire en reprenant la conception de Supabase, écrite en Laravel et Angular propres.

Décisions de départ :

- **Base unique : PostgreSQL.** ressurex-init tourne sous MySQL. La sécurité par ligne (RLS), le temps réel par la base et la recherche vectorielle exigent Postgres, donc la migration est la première étape technique.
- **Ta session par cookie est gardée.** Le cookie de session HttpOnly + CSRF (Sanctum) est plus sûr que le choix de Supabase côté navigateur (jetons lisibles par JavaScript ou stockés dans `localStorage`). On garde ce mode pour l'Angular et on y ajoute ce que Supabase fait mieux : sessions par appareil, révocation, second facteur porté par la session.
- **Des jetons JWT en plus, pour les autres clients.** Mobile, API externes et accès direct à Postgres ont des jetons courts signés ES256 avec rafraîchissement rotatif, comme Supabase.
- **Tout est module.** Chaque brique (auth, données, temps réel, stockage, fonctions, admin) devient un package Laravel et une librairie Angular dans un monorepo. Le chat sera le premier module construit dessus.
- **On ne copie pas les langages de Supabase.** Ses services sont en Go, Elixir, Haskell et TypeScript. On reprend leur conception (schémas, règles, flux), réécrite en PHP et TypeScript.
- **API de données 100 % Laravel** : endpoint `/rest/v1/{table}` à la syntaxe PostgREST, avec Orion comme moteur.

## Urgences à corriger avant tout

- [ ] **Révoquer le jeton GitHub** présent dans l'historique de ressurex-init (`docker-compose.yaml` du front), puis le purger de l'historique Git.
- [ ] **Changer l'`APP_KEY`, les mots de passe base et Redis et les clés Pusher** présents dans les fichiers d'exemple locaux du backend de ressurex-init.
- [x] **Second facteur par email lié à la session** (et non plus à l'utilisateur) : corrigé dans supabase-laravel.
- [x] **Règle de mot de passe « exactement 8 caractères »** : remplacée par un minimum de 12, côté Angular comme côté API (`Password::defaults()` n'était pas réglé et `/api/users` acceptait n'importe quel mot de passe ; corrigé, avec HIBP).
- [x] **Cookie de session `secure` et `CORS_ALLOWED_ORIGINS`** : configurables, documentés.
- [x] **Blocage de compte** : corrigé, avec le drapeau `is_blocked` dans la réponse 403.
- [x] **Aperçu Word par Google (gview)** : retiré lors du nettoyage du front.
- [x] **Seconde route `/broadcasting/auth`** : supprimée, la route unique passe par l'OTP.
- [x] **Canaux temps réel publics** `menus` et `global-backup-status` : rendus privés ; les menus partent en une seule diffusion par écriture, sans l'arbre des menus.
- [ ] **Changer le mot de passe de la base `supabaselaravel`** (partagé en clair dans la conversation).

## Architecture cible

Trois couches : des clients Angular partagés, des packages Laravel, et une base PostgreSQL unique qui applique les règles d'accès.

```
Angular (apps/web) : AuthClient · DataClient · RealtimeClient · StorageClient
        │  cookie HttpOnly + CSRF (Angular), JWT court (mobile, API)
        ▼
Laravel (apps/api + packages/)
  Middleware : session ou JWT → SET LOCAL ROLE + claims → RLS
  auth · rest (moteur Orion) · rls · storage · realtime · tâches
        │  une transaction par requête, au rôle de l'utilisateur
        ▼
PostgreSQL 18 (RLS, auth.uid(), jsonb, pgvector) · Redis · MinIO / S3
```

Toute requête passe par le même middleware, qui exécute la requête SQL sous le rôle de l'utilisateur : l'API, le temps réel et le stockage sont donc protégés par les mêmes politiques RLS.

## Programme par phases

### Phase 0 — Assainir

- [x] Reporter les correctifs génériques d'eCJ-UEMOA : intégrés directement dans supabase-laravel ; ressurex-init reste une base inchangée.
- [x] Retirer le code métier et les restes : formulaire juridique, chat non routé, restes Vex, fichiers parasites, 16 dépendances npm.
- [x] Corriger les classes manquantes et la suppression de dossiers au démarrage.
- [ ] Traiter les urgences restantes ci-dessus.

**Terminé quand** les projets démarrent, les tests passent et un scan de secrets (gitleaks) ne trouve plus rien.

### Phase 1 — Fondations

- [x] Monorepo `D:\supabase-laravel` : `apps/api`, `apps/web`, `packages/`, historique Git conservé.
- [x] PostgreSQL : base par défaut, image de production et sauvegardes `pg_dump` 18 (même version majeure que le serveur).
- [x] JSON des modules dynamiques en `jsonb` avec index GIN.
- [x] Docker Compose de développement : PostgreSQL 18 + pgvector, Redis, MinIO, Mailpit, Soketi.
- [x] CI sur chaque PR : tests API sur Postgres, build du front, gitleaks, Pint, Larastan.
- [x] Larastan installé, baseline générée (285 erreurs existantes) ; packages au niveau 8.
- [x] Monter Angular à la dernière version stable : 17 → 22.2 (TypeScript 6, builder `@angular/build`, Material 22, Formly 11), une majeure par commit ; intercepteurs fonctionnels, `inject()`, nouveau control flow partout (`src/app` et `src/@vex`), `input()`/`output()`/`viewChild()` par les schematics officiels. Reste : passer les ~100 composants `ChangeDetectionStrategy.Eager` en `OnPush`, ESLint 10 et `@types/node` 22, mat-select-search / ngx-otp-input 1.x toujours en `--legacy-peer-deps`.
- [x] Ajouter ESLint côté Angular : angular-eslint 17 dans la CI, 0 erreur, dette de 299 avertissements plafonnée (`maxWarnings`, à baisser à chaque remboursement).
- [x] Build du front réparé en CI : `engine.io-client` avait été figé en 6.6.6 pour TypeScript 5.2 ; l'ancrage est retiré depuis la montée en TypeScript 6.
- [x] Réparer `ng test` : `karma.conf.js` aligné sur les plugins du builder Angular (plus de `karma-coverage-istanbul-reporter`), 5 specs réparées (HttpClient, TranslateStore, Router, stubs AuthService / WebsocketService), `npm test -- --watch=false --browsers=ChromeHeadlessCI` dans le job web de la CI.
- [ ] Couverture `ng test --code-coverage` : exige `karma-coverage` (non installé, aucune nouvelle dépendance pour l'instant).
- [ ] Réparer `ng test` : `karma.conf.js` charge `karma-coverage-istanbul-reporter`, absent de `package.json`.
- [ ] Spec `ChangePasswordComponent should create` (`src/app/auth/change-password`) cassée : aucun fournisseur `HttpClient` dans son `TestBed` (vue en lançant les specs `auth/**` avec une config Karma hors dépôt).

**Terminé quand** `docker compose up` démarre tout le socle et la CI est verte.

### Phase 2 — Auth (`packages/auth`)

- [x] Table `auth_sessions` : appareil, IP, dernière activité, inactivité et durée maximale, `aal`.
- [x] Liste et révocation des appareils ; déconnexion locale, globale ou des autres appareils.
- [x] Facteurs MFA : TOTP, email, codes de secours ; niveau `aal1` / `aal2` porté par la session. SMS à faire.
- [x] JWT ES256 courts + refresh rotatif avec détection de réutilisation, endpoint JWKS, rotation des clés.
- [x] Lien magique ; Socialite et passkeys préparés comme points d'extension. Connexion anonyme à faire.
- [x] Contrôle HIBP, ré-authentification pour les actions sensibles, journal d'auth.
- [x] Points d'extension (événements Laravel) équivalents aux hooks d'auth de Supabase.
- [x] Côté Angular : `AuthClient` (session en signaux, `onAuthStateChange`, synchro entre onglets par `BroadcastChannel`), écrans TOTP (ajout avec QR code, challenge `aal2` à la connexion et pour les actions qui l'exigent), gardes qui lisent le store. Reste à migrer : voir `apps/web/src/app/core/auth-client/README.md`.

**Terminé quand** un mot de passe volé seul ne suffit plus à ouvrir une session MFA, test à l'appui.

### Phase 3 — Autorisation et RLS (`packages/rls`)

- [x] Middleware `rls` : transaction par requête, `SET LOCAL ROLE` et `request.jwt.claims` ; actif sur `/rest/v1`.
- [x] Fonctions SQL `auth.uid()`, `auth.jwt()`, `auth.role()`, `auth.has_permission()` et rôles `anon`, `authenticated`, `service_role`.
- [x] Helpers de politiques RLS dans les migrations (`Rls::policy()`, macros Blueprint).
- [x] Permissions Spatie publiées dans les claims.
- [x] Écrire les politiques RLS table par table pour les tables servies par `/rest/v1` (users, roles, permissions, categories, countries, menus, modules), UPDATE de `users` limité aux colonnes de profil, garde sur le propriétaire des tables ; tests via `/rest/v1` et en SQL direct.
- [x] Politiques RLS des tables restantes : `module_records`, `documents`, `notifications`, `activity_log`, `job_statuses`, `temporyfiles`, `user_languages`, `otps` et `personal_access_tokens` (lecture par le propriétaire seulement) (migration `add_rls_policies_to_api_tables`, tests en SQL direct). Chat non routé, `employees`, `preferences`, `media` : documentés dans la migration, sans politique.
- [ ] Matrice rôles × permissions dans l'admin.
- [ ] Option multi-organisation : `tenant_id` + RLS.

**Terminé quand** des tests de politiques prouvent qu'un utilisateur ne lit aucune ligne d'un autre, même via une requête SQL directe.

### Phase 4 — API de données (`packages/rest`)

- [x] Endpoint `/rest/v1/{table}` à la syntaxe PostgREST, Orion comme moteur (politiques, validations, hooks).
- [x] Filtres avec opérateurs, `or`/`not`, sélection de colonnes, relations imbriquées, tri, `Range` et `count`, upsert.
- [x] Tables non exposées par défaut (`config/rest.php`) ; erreurs au format PostgREST.
- [x] `DataClient` Angular `from<T>()` qui renvoie `{data, error, count}`.
- [x] Schéma OpenAPI et types TypeScript générés : `php artisan rest:openapi [--types=...]`, `GET /rest/v1/` limité aux tables que l'appelant peut lister, `DataClient.from('table')` typé, types vérifiés en CI.
- [x] Déplacer les notifications des Resources vers des observers : elles partent aussi via `/rest/v1`, après commit seulement.
- [x] Déplacer aussi le journal d'activité (`activity()->log()`) hors de `UsersResource` et `MenuResource` (règle 2) : écrit par les observers après commit, avec l'auteur comme causer.

**Terminé quand** une nouvelle table avec ses politiques est utilisable depuis Angular sans écrire de contrôleur.

### Phase 5 — Temps réel (`packages/realtime`)

- [x] ~~Reverb à la place de Soketi~~ : décision du 16 octobre 2026, on garde Soketi (déjà en place sur le serveur de dev, 192.168.1.13:6001).
- [ ] App Soketi dédiée à supabase-laravel : aujourd'hui l'app d'ecjuemoa est partagée, donc ses canaux privés de même nom aussi.
- [x] Changements de la base diffusés par une outbox transactionnelle (triggers + LISTEN/NOTIFY), filtrés par les politiques RLS : `packages/realtime`, `php artisan realtime:listen`, tables publiées opt-in dans `config/realtime.php` (aucune par défaut).
- [x] Broadcast entre clients et présence, canaux privés autorisés par règles (`presence-realtime.room.{room}`, `POST /realtime/v1/broadcast`).
- [x] `RealtimeClient` Angular : `channel().on()` en Observable, cycle de vie lié à la session (`apps/web/src/app/core/realtime-client`) : `postgres_changes` rejoint `private-realtime.{table}` + `private-realtime.user.{id}` en une opération, salles (présence `track/untrack/presenceState`, broadcast par `POST /realtime/v1/broadcast`), canaux applicatifs privés, `removeChannel/removeAllChannels` ; un seul Echo partagé avec `WebsocketService` ; `menus` et `global-backup-status` migrés.
- [x] Pusher user authentication : `pusher.signin()` côté client, `POST /api/broadcasting/user-auth` (mêmes gardes que `/api/broadcasting/auth`) ; le blocage d'un compte appelle `terminate_connections` (`Realtime::terminateConnections`, `ConnectionTerminator`, try/catch journalisé).
- [ ] Migrer les canaux restants de `WebsocketService` (`user.{id}`, `App.Models.User.{id}`, `presence-online-users`) et le démarrage par `AuthService` vers le `RealtimeClient` (voir `core/realtime-client/README.md`).
- [ ] Charger pusher-js depuis npm plutôt que par le `<script>` CDN d'`index.html` (`window.Pusher`).

**Terminé quand** une insertion en base apparaît en direct chez les seuls utilisateurs autorisés à la voir.

### Phase 6 — Stockage (`packages/storage`)

- [x] Tables `storage_buckets` et `storage_objects`, buckets publics et privés, limites de taille et de type réel.
- [x] URL signées, upload reprenable TUS 1.0, transformations d'images (GD).
- [x] `StorageClient` Angular façon supabase-js.
- [x] Activer le mode RLS du stockage avec ses politiques (`/storage/v1` sous le middleware `rls`, politiques de `storage_buckets`, `storage_objects`, `storage_resumable_uploads`) ; FilePond branché sur le `StorageClient` (mode `storage` du champ `file`, la valeur est une référence `{bucket, path}`).
- [x] Côté API, consommer les références d'objets envoyées par le champ `file` : règle `StorageObjectRef` (objet existant, propriétaire, lu sous le rôle de l'appelant), trait `HasStorageObjects` + table polymorphe `storage_object_links` avec ses politiques RLS, remplacement = ancien objet détaché (orphelin), `storage:prune-orphans` planifié ; branché sur `users.photo` (/api et /rest/v1, `photo_ref` dans la ressource), tests `StorageObjectLinksTest`.
- [ ] Brancher le champ `file` (mode `storage`) sur le formulaire de profil Angular (envoyer `photo` comme référence, relire `photo_ref`) et migrer les autres entités à fichiers (`documents`, médias Spatie) vers les références.

**Terminé quand** un fichier privé n'est accessible que par URL signée ou par son propriétaire.

### Phase 7 — Fonctions, tâches et webhooks

- [x] Horizon : `laravel/horizon` installé, `config/horizon.php` avec un superviseur par famille de files (`app` : default/high/low, `media` : `media_queue`, `backups` : `SimpleBackupJob::QUEUE`), tableau de bord `/horizon` réservé aux administrateurs non bloqués (`HorizonServiceProvider`, sans contournement `local`, test `HorizonAccessTest`), `horizon:snapshot` planifié ; production : service s6 `horizon` à la place des deux `queue:work` (image tout-en-un, documenté dans `production/docker-compose.yaml`), assets copiés dans le Dockerfile.
- [x] Historique des jobs : `job_statuses` complétée (uuid, connexion, durée, erreur, résumé de charge utile) et alimentée pour tout job par `RecordJobHistory` sur les événements de file (les Trackable gardent leur ligne unique) ; `GET /api/admin/jobs[/{id}]` (Form Request + Action + Resource, filtres statut/file/connexion/classe/propriétaire/période), tests `JobHistoryTest`.
- [x] File `media_queue` réellement écoutée : superviseur Horizon `media` en production, `composer run dev` lance un `queue:listen --queue=media_queue` en local.
- [x] Tâches planifiées gérables depuis l'admin (équivalent Supabase Cron, https://supabase.com/docs/guides/cron) : package `packages/cron` (tables `cron_jobs` / `cron_job_runs`, enregistrement dans le Scheduler depuis la table à chaque tick, exécution mise en file, liste blanche de commandes/jobs, `cron:prune`), `/api/cron/jobs` CRUD + exécution manuelle + historique réservés aux administrateurs, expression validée par `dragonmantank/cron-expression` (déjà présent), RLS admin seulement (`add_rls_policies_to_cron_tables`, test `CronTablePoliciesTest`), tests `CronJobApiTest` / `CronSchedulerTest` (horloge figée, fuseaux, liste blanche, 403).
- [ ] Horizon : vérifier sur le serveur Dokploy que le service s6 `horizon` démarre (ext-pcntl/posix de l'image) et que `/horizon` répond derrière Nginx ; `horizon:terminate` n'est pas appelé au déploiement (le conteneur redémarre).
- [ ] Historique des jobs : sous le pilote `sync` la file enregistrée est « sync » (`SyncJob::getQueue()`), le propriétaire n'est connu que par `JobQueued` (absent en `sync`) ; purge de `job_statuses` à prévoir (aucune rétention aujourd'hui).
- [ ] Cron : aucune classe de job de l'application n'est encore dans `allowed_jobs` (constructeurs avec `User`) ; écran Angular d'administration des tâches et de l'historique des jobs à faire en phase 9.
- [ ] Webhooks déclenchés par les changements de la base, signature HMAC.
- [ ] Sauvegarde `pg_dump` planifiée et procédure de restauration testée.
- [ ] Horizon, historique des jobs, file `media_queue` réellement écoutée.
- [ ] Tâches planifiées gérables depuis l'admin (équivalent Supabase Cron).
- [x] Webhooks déclenchés par les changements de la base, signature HMAC (`packages/webhooks` : second consommateur de l'outbox realtime, payload façon Supabase, `X-Webhook-Signature: t=…,v1=…`, tentatives à backoff, historique, rejeu, `/api/webhooks` admin, anti-SSRF).
- [x] Sauvegarde `pg_dump` planifiée et procédure de restauration testée (`backup:clean` + `backup:run` planifiés, `backup:restore` dans une base nommée, `docs/RESTAURATION.md`, exercice dans `tests/Feature/Backup`).
- [ ] Webhooks : CI avec `postgresql-client` de la version du serveur pour que l'exercice de restauration ne soit plus ignoré ; écran d'administration des webhooks (Angular).

**Terminé quand** une restauration depuis la dernière sauvegarde a été faite avec succès.

### Phase 8 — Vecteurs et IA

- [x] Extension pgvector, colonnes d'embeddings, recherche par similarité dans l'API de données : `packages/vector` (migration `create extension if not exists vector`, `$table->vector()` + `hnswIndex()` / `ivfflatIndex()`), `POST /rest/v1/rpc/match_{table}` dans `packages/rest` (arguments de `match_documents` de Supabase + `query_text`, `column`, `metric` ; sous le middleware `rls`).
- [x] Embeddings calculés automatiquement par job quand une ligne change : contrat `EmbeddingProvider` (drivers `fake`, `ollama`, `openai`-compatible), `config/vector.php` (tables, colonnes sources, dimension), listener Eloquent → job `RefreshEmbedding` (file `embeddings`, après commit, rôle de service, hash du texte source), `php artisan vector:sync`.
- [ ] Table d'exemple de l'application (`documents.name+description`) : la migration et la config `vector.tables` attendent un Postgres de dev/CI avec pgvector pour tous (le scénario complet tourne sur la table de test `vector_articles`).
- [ ] Recherche sémantique côté Angular : `DataClient.rpc('match_{table}', {...})` typé.

**Terminé quand** une recherche sémantique fonctionne sur une table d'exemple.

### Phase 9 — Studio d'administration (Angular)

- [x] Utilisateurs — invitation : `POST /auth/v1/admin/invite` (admin + `auth.reauth`, compte non confirmé, lien signé à usage unique de 24 h, réinvitation, `users.invited_by/invited_at`), acceptation par `POST /auth/v1/verify {type: invite}` ; Angular : formulaire d'invitation et colonne « invité / accepté » sur `/index/users`, page publique `/auth/invite` (source : `auth.admin.inviteUserByEmail`).
- [x] Utilisateurs — sessions : `GET/DELETE /auth/v1/admin/users/{user}/sessions[/{id}]` ; onglet Sessions de `/index/studio/users/:slug` (appareil, IP, dernière activité, révoquer une / toutes).
- [x] Utilisateurs — réinitialisation MFA : bouton avec confirmation sur la même page (`DELETE /auth/v1/admin/users/{user}/factors`), inscrite au journal d'activité (`App\Listeners\RecordUserAdministration`, comme l'invitation, les révocations et les bans).
- [x] Utilisateurs — bannissement temporaire : `users.banned_until`, `POST /auth/v1/admin/users/{user}/ban {duration}` et `/unban`, refus `user_banned` à la connexion, au rafraîchissement et sur toute requête, sessions / jetons / connexions temps réel fermés (`HandleBlockStatusChange::closeAccess`), fin automatique par comparaison de date ; Angular : 1 h / 24 h / 7 j / personnalisé, « banni jusqu'au » (source : `auth.admin.updateUserById` `ban_duration`).
- [ ] Utilisateurs — restes : la réauthentification du studio ne propose que le mot de passe (pas encore le second facteur de `POST /auth/v1/reauthenticate`) ; pas d'écran pour lister / annuler les invitations en attente ni de filtre « invités » / « bannis » dans la liste ; rôles invitables figés dans `supabase-auth.invite.allowed_roles` (`user`, `admin`) ; un compte banni déjà connecté est rejeté par l'API mais l'application Angular ne lui affiche pas encore de page dédiée (comme `/user-blocked`) ; pas de page Angular pour le lien magique (`/auth/magic-link`).
- [x] Éditeur de tables (liste générique) : `/index/studio/tables` (`pages/studio/tables`), catalogue par `GET /rest/v1/admin/tables` et politiques RLS par `GET /rest/v1/admin/tables/{table}/policies` (admins seulement, colonnes `$hidden` jamais décrites) ; grille paginée (`count=exact`), triée, filtrée (eq, neq, gt, gte, lt, lte, ilike, is null), recherche, insertion / modification / suppression par `DataClient.from(table)` sous le rôle RLS de l'administrateur, export CSV de la page. Source : https://supabase.com/docs/guides/database/tables.
- [ ] Éditeur de tables, restes : édition en ligne dans la cellule (aujourd'hui par dialogue), filtre `in` et filtres sur colonnes embarquées, export CSV de toutes les pages, colonnes à afficher / masquer, écriture des politiques RLS (lecture seule aujourd'hui), tables sans clé primaire en lecture seule.
- [x] Explorateur de fichiers — buckets (`/index/studio/storage`) : liste, création/édition (public/privé, taille max, types MIME, `allow_member_uploads`), vidage et suppression avec confirmation, sur `core/storage-client`.
- [x] Explorateur de fichiers — objets (`bucket/:bucket?prefix=`) : navigation par préfixe, fil d'Ariane, taille/type/date/propriétaire, aperçu image (`render/image` signé), téléchargement par URL signée, envoi (glisser-déposer, TUS au-delà de 6 Mo), nouveau dossier, renommer/déplacer/copier, suppression multiple, recherche par préfixe, tri serveur.
- [x] Explorateur de fichiers — politiques : `GET /storage/v1/admin/policies` (lecture seule de `pg_policies`, 403 non-admin, sous le rôle RLS de l'admin) et sa vue ; `object/list` renvoie `owner` (admin ou propriétaire seulement).
- [ ] Explorateur de fichiers, restes : copie d'un dossier entier et déplacement/copie vers un autre bucket depuis l'écran ; déplacement d'un dossier objet par objet côté navigateur (pas d'endpoint transactionnel) ; propriétaire affiché par identifiant (pas de nom) ; édition des politiques (lecture seule) ; libellé de menu ajouté sous `menu.studio-storage` (hors bloc `studio_storage`, la barre latérale lit `menu.<slug>`).
- [x] Studio › exploitation (`/index/studio/ops`, `apps/web/src/app/pages/studio/ops`, entrée de menu `studio-ops`, admin seulement) — réglages d'auth (https://supabase.com/docs/guides/auth/general-configuration) : `GET/PUT /auth/v1/admin/settings` (`packages/auth` : table `auth_settings`, cache, middleware `ApplyAuthSettings` en tête du groupe `api`, alias `auth.signup`) pour inscription ouverte, longueur minimale du mot de passe, MFA obligatoire pour les administrateurs, durées de session et de jetons, fournisseurs OAuth ; l'écran édite aussi les réglages généraux existants (`GET/POST /api/settings`) ; tests `AuthSettingsTest` (403, validation, prise en compte à la requête suivante).
- [x] Studio › journaux : une page qui unifie le journal d'activité (`GET /api/activity-logs`, filtres `causer_id` / `event` / `per_page` ajoutés derrière une Form Request, test `ActivityLogFiltersTest`), les livraisons d'un webhook (filtre de période ajouté) et les exécutions d'une tâche cron, avec filtres (période, utilisateur, type, statut) et détail.
- [x] Studio › jobs : historique `GET /api/admin/jobs` filtré (file, statut, classe, période), détail (erreur, durée, tentatives, charge utile), lien vers Horizon, relance d'un job échoué (`POST /api/admin/jobs/{job}/retry` = `queue:retry`, 409 s'il n'est plus dans `failed_jobs`, test `JobRetryTest`).
- [x] Studio › cron (écran d'administration des tâches de la phase 7) : CRUD sur `/api/cron/jobs`, activation, exécution immédiate, historique des exécutions, liste blanche en lecture, expression validée côté client et expliquée par `POST /api/cron/preview` (prochaines exécutions dans le fuseau de la tâche, test `CronPreviewTest`).
- [x] Studio › webhooks (écran d'administration de la phase 7) : CRUD sur `/api/webhooks` (table et événements pris dans `GET /api/webhooks/tables`, secret affiché une seule fois à la création et à la rotation), livraisons (statut, code HTTP, durée, tentative, détail), rejeu, envoi de test `POST /api/webhooks/{id}/test` (test `WebhookStudioApiTest`).
- [x] Studio › temps réel (`/index/studio/realtime`, `pages/studio/realtime`, entrée de menu `studio-realtime`, source : https://supabase.com/docs/guides/realtime/postgres-changes) : tables publiées (événements, visibilité row/table, colonnes masquées, abonnés actifs, état du déclencheur), publication / retrait d'une table, état de l'outbox (en attente, en échec avec `last_error`, diffusées), salles ouvertes. API `GET/POST/DELETE /realtime/v1/admin/publications` et `GET /realtime/v1/admin/outbox/stats` (`packages/realtime`, rôles de `realtime.admin_roles`) ; les publications créées depuis l'écran vivent dans `realtime_publications` (politiques RLS administrateur), fusionnées avec `config/realtime.php` qui reste en lecture seule et l'emporte ; tables du paquet et tables inconnues refusées ; tests `PublicationAdminTest`.
- [x] Studio › vecteurs (`/index/studio/vector`, `pages/studio/vector`, source : https://supabase.com/docs/guides/ai) : état de pgvector (installée / disponible / absente), fournisseur d'embeddings et dimension, tables de `vector.tables` (sources → colonne, lignes avec / sans embedding), bouton « recalculer » (un job `RefreshEmbedding` par ligne), essai de recherche sémantique par `rpc/match_{table}`. API `GET /vector/v1/admin/status` et `POST /vector/v1/admin/tables/{table}/reindex` (`packages/vector`, 409 sans pgvector) ; tests `VectorAdminTest`.
- [x] Studio › sauvegardes (`/index/studio/backups`, `pages/studio/backups`) : archives du disque de sauvegarde (nom, taille, date), lancement avec statut temps réel (carte `pages/backup` reprise), téléchargement par lien signé de 5 minutes, planification et rétention lues dans `config/backup.php`, rappel de la restauration en console (`docs/RESTAURATION.md`). API `GET /api/backup/archives`, `POST /api/backup/archives/{name}/link`, `GET …/download` (route `signed`, nom pris dans la liste : pas de traversée de chemin) ; tests `BackupArchivesTest` ; `/index/backup` redirige vers le nouvel écran.
- [ ] Studio › temps réel, vecteurs, sauvegardes, restes : écrans non vérifiés dans un navigateur (specs Karma et build seulement) ; une publication créée depuis l'écran n'a ni option `can` ni `model` (réservées à la config) et ne se modifie pas (retirer puis republier) ; le registre des publications est relu à chaque passe du listener mais reste en mémoire le temps d'un processus HTTP persistant (Octane) ; pas de relance ni de purge des entrées d'outbox en échec depuis l'écran ; abonnés comptés par table, sans la liste des utilisateurs ; « recalculer » met en file un job par ligne dans la requête (lent sur une très grande table) et force le recalcul ; pas de suivi de l'avancement de l'indexation ; `vector.tables` et le fournisseur ne se modifient que dans la config ; l'essai de recherche n'envoie ni seuil ni métrique ; pas de suppression d'archive ni de restauration depuis l'écran (voulu pour la restauration) ; la procédure de restauration est citée par son chemin dans le dépôt, sans lien cliquable ; le téléchargement passe par l'application (pas d'URL temporaire du disque S3) ; la carte de sauvegarde reste aussi sur la page Paramètres.
- [ ] Studio › exploitation, restes : « inscriptions fermées » non appliqué au callback OAuth (`/auth/v1/callback` : le resolver de l'application doit consulter `AuthSettings::signupEnabled()`, documenté dans `packages/auth/README.md`, non testé) ; surcharges d'auth non appliquées en console / jobs ; temps réel sur les journaux (aucune table publiée dans `config/realtime.php`, `cron_job_runs` / `webhook_deliveries` / `activity_log` ne sont pas servies par `/rest/v1`) ; journal d'activité paginé par `/api/activity-logs` et non par le `DataClient` pour la même raison ; liste blanche cron modifiable seulement dans `config/cron.php` ; un seul journal à la fois (pas de fusion chronologique des trois sources, les API de livraisons et d'exécutions sont par webhook / par tâche) ; `auth_settings` sans politique RLS (comme les autres tables `auth_*`, non exposée par `/rest/v1`) ; le logo du site reste sur la page Paramètres ; écrans non vérifiés dans un navigateur contre une API locale (specs Karma et build seulement).

**Terminé quand** chaque brique du socle se configure sans toucher au code.

### Phase 10 — Premier module : le chat

- [x] Canaux publics et privés, messages directs, rôles de canal, fils, non-lus, fichiers, mentions avec notification, réactions, épinglage, recherche, présence et « écrit… », construits uniquement avec les briques du socle : RLS sur toutes les tables `chat_*` (migration `create_chat_tables`), diffusion par l'outbox de `packages/realtime` (`php artisan realtime:listen` doit tourner) et salles `chat-{canal}` / `chat-lobby`, pièces jointes dans le bucket `chat-attachments` de `packages/storage`. API `/api/chat`, écran `/index/chat`.
- [ ] Restent hors périmètre : appels audio/vidéo, fédération, bots et intégrations, accusés de lecture par message, notifications push, messages programmés, modération avancée.

**Terminé quand** le chat tourne sans code d'infrastructure propre : c'est la preuve que le socle est réutilisable.

## Règles de code « Laravel très propre »

1. **Un package par brique**, avec son service provider, sa config publiable, ses migrations et ses tests. Une brique ne dépend d'une autre que par une interface (contrat).
2. **Contrôleurs minces** : une Form Request valide, une classe Action fait le travail, une Resource met en forme. Aucune écriture en base ni envoi de notification dans une Resource.
3. **Objets de données typés** (DTO) entre les couches ; `declare(strict_types=1)` partout ; PHPStan au niveau maximal pour les packages.
4. **Transactions explicites** pour toute écriture multiple ; la RLS s'applique dans la même transaction.
5. **Un seul format d'erreur** pour toute l'API : code machine, message, détails par champ.
6. **Pas de secret dans le dépôt** : variables d'environnement, `env:encrypt` pour le partage, clés qui tournent.
7. **Tests obligatoires** pour chaque règle de sécurité : politiques RLS, sessions, MFA, URL signées. Les tests tournent sur une base dédiée, jamais sur `supabaselaravel`.
8. **Côté Angular** : composants autonomes, signaux, intercepteurs et gardes fonctionnels, un client par brique (`AuthClient`, `DataClient`, `RealtimeClient`, `StorageClient`), erreurs renvoyées comme valeurs `{data, error}`.
9. **Chaque fonctionnalité reprise de Supabase cite sa source** (fichier ou page de doc), pour que la veille sache quoi comparer.

## Veille Supabase

Une tâche planifiée lira chaque mois le changelog et les versions GitHub de Supabase, puis remettra un bilan des nouveautés à reprendre en Laravel.

- **Base de comparaison** : l'inventaire Supabase du projet et la liste des fonctionnalités du socle.
- **Contenu du bilan** : nouveautés de la période, celles déjà couvertes, celles à ajouter avec leur équivalent Laravel et Angular, et les changements de sécurité à reporter en priorité.
- **À trancher** : la fréquence (mensuelle proposée) et la création de la tâche.
