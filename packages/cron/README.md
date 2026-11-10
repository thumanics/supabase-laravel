# supabase-laravel/cron

Équivalent de Supabase Cron (`pg_cron`, https://supabase.com/docs/guides/cron) pour Laravel : des tâches
planifiées stockées en table, enregistrées dans le Scheduler Laravel à chaque tick, gérées par les
administrateurs via une API REST, avec l'historique de chaque exécution. Espace de noms `SupabaseLaravel\Cron`.

Ce que Supabase fait en SQL (`cron.schedule(name, schedule, command)`, `cron.alter_job()`, `cron.unschedule()`,
lecture de `cron.job` et `cron.job_run_details`) se fait ici par `/api/cron/jobs`. Différence assumée :
pg_cron exécute du SQL sous le rôle du planificateur ; ici une tâche exécute une commande artisan ou une classe
de job PHP, donc **uniquement** ce qu'autorise la liste blanche de `config/cron.php`.

## Installation

Hors ligne (état actuel du monorepo) : entrée PSR-4 `SupabaseLaravel\Cron\` → `../../packages/cron/src/` dans
`apps/api/composer.json`, `CronServiceProvider` dans `bootstrap/providers.php`, puis `composer dump-autoload`
et `php artisan migrate`. Plus tard, via dépôt `path` : `composer require supabase-laravel/cron:*@dev`.

Configuration publiable : `php artisan vendor:publish --tag=cron-config` (déjà publiée dans
`apps/api/config/cron.php`, qui complète la liste blanche avec les commandes de l'application).

Aucune dépendance nouvelle : les expressions sont validées par `dragonmantank/cron-expression`, le parseur
que le Scheduler Laravel utilise déjà.

## Tables

- `cron_jobs` (id, name unique, description, schedule, timezone, type `command|job`, target, arguments jsonb,
  active, last_run_at, last_status, last_output, next_run_at, created_by, timestamps) — `cron.job`.
- `cron_job_runs` (id, cron_job_id, status `running|succeeded|failed`, trigger `schedule|manual`, started_at,
  finished_at, duration_ms, exit_code, output, error, timestamps) — `cron.job_run_details`.

RLS (migration `add_rls_policies_to_cron_tables` de l'application, patron des `add_rls_policies_*`) :
les deux tables sont réservées aux administrateurs (`auth.has_role()` sur `cron.admin_roles`) ; le
Scheduler et le worker écrivent comme rôle de connexion, hors contexte RLS. Rien pour `anon`.

## Fonctionnement

1. `CronServiceProvider` lit les lignes actives de `cron_jobs` quand le `Schedule` est résolu
   (`schedule:run`, `schedule:work`, `schedule:list`) : une ligne ajoutée ou désactivée par l'API vaut au tick
   suivant, sans déploiement (`Scheduling\ScheduleRegistrar`). Expression invalide ou cible hors liste blanche :
   ligne ignorée, avertissement dans le journal.
2. Une tâche due est **mise en file** (`Jobs\ExecuteCronJob`, file `cron.queue`) : le tick reste court, le
   worker exécute et enregistre. Une exécution par tâche à la fois (`Jobs\Middleware\SkipOverlappingRun`) :
   le verrou expire après `cron.timeout` + 60 s (le `$timeout` du job), donc un worker tué en pleine
   exécution (timeout Horizon, OOM, redéploiement) ne bloque jamais la tâche pour de bon ; une exécution
   abandonnée parce que le verrou est pris est journalisée (`Log::warning`).
3. `Actions\RunCronJob` revérifie la liste blanche et la forme des `arguments` (`Support\JobArguments`,
   mêmes règles qu'à l'écriture : une ligne écrite en SQL n'atteint jamais une commande ou un constructeur
   avec autre chose), lance la commande (`Artisan::call` avec sortie capturée)
   ou construit la classe de job par le conteneur (`arguments` = paramètres nommés du constructeur) et la
   dispatche en synchrone ; puis écrit la ligne `cron_job_runs` et met à jour `last_*` / `next_run_at`.
   Un échec est enregistré, jamais relancé : le Scheduler continue.
4. `cron:prune [--days=N]` supprime les exécutions terminées plus vieilles que `cron.retention_days`
   (planifié chaque nuit dans `routes/console.php`, et dans la liste blanche pour pouvoir être planifié
   depuis l'admin).

## Routes (préfixe `api/cron`, groupe `api` + `routes.auth_middleware`, administrateurs seulement)

`routes.auth_middleware` porte `auth:sanctum` **et** les gardes de compte de l'application (dans apps/api :
`user.is.blocked`, `verified`, `otp.verified`, comme le groupe admin de `routes/api.php`) : un administrateur
bloqué, non vérifié ou dont le second facteur est en attente ne planifie rien. Défense en profondeur :
`Authorization\RoleAdminResolver` refuse de lui-même un utilisateur bloqué.

| Méthode | Chemin | Rôle |
| --- | --- | --- |
| GET | `allow-list` | commandes et classes autorisées |
| POST | `preview` (`schedule`, `timezone`, `count` ≤ 10) | prochaines exécutions d'une expression (ISO 8601 UTC), rien n'est enregistré ; sert l'aperçu du formulaire du studio |
| GET | `jobs` (`active`, `type`, `last_status`, `search`, `per_page`) | liste paginée |
| POST | `jobs` | créer (`cron.schedule`) |
| GET / PUT / PATCH / DELETE | `jobs/{job}` | lire, modifier (`cron.alter_job`), supprimer (`cron.unschedule`) |
| POST | `jobs/{job}/run` | exécuter maintenant (202, exécution mise en file, `trigger` = manual) |
| GET | `jobs/{job}/runs` (`status`, `from`, `to`, `per_page`) | historique |

Corps de création / modification : `name` (lettres, chiffres, `. : - _`, unique), `schedule` (cinq champs
ou `@hourly`, `@daily`, `@weekly`, `@monthly`, `@yearly`), `timezone` (identifiant IANA, défaut
`cron.timezone` puis `app.timezone`), `type`, `target`, `arguments` (objet de scalaires ou de listes de
scalaires, clés `--option` ou `argument`), `active`, `description`.

Erreurs : un seul format, `{error, message, errors?}` ; 403 `forbidden` pour un non-administrateur, 422 avec
détails par champ (`schedule`, `target` hors liste blanche…), 409 `disabled` quand `CRON_ENABLED=false`.

## Configuration (`config/cron.php`)

| Clé | Rôle |
| --- | --- |
| `enabled` | `false` : rien n'est planifié, routes non servies, tables conservées |
| `routes.prefix`, `routes.middleware`, `routes.auth_middleware` | montage de l'API |
| `rls.enabled`, `rls.middleware` | ajoute le middleware `rls` de packages/rls aux routes |
| `admin_roles` | rôles administrateurs (`hasAnyRole`) ; autre règle : lier `Contracts\AdminResolver` |
| `allowed_commands`, `allowed_jobs` | liste blanche ; une classe de job doit être constructible par le conteneur depuis `arguments` seuls |
| `queue`, `timeout`, `timezone`, `output_limit`, `retention_days` | file d'exécution, durée maximale d'une exécution (verrou de chevauchement = `timeout` + 60 s), fuseau par défaut, sortie conservée, rétention |

## Tests (`apps/api/tests/Feature/Cron`, `tests/Feature/Rls/CronTablePoliciesTest`)

Planification lue de la table, `schedule:run` à horloge figée (fuseaux compris), liste blanche respectée à
l'écriture comme à l'exécution (une ligne écrite en SQL hors liste n'exécute rien), 403 pour un
non-administrateur, 403 / 400 pour un administrateur bloqué, non vérifié ou en attente d'OTP, validation de
l'expression et des arguments (revérifiés à l'exécution), verrou de chevauchement qui expire, exécution
manuelle, historique, purge, politiques RLS.
