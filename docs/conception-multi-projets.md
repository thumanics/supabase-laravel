# Conception : plusieurs projets isolés sur une même installation

Document de conception, sans code. Il traite le point **B** de `features-next.md` : « plusieurs clients isolés sur une même installation ». C'est la condition de l'abonnement, de l'hébergement mutualisé et de l'API de gestion (n° 20).

Convention : ce qui est marqué **(à créer)** n'existe pas. Le reste a été lu dans le code et est cité avec son chemin. Ce qui n'a pas pu être confirmé est marqué **non vérifié**.

**Décisions retenues** (le propriétaire a laissé le choix) : une base PostgreSQL par projet ; adresses `<ref>.exemple.com` et `console.exemple.com` ; pas de clé publiable obligatoire côté navigateur, clé secrète pour le serveur à serveur ; Phoenix pour le temps réel des nouveaux projets ; purge 30 jours après suppression avec sauvegarde finale ; restauration à un instant donné réservée à la plateforme au début ; registre et organisations minimales dans la console v1, plans avec l'API de gestion ; accès d'un administrateur de la plateforme au studio d'un projet par jeton de passage court journalisé ; clé de chiffrement par projet protégée par la clé de l'installation.

---

## 1. Objectif et périmètre

Un **projet** est l'équivalent d'un projet Supabase. Il a :
- ses données ;
- ses utilisateurs et leurs sessions ;
- ses fichiers et son temps réel ;
- ses réglages (Configuration, Modules de la plateforme, modèles d'e-mails) ;
- ses clés de signature et ses clés d'API.

Un **administrateur de la plateforme** crée, suspend, réactive et supprime des projets depuis une console. L'API de gestion et la facturation se brancheront ensuite sur le même registre.

**Hors périmètre :**
- La « multi-organisation » *à l'intérieur* d'un projet (`tenant_id` + RLS, `docs/PROGRAMME.md`). Elle reste possible dans un projet.
- Un code différent par projet. Tous les projets exécutent le même code et les mêmes migrations : les ressources REST sont déclarées en code (`apps/api/config/rest.php`, contrôleurs Orion). Ce qui varie, ce sont les données, les règles ajoutées depuis le studio, les modules d'exécution, les tâches planifiées et les réglages.

## 2. Ce que le code impose

| Élément | Chemin | Conséquence pour le multi-projets |
| --- | --- | --- |
| Rôles `anon`, `authenticated`, `service_role` | `packages/rls/database/migrations/2026_10_16_000000_create_rls_foundations.php` | Communs à tout le cluster, créés une seule fois, jamais supprimés. Leurs droits (GRANT) valent base par base. |
| `auth.uid()` en `bigint` | même fichier, `rls.uid_type` | L'utilisateur n° 5 existe dans chaque projet. Une règle `user_id = auth.uid()` ne distingue pas les projets. |
| Contexte RLS | `packages/rls/src/RlsManager.php` | `SET LOCAL ROLE` et claims par transaction, sur **une** connexion (`rls.connection`). Compatible avec un pooler en mode transaction. |
| Ajout de claims | `DefaultClaimsProvider::extend()` | Point d'accroche prévu pour un claim `ref`. |
| Jetons d'accès | `packages/auth/src/Services/TokenService.php`, `KeyManager.php` | `iss` vient d'`APP_URL`. Les clés ES256 sont stockées en base, donc propres à chaque base. |
| Session navigateur | `config/session.php` (`SESSION_DOMAIN`), `config/sanctum.php` (`stateful`) | Cookie Sanctum. Les domaines « stateful » et CORS (`config/cors.php`) sont des listes fixes. |
| Cache, sessions, files | `.env.example` : `CACHE_STORE=redis`, `SESSION_DRIVER=redis`, `QUEUE_CONNECTION=redis`, un seul `REDIS_PREFIX` | Clés de cache, de limiteurs (20 `RateLimiter::for`) et de verrous sans notion de projet. |
| Réglages | `app/Services/Studio/PlatformSettings.php` | Lus en base, copiés dans la config par `apply()`, qui sait remettre les valeurs d'origine. Clé de cache unique. Certains réglages demandent un redémarrage (`EFFECT_RESTART`). |
| Stockage | `packages/storage/src/Models/StorageObject.php`, `Support/UrlSigner.php` | Une seule racine de disque. **L'URL signée porte `bucket/nom`, signée par une clé tirée d'`APP_KEY` : elle est valable sur un autre projet qui a le même objet.** |
| Médias | `config/media-library.php` (`DefaultPathGenerator`) | Chemins nommés par l'id du média : collision entre projets. |
| Temps réel, changements | `packages/realtime/src/Listener/NotificationListener.php`, service `realtime-listener` | Un `LISTEN` sur une connexion, un seul processus. |
| Soketi | `docker-compose.yml` (application `app`) | Canaux `private-user.{id}` : **mélange entre projets** sur une même application Soketi. |
| Phoenix (Supabase Realtime) | `production/realtime-phoenix/`, `app/Services/Chat/PhoenixRealtime.php` | Déjà multi-locataire : un secret JWT et une base par locataire. |
| Tâches planifiées | `packages/cron/src/Scheduling/ScheduleRegistrar.php`, `routes/console.php` | Lit `cron_jobs` d'une seule base. Une douzaine de commandes planifiées globales. |
| Files | `config/horizon.php` | Six superviseurs partagés. |
| Studio | `Studio/SqlController.php`, `ConnectionsController.php`, `DatabaseStatusController.php`, `PolicyController` | L'éditeur SQL s'exécute **sous le rôle de connexion**. Les écrans Connexions et État filtrent déjà par `current_database()`. L'éditeur de règles exécute du DDL. |
| Restauration à un instant donné | `production/postgres-ha/scripts/backup-loop.sh` | pgBackRest restaure **le cluster entier**, sur place. |
| Synchronisation hors ligne | `packages/sync/src/Journal/Epoch.php`, `Support/Cursor.php` | L'époque inclut l'oid de la base. Journal et curseurs par base. IndexedDB par origine. |
| État des processus | fournisseurs de services | 49 `singleton`, environ 50 propriétés statiques. Les workers Horizon vivent longtemps. |
| Volume | migrations | Environ 97 tables, 57 index uniques, 82 règles RLS, 213 appels `DB::`, 182 références à `public.` dans 23 fichiers. |

## 3. Les trois options, coût réel ici

| Critère | 1. Une base par projet | 2. Un schéma par projet | 3. Tables partagées + `project_id` |
| --- | --- | --- | --- |
| Changements dans les tables, règles, index | Aucun | 182 `public.` à réécrire, schéma `auth` dupliqué par projet | `project_id` partout, 57 index à élargir, 82 règles à réécrire, 213 `DB::` à vérifier |
| Rôles communs au cluster | Sans danger : les droits s'arrêtent à la base | **Dangereux** : `authenticated` voit les tables de tous les schémas | Correct si chaque règle teste `project_id` ; **un oubli expose un autre client** |
| Éditeur SQL, règles, Connexions | Fonctionnent tels quels (rôle de connexion propre au projet, non superutilisateur) | À restreindre par schéma | **Impossibles à offrir** à l'administrateur d'un projet |
| Migrations | N passages (parallélisés, base modèle pour les créations) | N passages | Un passage |
| Sauvegarde ou restauration d'un projet | `pg_dump` d'une base ; restauration ciblée par instance de travail puis échange | `pg_dump -n` | Quasi impossible |
| Suppression | `DROP DATABASE` après délai | `DROP SCHEMA` | `DELETE` sur 97 tables |
| Connexions | Une par base et par processus ; pooler au-delà de quelques dizaines de projets | Une base | Une base |
| Voisin bruyant | Limité | Faible isolation | Nulle |

## 4. Recommandation retenue

**Une base PostgreSQL par projet**, plus une base **plateforme** pour le registre, les administrateurs de la plateforme, les opérations et, plus tard, la facturation.

1. **L'isolation vient de PostgreSQL, pas de notre rigueur.** Les règles, les index et le studio complet restent valables sans modification.
2. **Le coût se concentre dans l'infrastructure** : contexte de projet par requête, tâche et commande ; provisionnement ; écoute du temps réel ; migrations en série. Code neuf, contenu et testable.
3. **Plusieurs briques sont déjà prêtes** : Phoenix multi-locataire ; clés JWT, modèles d'e-mails, réglages et journal de synchronisation en base ; écrans du studio filtrés par `current_database()`.
4. **La reprise de l'existant se fait sans déplacement de données** : la base actuelle devient le projet 1.
5. **Les projets peuvent être répartis sur plusieurs clusters** sans refonte.

## 5. Architecture cible

```
            *.exemple.com (TLS joker)        console.exemple.com
                   |                                 |
        Nginx / Traefik  ------------------------------------------
                   |                                 |
   Angular (même build) : app + studio du projet   Angular : console plateforme
                   |                                 |
   API Laravel  ->  ResolveProject (hôte -> projet, registre en cache)
                   |
        ProjectContext::run(projet) (à créer)
           |-- connexions pgsql / pgsql_read / pgsql_log -> base du projet
           |-- préfixes cache / session / limiteurs / verrous
           |-- racine de disque stockage et médias, clé d'URL signée
           |-- PlatformSettings::apply() du projet, CORS, Sanctum, iss
           '-- locataire Phoenix du projet
                   |
   PostgreSQL : [plateforme] [p_ref1] [p_ref2] ... (un ou plusieurs clusters)
   Redis : files Horizon partagées (charge utile marquée du projet)
   Workers : Horizon (bascule de contexte par tâche),
             planificateur (déroulé projet par projet),
             realtime:listen --all (une connexion LISTEN par projet)
   Phoenix : un locataire par projet (<ref>.rt.exemple.com)
   Stockage : <racine>/projects/<ref>/... (projet 1 : racine actuelle)
```

## 6. Registre de la plateforme (base `plateforme`, à créer)

| Table | Colonnes principales |
| --- | --- |
| `projects` | `id` (uuid), `ref` (20 caractères `a-z0-9`, immuable, sous-domaine), `name`, `organization_id`, `status` (`provisioning`, `active`, `suspended`, `deleting`, `deleted`, `failed`), `db_host`, `db_port`, `db_name`, `db_username`, `db_password` (chiffré), `db_read_host`, `storage_root`, `cache_prefix`, `jwt_issuer`, `realtime_tenant`, `plan_id`, `last_migration`, `suspended_at`, `suspension_reason`, `purge_after`, horodatages |
| `project_domains` | `project_id`, `host` (unique), `kind` (`platform` / `custom`), `is_primary`, `verified_at` |
| `project_origins` | `project_id`, `origin` (CORS et Sanctum « stateful ») |
| `project_api_keys` | `id`, `project_id`, `kind` (`publishable` / `secret`), `prefix`, `hash`, `name`, `last_used_at`, `expires_at`, `revoked_at` |
| `project_secrets` | `project_id`, `key` (secret Phoenix, clé d'URL signée…), `ciphertext` |
| `project_operations` | `id`, `project_id`, `type` (`provision`, `migrate`, `suspend`, `resume`, `delete`, `purge`, `backup`, `restore`), `status`, `step`, `error`, `requested_by`, dates. Machine à états rejouable. |
| `platform_users` | administrateurs de la plateforme (garde séparée, second facteur obligatoire) |
| `organizations`, `organization_members` | propriétaires des projets (prépare la facturation) |
| `plans`, `project_usage_daily` | limites et consommation (taille de base, octets stockés, requêtes, messages temps réel, utilisateurs actifs) |
| `platform_settings`, `platform_audit_log` | réglages de l'installation, journal des actions |

## 7. Routage des requêtes

1. **Hôte d'abord.** Le middleware `ResolveProject` (à créer) est placé **avant** `HandleCors`. Il cherche l'hôte dans `project_domains` (cache mémoire et Redis 60 s, invalidé à chaque changement). Hôte inconnu : 404. Projet suspendu : 503 `project_suspended`. Projet en création : 503. L'en-tête `X-Project-Ref` n'est accepté que sur `console.exemple.com`, pour un administrateur de la plateforme authentifié.
2. **Mode mono-projet.** Avec `PROJECTS_MODE=single` (défaut), le résolveur renvoie toujours le projet construit depuis le `.env`, sans lire le registre : comportement actuel inchangé.
3. **`ProjectContext::run`** (requête, tâche, commande) : `database.default` sur `project_<ref>` (et `pgsql_read`, `pgsql_log`) ; `DB::purge` du projet précédent dans les workers ; préfixes de cache et de sessions ; racine des disques stockage et médias ; `iss` des jetons ; `PlatformSettings::apply()` et `PlatformFeatures` du projet ; origines CORS et Sanctum ; locataire Phoenix ; réinitialisation des instances « scoped ».
4. **Cookies.** `SESSION_DOMAIN` reste vide : le cookie est lié à l'hôte, donc à un seul projet.
5. **Front.** L'API est déduite de `location.host` (`/env.js` reste possible pour le projet 1). Le sous-domaine isole aussi IndexedDB, donc la copie hors ligne.
6. **TLS.** Certificat joker `*.exemple.com` (DNS-01) et `*.rt.exemple.com`. Domaines personnalisés plus tard, avec vérification.

## 8. Changements par composant

| Composant | Changement | Fichiers et zones |
| --- | --- | --- |
| Contexte (à créer) | `Project`, `ProjectContext`, `ResolveProject`, `ProjectRegistry` ; singletons à état passés en `scoped` | `app/Services/Projects/`, `bootstrap/app.php`, fournisseurs |
| RLS | Claim `ref` ; rôle de connexion propre à chaque projet, **jamais superutilisateur**, membre des trois rôles communs | `packages/rls`, provisionneur |
| Auth | `iss` = `https://<ref>.exemple.com/auth/v1` ; `JwtGuard` vérifie `iss` et `ref` ; clés publiables et secrètes | `TokenService.php`, `Guards/JwtGuard.php`, middleware `apikey` |
| Stockage | Racine `projects/<ref>/` ; **clé de `UrlSigner` dérivée par projet** et claim `ref` ; purges par projet | `UrlSigner.php`, `ObjectStore::disk()` |
| Médias, sauvegardes | Disques préfixés ; `backup:run` par base, archives `backups/<ref>/` | `config/media-library.php`, `config/filesystems.php`, `config/backup.php` |
| Files | Charge utile marquée `project_ref` ; contexte à `JobProcessing` ; étiquette Horizon ; tâche d'un projet suspendu relâchée | `AppServiceProvider`, `config/horizon.php` |
| Planificateur | Commandes « par projet » ; `ScheduleRegistrar` lit `cron_jobs` de chaque projet actif | `routes/console.php`, `packages/cron` |
| Temps réel | `realtime:listen --all` : un `LISTEN` par projet actif ; Phoenix un locataire par projet | `NotificationListener.php`, `PhoenixRealtime.php` |
| Réglages | Champ `scope` (`project` / `installation`) ; réglages de redémarrage et d'installation dans la plateforme ; briques plafonnées par le plan | `PlatformSettings.php`, `PlatformFeatures.php` |
| GraphQL, REST | Cache du schéma par projet | `config/graphql.php` |
| Métriques, alertes, journaux | Compteurs préfixés ; évaluation par projet ; alertes d'installation dans la console ; agrégats quotidiens | `app/Services/Studio/Reports`, `Alerts`, `LogDrains` |
| Restauration | Instance de travail avec `--db-include`, `pg_dump`, échange de base | `postgres-ha/scripts/`, `DatabaseBackups.php` |
| Synchronisation | Rien de nouveau | `packages/sync` |
| Studio | Inchangé pour l'administrateur du projet ; console plateforme `/platform/**` sur l'hôte console | `apps/web/src/app/pages/platform/` |
| API plateforme | `/platform/v1/projects…`, garde `platform`, ré-authentification | `routes/platform.php` |

## 9. Bascule de l'installation actuelle en « projet 1 », sans interruption

1. Déployer avec `PROJECTS_MODE=single` : rien ne change.
2. Créer la base `plateforme`, lancer `php artisan platform:install` qui enregistre le projet 1 **avec les valeurs actuelles** (base, racine de stockage, hôtes, `iss`, locataire Phoenix).
3. Changer le propriétaire des objets de la base actuelle vers un rôle de connexion non superutilisateur, puis basculer `DB_USERNAME`.
4. Passer en `PROJECTS_MODE=registry`. Retour arrière immédiat en repassant à `single`.
5. Les tables d'installation sont copiées dans la plateforme, lisibles dans le projet 1 pendant une version.

Aucune donnée ni aucun fichier n'est déplacé ; les appareils hors ligne gardent leur époque.

## 10. Plan de livraison

**S** quelques jours, **M** une à deux semaines, **L** plus de deux semaines.

| # | Étape | Taille | Ce qui est testé |
| --- | --- | --- | --- |
| 1 | Audit de l'état des processus (singletons `scoped`, statiques, connexions nommées) | M | Suite actuelle ; un worker traite deux tâches sans fuite d'état |
| 2 | `Project`, `ProjectContext` en mode mono-projet | S | Suite actuelle ; le contexte rend la configuration d'aujourd'hui |
| 3 | Base plateforme, registre, `platform:install`, bascule du projet 1 | M | Enregistrement rejouable ; mode `registry` identique au mode `single` |
| 4 | Résolution par l'hôte, CORS et Sanctum par projet, cache et sessions préfixés, suspension | M | Deux bases : même `users.id` sans fuite ; jeton de A refusé par B ; origine de A refusée par B ; projet suspendu = 503 |
| 5 | Files et planificateur par projet | M | Tâche de A exécutée dans A ; tâche planifiée de A non lancée dans B |
| 6 | Provisionnement (`projects:create`, `projects:migrate`, suspension, suppression différée) | L | Création, migration, reprise après échec, purge |
| 7 | Stockage, médias, URL signées, sauvegardes par projet | M | Objet et URL signée de A refusés sur B |
| 8 | Temps réel par projet | L | Changement de A remis aux seuls abonnés de A |
| 9 | Auth : `iss`, `ref`, clés publiables et secrètes | M | Clé de A refusée sur B ; JWKS distincts |
| 10 | Réglages par portée et console plateforme | L | Un admin de projet n'atteint pas `/platform/v1` |
| 11 | Exploitation : sauvegarde par projet, restauration ciblée, consommation | L | Restauration d'un projet sans toucher aux autres |
| 12 | API de gestion (n° 20), plans et facturation, domaines personnalisés | L | — |

**Statut** : étapes 1 à 11 réalisées (étapes 5 et 6 : voir « Files, planificateur et provisionnement » ; étapes 7 à 9 : voir « Stockage, temps réel et auth par projet » ; étapes 10 et 11 : voir « Réglages par portée, console et exploitation » ci-dessous). Reste l'étape 12.

Les étapes 1 à 4 sont livrables seules et laissent l'installation actuelle intacte. Un second client peut être hébergé à partir de l'étape 6, une fois les étapes 7 et 8 faites.

### Audit de l'état des processus (étapes 1 à 4, réalisées)

Mode `PROJECTS_MODE=single` par défaut : aucune lecture du registre, aucune connexion `platform` ouverte, `ProjectContext` ne touche pas à la configuration. En mode `registry`, `ResolveProject` (premier middleware global, avant `HandleCors`) choisit le projet par l'hôte (cache 60 s), applique `ProjectContext::enter()` puis `leave()` en fin de requête, dans un rappel `app()->terminating()` qui passe après tous les autres : les rappels `terminating` et les `dispatch()->afterResponse()` de la requête (envoi du code par SMS de `PhoneOtpController`) s'exécutent encore dans le projet. `X-Project-Ref` est refusé sur l'hôte de tout projet (403 `project_header_refused`) ; il n'est honoré que sur l'hôte console, par l'API de plateforme, pour un administrateur de plateforme connecté (étape 10). L'hôte de la console (`PROJECTS_CONSOLE_HOST`) n'appartient à aucun projet.

**Ce que `ProjectContext` applique et restaure** : les connexions `pgsql`, `pgsql_read`, `pgsql_log` (réécrites en place : tout le code qui les nomme suit ; `database.default` ne change pas ; une connexion dont la cible change est purgée, une connexion inchangée ne l'est jamais) ; le préfixe de clés des magasins de cache (donc des sessions et des limiteurs) quand le magasin accepte `setPrefix` (Redis, base de données ; pas `array` ni `file`) ; la racine des disques locaux ; `cors.allowed_origins` et `sanctum.stateful` (toujours ceux du projet : une origine non listée est refusée) ; l'`iss` des jetons ; les réglages `PlatformSettings` / `PlatformFeatures` du projet (la configuration est restaurée en entier à la sortie, les « originaux » des deux services restent donc exacts) ; les instances `scoped`, les caches par processus (`projects.flush`) et le cache de `spatie/permission`. Ne pas changer de projet dans une transaction ouverte.

**Passé en `scoped`** : `SchemaInspector` et `DatabaseSchema` (packages/rest), `EmbeddedTableRegistry` (packages/vector) : ils mémorisent les colonnes ou les tables de la base connectée et personne ne les retient dans un singleton. `flush()` ajouté aux deux premiers. Déjà `scoped` : `PushTables`, `GatewayFactory`, `ChatProfiles`, `ImpersonationManager`.

**Reste en singleton, vidé par `projects.flush`** (d'autres singletons les retiennent, un `scoped` créerait deux instances) : `PublicationRegistry`, `PayloadBuilder`, `ChangeDispatcher`, `ChangeWebhookConsumer`.

**Reste à traiter** (étapes suivantes) :
- `PlatformSettings`, `PlatformFeatures`, `AuthSettings` : singletons qui mémorisent la configuration d'origine ; sûrs avec la restauration complète de la configuration, mais `AuthSettings::$defaults` est figé à la première résolution (ne pas la résoudre à l'intérieur d'un projet).
- Étape 5 (faite pour le contexte des tâches et du planificateur) : `failed_jobs`, `job_batches` et l'historique `job_statuses` sont écrits dans la base du projet de la tâche : le worker entre dans le projet avant tout autre écouteur de `JobProcessing`, et une tâche refusée parce que son projet est suspendu, en création ou en cours de suppression échoue elle aussi à l'intérieur de son contexte (`failed()`, `JobFailed`, `failed_jobs`). Une tâche dont le projet est inconnu, purgé ou jamais construit, ou sans référence quand `PROJECTS_QUEUE_REQUIRE_REF=true`, n'a aucune base où échouer : elle est supprimée de la file et journalisée (uuid, référence, classe, jamais la charge utile), sans `failed()` ni `failed_jobs` dans l'installation ; étiquette Horizon et limiteur de files par projet restent à faire.
- Étape 7 (faite) : `UrlSigner` a une clé et un claim `ref` par projet ; les médias suivent les disques.
- Étape 8 (faite pour le temps réel) : `NotificationListener`, `SubscriptionStore`, `OutboxRepository` résolvent leur connexion à chaque appel et tournent dans un processus par projet (`projects:realtime-listen`). `VectorSchema`, `EmbeddingManager`, `ReadReplica` : **non vérifié**.
- Étape 9 (faite) : `KeyManager` est remplacé par `ProjectKeyManager` (trousseau du projet), `TokenService` ajoute le claim `ref`, `Jwt` le vérifie.
- Statiques à sens unique, sans état de projet : `PlatformSettings::$registry`, `PlatformFeatures::$catalogue`, `DefaultClaimsProvider::$extensions`, `PendingKey`, `MenuResource::$roleDisplayNamesCache` (noms de rôles, **à vider**), `LogDrainBuffer` (seuils et mémo), `UserObserver`/`MenuObserver` (compteurs de transaction).
- Un store de cache `array` ou `file` n'est pas isolé par projet : utiliser Redis (ou la base) dès que `PROJECTS_MODE=registry`.

**Registre** : connexion `platform` (`PLATFORM_DB_*`, sinon la base de l'application), migrations dans `database/migrations/platform` (jamais lancées par `php artisan migrate`), `php artisan platform:install` (rejouable ; enregistre l'installation comme projet 1 : `id` est un entier, pas un uuid ; mot de passe de base chiffré avec `APP_KEY` ; origines en lignes `cors` et `stateful` de `project_origins`). Le registre est lu par `ProjectRegistry`.

### API de gestion, version restreinte

Préfixe `/platform/v1`, servi **uniquement** sur l'hôte console (`PROJECTS_CONSOLE_HOST`) en mode `registry` (`platform/v1/*` est dans `projects.console_paths`) ; ailleurs, et en mode `single`, c'est un 404 sans jamais ouvrir la connexion `platform`. Routes dans `routes/platform.php`, chargé hors du groupe `api` : ni session, ni Sanctum, ni jeton personnel ou OAuth (`sl_pat_…` / `sl_oat_…` reçoivent 401). Limiteur dédié `platform-api` (`PROJECTS_API_RATE_LIMIT`, 60/min par adresse). Erreurs : `{error, message}`.

**Authentification** : clé de plateforme `Authorization: Bearer sl_plk_…`, stockée hachée (sha256) dans `platform_api_keys` (id, name, prefix, hash, last_used_at, expires_at, revoked_at, scopes, project_refs), comparaison à temps constant, jamais journalisée. Commandes : `platform:key:create {name} {--expires=} {--scope=*} {--project=*}` (la clé n'est affichée qu'une fois), `platform:key:list` (préfixe seulement), `platform:key:revoke {prefix}`. Sans `--scope`, la clé a `*` (tous les droits : la garder côté serveur). Portées : `projects:read`, `projects:write`, `keys:manage`, `backups:read`, `backups:write`, `settings:write`, `usage:read` (`x:write` inclut `x:read`) ; `--project=<ref>` (répétable) restreint la clé à ces projets (ni liste ni création). Chaque route de `/platform/v1` est associée à une portée (`App\Platform\PlatformKeyScopes`) ; une route non associée (`auth/*`, `project`) est refusée à toute clé (403 `insufficient_scope`). Les routes protégées par la ré-authentification (suppression, clés de projet, limites, réglages) exigent la portée correspondante.

**Endpoints** : `GET /projects`, `GET /projects/{ref}` (jamais de mot de passe de base ni de secret) ; `POST /projects/{ref}/suspend` (`reason` requis, ≤ 500) et `/resume` (409 hors `active` -> `suspended` -> `active`) ; `GET|POST|DELETE /projects/{ref}/domains[/{id}]` (hôte en minuscules, unique globalement, hôte console refusé, `kind` platform|custom, on ne supprime pas le dernier domaine primaire d'un projet actif : 409) ; `GET|POST|DELETE /projects/{ref}/origins[/{id}]` (`cors` : `http(s)://hôte[:port]` sans chemin ; `stateful` : `hôte[:port]`). Chaque modification écrit une ligne `project_operations` (statut `done`, `requested_by` = `platform_key:<préfixe>`) et oublie le cache hôte -> projet de `ProjectRegistry` : une suspension est immédiate. La colonne `suspension_reason` passe en `text` (migration `2026_11_23_100100`).

**Ajouts de l'étape 6** : `POST /projects` (`name`, `host`, `ref` facultative : création asynchrone, 202 avec l'opération), `DELETE /projects/{ref}` (suppression différée, 202), `POST /projects/{ref}/migrate` (202 avec l'opération), `GET /operations/{id}` (type, statut, dernière étape faite, erreur sans secret). Mêmes protections (hôte console, clé `sl_plk_`, limite par clé, `requested_by`). Refus : 422 (`validation_failed`, `invalid_host`, `invalid_ref`), 409 (`ref_taken`, `host_taken`, `database_exists`, `role_exists`, `invalid_transition`, `project_protected`).

**Ce qui manque** : clés de plateforme par portée, plans et facturation, vérification des domaines personnalisés (étape 12). Administrateurs de plateforme, session de console et `X-Project-Ref` : faits (étape 10, plus bas).

### Files, planificateur et provisionnement (étapes 5 et 6, réalisées)

En mode `single`, rien de ce qui suit n'agit : aucune clé ajoutée aux tâches, aucun registre lu, `projects:schedule-run` est `schedule:run`, les commandes `projects:*` refusent de s'exécuter.

**Files (étape 5)** — `App\Projects\Queue\ProjectJobContext`, branché dans `ProjectsServiceProvider`.
- Une tâche mise en file dans un projet porte `project_ref` (hook `Queue::createPayloadUsing`). Le worker entre dans ce projet à `JobProcessing` et le quitte à `JobAttempted` (émis dans un `finally` : aussi après une exception, et après le `failed()` de la tâche).
- Tâche sans `project_ref` : contexte de l'installation ; avec `PROJECTS_QUEUE_REQUIRE_REF=true` elle est supprimée et journalisée (jamais traitée dans l'installation), sauf les tâches de la plateforme (interface `PlatformJob`, clé `platform_job`).
- Projet suspendu ou en création : la tâche n'est pas exécutée, le worker entre quand même dans le projet, la relâche (son `backoff`) puis la met en échec quand ses essais sont épuisés, dans la base du projet (`queue:retry` après la reprise). Projet en cours de suppression : échec immédiat, dans le projet. Projet inconnu, purgé (`deleted`) ou jamais construit (`failed`) : tâche supprimée et journalisée sans sa charge utile, aucun `failed()` ni `failed_jobs`. Jamais d'exécution dans un autre projet ; un registre illisible relâche la tâche.

**Planificateur (étape 5)** — `php artisan projects:schedule-run`, **à lancer chaque minute à la place de `schedule:run`** (le service `scheduler-worker` de l'image appelle encore `schedule:run` : à changer au passage en mode `registry`).
- Un processus `schedule:run` par projet **actif**, lancé avec la variable `PROJECT_REF` (`PROJECTS_SCHEDULE_CONCURRENCY` en parallèle, 4 par défaut). Un processus console qui reçoit `PROJECT_REF` entre dans ce projet au démarrage (`App\Projects\ConsoleProject`) ou s'arrête si le projet n'est pas actif ; les commandes que le planificateur lance héritent de la variable. Le planificateur lit donc les `cron_jobs` et les réglages du projet.
- Verrous `withoutOverlapping` / `onOneServer` : nom préfixé par la référence du projet (`ProjectEventMutex`, `ProjectSchedulingMutex`), en plus du préfixe de cache du projet.
- Une fois par heure, `projects:schedule-run` lance `projects:purge`.
- Fenêtre glissante : `PROJECTS_SCHEDULE_CONCURRENCY` processus au plus, le suivant démarre dès qu'un processus finit (un projet lent n'occupe qu'une place). Un `schedule:run` qui n'a pas fini après `PROJECTS_SCHEDULE_TIMEOUT` secondes (55) est arrêté et signalé (code de sortie 1).
- Limites : avec beaucoup de projets, augmenter `PROJECTS_SCHEDULE_CONCURRENCY` pour que tous démarrent dans la minute ; une tâche planifiée au premier plan de plus de 55 s est coupée (la mettre en file ou en arrière-plan). Les tâches d'installation (`horizon:snapshot`, `backup:run`…) sont lancées une fois par projet.

**Provisionnement (étape 6)** — `app/Platform/Provisioning`.
- `projects:create {ref} {name} --host= [--db-host= --db-port= --db-read-host=] [--admin-email= --admin-name=] [--resume]`, `projects:admin:create {ref} {email} [--name=]`, `projects:retry {operation} [--force]`, `projects:migrate {ref?} [--all]`, `projects:suspend {ref} [--reason=]`, `projects:resume {ref}`, `projects:delete {ref} [--days=]`, `projects:purge`.
- Machine à états (`ProjectProvisioner`) : une ligne `project_operations` par opération (`pending` -> `running` -> `done` | `failed`), `step` = dernière étape faite, reprise à l'étape suivante, chaque étape rejouable. Création : `role` -> `database` -> `secure` -> `migrate` -> `seed` -> `activate` ; migration : `migrate` -> `seed` ; purge : `database` -> `role` -> `files` -> `finish`. Une opération n'a qu'un exécutant (prise par une mise à jour conditionnelle) et une seule opération s'exécute à la fois par projet (verrou consultatif PostgreSQL de session sur la connexion plateforme, `pg_try_advisory_lock`, clé = identifiant du projet : sinon `operation_in_progress`, l'opération reste telle quelle pour `projects:retry`). Les changements de statut du provisionnement sont conditionnels (`provisioning` -> `active` ou `failed` seulement si le projet est encore `provisioning`) : un projet supprimé entre-temps n'est ni activé ni marqué `failed`.
- Base et rôle nommés `<PROJECTS_DB_PREFIX><ref>` (`p_` par défaut), jamais choisis par l'appelant. Le projet et son domaine sont enregistrés (`provisioning`, 503) avec un mot de passe aléatoire chiffré **avant** toute création ; refus si la base ou le rôle existe déjà dans le cluster, si le nom est celui de la base plateforme ou de l'installation, ou si un autre projet le porte.
- Connexion `platform_admin` (`PLATFORM_ADMIN_DB_*`, à défaut `PLATFORM_DB_USERNAME` / `PLATFORM_DB_PASSWORD`, **jamais** `DB_USERNAME`) : rôle avec `CREATEDB` et `CREATEROLE`. La création est refusée (`admin_role_forbidden`) si ce rôle n'est pas renseigné ou s'il est celui de l'installation. Le rôle du projet est créé `LOGIN` sans aucun privilège de cluster, propriétaire de sa base ; `REVOKE ALL ON DATABASE ... FROM PUBLIC` ; membre de `anon`, `authenticated`, `service_role` s'ils existent (`PROJECTS_DB_MEMBER_OF`) ; extensions de `PROJECTS_DB_EXTENSIONS` créées par l'administrateur dans la nouvelle base. Seul le vérificateur SCRAM-SHA-256 du mot de passe est envoyé au serveur.
- Suppression différée (dans une transaction, ligne du projet verrouillée ; refusée `operation_in_progress` tant qu'une opération est `pending` ou `running`) : `deleting` (404 immédiat), `purge_after` = +`PROJECTS_PURGE_AFTER_DAYS` (30). La purge supprime la base (si elle appartient au rôle du projet), le rôle, `<racine>/projects/<ref>`, puis libère les hôtes et passe en `deleted`. **L'installation enregistrée par `platform:install` n'est jamais supprimée ni purgée** (ses noms ne sont pas les noms dérivés).
- Migration : refusée (409 `operation_in_progress`) tant qu'une migration ou la création du projet est `pending` ou `running` ; en série ; un projet en échec est signalé (opération `failed`, code de sortie 1) sans arrêter les autres, **son statut ne change pas** (écart voulu avec le risque « marqué `failed` » du § 11 : un projet actif n'est pas coupé par un échec de migration).
- Données de référence (étape `seed`, `ProjectSeeder` / `ArtisanProjectSeeder`) : `db:seed --class=ReferenceDataSeeder` dans le contexte du projet, comme les migrations. `ReferenceDataSeeder` regroupe ce que `DatabaseSeeder` donne à l'installation hors comptes (traductions, rôles, permissions et leur attribution, pays, langues, groupes et entrées de la barre latérale, préférences) ; `DatabaseSeeder` = `ReferenceDataSeeder` + `UserSeeder`. Jamais de compte dans un projet (ni `ADMIN_EMAIL` / `ADMIN_PASSWORD`, ni utilisateurs de démonstration). Rejouable. À la création l'étape s'exécute toujours ; à la migration (`projects:migrate`) seulement si la base n'a aucun rôle (projet créé avant l'étape), pour ne pas écraser ce qu'un administrateur a modifié (attribution des permissions, menus intégrés, traductions), et jamais pour l'installation (semée par `app:init`).
- Premier administrateur d'un projet (`App\Platform\ProjectAdministrators`) : `projects:admin:create`, `--admin-email` de `projects:create`, `POST projects/{ref}/admins`. Utilisateur vérifié au rôle `admin` créé par Eloquent dans le contexte du projet (la limite `max_users` s'applique) ; mot de passe généré, rendu une fois, jamais écrit dans le registre ni dans un journal. Refus : `email_taken`, `project_limit_reached`, `project_not_seeded`, `invalid_transition` (projet ni actif ni suspendu).

**Reste à faire après l'étape 6** :
- **Préalable à la première création** : fermer les bases antérieures, `REVOKE CONNECT ON DATABASE <plateforme> FROM PUBLIC` et de même pour la base du projet 1 (après `GRANT CONNECT` à leur propre rôle). Le rôle d'un projet est membre de `anon`, `authenticated` et `service_role`, qui ont des droits sur les tables de **chaque** base de projet : dans une base ouverte à `PUBLIC` il lirait les données d'un autre client. `projects:create` et `POST /projects` refusent donc (`cluster_open`, 409) tant que la base plateforme, celle de l'installation ou celle d'un projet du registre accepte encore tous les rôles. Les bases du cluster hors registre ne sont pas contrôlées.
- Migrations d'un nouveau projet sous son rôle non superutilisateur : vérifiées sur le cluster local des tests (rôles communs déjà présents, sans `pgvector`) ; **non vérifié** avec `pgvector` (`PROJECTS_DB_EXTENSIONS=vector`) ni sur un cluster vierge, où les rôles communs doivent être créés par un rôle `CREATEROLE` avant la première création.
- ~~Premier administrateur du projet~~ : fait (voir ci-dessus ; pas encore d'écran dans la console, la commande et l'API seulement). Restent : sauvegarde finale avant purge (étape 11), limite de connexions par rôle, étiquette Horizon et limiteur de files par projet. (`jwt_issuer`, trousseau de signature et secret temps réel sont créés avec le projet depuis l'étape 9.)
- Les colonnes `timestamptz` du registre sont écrites sans fuseau : avec un serveur PostgreSQL qui n'est pas en UTC, `purge_after` relu en PHP est décalé du fuseau du serveur (la sélection SQL de la purge reste cohérente).

### Stockage, temps réel et auth par projet (étapes 7 à 9, réalisées)

En mode `single`, rien de ce qui suit n'agit : pas de claim `ref`, clés de signature de la table `auth_signing_keys`, `UrlSigner` et `PhoenixRealtime` inchangés, en-tête `apikey` ignoré, `projects:realtime-listen` est `realtime:listen`.

**L'installation (projet 1)** est reconnue par sa référence (celle que `platform:install` a dérivée de sa base). Elle garde ce qu'elle a signé avant le registre : ses clés de signature en base, sa clé d'URL signée, son locataire et son secret Phoenix, son diffuseur. Tout autre projet a les siens.

**Stockage (étape 7)**
- Disques locaux : racine du projet (étape 2). Disques `s3` (S3, MinIO) : `root` = `<root du disque>/projects/<ref>` (`ProjectContext::objectPrefix`), disque reconstruit à l'entrée et à la sortie. L'installation n'a pas de préfixe.
- Médias (Spatie) : chemins `{id}/…` sur un disque déjà propre au projet (racine ou préfixe) : pas de générateur de chemins dédié.
- URL signées et jetons d'envoi signés (`packages/storage`, `UrlSigner`) : `supabase-storage.signing_scope` = référence du projet ; clé = HMAC de la clé de l'installation par la référence, claim `ref` ajouté (jamais repris de l'appelant) et vérifié. Une URL signée de A est refusée par B et par l'installation, même seau et même nom.
- Point d'accès S3 et clés S3 (n° 19) : les clés et leurs secrets sont dans la base et le coffre du projet ; la signature SigV4 couvre l'en-tête `Host`. Rien n'a été ajouté.
- `storage:prune-orphans` et les autres purges : lancées par le planificateur du projet (`PROJECT_REF`), donc sur sa base et ses disques.
- Purge d'un projet : en plus de `<racine>/projects/<ref>`, le préfixe `projects/<ref>` de chaque disque `s3` qui a un seau, depuis l'installation seulement (jamais depuis un projet), puis les secrets et les clés d'API du projet.
- Sauvegardes (`backup:run`, spatie) : la base est celle du projet (connexion réécrite) ; l'archive va sur le disque de sauvegarde, donc sous la racine ou le préfixe du projet ; le répertoire temporaire et les fichiers sources sont ceux du projet. pgBackRest reste par cluster (étape 11).

**Temps réel (étape 8)**
- Un locataire Phoenix par projet : `realtime_tenant` du registre (un libellé d'hôte) et le secret `realtime_jwt_secret` (`project_secrets`, créé avec le projet). `PhoenixRealtime` envoie à l'adresse `CHAT_PHOENIX_URL` avec l'en-tête `Host` du locataire (premier libellé remplacé), signe diffusions et jetons avec le secret du projet, ajoute `ref` au jeton et donne au navigateur l'adresse du socket du locataire.
- Sans locataire ou sans secret : pas de temps réel pour ce projet (`enabled: false`, rien n'est envoyé, rien n'est signé). Jamais le locataire ni le secret de l'installation.
- Diffuseur partagé (Pusher, Soketi, Reverb : `private-user.5` serait le même canal partout) : coupé pour tout projet autre que l'installation (`broadcasting.default` = `null`), sauf `PROJECTS_REALTIME_SHARED_BROADCASTER=true`.
- `php artisan projects:realtime-listen` (**à lancer à la place de `realtime:listen`** ; le service `realtime-listener` appelle encore l'ancienne commande) : un processus `realtime:listen` par projet actif, lancé avec `PROJECT_REF` ; la liste est relue toutes les `PROJECTS_REALTIME_REFRESH` secondes (30) : écouteur d'un nouveau projet démarré, d'un projet suspendu ou supprimé arrêté, écouteur mort relancé. `--drain` : les changements en attente de chaque projet actif, dans son contexte, puis sortie.
- Outbox, abonnements, messages de `realtime.send()` (n° 18), relecture : dans la base du projet. Autorisation des canaux privés (`/api/broadcasting/phoenix`) : dans la requête, donc dans le projet.
- `php artisan projects:realtime-tenant {ref} [--tenant=] [--show-secret] [--off]` : fixe le locataire (la référence par défaut, unique) et affiche le secret sur demande. **Le locataire lui-même est créé sur le serveur Phoenix par l'exploitant** (nom, secret, base du projet) : non automatisé, **non vérifié** sur un serveur réel.

**Auth (étape 9)**
- `iss` = `jwt_issuer` du projet, fixé à la création (l'émetteur de l'installation avec l'hôte du projet) ; à défaut il est dérivé du domaine principal.
- Claim `ref` : ajouté par `TokenService` après les hooks (un hook ne peut pas le changer), vérifié par `Jwt::decode`. Un jeton de A est refusé par B même avec la même clé et le même émetteur ; un jeton sans `ref` est refusé partout sauf sur l'installation, qui accepte encore ses jetons d'avant le registre. `PROJECTS_INSTALLATION_REQUIRE_REF=true` ferme cette tolérance (à activer une durée de vie de jeton après la bascule).
- Clés de signature : trousseau ES256 du projet dans `project_secrets` (`jwt_keys`, chiffré avec `APP_KEY`), créé avec le projet. `App\Projects\Auth\ProjectKeyManager` signe, vérifie et publie le JWKS avec ce trousseau ; rien n'est écrit dans `auth_signing_keys`. Rotation : `PROJECT_REF=<ref> php artisan supabase-auth:keys rotate` (verrou de ligne sur le secret). Un projet sans trousseau (l'installation) garde les clés de sa base.
- Clés d'API : table `project_api_keys` du registre (migration `2026_11_24_100000` : **relancer `platform:install`**). `sl_pk_…` (publiable) et `sl_sk_…` (secrète), sha256 seul stocké, préfixe de 14 caractères, expiration, révocation immédiate. `projects:key:create {ref} {name} [--kind=publishable|secret] [--expires=]`, `projects:key:list {ref}`, `projects:key:revoke {prefix}`.
- Middleware global `VerifyProjectApiKey` (après `HandleCors`) : une clé présentée (`apikey`, ou `Authorization: Bearer sl_pk_…`) doit être une clé vivante du projet de l'hôte, sinon 401 `invalid_api_key`. Elle n'est pas exigée (décision du début), sauf `PROJECTS_API_KEYS_REQUIRED=true` (401 `api_key_required`). Une valeur `apikey` qui n'a pas la forme d'une clé de projet est ignorée. Le client JavaScript envoie déjà `apikey` (option `apiKey`).
- Jetons personnels (`sl_pat_`), jetons OAuth, clés S3 : stockés dans la base du projet, donc isolés par la base (pas de contrôle supplémentaire). Clés de plateforme (`sl_plk_`) : hôte console seulement.

**Reste à faire après l'étape 9** :
- La clé secrète identifie un appel serveur mais **ne donne pas** le rôle `service_role` : à décider avec l'étape 10. Pas d'endpoint `/platform/v1` pour les clés ni pour le locataire temps réel.
- Création du locataire Phoenix par l'API du serveur ; domaine `*.rt.exemple.com` ; émetteurs tiers pour le temps réel.
- URL publique des fichiers d'un projet sur un disque local `public` : `/storage` pointe sur le répertoire de l'installation ; il faut un alias par hôte dans Nginx (ou un disque objet).
- Restauration d'une sauvegarde par projet : faite (étape 11, `projects:restore`).
- `projects:realtime-listen --drain` enchaîne les projets dans un seul processus : le consommateur Phoenix du chat est choisi à la première résolution ; le mode normal (un processus par projet) n'a pas cette limite.
- Jetons sans état tirés d'`APP_KEY` hors stockage : la preuve de travail du captcha (`PowCaptcha`) reste valable d'un projet à l'autre (sans effet sur les données) ; le curseur de synchronisation porte déjà l'oid de la base.
- Trousseau et secrets chiffrés avec `APP_KEY` : la « clé de chiffrement par projet » des décisions n'est pas faite.
- Les secrets d'un projet (trousseau, secret temps réel) sont lus dans le registre à la demande et oubliés à chaque entrée et sortie de projet : en mode `registry`, une requête qui vérifie ou signe un jeton, ou qui présente une clé d'API, ouvre la connexion `platform`. À mettre en cache chiffré (comme le mot de passe de base dans `ProjectRegistry`) si le nombre de connexions devient un problème.
- L'installation est reconnue par l'hôte, le port et le nom de sa base : si l'un change après `platform:install` (PgBouncer, nouvel hôte), elle est traitée comme un projet ordinaire (plus de temps réel sans locataire, jetons et URL signées d'avant refusés) : relancer `platform:install` ne suffit pas, il faut mettre à jour sa ligne du registre.
- `realtime.terminate.connection` (coupure des connexions Pusher d'un compte banni) nomme sa connexion : sur une application Pusher partagée, un projet couperait les connexions du même identifiant d'un autre projet. Sans objet avec Phoenix.
- Liens signés de Laravel (`URL::temporarySignedRoute` : archives de sauvegarde, exports, vérification d'e-mail) : la signature couvre l'URL complète, donc l'hôte du projet ; rien n'a été changé.

### Réglages par portée, console et exploitation (étapes 10 et 11, réalisées)

En mode `single`, rien de ce qui suit n'agit : aucune limite n'est posée (`projects.current_limits` et `supabase-storage.max_total_bytes` restent `null`), `/platform/v1/auth/*` répond 404, les commandes `projects:backup`, `projects:restore` et `projects:collect-usage` refusent de s'exécuter. Migration du registre `2026_11_25_100000` : **relancer `platform:install`**.

**Administrateurs de plateforme (étape 10)**
- Table `platform_users` du registre (e-mail, mot de passe haché, secret TOTP chiffré avec `APP_KEY`, compteur d'échecs, verrou). Ce ne sont **pas** des utilisateurs d'un projet : aucune garde de l'application (`Auth::guard`, Sanctum, JWT d'un projet) n'est utilisée ni consultée ; un administrateur de projet, sa session, son jeton Sanctum ou personnel reçoivent 401 sur l'hôte console et 404 sur l'hôte de leur projet (test).
- `php artisan platform:admin:create {email} [--name=] [--reset]` : mot de passe généré, affiché une fois. `--reset` : nouveau mot de passe, authentificateur oublié, verrou levé, sessions fermées.
- Connexion en deux temps, toujours : `POST /platform/v1/auth/login` (mot de passe) rend un défi de 5 minutes et, tant qu'aucun authentificateur n'est confirmé, le secret à enrôler (`otpauth://`) ; `POST /platform/v1/auth/totp` (défi + code) ouvre la session. Le second facteur est **obligatoire** : il n'existe pas de session sans code. Paramètres TOTP fixes (6 chiffres, 30 s, une période de dérive) : la classe `Totp` de `packages/auth` est réutilisée, jamais les réglages d'un projet. Un code n'est accepté qu'une fois (dernier compteur mémorisé, mise à jour conditionnelle).
- Verrouillage : `PROJECTS_CONSOLE_MAX_ATTEMPTS` échecs (5), mot de passe ou code confondus, verrouillent le compte `PROJECTS_CONSOLE_LOCK_MINUTES` minutes (15) ; les connexions en cours sont abandonnées, les sessions ouvertes restent (n'importe qui peut rater une connexion). E-mail inconnu : même réponse, même coût. Limiteur par adresse sur `login` et `totp` (`PROJECTS_CONSOLE_LOGIN_RATE_LIMIT`, 10/min).
- Session : jeton opaque dont seul le sha256 est stocké (`platform_sessions`), remis dans un cookie **propre à l'hôte console** (pas d'attribut `Domain`, `HttpOnly`, `SameSite=Strict`, `Secure` en HTTPS, chemin `/platform/v1`). Durée `PROJECTS_CONSOLE_SESSION_MINUTES` (480), fin après `PROJECTS_CONSOLE_IDLE_MINUTES` d'inactivité (30). Toute requête qui modifie doit porter `X-Console-Csrf` (jeton dérivé de la session, rendu par `totp` et `GET /auth/me`) et, quand le navigateur envoie `Origin`, venir de l'hôte console. Une requête avec `Authorization` est une requête par clé : son cookie n'est jamais regardé.
- Ré-authentification : suppression d'un projet, création et révocation d'une clé d'API, changement de limites ou de réglages d'installation exigent un mot de passe **et** un code de moins de `PROJECTS_CONSOLE_REAUTH_MINUTES` minutes (10), sinon 403 `reauthentication_required` ; `POST /platform/v1/auth/reauth`. Une clé `sl_plk_` passe (elle est sa propre preuve).
- `requested_by` des opérations : `platform_user:<id>` ou `platform_key:<préfixe>`.
- `X-Project-Ref` : toujours refusé (403) sur l'hôte d'un projet. Sur l'hôte console, il n'est honoré que par l'API de plateforme et pour un administrateur connecté (`GET /platform/v1/project` : lecture en direct **dans** le projet nommé, avec ses limites) ; avec une clé c'est 403 `project_header_refused`, sans session 401.

**Réglages par portée (étape 10)**
- Réglages de **projet** : inchangés, dans la base du projet (`platform_settings`, `PlatformSettings`, `PlatformFeatures`). Réglages d'**installation** : table `installation_settings` du registre (jamais dans une base de projet), lus et écrits par `/platform/v1/settings` : `default_limits` (limites par défaut de tout projet) et `base_domain` (un projet créé sans hôte est nommé `<ref>.<base_domain>`).
- Limites (`App\Platform\PlatformLimits`) : `allowed_features` (briques autorisées, `null` = toutes), `max_storage_bytes`, `max_users`. Valeur effective d'un projet = sa colonne `projects.limits` clé par clé, sinon `default_limits`, sinon `PROJECTS_LIMIT_FEATURES` / `PROJECTS_LIMIT_STORAGE_BYTES` / `PROJECTS_LIMIT_USERS`. `GET|PUT /platform/v1/projects/{ref}/limits`. Elles voyagent avec la résolution hôte -> projet (cache oublié à chaque changement).
- Application côté projet, que le projet ne peut pas lever : `ProjectContext` écrit les limites dans la configuration du projet servi (restaurée à la sortie).
  - Briques : une brique hors liste est `off` quoi que le projet ait enregistré (`PlatformFeatures::stateFromRows`, drapeau du paquet coupé, menus masqués) ; l'activer depuis le studio est refusé (422 `feature_not_allowed`).
  - Stockage : `supabase-storage.max_total_bytes`, vérifié dans `ObjectStore` au point commun de tous les envois (direct, reprise, S3, URL signée, copie) : 413 `quota_exceeded`. Un remplacement compte l'ancienne version (léger surcompte). Le total est lu sous `pg_advisory_xact_lock` dans la transaction de l'écriture (deux envois simultanés ne passent pas tous les deux) ; la consommation quotidienne mesure les octets sur le disque (`objects/`), pas la somme des lignes.
  - Comptes : création d'un `User` refusée au-delà de `max_users` (403 `project_limit_reached`), quel que soit le chemin (inscription, administration, import). Le comptage applicatif se fait sous `pg_advisory_xact_lock`, et la base du projet refuse elle-même l'insertion : déclencheur `BEFORE INSERT` sur `users` (`App\Projects\ProjectUserGuard`, même verrou, SQLSTATE `PLU01` traduit en 403), limite lue dans `_platform.limits` (schéma fermé à PUBLIC), écrite par la plateforme à la migration du projet, à chaque changement de limite et à chaque collecte de consommation. Limite connue : le rôle du projet possède sa base, donc la table et le déclencheur ; qui exécute du SQL arbitraire sous ce rôle peut le retirer (il est reposé à la migration ou à la collecte suivante).
- Les plans (`plan_id`) ne sont pas faits : les limites se règlent par défaut d'installation et par projet.

**Console (étape 10)** — `apps/web/src/app/pages/console`, route `/console` hors de la coquille de l'application, servie sur l'hôte console seulement (la garde interroge `/platform/v1/auth/me` : 404 ailleurs, retour à l'application ; aucun menu n'y mène). Connexion + TOTP (enrôlement au premier accès), liste des projets (statut, domaines, limites dépassées), créer, suspendre, reprendre, supprimer, puis par projet : limites, clés d'API (la clé n'est montrée qu'à la création), consommation, sauvegardes, opérations. Le client HTTP de la console ne passe pas par les intercepteurs de l'application. **La console doit être servie sur la même origine que `/platform/v1`** (Nginx de l'hôte console) : `platform/v1/*` n'est pas dans les chemins CORS.

**Endpoints ajoutés** : `POST auth/login`, `POST auth/totp`, `GET auth/me`, `POST auth/logout`, `POST auth/reauth` ; `GET projects/{ref}/operations` ; `GET|POST projects/{ref}/keys`, `DELETE projects/{ref}/keys/{id}` ; `POST projects/{ref}/admins` (premier administrateur du projet, ré-authentification requise pour une session) ; `GET|PUT projects/{ref}/limits` ; `GET projects/{ref}/usage?days=` ; `GET|POST projects/{ref}/backups` ; `GET|PUT settings` ; `GET project` (`X-Project-Ref`). `GET projects[/{ref}]` rend aussi `limits` et `over_limits`.

**Sauvegarde et restauration par projet (étape 11)** — `App\Platform\Backup\ProjectBackups`, sans entrer dans le projet (tout vient de sa ligne du registre).
- `php artisan projects:backup {ref?} [--all] [--only-db]` : `pg_dump` (format personnalisé) de la base du projet **avec ses propres identifiants** (mot de passe dans l'environnement du processus, jamais en argument), plus les fichiers sous sa racine (sans ses sauvegardes ; pour l'installation, sans `projects/`), dans un zip chiffré AES-256 `<racine>/projects/<ref>/backups/<date>-<ref>.zip` (`PROJECTS_BACKUP_ROOT`, à défaut la racine de stockage). Clé de l'archive dérivée de `PROJECTS_BACKUP_KEY` (à défaut `APP_KEY`) et de la référence : l'archive d'un projet ne s'ouvre pas avec la clé d'un autre. Aucune archive en clair n'est écrite si PHP ne sait pas chiffrer. Rétention : `PROJECTS_BACKUP_KEEP` archives (7) et `PROJECTS_BACKUP_KEEP_DAYS` (0 = sans limite d'âge). `--all` : projets actifs et suspendus, un échec n'arrête pas les autres.
- `php artisan projects:restore {ref} {archive|latest} [--in-place] [--with-files] [--drop-previous] [--force] [--list]` : par défaut, restauration dans une base neuve `<base>_r<hex>` appartenant au rôle du projet (créée et fermée par le provisionneur), puis bascule : projet suspendu le temps de l'échange (503), sessions coupées, base en service renommée `<base>_o<hex>`, base restaurée renommée à sa place, projet repris. L'ancienne base est **conservée** (nom affiché, à supprimer une fois la restauration vérifiée) sauf `--drop-previous`. `--in-place` : par-dessus la base en service, après confirmation, projet suspendu pendant l'opération. La restauration se fait en une seule transaction (un échec laisse la base telle qu'elle était) ; les tables reviennent avec leurs droits (`anon`, `authenticated`, `service_role`) et leurs règles RLS, sans leur propriétaire d'origine (elles appartiennent au rôle du projet). Les extensions ne sont pas restaurées par le rôle du projet (elles sont créées par le rôle d'administration : `PROJECTS_DB_EXTENSIONS`). L'installation (projet 1) n'est jamais échangée : `--in-place` seulement.
- Rien d'un autre projet n'est lu ni écrit : noms dérivés du projet, base et rôle vérifiés (propriétaire), archive reconnue par son nom et son manifeste. Testé avec les vrais outils sur deux bases `pt_*` (créées puis supprimées) : B intact après la restauration de A, le rôle de B ne peut pas ouvrir la base de A.
- Chaque exécution est une ligne `project_operations` (`backup`, `restore`), sous le verrou du projet (`ProjectProvisioner::exclusive`) ; erreurs sans secret.
- Planification : `projects:schedule-run` lance `projects:backup --all` à `PROJECTS_BACKUP_AT` (02:30) et `projects:collect-usage --all` à `PROJECTS_USAGE_AT` (23:55), après le tour des projets. Depuis la console : `POST projects/{ref}/backups` (tâche de plateforme en file).

**Consommation (étape 11)** — table `project_usage_daily` (une ligne par projet et par jour, rejouable), `php artisan projects:collect-usage {ref?} [--all] [--day=]`, mesurée **dans** le projet : taille de la base, octets stockés, requêtes API (compteurs `studio_metric_buckets` du jour : zéro si la brique Rapports est coupée), messages `realtime.send()` du jour, comptes actifs (sessions vues dans la journée : approximation), nombre de comptes. `over_limits` liste les limites de l'étape 10 dépassées ; exposé par `GET projects/{ref}/usage`, `GET projects` et la console.

**Reste à faire après l'étape 11** :
- Étape 12 : API de gestion complète, plans et facturation (les limites existent, pas les plans), vérification des domaines personnalisés, organisations.
- Sauvegarde finale automatique avant purge (lancer `projects:backup {ref}` avant `projects:purge` ; la purge supprime `projects/<ref>`, donc aussi ses archives si `PROJECTS_BACKUP_ROOT` n'est pas ailleurs). Destination distante (S3) des archives, objets des disques `s3` d'un projet (seuls les fichiers locaux sont archivés), restauration à un instant donné par projet.
- Les bases `<base>_o<hex>` laissées par une restauration ne sont pas purgées automatiquement.
- Bascule de restauration **non vérifiée** avec un rôle d'administration non superutilisateur (le poste de test utilise `postgres`) : `ALTER DATABASE … RENAME` et la coupure des sessions demandent que ce rôle soit membre du rôle du projet.
- Une table en `FORCE ROW LEVEL SECURITY` ferait échouer `pg_dump` sous le rôle du projet (il n'a pas `BYPASSRLS`) : aucune migration n'en crée aujourd'hui. Restauration **non vérifiée** sur une base portant toutes les migrations de l'application et `pgvector` (testée sur une base réduite : table, droits, règle RLS, commentaire).
- Les noms des fichiers d'une archive ne sont pas chiffrés (leur contenu l'est). Les archives sont sous la racine du projet par défaut : mettre `PROJECTS_BACKUP_ROOT` hors des disques servis.
- Console : pas de code QR (secret et lien `otpauth://` affichés), pas de codes de secours ni de lien d'activation (un administrateur qui perd son téléphone est réinitialisé par `platform:admin:create --reset`), pas d'écran des réglages d'installation (API seulement), pas de journal `platform_audit_log` séparé (les actions sont dans `project_operations`).
- Dépassement constaté par la collecte : signalé, pas d'action automatique (ni suspension ni alerte).
- La clé secrète d'un projet ne donne toujours pas le rôle `service_role`.

## 11. Risques

- **Fuite d'état dans les workers** : étape 1, test de deux tâches enchaînées, `DB::purge` à chaque bascule.
- **Nombre de connexions** : purge à la bascule, PgBouncer en mode transaction, limite par rôle.
- **Durée des déploiements** : migrations parallèles bornées, projet en échec marqué `failed` sans bloquer les autres.
- **Restauration à un instant donné par projet** : plus lourde (instance de travail).
- **Plafond d'un cluster** : à mesurer (**non vérifié**) ; répartition sur plusieurs clusters possible.
- **Soketi** : gestionnaire d'applications par base **non vérifié** ; les nouveaux projets passent par Phoenix.
- **Voisin bruyant sur les files** : limiteur par projet, puis files dédiées pour les plans supérieurs.
