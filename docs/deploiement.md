# Consignes de déploiement

Ce document rassemble tout ce qu'il faut faire pour mettre en service les
fonctionnalités livrées : variables d'environnement, proxy, processus à lancer
et passage au mode multi-projets. Les explications de conception sont dans
[`conception-multi-projets.md`](conception-multi-projets.md), la restauration
d'une sauvegarde dans [`RESTAURATION.md`](RESTAURATION.md), le serveur MCP dans
[`mcp.md`](mcp.md).

Aucune valeur secrète ne figure ici : les secrets se génèrent sur le serveur et
vont dans le `.env` (ou dans le coffre du Studio quand l'écran le propose).

---

## 1. À chaque déploiement

1. **Migrations de l'application** : `php artisan migrate --force`. L'image de
   production le fait au démarrage (`scripts/db-migrate.sh`) : une migration
   en échec fait échouer le service `db-migration` et le conteneur s'arrête
   (`S6_BEHAVIOUR_IF_STAGE2_FAILS=2` dans l'image de base) au lieu de servir
   un schéma à moitié migré ; `restart: unless-stopped` le relance.
2. **Migrations du registre** (mode `registry` seulement) : `php artisan platform:install`.
   Elle est rejouable ; à relancer après chaque mise à jour qui ajoute une
   migration dans `database/migrations/platform` (dernière en date :
   `2026_11_25_110000_add_failed_attempts_to_platform_sessions`, sans laquelle
   la ré-authentification de la console échoue).
3. **Migrations des projets hébergés** (mode `registry`) : `php artisan projects:migrate --all`.
   Un projet créé avant l'étape `seed` (aucun rôle dans sa base) y reçoit aussi
   ses données de référence ; un projet qui a déjà ses rôles n'est pas resemé.
4. **Synchroniser le temps réel** si les publications ou `realtime.send` ont
   changé : `php artisan realtime:sync`.
5. **Redémarrer les processus longs** (serveur PHP / php-fpm, `queue:work` ou
   Horizon, `realtime:listen`, planificateur) pour qu'ils chargent le nouveau
   code. C'est indispensable après la migration
   `2026_11_20_140100_move_platform_secrets_to_vault` : les secrets de la
   plateforme sont lus dans le coffre à partir de cette version.
6. **CI** : vérifier sur GitHub que les workflows sont verts pour le commit
   déployé. `deploy-api.yml` et `deploy-web.yml` du dépôt ne se déclenchent que
   manuellement (`workflow_dispatch`).

---

## 2. Variables d'environnement

Toutes ont une valeur par défaut sûre : une fonctionnalité qui en dépend reste
coupée tant qu'elle n'est pas réglée. La liste complète est dans
`apps/api/.env.example` et dans les fichiers `config/*.php`.

### Sécurité générale

| Variable | Rôle | À régler |
|---|---|---|
| `TRUSTED_PROXIES` | Proxys dont les en-têtes `X-Forwarded-For/Proto/Port` sont crus (adresses ou CIDR, `*` seulement si l'API n'est joignable que par le proxy). `X-Forwarded-Host` n'est **jamais** cru. | **Oui** derrière Traefik / Nginx : sans elle, toutes les requêtes ont l'adresse du proxy (limites de débit partagées, liste d'adresses des jetons inopérante, cookie `Secure` mal posé). |
| `VAULT_KEY` | Clé maîtresse du coffre. Sans elle, dérivée d'`APP_KEY`. | Recommandé : une clé dédiée (`php artisan vault:rotate-key` pour changer). |
| `VAULT_PREVIOUS_KEYS` | Anciennes clés acceptées en lecture après une rotation. | Pendant une rotation. |

### Jetons, OAuth, MCP

| Variable | Rôle |
|---|---|
| `ACCESS_TOKENS_RATE_LIMIT` | Requêtes par minute et par jeton d'accès personnel. |
| `SCHEMA_PUSH` | `true` pour autoriser `supabase-laravel db push` (portée `schema:write`) à modifier la base principale. Désactivé par défaut ; c'est le seul interrupteur (`STUDIO_SCHEMA_WRITES` ne l'ouvre pas). Voir la section 5 ter. |
| `DECLARATIVE_ALLOW_CODE_PUSH`, `DECLARATIVE_ALLOW_SECURITY_PUSH` | `false` par défaut. Un `db push` par jeton dont la différence porte le drapeau `code` (fonction, contrainte `CHECK`, valeur par défaut, index sur expression, règle d'accès…), respectivement `security` (RLS, règle d'accès, droits, `SECURITY DEFINER`), est refusé (403) tant que l'interrupteur correspondant est fermé, même si le client donne son accord. `php artisan schema:apply` n'est pas concerné. |
| `SCHEMA_PATH`, `SCHEMA_MAX_FILES`, `SCHEMA_MAX_BYTES`, `SCHEMA_MAX_STATEMENTS` | Dossier des fichiers de schéma (`database/schema`) et bornes d'un envoi (2000 fichiers, 8 Mo, 20000 instructions). |
| `SCHEMA_TIMEOUT_MS`, `SCHEMA_MAX_ROUNDS` | Bornes du chargement des fichiers dans la base jetable : durée totale à l'horloge (120000 ms) et nombre de tours de rejeu d'une instruction qui dépend d'un fichier lu plus tard (100). Chaque instruction reste sous `BRANCHES_STATEMENT_TIMEOUT_MS` et `BRANCHES_LOCK_TIMEOUT_MS`, renvoyés avant chacune. |
| `SCHEMA_SCRATCH_TTL_MINUTES`, `BRANCHES_ORPHAN_MINUTES` | Durée de vie de la ligne de registre d'une base jetable (15 min) et âge à partir duquel `branches:prune` supprime une base jetable de cette installation qu'aucune ligne ne nomme (30 min). |
| `SCHEMA_REFUSED_EXTENSIONS` | Extensions de la base principale qui ne sont **pas** recréées dans la base jetable (`dblink,postgres_fdw,file_fdw,http,pg_net` : elles atteignent le réseau ou les fichiers du serveur). |
| `OAUTH_ENABLED`, `OAUTH_ISSUER` | Serveur OAuth 2.1. **Fixer `OAUTH_ISSUER`** à l'URL publique HTTPS de l'API (sinon l'émetteur vient d'`APP_URL`). |
| `OAUTH_DYNAMIC_REGISTRATION`, `OAUTH_REGISTRATION_*` | Enregistrement dynamique des clients (MCP) et ses limites. |
| `OAUTH_ACCESS_TOKEN_TTL`, `OAUTH_AUTH_CODE_TTL`, `OAUTH_REFRESH_TOKEN_DAYS` | Durées de vie. |
| `MCP_MAX_REQUEST_BYTES`, `MCP_MAX_RESULT_BYTES` | Bornes du serveur MCP. |

### Authentification

| Variable | Rôle |
|---|---|
| `AUTH_HOOKS_REQUIRE_HTTPS`, `AUTH_HOOKS_ALLOW_PRIVATE_NETWORKS` | Webhooks des hooks d'authentification (HTTPS et réseaux publics par défaut). |
| `AUTH_HOOKS_POSTGRES_ROLE` | Rôle sous lequel s'exécutent les hooks en fonction PostgreSQL (`supabase_auth_admin`) ; la migration le crée si le rôle de connexion a `CREATEROLE`, sinon le créer à la main. |
| `THIRD_PARTY_AUTH_ENABLED` | Jetons d'émetteurs tiers (Firebase, Auth0, Keycloak…), réglés ensuite dans Studio › Fournisseurs d'identité. |

### Studio

| Variable | Rôle |
|---|---|
| `STUDIO_SCHEMA_WRITES` | Écritures du concepteur de schéma (`false` par défaut). Une table créée n'est exposée par `/rest/v1` qu'une fois déclarée dans `rest.resources` et dotée de droits. |
| `STUDIO_AI_ENABLED`, `STUDIO_AI_DRIVER`, `STUDIO_AI_MODEL`, `STUDIO_AI_BASE_URL`, `STUDIO_AI_API_KEY`, `STUDIO_AI_MAX_TOKENS`, `STUDIO_AI_DAILY_QUOTA`, `STUDIO_AI_TIMEOUT` | Assistant IA (coupé par défaut). De préférence, régler le fournisseur dans Studio › Configuration › IA (clé au coffre) et activer la brique dans Studio › Modules de la plateforme. |
| `STUDIO_AI_ALLOW_PRIVATE_NETWORKS` | `true` seulement pour un Ollama local. |
| `STUDIO_LOG_DRAINS_ALLOW_PRIVATE` | `false` par défaut (c'était `true`) : les exports de journaux, les webhooks d'alerte, la passerelle SMS Android et les adresses saisies dans Studio › Configuration ne joignent que des adresses publiques. Mettre `true` si Loki, un collecteur ou la passerelle SMS sont sur le réseau local, sinon ces envois sont refusés (« réseau privé ») après la mise à jour. Les adresses de lien local et de métadonnées cloud restent toujours refusées. En mode `registry`, seule l'installation règle ce commutateur, l'adresse de la passerelle SMS et l'adresse du fournisseur d'IA : dans un projet hébergé ces trois réglages sont en lecture seule et valent ce que donne le `.env` de la plateforme. |
| `BRANCHES_MERGE` | Fusion d'une branche depuis le Studio (`false` par défaut ; la commande `branches:merge` reste disponible). La fusion écrit dans la base principale : ne l'ouvrir qu'en connaissance de cause. |
| `BRANCHES_WRITES` | Sur une branche, l'éditeur SQL, le concepteur de schéma et les règles RLS écrivent même si `STUDIO_SQL_WRITES`, `STUDIO_SCHEMA_WRITES` et `STUDIO_POLICY_WRITES` sont à `false` (`true` par défaut). |
| `BRANCHES_MAX`, `BRANCHES_TTL_HOURS`, `BRANCHES_PRUNE_AT` | Nombre de branches par installation ou projet (5), durée de vie en heures (168 ; `0` : jamais) et heure de la purge quotidienne (`04:10`). |
| `BRANCHES_STRATEGY` | `auto` (défaut : une branche avec données est copiée par `CREATE DATABASE … TEMPLATE` si personne n'est connecté à la source, sinon par `pg_dump`) ou `dump` (toujours `pg_dump` / `pg_restore`). |
| `BRANCHES_DB_PREFIX` | Préfixe des bases et des rôles des branches (`br_`). |
| `BRANCHES_ALLOW_OPEN_SOURCE` | `false` par défaut : une branche est refusée tant que la base source accepte les connexions de tous les rôles (voir ci-dessous). |
| `BRANCHES_LOCK_TIMEOUT_MS`, `BRANCHES_STATEMENT_TIMEOUT_MS` | Délais d'une fusion : attente d'un verrou (5000) et durée d'une instruction (60000). |
| `STUDIO_AI_AUDIT_CONTENT` | `true` pour garder le prompt et la réponse dans le journal (non recommandé). |

### Stockage compatible S3 et temps réel

| Variable | Rôle |
|---|---|
| `SUPABASE_STORAGE_S3`, `SUPABASE_STORAGE_S3_REGION` | Point d'accès `/storage/v1/s3` (les clés se créent dans Studio › Stockage › Accès S3). |
| `SUPABASE_STORAGE_S3_RATE_LIMIT`, `SUPABASE_STORAGE_S3_UNSIGNED_RATE_LIMIT` | Débit par clé vérifiée et par adresse, et pour les requêtes non signées. |
| `REALTIME_BROADCAST_RETENTION_DAYS` | Conservation des messages relisibles (`realtime.send`, 3 jours). |

### Valeurs de production

Ce que l'image et `apps/api/production/docker-compose.yaml` règlent par défaut,
et ce qu'il reste à fournir. Une valeur du `.env` du déploiement l'emporte
toujours.

| Variable | Valeur de production | Pourquoi |
|---|---|---|
| `PHP_OPCACHE_ENABLE`, `PHP_OPCACHE_VALIDATE_TIMESTAMPS` | `1` et `0` (défauts du compose) | Le code d'une image ne change pas : OPcache actif, sans relecture des fichiers. `VALIDATE_TIMESTAMPS=1` seulement si les sources sont montées en volume. |
| `PHP_MEMORY_LIMIT` | `256M` tant qu'elle n'est pas réglée | L'image de base (serversideup/php) exporte `256M` : le repli `512M` de `zzz-custom-php.ini` (`${PHP_MEMORY_LIMIT:-512M}`, syntaxe de PHP 8.3) ne joue donc pas. La régler (`512M`) si les processus Horizon, dont le seuil `memory` est de 512 Mo, doivent pouvoir l'atteindre ; le compose ne la transmet pas, la mettre dans le `.env`. `expose_php` est coupé. |
| `LOG_LEVEL` | `warning` (défaut du compose) | `debug` est trop bavard en production (volume des journaux, données de requêtes). |
| `SESSION_SECURE_COOKIE` | `true` | Défaut de `config/session.php` dès que `APP_ENV=production`. Ne mettre `false` que pour une pile servie en HTTP (réseau local, pile de vérification). |
| `SESSION_ENCRYPT` | `false` (inchangé) | Les sessions sont dans Redis, côté serveur. Passer à `true` déconnecte toutes les sessions en cours. |
| `CACHE_STORE` | `redis` | **À mettre dans le `.env`** : le compose ne transmet que `CACHE_DRIVER`, que rien ne lit ; sans `CACHE_STORE`, le cache est la table `cache` de la base. Les verrous du planificateur (`onOneServer`) et de `migrate --isolated` vivent dans ce cache : il doit être commun à tous les réplicas (`redis` ou `database`, jamais `file` ni `array`). |
| `REDIS_QUEUE_RETRY_AFTER` | `3700` (défaut de `config/queue.php`) | Doit dépasser le plus long `timeout` de `config/horizon.php` (sauvegardes : 3600 s), sinon une tâche encore en cours est donnée à un second processus et tourne deux fois. Revers : la tâche d'un processus mort attend ce délai avant d'être reprise. |
| `MIGRATE_ISOLATED` | `auto` | Au démarrage, `migrate --force` prend le verrou de Laravel (`--isolated`) quand `CACHE_STORE` vaut `redis`, `memcached` ou `dynamodb` : un seul réplica migre, les autres passent (code 0) sans attendre la fin. `1` / `0` force le choix ; avec le cache `database`, `1` ferait échouer une première installation (la table `cache_locks` n'existe pas encore). |
| `AUTORUN_LARAVEL_MIGRATION_ISOLATION` | `true` avec plusieurs réplicas et `CACHE_STORE=redis` | Avec `AUTORUN_ENABLED=true` (défaut du compose de production), l'image de base lance elle-même `migrate --force` avant nos services, **sans verrou** par défaut : c'est cette variable qui lui ajoute `--isolated`. Même réserve qu'au-dessus pour le cache `database`. |
| `PROJECTS_MIGRATE_STRICT` | `0` (compose de production), `1` (pré-production) | Mode `registry` : `1` fait échouer le démarrage quand le registre ou un projet n'a pas pu être migré. |
| `stop_grace_period`, `S6_KILL_GRACETIME` | `120s` et `15000` ms | À l'arrêt, s6 arrête ses services et attend qu'ils finissent : Horizon termine la tâche en cours, dans la limite de `stop_grace_period` (Docker tue le conteneur ensuite ; 10 s sans ce réglage). `S6_KILL_GRACETIME` est le délai laissé ensuite aux processus restants ; il s'ajoute à chaque arrêt. Une sauvegarde d'une heure n'y tient pas : ne pas redéployer pendant la fenêtre des sauvegardes. |
| `BACKUP_ARCHIVE_PASSWORD` | à fournir (ou Studio › Sauvegardes) | Chiffre le zip de `backup:run` (AES-256). Sans lui, l'archive est lisible par quiconque atteint le disque de sauvegarde ; en production, `backup:run` l'écrit en avertissement dans les journaux à chaque passage. Le garder hors du serveur : il faut celui du moment de la sauvegarde pour restaurer ([`RESTAURATION.md`](RESTAURATION.md)). |

**Chiffrer le dépôt pgBackRest** (`apps/api/production/postgres-ha`). Le dépôt
(sauvegardes de base et WAL) n'est pas chiffré par défaut. Deux variables du
`.env` de la pile, transmises par le compose aux services `postgres` et
`postgres-backup` (et donc à `restore-pitr.sh`) :

| Variable | Défaut | Rôle |
|---|---|---|
| `PGBACKREST_REPO1_CIPHER_TYPE` | `none` | `aes-256-cbc` pour chiffrer le dépôt 1 (`repo1-cipher-type`). |
| `PGBACKREST_REPO1_CIPHER_PASS` | vide | Phrase secrète (`repo1-cipher-pass`), obligatoire dès que le type n'est pas `none` ; en garder une copie hors du serveur. |

Le compose passe toujours les deux variables, mais `scripts/pgbackrest-cipher.sh`
(lu par `primary-entrypoint.sh`, `backup-loop.sh` et `restore-pitr.sh`) ne les
laisse dans l'environnement que si elles ont un sens : type `none` ou vide,
les deux sont retirées (une option `PGBACKREST_*` vide n'est pas valide pour
pgBackRest) ; type renseigné sans phrase secrète, le script s'arrête avec un
message plutôt que de créer un dépôt illisible.

Le chiffrement se choisit **avant la création de la stanza** : pgBackRest
refuse de l'activer, ou de le retirer, sur une stanza qui existe. Une
installation en service, dont la stanza `main` n'est pas chiffrée, **ne change
pas** : laisser `none`. Pour passer au chiffrement, il faut un dépôt neuf
(nouveau volume `pgbackrest`, ou nouveau chemin), les deux variables
renseignées, puis `stanza-create` (fait par `backup-loop.sh` au démarrage) et
une sauvegarde complète ; l'ancien dépôt reste lisible sans phrase secrète
tant qu'il est conservé. Les stockages distants du Studio (dépôts 2 à 9,
`conf.d/repoN.conf`) ne sont pas concernés : leur chiffrement se règle côté
compartiment.

**Pooler de connexions (PgBouncer, profil `pooler`).** Optionnel, absent par
défaut. Les composes `apps/api/production/docker-compose.yaml` (service
`pgbouncer`) et `apps/api/production/preprod/docker-compose.yml` (service
`sl-preprod-pgbouncer`) portent un PgBouncer (image `edoburu/pgbouncer`, mode
`transaction`) activé par `COMPOSE_PROFILES=pooler`. Une image dans un compose
n'est pas une dépendance de l'application. Mise en service :

| Variable | Valeur | Rôle |
|---|---|---|
| `DB_HOST`, `DB_PORT` | `pgbouncer`, `6432` | L'API (requêtes, files d'attente) passe par le pooler. |
| `DB_DIRECT_HOST`, `DB_DIRECT_PORT` | la base elle-même, `5432` | Connexion `pgsql_direct` (`config/database.php`) pour ce qui exige une session entière. Vides : `pgsql_direct` est la connexion par défaut sous un autre nom, rien ne change. Avec l'hôte direct seul, le port direct vaut `5432`. `DB_DIRECT_SSLMODE` : sinon `DB_SSLMODE`. |
| `DB_POOLER` | `true` | Passe PDO en requêtes préparées émulées (`PDO::ATTR_EMULATE_PREPARES`) : une requête préparée côté serveur ne survit pas à un pool par transaction. |
| `POOLER_UPSTREAM_HOST`, `POOLER_UPSTREAM_PORT` | défaut : `DB_DIRECT_*` | Où PgBouncer se connecte (production). |
| `POOLER_AUTH_TYPE`, `POOLER_MAX_CLIENT_CONN`, `POOLER_DEFAULT_POOL_SIZE` | `scram-sha-256`, `500`, `20` | Réglages de PgBouncer. |

Ce qui **doit garder une connexion directe** (session de bout en bout, que le
mode transaction rompt) :

- `LISTEN` / `NOTIFY` : `php artisan realtime:listen` (`packages/realtime`,
  `ListenCommand`). Dès que `DB_DIRECT_HOST` est renseigné, `config/realtime.php`
  fait pointer `realtime.connection` sur `pgsql_direct` (sauf
  `REALTIME_CONNECTION` explicite). Derrière un pooler, une écoute `LISTEN`
  n'arriverait jamais.
- Les verrous consultatifs **de session** (`pg_try_advisory_lock`) : le
  provisionnement des projets et les branches, qui les prennent sur la
  connexion `platform`. Sans `PLATFORM_DB_HOST`, celle-ci suit
  `DB_DIRECT_HOST`, jamais le pooler ; avec `PLATFORM_DB_HOST`, il doit
  désigner la base, pas le pooler. Les verrous `pg_advisory_xact_lock` (quota
  de stockage, blocs d'identifiants de la synchronisation, garde d'utilisateurs)
  vivent dans une transaction : le mode transaction les supporte.
- Les migrations : l'étape `db-migration` (`db-migrate.sh`) ajoute
  `--database=pgsql_direct` dès que `DB_DIRECT_HOST` est renseigné. Avec
  `AUTORUN_ENABLED=true`, l'image de base lance elle-même un `migrate` sur la
  connexion par défaut (donc le pooler) avant nos services : y mettre
  `AUTORUN_LARAVEL_MIGRATION=false` quand le pooler est actif, pour que seule
  l'étape `db-migration` migre, en direct.
- Les fonctions de session de la file d'attente : la file `database` et les
  verrous du cache `database` supposent un `SELECT ... FOR UPDATE` dans une
  transaction (acceptable) mais pas de `SET` de session ; Redis (défaut) n'est
  pas concerné.

Limites : un seul rôle par PgBouncer tel que le compose le configure. Le mode
multi-projets (un rôle et une base par projet, `PLATFORM_*`) ne passe pas par
lui : le registre et les projets restent en direct. `search_path` est celui par
défaut (`public`) : ne pas compter sur un `SET search_path` de session. TLS :
`POOLER_SERVER_SSLMODE` règle le lien PgBouncer vers la base ; le lien de l'API
vers PgBouncer est en clair sur le réseau Docker (`DB_SSLMODE=prefer`).

---

## 3. Proxy et serveur web

- **En-tête `Host`** : le proxy doit transmettre l'hôte tel que le client l'a
  envoyé. La signature SigV4 du point d'accès S3 le couvre, et en mode
  `registry` c'est lui qui choisit le projet.
- **Apache** : le `.htaccess` par défaut de Laravel redirige les chemins qui
  finissent par `/`, ce qui casse `ListBuckets` du point d'accès S3. Retirer
  cette règle pour `/storage/v1/s3`, ou servir l'API par Nginx.
- **Console de la plateforme** (mode `registry`) : la servir sur la **même
  origine** que `/platform/v1` (l'hôte `PROJECTS_CONSOLE_HOST`) ; ce chemin
  n'est pas dans les chemins CORS.
- **Fichiers publics des projets** : `/storage` pointe sur le répertoire de
  l'installation ; pour le disque `public` d'un projet hébergé, prévoir un alias
  Nginx par hôte.
- **Corps des `DELETE`** : le concepteur de schéma envoie `cascade` dans le
  corps d'un `DELETE` ; vérifier que le proxy ne le retire pas.

---

## 4. Processus à faire tourner

| Processus | Mode `single` (défaut) | Mode `registry` |
|---|---|---|
| Serveur HTTP (php-fpm / Octane) | inchangé | inchangé |
| Files | `queue:work` / Horizon | inchangé (la ref du projet voyage dans la tâche) |
| Planificateur | `schedule:run` chaque minute (ou `schedule:work`, qui le fait lui-même) | **`projects:schedule-run`** chaque minute |
| Temps réel | `realtime:listen` | **`projects:realtime-listen`** |

L'image de production (`apps/api/production`) suit `PROJECTS_MODE` toute seule :
ses services `scheduler-worker` et `realtime-listener` lancent la commande du
mode en cours, et au démarrage, en mode `registry`, elle lance les migrations
du registre puis `projects:migrate --all` (un échec est écrit en erreur dans
les journaux et les projets ne sont pas migrés sur un registre qui n'a pas pu
l'être ; `PROJECTS_MIGRATE_STRICT=1` fait échouer le démarrage à la place).
`platform:install` reste une commande lancée une fois, à la main.
Hors de cette image, remplacer les deux commandes à la main.

Le service `scheduler-worker` lance `schedule:work` en mode `single` ; en mode
`registry`, une passe `projects:schedule-run` au début de chaque minute, et il
transmet le signal d'arrêt à la passe en cours. Toutes les tâches de
`routes/console.php` portent `onOneServer()` : avec plusieurs réplicas de
l'image, chacune ne part qu'une fois par échéance, à condition que le cache
soit commun aux réplicas (voir « Valeurs de production », § 2).

Tâches planifiées ajoutées (lancées par le planificateur, rien à faire) :
`oauth:prune` (horaire), `realtime:prune-broadcasts` (quotidienne),
`supabase-storage:prune-uploads`, `branches:prune` (quotidienne, heure
`BRANCHES_PRUNE_AT` : supprime la base et le rôle des branches expirées, des
bases jetables des schémas déclaratifs qu'un processus mort a laissées, et de
celles de cette installation qu'aucune ligne du registre ne nomme ; en
mode `registry`, celles de tous les projets), et en mode `registry` `projects:purge`,
`projects:backup --all`, `projects:collect-usage` (heures `PROJECTS_BACKUP_AT`
et `PROJECTS_USAGE_AT`).

---

## 5. Passer au mode multi-projets (`PROJECTS_MODE=registry`)

Le mode `single` (défaut) ne lit jamais le registre et ne change rien. Le
passage se fait dans cet ordre ; **la création d'un projet est refusée tant que
les points 1 à 3 ne sont pas faits.**

1. **Base du registre à part** : `PLATFORM_DB_DATABASE` (et `PLATFORM_DB_HOST`,
   `PLATFORM_DB_PORT`, `PLATFORM_DB_USERNAME`, `PLATFORM_DB_PASSWORD`) doivent
   désigner une base **distincte** de celle de l'installation. Un registre dans
   la base du projet 1 est refusé (ses administrateurs pourraient le lire avec
   l'éditeur SQL). `PROJECTS_ALLOW_SHARED_REGISTRY` est réservé aux tests.
2. **Rôle d'administration dédié** : `PLATFORM_ADMIN_DB_USERNAME` /
   `PLATFORM_ADMIN_DB_PASSWORD`, un rôle qui a `CREATEDB` et `CREATEROLE`,
   **différent** du rôle de l'installation (refusé sinon).
3. **Fermer les bases à `PUBLIC`** : sur la base du registre, celle de
   l'installation et celle de chaque projet, donner `CONNECT` au rôle propre
   puis `REVOKE CONNECT ON DATABASE … FROM PUBLIC`. Tant qu'une base du
   registre est ouverte à tous, `projects:create` répond `cluster_open`.

   **Ce que fait une fois l'administrateur de la base (superutilisateur)**,
   vérifié sur PostgreSQL 18 avec des rôles applicatifs sans aucun privilège
   de superutilisateur (liste complète et rejouable :
   `apps/api/production/registry-check/dba.sql`) :
   - créer les trois rôles de la couche RLS, `anon`, `authenticated` et
     `service_role` (ce dernier avec `BYPASSRLS`, que seul un superutilisateur
     peut donner), et les donner au rôle de l'installation ;
   - les donner au rôle d'administration **avec `ADMIN OPTION`**
     (`grant anon, authenticated, service_role to <admin> with admin option,
     inherit false, set false`) : depuis PostgreSQL 16, `CREATEROLE` ne suffit
     plus pour les attribuer au rôle d'un nouveau projet ;
   - `PLATFORM_ADMIN_DB_DATABASE` : la base où le rôle d'administration se
     connecte. Par défaut c'est celle du registre, qu'il ne peut plus ouvrir
     une fois fermée à `PUBLIC` : indiquer `postgres` (ou lui donner `CONNECT`
     sur le registre) ;
   - **pgvector** n'est pas une extension « de confiance » : ni le rôle de
     l'installation ni le rôle d'administration ne peuvent la créer. La créer
     une fois dans la base de l'installation, et dans une base modèle
     (`create database … ; create extension vector ; alter database … with
     is_template true allow_connections false`) désignée par
     `PROJECTS_DB_TEMPLATE` : chaque projet en est copié. Ne pas mettre
     `vector` dans `PROJECTS_DB_EXTENSIONS` dans ce cas. Sans cela, les
     migrations passent quand même (un avertissement, pas de recherche
     sémantique).

   Depuis PostgreSQL 16, le rôle d'administration devient membre (`INHERIT`,
   `SET`) du rôle de chaque projet qu'il crée : c'est ce qui lui permet de lui
   attribuer sa base et de la fermer. Il peut donc lire les bases des projets ;
   ses identifiants se protègent comme ceux d'un superutilisateur.
4. **Installer le registre** : `php artisan platform:install` (l'installation
   actuelle devient le projet 1, sans déplacement de données).
5. **Hôte de la console** : `PROJECTS_CONSOLE_HOST` (ex. `console.exemple.com`),
   un certificat pour cet hôte et `*.exemple.com` (DNS-01).
6. **Premier administrateur de plateforme** :
   `php artisan platform:admin:create <email>` (mot de passe affiché une fois ;
   le TOTP s'enrôle à la première connexion sur `/console`).
7. **Clés de l'API de gestion** (scripts, CI) : `php artisan platform:key:create <nom>`.
8. **Basculer** : `PROJECTS_MODE=registry`, remplacer les processus (§ 4),
   redémarrer.
9. **Créer un projet** : `php artisan projects:create <ref> "<nom>" --host=<hôte>`
   ou depuis la console. La création migre la base du projet puis y écrit les
   **données de référence** (étape `seed` : rôles `admin` et `user`,
   permissions, menus et groupes de la barre latérale, pays, langues,
   traductions, préférences par défaut), sans aucun compte : ni
   `ADMIN_EMAIL` / `ADMIN_PASSWORD` (réservés à l'installation), ni données de
   démonstration. Un projet créé avant cette étape les reçoit à sa prochaine
   migration : `php artisan projects:migrate <ref>` (ou `--all`).
   Puis, pour chaque projet :
   - **premier administrateur** du projet :
     `php artisan projects:admin:create <ref> <email> [--name="Prénom Nom"]`
     (utilisateur au rôle `admin` dans la base du projet ; mot de passe généré,
     affiché une seule fois, jamais journalisé ; connexion sur `/admin/login`
     de l'hôte du projet). Refusé si l'e-mail existe déjà dans ce projet, si sa
     limite de comptes (`max_users`) est atteinte ou s'il n'a pas encore ses
     données de référence. En une fois à la création :
     `php artisan projects:create <ref> "<nom>" --host=<hôte> --admin-email=<email> [--admin-name=]` ;
     par l'API de gestion : `POST /platform/v1/projects/{ref}/admins`
     (`{"email": …, "name": …}`, mot de passe dans la réponse seulement) ;
   - **temps réel** : créer son locataire sur le serveur Phoenix, puis
     `php artisan projects:realtime-tenant <ref> --tenant=<locataire>` (sans
     locataire, le projet n'a pas de temps réel, jamais celui de l'installation) ;
     `--sync` lui pousse ensuite la JWKS du projet, pour un client supabase-js
     (voir § 5 quinquies) ;
   - **clés d'API** du projet : `php artisan projects:key:create <ref> <nom>`
     (`--kind=publishable` pour les clients, préfixe `sl_pk_` ; `--kind=secret`
     de serveur à serveur, préfixe `sl_sk_` ; `--expires=` facultatif).
10. **Après une durée de vie de jeton** suivant la bascule :
    `PROJECTS_INSTALLATION_REQUIRE_REF=true` (l'installation n'accepte plus de
    jeton sans claim `ref`). Puis, si les clients envoient leur clé :
    `PROJECTS_API_KEYS_REQUIRED=true`.

Réglages utiles du mode `registry` :

| Variable | Rôle |
|---|---|
| `PROJECTS_STORAGE_BASE_ROOT` | Racine des fichiers ; ceux d'un projet sont sous `<racine>/projects/<ref>` (jamais dans la sauvegarde de l'installation). |
| `PROJECTS_BACKUP_ROOT`, `PROJECTS_BACKUP_KEY`, `PROJECTS_BACKUP_KEEP`, `PROJECTS_BACKUP_KEEP_DAYS`, `PROJECTS_BACKUP_TIMEOUT`, `PROJECTS_BACKUP_BIN_PATH` | Sauvegardes par projet : placer `PROJECTS_BACKUP_ROOT` **hors** des disques servis et donner une clé dédiée (sinon dérivée d'`APP_KEY`). `pg_dump` / `pg_restore` doivent être installés. |
| `PROJECTS_DB_EXTENSIONS` | Extensions créées dans chaque nouvelle base (ex. `vector` pour pgvector). |
| `PROJECTS_PURGE_AFTER_DAYS` | Délai entre la suppression d'un projet et sa purge. |
| `PROJECTS_LIMIT_FEATURES`, `PROJECTS_LIMIT_STORAGE_BYTES`, `PROJECTS_LIMIT_USERS` | Limites par défaut des nouveaux projets (modifiables par projet dans la console). |
| `PROJECTS_SCHEDULE_CONCURRENCY`, `PROJECTS_SCHEDULE_TIMEOUT` | Planificateur multi-projets. |
| `PROJECTS_QUEUE_REQUIRE_REF` | Refuser une tâche sans projet (`false` par défaut). Recommandé à `true` en production une fois vérifié qu'aucune tâche utile n'est poussée hors d'un projet : une tâche sans référence est alors supprimée et journalisée au lieu de s'exécuter dans l'installation. Seules les tâches marquées `PlatformJob` passent ; les notifications, courriels, écouteurs et diffusions mis en file depuis une commande lancée hors projet (`php artisan …` sans contexte) ne peuvent pas porter cette marque et seraient perdus, d'où la valeur par défaut. |
| `PROJECTS_REALTIME_SHARED_BROADCASTER` | Laisser Pusher/Soketi aux projets hébergés (coupé par défaut). |
| `PROJECTS_CONSOLE_*` | Session, verrouillage, ré-authentification et limites de la console. |

---

## 5 bis. Branches de base de données (Studio › Branches)

Prérequis, dans les deux modes :

- **Migrations** : `php artisan migrate` crée `database_branches` et
  `database_branch_operations` et l'entrée de menu « Branches » ; en mode
  `registry`, relancer aussi `php artisan platform:install` (le registre des
  branches vit dans la base de la plateforme).
- **Rôle d'administration du cluster** : `PLATFORM_ADMIN_DB_USERNAME` /
  `PLATFORM_ADMIN_DB_PASSWORD` (connexion `platform_admin`), avec `CREATEDB`
  et `CREATEROLE`, de préférence distinct du rôle de l'installation. Sans lui,
  l'écran l'indique et la création est refusée. La copie par `TEMPLATE` (une
  branche avec données, source sans session) demande en plus que ce rôle puisse
  changer le propriétaire des objets copiés (superutilisateur, ou membre des
  deux rôles) ; sinon laisser `BRANCHES_STRATEGY=dump`.
- **`pg_dump` / `pg_restore`** de la même version majeure que le serveur, dans
  le `PATH` ou sous `PROJECTS_BACKUP_BIN_PATH` (`DB_DUMP_BINARY_PATH` à défaut).
- **Base source fermée** : le rôle d'une branche n'a aucun droit sur les autres
  bases à condition que celles-ci n'acceptent pas tous les rôles. Sur la base de
  l'installation (mode `single`) : `GRANT CONNECT ON DATABASE "<base>" TO
  "<rôle de l'application>"` puis `REVOKE CONNECT ON DATABASE "<base>" FROM
  PUBLIC`. Tant que ce n'est pas fait la création répond `source_open`
  (`BRANCHES_ALLOW_OPEN_SOURCE=true` lève le refus, non recommandé).
- **`DB_HOST` / `DB_DATABASE` / `DB_USERNAME`** : la source doit être décrite
  ainsi (pas par `DB_URL`).
- **Sauvegarde avant fusion** : en mode `single`, `backup:run --only-db` doit
  fonctionner (disque et chiffrement de `config/backup.php`) ; en mode
  `registry`, la sauvegarde par projet (`PROJECTS_BACKUP_ROOT`,
  `PROJECTS_BACKUP_KEY`). Une sauvegarde qui échoue empêche la fusion.

Commandes : `branches:create {name} [--from=main] [--with-data]`,
`branches:list`, `branches:diff {name} [--sql]`, `branches:merge {name}
[--accept-source-changes] [--allow-destructive] [--allow-code] [--allow-security] [--force]`,
`branches:delete {name} [--force]`, `branches:prune`. En mode `registry`,
ajouter `--project=<ref>` (sauf `branches:prune`, qui traite tous les projets).

Une branche « avec données » contient une copie de toutes les lignes, données
personnelles et secrets compris : la réserver aux cas où le schéma seul ne
suffit pas, et la supprimer dès la fin de l'essai.

---

## 5 ter. Schémas déclaratifs et CLI

Le schéma `public` se décrit en fichiers SQL versionnés (`database/schema` :
`tables/<table>.sql`, `functions.sql`, `policies.sql`). Rien à migrer : la
fonction réutilise les branches (section 5 bis).

Prérequis : le **rôle d'administration du cluster** (`PLATFORM_ADMIN_DB_*`,
`CREATEDB` et `CREATEROLE`) et la **base source fermée** de la section 5 bis.
`pg_dump` n'est pas nécessaire. Avant d'appliquer, la **sauvegarde** de la
section 5 bis doit fonctionner.

| Commande | Effet |
|---|---|
| `php artisan schema:dump [--path=] [--clean]` | Écrit l'état actuel en fichiers. Deux exécutions de suite donnent les mêmes octets. Un fichier de `tables/` sans table correspondante est signalé et conservé ; `--clean` le supprime. |
| `php artisan schema:diff [--path=] [--prune] [--json]` | Charge les fichiers dans une base jetable (supprimée à la fin, même en cas d'échec) et affiche ce qui manque à la base principale, avec les drapeaux `destructive`, `code`, `security`. Ne modifie rien. |
| `php artisan schema:diff --write [--name=] [--migrations-path=]` | Écrit la différence dans `database/migrations/<date>_schema_<nom>.php` ; `down()` revient en arrière, ou lève une exception si la migration perd des données. **Voie recommandée en production** : relire la migration, puis `php artisan migrate`. |
| `php artisan schema:apply [--path=] [--prune] [--allow-destructive] [--allow-code] [--allow-security] [--force]` | Applique comme une fusion de branche : sauvegarde, verrou du projet, une transaction. **Refusé en production sans `--force`.** |

En mode `registry`, ajouter `--project=<ref>`.

À savoir :

- Les fichiers ne sont exécutés **que dans la base jetable**, sous un rôle sans
  droit sur les autres bases. Avant toute exécution, une liste blanche refuse
  tout ce qui n'est pas une définition : seuls passent `create` / `alter` /
  `drop` de `table`, `index`, `function`, `procedure`, `policy`, `type`,
  `sequence`, `view`, `grant` / `revoke` de droits sur un objet, et `comment`.
  Sont refusés entre autres les commandes psql, `copy`, `do`, `select`,
  `alter system`, les rôles, les bases, les extensions, `create table … as`.
- La base principale ne reçoit que le SQL reconstruit depuis les catalogues de
  la base jetable, jamais le texte des fichiers. **Ce SQL reste celui de
  l'auteur des fichiers** : le corps des fonctions, les règles d'accès et les
  droits y sont repris tels quels. Un `db push` par jeton revient donc à
  exécuter le SQL du porteur du jeton sur la base principale ; d'où
  `SCHEMA_PUSH`, puis `DECLARATIVE_ALLOW_CODE_PUSH` et
  `DECLARATIVE_ALLOW_SECURITY_PUSH`, tous fermés par défaut.
- Du code des fichiers peut s'exécuter dans la base jetable (une borne de
  partition, une valeur par défaut ou un index évaluent une fonction). Elle est
  donc bornée : rôle limité à une session, délais renvoyés avant chaque
  instruction, durée totale et tours de rejeu plafonnés, tout dans une seule
  transaction annulée à la fin (rien n'est jamais validé), sans les extensions
  de `SCHEMA_REFUSED_EXTENSIONS`. Une instruction en échec est signalée par son
  fichier, sa position et son code SQLSTATE ; le texte de l'erreur PostgreSQL
  n'est écrit que dans le journal du serveur.
- La base jetable est inscrite au registre des branches avant d'être créée
  (statut `scratch`, jamais listée) : si le processus meurt, `branches:prune`
  la supprime. La purge supprime aussi les bases jetables de cette installation
  (étiquetées par un commentaire dérivé de `APP_KEY`) qu'aucune ligne ne nomme.
- Le schéma `public` contient aussi les tables de la plateforme. **Une table ou
  une fonction qu'aucun fichier ne déclare est laissée en place** ; `--prune`
  demande explicitement de la supprimer (changement `destructive`).
- La base jetable reçoit les autres schémas de la base principale avec leurs
  fonctions (`auth.uid()` dans une règle d'accès) et les droits par défaut du
  schéma `public`. Les tables, vues ou types d'un autre schéma ne sont pas
  reproduits.
- **Vues, déclencheurs et types personnalisés ne sont pas comparés** : ils
  restent du ressort des migrations. Une fonction `SECURITY DEFINER` n'est
  jamais redonnée à `PUBLIC` par le dump.

### CLI `supabase-laravel` (`packages/cli`)

Installation et exemples : `packages/cli/README.md`. La CLI parle à
`/api/cli/v1`, réservé aux **jetons d'accès personnels** (une session de
navigateur y est refusée) d'un **administrateur**, avec ces portées, absentes
du serveur OAuth :

| Portée | Ouvre |
|---|---|
| `schema:read` | `db dump`, `gen types` |
| `schema:write` | `db diff` (les fichiers s'exécutent dans une base jetable du cluster ; chaque appel est journalisé, événement `schema.cli_diff`) et `db push` (en plus : `SCHEMA_PUSH=true`, et `DECLARATIVE_ALLOW_CODE_PUSH` / `DECLARATIVE_ALLOW_SECURITY_PUSH` selon les drapeaux de la différence) |
| `branches` | `branches list | create | diff | merge | delete` (`merge` demande aussi `BRANCHES_MERGE=true`) |
| `functions` | `functions list | deploy | delete` (fonctions edge, § 5 sexies : un jeton qui la porte déploie du code exécuté au prochain appel) |

`studio:write` n'ouvre aucune de ces routes, et ces portées n'ouvrent pas le
Studio. `db push` envoie les fichiers ; la base principale reçoit les
définitions reconstruites depuis la base jetable, corps de fonctions, règles
d'accès et droits compris : **un jeton `schema:write` avec `SCHEMA_PUSH=true`
et les deux interrupteurs `DECLARATIVE_ALLOW_*` ouverts exécute le SQL de son
porteur sur la base principale**. L'application exige la référence du projet
(`confirm`), l'empreinte de la différence lue (`expected`) et les accords ;
sans les interrupteurs serveur, les accords du client ne suffisent pas.

**Compromis à connaître** : dans le Studio, créer, fusionner ou supprimer une
branche demande une ré-authentification récente. Un jeton ne peut pas la
fournir : la CLI la remplace par le nom de la branche retapé (ou `--yes`),
l'empreinte de la différence pour la fusion, et la portée `branches`. Un jeton
volé portant cette portée peut donc créer et supprimer des branches, et
fusionner si `BRANCHES_MERGE=true`. Donner ces jetons avec une durée courte et
une liste d'adresses IP autorisées.

---

## 5 quater. Une adresse par projet, et la pré-production Dokploy

**Une adresse par projet.** En mode `registry`, `SESSION_DOMAIN` reste vide :
le cookie de session appartient à l'hôte qui l'a posé, donc à un seul projet.
Le front d'un projet doit alors être servi **sur le même hôte que son API**
(sur un autre hôte, il ne peut pas lire le cookie anti-CSRF). L'image du front
le fait seule avec `APP_API_UPSTREAM` (ex. `http://api:8080`) : nginx relaie
vers l'API les chemins `/api`, `/auth/v1`, `/rest/v1`, `/storage`,
`/realtime/v1`, `/sync/v1`, `/vector/v1`, `/platform/v1`, `/graphql`,
`/horizon`, `/.well-known`, `/oauth/{authorize,register,revoke,token}` et
`/up`, en gardant l'hôte demandé ; tout le reste est le front. Un seul
conteneur de front sert ainsi l'installation, tous les projets et la console
(`/console` sur l'hôte console). `APP_API_URL` vaut alors `/api`, et
`APP_API_MAX_BODY` (défaut `100m`) borne les envois relayés. Le proxy
(Traefik) n'a qu'une règle par hôte, vers le front. Côté API : déclarer
l'hôte du projet parmi ses origines « stateful » (console ou
`POST /platform/v1/projects/{ref}/origins`), et `TRUSTED_PROXIES`.

**Pré-production déployée par Dokploy** (`apps/api/production/preprod`) :

1. Sur le serveur, une fois : `sh make-env.sh <domaine de base>` (ex.
   `192.168.1.13.sslip.io`). Il écrit sous `/etc/dokploy/sl-preprod/` trois
   fichiers `0600` avec des secrets générés, jamais affichés : `stack.env`
   (application), `db.env` (PostgreSQL seul : l'application ne reçoit pas le
   mot de passe du superutilisateur), `redis.env`. Le dossier est sous
   `/etc/dokploy` parce que Dokploy lance `docker compose` depuis son propre
   conteneur, qui ne voit que cette arborescence.
2. Dans Dokploy : un service Compose, source GitHub, chemin
   `./apps/api/production/preprod/docker-compose.yml`. Onglet *Environment* :
   `SL_PREPROD_DOMAIN=<domaine de base>` et, au besoin, toute variable non
   secrète (ce qui y est écrit l'emporte sur `stack.env`). Onglet *Domains* :
   `slp-p1.<base>`, `slp-a.<base>`, `slp-b.<base>`, `slp-console.<base>`, tous
   vers le service `web`, port 80.
3. Déployer, puis, sur le serveur, depuis
   `/etc/dokploy/compose/<appName>/code/apps/api/production/registry-check` :
   `SL_REG_MANAGED=1 SL_PREPROD_DOMAIN=<base> SL_API_CONTAINER=<appName>-api-1
   SL_PG_CONTAINER=<appName>-sl-preprod-pg-1 SL_WEB_CONTAINER=<appName>-web-1
   bash check.sh`. La liste crée deux projets : pour la rejouer, supprimer
   d'abord les conteneurs et les trois volumes de la pile.
4. Console : `php artisan platform:admin:create <email>` dans le conteneur de
   l'API, puis `http://slp-console.<base>/console` (mot de passe affiché une
   fois ; le TOTP s'enrôle à la première connexion).

---

## 5 quinquies. Brancher `@supabase/supabase-js` sur Supabase Realtime

Le serveur Phoenix (`apps/api/production/realtime-phoenix`, image d'origine
`supabase/realtime`) peut servir un client `@supabase/supabase-js` /
`@supabase/realtime-js` sans modification, à côté du client maison de
`packages/js` (jeton court de `POST /api/broadcasting/phoenix`), qui ne change
pas.

**Ce que le client ouvre.** `createClient(url, clé)` ouvre
`ws(s)://<hôte>/realtime/v1/websocket?apikey=<clé>&vsn=…` et, pour un
`channel.send()` hors connexion, `POST /realtime/v1/api/broadcast`. Le serveur
attend `/socket/websocket` et `/api/broadcast`, et lit son locataire dans le
**premier libellé de l'en-tête `Host`** (`realtime-dev.…` → `realtime-dev`).

**Relais par le front.** Dans l'image du front, `APP_REALTIME_UPSTREAM`
(ex. `http://realtime-dev.supabase-realtime:4000`) relaie exactement ces deux
chemins (WebSocket avec `Upgrade`, délai de lecture d'une heure ; envoi HTTP
sous la limite de l'API relayée). Rien d'autre du serveur n'est exposé (ni
`/api/tenants`) ; le reste de `/realtime/v1` (`broadcast`, `replay`, `admin`)
reste à l'API. Vide (défaut) : rien ne change. Le locataire :

- sans `APP_REALTIME_TENANT`, nginx transmet l'hôte du visiteur : le
  locataire d'un projet est le **premier libellé de son hôte** (hôte
  `slp-a.<base>` → `projects:realtime-tenant <ref> --tenant=slp-a` ; la
  commande prévient si aucun hôte du projet ne commence par le locataire) ;
- avec `APP_REALTIME_TENANT=realtime-dev`, toutes les connexions vont à ce
  locataire (installation seule, hôte quelconque).

Derrière un autre proxy, reproduire la même chose : réécrire
`/realtime/v1/websocket` en `/socket/websocket` (en-têtes `Upgrade` et
`Connection: upgrade`) et `/realtime/v1/api/broadcast` en `/api/broadcast`,
avec un `Host` dont le premier libellé est le locataire. L'image de l'API ne
relaie pas le temps réel. nginx résout l'hôte de `APP_REALTIME_UPSTREAM` au
démarrage : un nom inconnu à ce moment empêche le front de démarrer.

**Clé du client : la clé anon du locataire.** Le serveur n'accepte à
l'ouverture que des JWT de son locataire ; une clé `sl_pk_…` est opaque, et
supabase-js présente aussi sa clé comme `access_token` quand personne n'est
connecté. La clé du client est donc la **clé anon** du locataire : un JWT HS256
de rôle `anon`, signé avec le secret du locataire (expire le 01/01/2036, la
même à chaque lecture ; changer le secret du locataire la révoque). Elle est
publique comme une clé publiable et n'ouvre que ce que le rôle `anon` peut
lire.

- installation : `php artisan realtime:phoenix-tenant --anon-key` ;
- projet : `php artisan projects:realtime-tenant <ref> --anon-key` ;
- Studio : `GET /api/studio/realtime-key` (administrateurs : `anon_key`,
  `tenant`, `websocket_url`).

```js
import { createClient } from '@supabase/supabase-js'

// Même origine que le front et l'API du projet.
const supabase = createClient('https://slp-a.example.org', '<clé anon>')
await supabase.auth.signInWithPassword({ email, password })

supabase.channel('room:42', { config: { private: true } })
  .on('broadcast', { event: 'message' }, ({ payload }) => console.log(payload))
  .subscribe()
```

L'API ignore cette clé (en-tête `apikey` et `Authorization` d'un client
déconnecté) : sans `PROJECTS_API_KEYS_REQUIRED`, `/auth/v1` et `/rest/v1`
répondent comme sans clé. Si le projet **exige** une clé `sl_pk_`, la garder
comme clé du client et ne donner la clé anon qu'au temps réel :

```js
const supabase = createClient(url, 'sl_pk_…', {
  realtime: {
    params: { apikey: '<clé anon>' },
    // Déconnecté : aucun access_token, le serveur prend la clé anon de l'adresse.
    accessToken: async () => (await supabase.auth.getSession()).data.session?.access_token ?? null,
  },
})
```

**Jetons des comptes : la JWKS de l'API.** Connecté, supabase-js envoie le
jeton d'accès ES256 du compte (`phx_join`, puis `access_token` à chaque
rafraîchissement). Le locataire le vérifie avec la JWKS de l'API, qu'il garde
lui-même (`jwt_jwks` est un jeu de clés, pas une adresse) ; son secret HS256
reste pour les jetons signés par l'API (jeton court, envois du serveur, clé
anon).

- installation : `php artisan realtime:phoenix-tenant` pousse la JWKS au
  locataire (`PUT /api/tenants/<locataire>`, signé avec
  `CHAT_PHOENIX_ADMIN_SECRET`, défaut `CHAT_PHOENIX_JWT_SECRET` : le
  `API_JWT_SECRET` du serveur). Le seed du compose recrée `realtime-dev` à
  chaque démarrage du conteneur : donner aussi la JWKS dans
  `REALTIME_JWT_JWKS` (`realtime:phoenix-tenant --jwks`, une ligne de JSON ;
  `null` par défaut, une valeur vide bloquerait le seed) ;
- projet : `php artisan projects:realtime-tenant <ref> --sync` (JWKS **du
  projet**) ;
- le secret n'est jamais renvoyé (il est donné à la création du locataire) :
  le serveur prend tout `jwt_secret` reçu pour un changement et coupe alors
  toutes les connexions du locataire. Une JWKS différente les coupe aussi (les
  clients se reconnectent seuls) ; la même JWKS ne change rien ;
- à refaire après chaque nouvelle clé de signature : après
  `supabase-auth:keys generate` (la clé d'attente est déjà publiée), puis la
  rotation ne coupe aucun jeton ;
- `CHAT_PHOENIX_TENANT` : nom du locataire de l'installation s'il n'est pas le
  premier libellé de `CHAT_PHOENIX_HOST` (ou de `CHAT_PHOENIX_URL`).

Seul un locataire existant est mis à jour : sa création (réglages de la base
de son extension `postgres_cdc_rls`) reste à l'exploitant ; sinon la commande
échoue sans rien écrire.

**Canaux privés et `postgres_changes`.** Au premier démarrage sur une base, le
serveur crée `realtime.messages` (RLS active, droits pour `anon`,
`authenticated`, `service_role`). Un canal privé n'est ouvert qu'à qui une
politique de `realtime.messages` le permet : celles de l'application
(`chat_rooms_members_read`, `realtime_topics_granted_*`, ces dernières lisent
la revendication `topics` du jeton court, absente d'un jeton de compte) sont
posées par des migrations qui sautent la table tant qu'elle n'existe pas ;
après ce premier démarrage : `php artisan realtime:phoenix-tenant --policies`
(projet : `projects:realtime-tenant <ref> --policies`). Pour un client
supabase-js, écrire les politiques de ses sujets, par exemple :

```sql
create policy room_members_read on realtime.messages for select to authenticated
using (realtime.topic() = 'room:' || (auth.jwt() ->> 'sub'));
```

Pour `postgres_changes` sous RLS, par table : `alter publication
supabase_realtime add table public.<table>;` (la publication est créée par
`prepare.sql`), `replica identity full` pour l'ancienne ligne, et `grant
select` au rôle qui écoute ; le serveur relit chaque changement sous le rôle et
les revendications de l'abonné (`auth.uid()`, `auth.jwt()`). Cette
publication est celle du serveur Phoenix, distincte des publications de
`packages/realtime` (Studio › Temps réel).

**Limites.** Le serveur vérifie la signature, `role` et `exp` d'un jeton de
compte, rien d'autre : ni sa session (un jeton d'une session révoquée reste
valable sur le temps réel jusqu'à son expiration, `AUTH_JWT_TTL`, 1 h par
défaut), ni ce que vérifie la route du jeton court (compte bloqué, OTP en
attente, e-mail non vérifié). Les politiques de `realtime.messages` et des
tables sont donc la seule barrière : les écrire en conséquence.

---

## 5 sexies. Edge Functions (`/functions/v1`)

Des fonctions TypeScript (Deno) appelées comme sur Supabase :
`supabase.functions.invoke('hello', { body })` (supabase-js ou
`client.functions.invoke()` de `packages/js`) envoie `POST /functions/v1/hello`.
Optionnel : sans moteur configuré, `/functions/v1` répond 404
`functions_disabled` et rien d'autre ne change.

**Le chemin d'une requête.** Le client appelle l'API (ou le front, qui relaie
`/functions/v1/` vers l'API en mode « même origine », `APP_API_UPSTREAM`).
L'API vérifie que la fonction existe et est active (sinon 404
`function_not_found`) et, si `verify_jwt` est activé (par défaut), que
l'appelant est un utilisateur connecté (session, jeton d'accès de `/auth/v1`)
ou présente une clé du projet (`apikey`, vérifiée par `VerifyProjectApiKey`) ;
sinon 401 `unauthorized`. Les refus de l'API portent `x-relay-error: true`
(supabase-js lève alors `FunctionsRelayError`). Une requête `OPTIONS` passe
toujours : la fonction gère elle-même CORS, comme sur Supabase. L'API relaie
ensuite la requête telle quelle au moteur (méthode, chemin après le nom,
chaîne de requête, en-têtes dont `Authorization` et `apikey`, corps en flux,
statut et en-têtes de la réponse). Ne sont jamais transmis : les cookies, le
jeton CSRF, `Host`, les en-têtes hop-by-hop ; `Set-Cookie` d'une fonction
n'atteint pas le client (l'hôte de l'API porte le cookie de session). Un corps
`multipart/form-data` est réémis en parties (PHP l'a déjà lu). Un jeton
d'accès personnel (`sl_pat_…`) n'appelle pas les fonctions (refus
`insufficient_scope`).

**Le moteur.** L'image officielle `supabase/edge-runtime`, version épinglée
`v1.79.2` (celle du `docker-compose.yml` de Supabase auto-hébergé ;
`EDGE_RUNTIME_IMAGE_TAG` pour une autre), lancée avec
`start --main-service /home/deno/functions/main`. Le routeur
`apps/api/production/edge-functions/main/index.ts` (monté en lecture seule
par-dessus le répertoire partagé) démarre un worker sur
`/home/deno/functions/<nom>` (`EdgeRuntime.userWorkers.create`), choisi par
les seuls en-têtes que l'API écrit (`x-sl-function-slug`, `x-sl-function-dir`),
jamais par le chemin ; l'API refuse (400 `invalid_path`) un chemin qui
contient un segment `.` ou `..`, même encodé (`%2e%2e`) ; un nouveau
déploiement (autre somme de contrôle, `x-sl-function-version`) démarre un
nouveau worker. Avec `FUNCTIONS_RELAY_SECRET`, le moteur ne répond qu'à
l'API (en-tête `x-sl-relay`) et suit ses décisions ; ses en-têtes `x-sl-*`
sont retirés avant la fonction. Sans secret, il ne doit être joignable par
personne d'autre que l'API (`VERIFY_JWT=true` lui fait alors vérifier le
jeton avec le JWKS de l'API : `SUPABASE_JWKS` ou `JWKS_URL`, ES256/RS256). Le
conteneur n'a **aucun port publié**. Ses variables (`SUPABASE_URL`,
`SUPABASE_ANON_KEY`, `SUPABASE_SERVICE_ROLE_KEY`…) sont transmises aux
fonctions, sauf celles du routeur (secret, JWKS) : n'y mettre aucun autre
secret.

**Le code.** Le Studio (Studio › Automatisation › Edge Functions) et la CLI
(`supabase-laravel functions new | deploy | list | delete`, portée
`functions`) écrivent les fichiers dans `FUNCTIONS_PATH`
(`<FUNCTIONS_PATH>/<nom>/index.ts` et les autres fichiers de la fonction),
le répertoire que le moteur monte comme `/home/deno/functions`. La table
`edge_functions` garde le nom, `verify_jwt`, l'état (`ACTIVE` / `INACTIVE`),
la version, la liste des fichiers et leur somme de contrôle. Un déploiement
est écrit à côté puis échangé par renommage (le moteur ne lit jamais un
déploiement à moitié écrit). Noms : lettres, chiffres, `-` et `_`, pas de `_`
en tête, `main` réservé ; chemins relatifs sans `..` ni fichier caché ;
extensions de texte (`.ts`, `.js`, `.json`…) ; 50 fichiers et 2 Mo au plus
par défaut (`FUNCTIONS_MAX_FILES`, `FUNCTIONS_MAX_BYTES`). Les écritures du
Studio et l'appel de test demandent une authentification récente et ne sont
jamais ouverts à un jeton ; chaque écriture est journalisée (`studio`,
`edge_function.*`, sans le code). En mode `registry`, le code d'un projet
autre que l'installation vit sous `<FUNCTIONS_PATH>/_projects/<ref>/<nom>`
(un seul moteur pour tous les projets) : **`FUNCTIONS_RELAY_SECRET` y est
obligatoire** (sans lui, quiconque joint le moteur choisirait la fonction
d'un autre projet par en-tête ; l'API refuse alors l'appel d'une fonction de
projet, 503 `functions_relay_secret_required`).

**Activer (Dokploy, compose séparé).**

1. Déployer `apps/api/production/edge-functions/docker-compose.yml` sur le
   réseau `dockploynetwoork`, avec `FUNCTIONS_RELAY_SECRET` (32 caractères ou
   plus, `openssl rand -hex 32`) et `FUNCTIONS_HOST_PATH` (répertoire de
   l'hôte, par défaut `/var/lib/supabase-laravel/functions`). Le service
   `functions-perms` le donne à l'utilisateur de l'API (uid 9999).
2. Côté API : monter le même répertoire de l'hôte (ex.
   `/var/lib/supabase-laravel/functions:/var/lib/edge-functions`) et
   renseigner :

   | Variable | Valeur |
   |---|---|
   | `FUNCTIONS_UPSTREAM` | `http://supabase-edge-functions:9000` (vide : désactivé) |
   | `FUNCTIONS_PATH` | `/var/lib/edge-functions` (défaut : `storage/app/edge-functions`) |
   | `FUNCTIONS_RELAY_SECRET` | la même valeur que le moteur |
   | `FUNCTIONS_TIMEOUT` | durée maximale d'un appel en secondes (défaut 150) |

3. `php artisan migrate` (table `edge_functions`, entrée de menu), puis
   déployer une fonction depuis le Studio et la tester (bouton « Envoyer »).

**Pré-production.** `COMPOSE_PROFILES=functions` démarre
`sl-preprod-functions` (et `sl-preprod-functions-perms`) dans
`apps/api/production/preprod/docker-compose.yml` ; le volume `functions` est
déjà monté dans l'API (`/var/lib/edge-functions`). Renseigner dans l'onglet
Environment `FUNCTIONS_UPSTREAM=http://sl-preprod-functions:9000` et
`FUNCTIONS_RELAY_SECRET` (jamais dans `stack.env` : le moteur ne lit pas ce
fichier, ses variables atteignent les fonctions).

**Limites connues.** Pas de journaux d'exécution dans le Studio (la sortie du
conteneur : `docker logs supabase-edge-functions`) ; chaque fonction est
déployée seule (un import `../_shared/…` ne se résout pas sur le serveur :
copier le code partagé dans le dossier de la fonction) ; pas de variables
d'environnement par fonction ; pas de `config.toml` lu par la CLI
(`--no-verify-jwt` à la place).

---

## 6. Points non vérifiés en conditions réelles

À tester sur un environnement de préproduction avant la production :

- Edge Functions (§ 5 sexies) contre un vrai conteneur `supabase/edge-runtime` :
  le routeur `main/index.ts` (options `forceCreate` et `maybeEntrypoint` de
  `EdgeRuntime.userWorkers.create`, import `jsr:@panva/jose@6` sans relais),
  les droits du répertoire partagé entre l'API (uid 9999) et le moteur, le
  flux de bout en bout (seuls les tests avec `Http::fake` passent).
- Point d'accès S3 avec un vrai `rclone` ou `aws-cli` (signature vérifiée par
  une implémentation indépendante, mais jamais avec ces outils).
- Assistant IA avec un vrai fournisseur (OpenAI ou Ollama).
- Mode `registry` : **éprouvé** sur un serveur réel (PostgreSQL 18, image de
  production, rôles sans superutilisateur), de deux façons :
  - le 24/11/2026, pile lancée à la main, `apps/api/production/registry-check`
    (`sh up.sh && bash check.sh`, puis `sh down.sh`) ;
  - le 26/11/2026, pile **déployée par Dokploy depuis GitHub**, derrière son
    Traefik : `apps/api/production/preprod` (voir § 5 quater), même liste de
    vérifications lancée avec `SL_REG_MANAGED=1`.

  Couvert : deux projets avec leur administrateur, isolation en base et par
  HTTP, API de gestion, CORS par projet, sauvegarde et restauration,
  planificateur, écoute temps réel, Horizon, front et console servis, une
  adresse par projet. À rejouer après tout changement de l'image, du
  provisionnement ou des migrations. Restent à éprouver : un locataire Phoenix
  réel, plusieurs serveurs, une base volumineuse, HTTPS (certificat joker,
  cookies `Secure`).
- Image de production : l'arrêt du conteneur quand `db-migration` échoue, le
  délai d'arrêt (`stop_grace_period`, `S6_KILL_GRACETIME`) avec Horizon en
  charge, et le planificateur `schedule:work` / la boucle du mode `registry`
  sous s6 : écrits d'après la documentation de s6-overlay et de l'image de
  base, pas encore observés dans un conteneur.
- Console de la plateforme ouverte dans un navigateur : connexion et TOTP
  (seuls les tests les couvrent ; l'API de gestion, elle, est éprouvée avec
  une vraie clé).
- Branches de base de données : création avec un rôle d'administration non
  superutilisateur (copie `TEMPLATE` comprise), sur une base volumineuse (la
  création est synchrone dans la requête), et fusion avec la vraie sauvegarde
  préalable (`backup:run` ou `projects:backup`) ; écran Studio › Branches dans
  un navigateur.
- Schémas déclaratifs et CLI : `schema:diff` et `db push` avec un rôle
  d'administration non superutilisateur et une base source fermée (les tests
  tournent avec le superutilisateur local), sur un schéma contenant des vues,
  des types personnalisés ou des tables hors de `public` ; la CLI contre une
  vraie API (ses tests simulent `fetch`) ; le fichier d'identifiants sous
  Windows, où les droits `0600` n'existent pas (il est dans le profil de
  l'utilisateur).
