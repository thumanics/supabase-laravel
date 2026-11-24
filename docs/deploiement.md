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

1. **Migrations de l'application** : `php artisan migrate --force`.
2. **Migrations du registre** (mode `registry` seulement) : `php artisan platform:install`.
   Elle est rejouable ; à relancer après chaque mise à jour qui ajoute une
   migration dans `database/migrations/platform` (dernière en date :
   `2026_11_25_110000_add_failed_attempts_to_platform_sessions`, sans laquelle
   la ré-authentification de la console échoue).
3. **Migrations des projets hébergés** (mode `registry`) : `php artisan projects:migrate --all`.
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
| Planificateur | `schedule:run` chaque minute | **`projects:schedule-run`** chaque minute (remplace `schedule:run` dans le service `scheduler-worker` de l'image de production) |
| Temps réel | `realtime:listen` | **`projects:realtime-listen`** (remplace `realtime:listen` dans le service `realtime-listener`) |

Tâches planifiées ajoutées (lancées par le planificateur, rien à faire) :
`oauth:prune` (horaire), `realtime:prune-broadcasts` (quotidienne),
`supabase-storage:prune-uploads`, `branches:prune` (quotidienne, heure
`BRANCHES_PRUNE_AT` : supprime la base et le rôle des branches expirées ; en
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
   ou depuis la console. Puis, pour chaque projet :
   - **temps réel** : créer son locataire sur le serveur Phoenix, puis
     `php artisan projects:realtime-tenant <ref> --tenant=<locataire>` (sans
     locataire, le projet n'a pas de temps réel, jamais celui de l'installation) ;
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
| `PROJECTS_QUEUE_REQUIRE_REF` | Refuser une tâche sans projet. |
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

## 6. Points non vérifiés en conditions réelles

À tester sur un environnement de préproduction avant la production :

- Point d'accès S3 avec un vrai `rclone` ou `aws-cli` (signature vérifiée par
  une implémentation indépendante, mais jamais avec ces outils).
- Assistant IA avec un vrai fournisseur (OpenAI ou Ollama).
- Mode `registry` complet : création de projet, locataire Phoenix réel,
  restauration avec un rôle d'administration non superutilisateur, migrations
  avec `pgvector`.
- Console de la plateforme ouverte dans un navigateur (seuls les tests la
  couvrent).
- Branches de base de données : création avec un rôle d'administration non
  superutilisateur (copie `TEMPLATE` comprise), sur une base volumineuse (la
  création est synchrone dans la requête), et fusion avec la vraie sauvegarde
  préalable (`backup:run` ou `projects:backup`) ; écran Studio › Branches dans
  un navigateur.
