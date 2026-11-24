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
`supabase-storage:prune-uploads`, et en mode `registry` `projects:purge`,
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
