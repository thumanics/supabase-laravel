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

**Statut** : étapes 1 à 6 réalisées (étapes 5 et 6 : voir « Files, planificateur et provisionnement » ci-dessous). Restent les étapes 7 à 12.

Les étapes 1 à 4 sont livrables seules et laissent l'installation actuelle intacte. Un second client peut être hébergé à partir de l'étape 6, une fois les étapes 7 et 8 faites.

### Audit de l'état des processus (étapes 1 à 4, réalisées)

Mode `PROJECTS_MODE=single` par défaut : aucune lecture du registre, aucune connexion `platform` ouverte, `ProjectContext` ne touche pas à la configuration. En mode `registry`, `ResolveProject` (premier middleware global, avant `HandleCors`) choisit le projet par l'hôte (cache 60 s), applique `ProjectContext::enter()` puis `leave()` en fin de requête, dans un rappel `app()->terminating()` qui passe après tous les autres : les rappels `terminating` et les `dispatch()->afterResponse()` de la requête (envoi du code par SMS de `PhoneOtpController`) s'exécutent encore dans le projet. `X-Project-Ref` n'est **pas** honoré (il faut un administrateur de plateforme authentifié, étape 10) : une requête qui l'envoie reçoit 403 `project_header_refused`. L'hôte de la console (`PROJECTS_CONSOLE_HOST`) n'appartient à aucun projet.

**Ce que `ProjectContext` applique et restaure** : les connexions `pgsql`, `pgsql_read`, `pgsql_log` (réécrites en place : tout le code qui les nomme suit ; `database.default` ne change pas ; une connexion dont la cible change est purgée, une connexion inchangée ne l'est jamais) ; le préfixe de clés des magasins de cache (donc des sessions et des limiteurs) quand le magasin accepte `setPrefix` (Redis, base de données ; pas `array` ni `file`) ; la racine des disques locaux ; `cors.allowed_origins` et `sanctum.stateful` (toujours ceux du projet : une origine non listée est refusée) ; l'`iss` des jetons ; les réglages `PlatformSettings` / `PlatformFeatures` du projet (la configuration est restaurée en entier à la sortie, les « originaux » des deux services restent donc exacts) ; les instances `scoped`, les caches par processus (`projects.flush`) et le cache de `spatie/permission`. Ne pas changer de projet dans une transaction ouverte.

**Passé en `scoped`** : `SchemaInspector` et `DatabaseSchema` (packages/rest), `EmbeddedTableRegistry` (packages/vector) : ils mémorisent les colonnes ou les tables de la base connectée et personne ne les retient dans un singleton. `flush()` ajouté aux deux premiers. Déjà `scoped` : `PushTables`, `GatewayFactory`, `ChatProfiles`, `ImpersonationManager`.

**Reste en singleton, vidé par `projects.flush`** (d'autres singletons les retiennent, un `scoped` créerait deux instances) : `PublicationRegistry`, `PayloadBuilder`, `ChangeDispatcher`, `ChangeWebhookConsumer`.

**Reste à traiter** (étapes suivantes) :
- `PlatformSettings`, `PlatformFeatures`, `AuthSettings` : singletons qui mémorisent la configuration d'origine ; sûrs avec la restauration complète de la configuration, mais `AuthSettings::$defaults` est figé à la première résolution (ne pas la résoudre à l'intérieur d'un projet).
- Étape 5 (faite pour le contexte des tâches et du planificateur) : `failed_jobs`, `job_batches` et l'historique `job_statuses` sont écrits dans la base du projet de la tâche : le worker entre dans le projet avant tout autre écouteur de `JobProcessing`, et une tâche refusée parce que son projet est suspendu, en création ou en cours de suppression échoue elle aussi à l'intérieur de son contexte (`failed()`, `JobFailed`, `failed_jobs`). Une tâche dont le projet est inconnu, purgé ou jamais construit, ou sans référence quand `PROJECTS_QUEUE_REQUIRE_REF=true`, n'a aucune base où échouer : elle est supprimée de la file et journalisée (uuid, référence, classe, jamais la charge utile), sans `failed()` ni `failed_jobs` dans l'installation ; étiquette Horizon et limiteur de files par projet restent à faire.
- Étape 7 : `UrlSigner` (clé tirée d'`APP_KEY`), chemins des médias.
- Étape 8 : `NotificationListener`, `SubscriptionStore`, `OutboxRepository`, `VectorSchema`, `EmbeddingManager`, `ReadReplica` (connexion unique, un `LISTEN`).
- Étape 9 : `KeyManager` / `TokenService` (clés par base : suffisantes, `iss` déjà par projet) et claim `ref`.
- Statiques à sens unique, sans état de projet : `PlatformSettings::$registry`, `PlatformFeatures::$catalogue`, `DefaultClaimsProvider::$extensions`, `PendingKey`, `MenuResource::$roleDisplayNamesCache` (noms de rôles, **à vider**), `LogDrainBuffer` (seuils et mémo), `UserObserver`/`MenuObserver` (compteurs de transaction).
- Un store de cache `array` ou `file` n'est pas isolé par projet : utiliser Redis (ou la base) dès que `PROJECTS_MODE=registry`.

**Registre** : connexion `platform` (`PLATFORM_DB_*`, sinon la base de l'application), migrations dans `database/migrations/platform` (jamais lancées par `php artisan migrate`), `php artisan platform:install` (rejouable ; enregistre l'installation comme projet 1 : `id` est un entier, pas un uuid ; mot de passe de base chiffré avec `APP_KEY` ; origines en lignes `cors` et `stateful` de `project_origins`). Le registre est lu par `ProjectRegistry`.

### API de gestion, version restreinte

Préfixe `/platform/v1`, servi **uniquement** sur l'hôte console (`PROJECTS_CONSOLE_HOST`) en mode `registry` (`platform/v1/*` est dans `projects.console_paths`) ; ailleurs, et en mode `single`, c'est un 404 sans jamais ouvrir la connexion `platform`. Routes dans `routes/platform.php`, chargé hors du groupe `api` : ni session, ni Sanctum, ni jeton personnel ou OAuth (`sl_pat_…` / `sl_oat_…` reçoivent 401). Limiteur dédié `platform-api` (`PROJECTS_API_RATE_LIMIT`, 60/min par adresse). Erreurs : `{error, message}`.

**Authentification** : clé de plateforme `Authorization: Bearer sl_plk_…`, stockée hachée (sha256) dans `platform_api_keys` (id, name, prefix, hash, last_used_at, expires_at, revoked_at), comparaison à temps constant, jamais journalisée. Commandes : `platform:key:create {name} {--expires=}` (la clé n'est affichée qu'une fois), `platform:key:list` (préfixe seulement), `platform:key:revoke {prefix}`. Une clé donne tous les droits de cette API : la garder côté serveur.

**Endpoints** : `GET /projects`, `GET /projects/{ref}` (jamais de mot de passe de base ni de secret) ; `POST /projects/{ref}/suspend` (`reason` requis, ≤ 500) et `/resume` (409 hors `active` -> `suspended` -> `active`) ; `GET|POST|DELETE /projects/{ref}/domains[/{id}]` (hôte en minuscules, unique globalement, hôte console refusé, `kind` platform|custom, on ne supprime pas le dernier domaine primaire d'un projet actif : 409) ; `GET|POST|DELETE /projects/{ref}/origins[/{id}]` (`cors` : `http(s)://hôte[:port]` sans chemin ; `stateful` : `hôte[:port]`). Chaque modification écrit une ligne `project_operations` (statut `done`, `requested_by` = `platform_key:<préfixe>`) et oublie le cache hôte -> projet de `ProjectRegistry` : une suspension est immédiate. La colonne `suspension_reason` passe en `text` (migration `2026_11_23_100100`).

**Ajouts de l'étape 6** : `POST /projects` (`name`, `host`, `ref` facultative : création asynchrone, 202 avec l'opération), `DELETE /projects/{ref}` (suppression différée, 202), `POST /projects/{ref}/migrate` (202 avec l'opération), `GET /operations/{id}` (type, statut, dernière étape faite, erreur sans secret). Mêmes protections (hôte console, clé `sl_plk_`, limite par clé, `requested_by`). Refus : 422 (`validation_failed`, `invalid_host`, `invalid_ref`), 409 (`ref_taken`, `host_taken`, `database_exists`, `role_exists`, `invalid_transition`, `project_protected`).

**Ce qui manque** : administrateurs de plateforme, clés par portée et `X-Project-Ref` (étape 10), plans et facturation, vérification des domaines personnalisés.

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
- `projects:create {ref} {name} --host= [--db-host= --db-port= --db-read-host=] [--resume]`, `projects:retry {operation} [--force]`, `projects:migrate {ref?} [--all]`, `projects:suspend {ref} [--reason=]`, `projects:resume {ref}`, `projects:delete {ref} [--days=]`, `projects:purge`.
- Machine à états (`ProjectProvisioner`) : une ligne `project_operations` par opération (`pending` -> `running` -> `done` | `failed`), `step` = dernière étape faite, reprise à l'étape suivante, chaque étape rejouable. Création : `role` -> `database` -> `secure` -> `migrate` -> `activate` ; purge : `database` -> `role` -> `files` -> `finish`. Une opération n'a qu'un exécutant (prise par une mise à jour conditionnelle) et une seule opération s'exécute à la fois par projet (verrou consultatif PostgreSQL de session sur la connexion plateforme, `pg_try_advisory_lock`, clé = identifiant du projet : sinon `operation_in_progress`, l'opération reste telle quelle pour `projects:retry`). Les changements de statut du provisionnement sont conditionnels (`provisioning` -> `active` ou `failed` seulement si le projet est encore `provisioning`) : un projet supprimé entre-temps n'est ni activé ni marqué `failed`.
- Base et rôle nommés `<PROJECTS_DB_PREFIX><ref>` (`p_` par défaut), jamais choisis par l'appelant. Le projet et son domaine sont enregistrés (`provisioning`, 503) avec un mot de passe aléatoire chiffré **avant** toute création ; refus si la base ou le rôle existe déjà dans le cluster, si le nom est celui de la base plateforme ou de l'installation, ou si un autre projet le porte.
- Connexion `platform_admin` (`PLATFORM_ADMIN_DB_*`, à défaut `PLATFORM_DB_USERNAME` / `PLATFORM_DB_PASSWORD`, **jamais** `DB_USERNAME`) : rôle avec `CREATEDB` et `CREATEROLE`. La création est refusée (`admin_role_forbidden`) si ce rôle n'est pas renseigné ou s'il est celui de l'installation. Le rôle du projet est créé `LOGIN` sans aucun privilège de cluster, propriétaire de sa base ; `REVOKE ALL ON DATABASE ... FROM PUBLIC` ; membre de `anon`, `authenticated`, `service_role` s'ils existent (`PROJECTS_DB_MEMBER_OF`) ; extensions de `PROJECTS_DB_EXTENSIONS` créées par l'administrateur dans la nouvelle base. Seul le vérificateur SCRAM-SHA-256 du mot de passe est envoyé au serveur.
- Suppression différée (dans une transaction, ligne du projet verrouillée ; refusée `operation_in_progress` tant qu'une opération est `pending` ou `running`) : `deleting` (404 immédiat), `purge_after` = +`PROJECTS_PURGE_AFTER_DAYS` (30). La purge supprime la base (si elle appartient au rôle du projet), le rôle, `<racine>/projects/<ref>`, puis libère les hôtes et passe en `deleted`. **L'installation enregistrée par `platform:install` n'est jamais supprimée ni purgée** (ses noms ne sont pas les noms dérivés).
- Migration : refusée (409 `operation_in_progress`) tant qu'une migration ou la création du projet est `pending` ou `running` ; en série ; un projet en échec est signalé (opération `failed`, code de sortie 1) sans arrêter les autres, **son statut ne change pas** (écart voulu avec le risque « marqué `failed` » du § 11 : un projet actif n'est pas coupé par un échec de migration).

**Reste à faire après l'étape 6** :
- **Préalable à la première création** : fermer les bases antérieures, `REVOKE CONNECT ON DATABASE <plateforme> FROM PUBLIC` et de même pour la base du projet 1 (après `GRANT CONNECT` à leur propre rôle). Le rôle d'un projet est membre de `anon`, `authenticated` et `service_role`, qui ont des droits sur les tables de **chaque** base de projet : dans une base ouverte à `PUBLIC` il lirait les données d'un autre client. `projects:create` et `POST /projects` refusent donc (`cluster_open`, 409) tant que la base plateforme, celle de l'installation ou celle d'un projet du registre accepte encore tous les rôles. Les bases du cluster hors registre ne sont pas contrôlées.
- Migrations d'un nouveau projet sous son rôle non superutilisateur : vérifiées sur le cluster local des tests (rôles communs déjà présents, sans `pgvector`) ; **non vérifié** avec `pgvector` (`PROJECTS_DB_EXTENSIONS=vector`) ni sur un cluster vierge, où les rôles communs doivent être créés par un rôle `CREATEROLE` avant la première création.
- Premier administrateur du projet, `jwt_issuer` et clés par projet (étape 9), fichiers (étape 7), sauvegarde finale avant purge (étape 11), limite de connexions par rôle, étiquette Horizon et limiteur de files par projet.
- Les colonnes `timestamptz` du registre sont écrites sans fuseau : avec un serveur PostgreSQL qui n'est pas en UTC, `purge_after` relu en PHP est décalé du fuseau du serveur (la sélection SQL de la purge reste cohérente).

## 11. Risques

- **Fuite d'état dans les workers** : étape 1, test de deux tâches enchaînées, `DB::purge` à chaque bascule.
- **Nombre de connexions** : purge à la bascule, PgBouncer en mode transaction, limite par rôle.
- **Durée des déploiements** : migrations parallèles bornées, projet en échec marqué `failed` sans bloquer les autres.
- **Restauration à un instant donné par projet** : plus lourde (instance de travail).
- **Plafond d'un cluster** : à mesurer (**non vérifié**) ; répartition sur plusieurs clusters possible.
- **Soketi** : gestionnaire d'applications par base **non vérifié** ; les nouveaux projets passent par Phoenix.
- **Voisin bruyant sur les files** : limiteur par projet, puis files dédiées pour les plans supérieurs.
