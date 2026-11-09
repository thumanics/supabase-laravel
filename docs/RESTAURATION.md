# Sauvegarde et restauration de la base

Sauvegardes : `spatie/laravel-backup` (`backup:run`), dump PostgreSQL par `pg_dump`
(format SQL en clair, `db-dumps/postgresql-<base>.sql` dans l'archive zip), déposé sur
le disque `BACKUP_DISK` (défaut `local` = `storage/app/private/<APP_NAME>-backup/`),
chiffré quand `BACKUP_ARCHIVE_PASSWORD` est défini. Restauration : `php artisan
backup:restore` (`app/Console/Commands/BackupRestoreCommand.php`), par `psql`.

## Planification

`routes/console.php`, réglé dans `config/backup.php` (`schedule`) :

| Variable | Défaut | Rôle |
| --- | --- | --- |
| `BACKUP_SCHEDULE_ENABLED` | `true` | planifie `backup:clean` puis `backup:run` chaque jour |
| `BACKUP_CLEAN_AT` | `01:30` | heure (fuseau `app.timezone`) de `backup:clean` : applique la rétention `cleanup` |
| `BACKUP_RUN_AT` | `02:00` | heure de `backup:run` (`withoutOverlapping`, en arrière-plan) |
| `BACKUP_ONLY_DB` | `false` | `true` : base seule (`--only-db`), les fichiers vivent dans l'image |
| `BACKUP_KEEP_ALL_DAYS` … `BACKUP_MAX_MEGABYTES` | 7 / 16 / 8 / 4 / 2 / 5000 | rétention : tout 7 jours, une par jour 16 jours, une par semaine 8 semaines, une par mois 4 mois, une par an 2 ans, 5 Go maximum |
| `DB_DUMP_BINARY_PATH` | *(vide = `PATH`)* | dossier de `pg_dump` / `psql` quand ils ne sont pas dans le `PATH` |

Le scheduler doit tourner (`php artisan schedule:work` ou cron `schedule:run` chaque
minute ; service s6 `scheduler-worker` de l'image). Une sauvegarde manuelle depuis
l'administration passe par `SimpleBackupJob` (file `backups`).

**Même version majeure.** `pg_dump` et `psql` doivent avoir la version majeure du
serveur (18 en production : `postgresql18-client` dans `production/Dockerfile` ;
17 en local avec les binaires de Laragon). `pg_dump 17` refuse un serveur 18.

## Procédure de restauration

### 1. Lister les archives

```bash
php artisan backup:restore --list            # disque BACKUP_DISK, du plus récent au plus ancien
php artisan backup:restore --list --disk=s3  # un autre disque de config/backup.php
```

### 2. Restaurer dans une base de vérification (recommandé)

```bash
php artisan backup:restore latest --database=app_restore_2026_10_29
# ou une archive précise, en recréant la base cible si elle existe déjà :
php artisan backup:restore 2026-10-29-02-00-00.zip --database=app_restore_2026_10_29 --drop
```

La commande :

1. télécharge l'archive du disque de sauvegarde dans `storage/app/backup-temp/` (zip
   chiffré : déchiffré avec `BACKUP_ARCHIVE_PASSWORD`, qui doit donc être celui du moment
   de la sauvegarde) ;
2. en extrait le dump `db-dumps/postgresql-*.sql` (décompressé s'il est `.gz`) ;
3. crée la base cible (`template0`, UTF8) sur le même serveur que la connexion courante,
   via la base de maintenance `postgres` (`--drop` la supprime d'abord, `WITH (FORCE)`) ;
4. applique le dump avec `psql --single-transaction -v ON_ERROR_STOP=1` : une erreur
   annule tout, la cible reste vide, jamais à moitié restaurée ;
5. affiche le nombre de tables du schéma `public` ;
6. supprime les fichiers temporaires.

**La base courante (`DB_DATABASE`) n'est jamais la cible sans `--force`** ; `--drop` ne
s'applique jamais à elle.

Vérifier ensuite (ex. `psql -d app_restore_2026_10_29 -c 'select count(*) from users'`),
puis mettre la base restaurée en service soit en changeant `DB_DATABASE` (redémarrer
l'API, les workers et `realtime:listen`), soit par renommage :

```sql
alter database app rename to app_broken_2026_10_29;
alter database app_restore_2026_10_29 rename to app;
```

(les connexions à `app` doivent être fermées : `php artisan down`, arrêt des workers).

### 3. Restaurer dans la base courante (dernier recours)

```bash
php artisan down
php artisan backup:restore latest --force     # demande confirmation en mode interactif
php artisan up
```

Tous les schémas que le dump crée (`public`, `auth`, `realtime`, …) sont **supprimés**
de la base courante avant l'application du dump. À réserver au cas où une base séparée
n'est pas possible ; préférer le point 2.

### 4. Après la restauration

- `php artisan migrate --pretend` : rien à faire si l'archive est de la version déployée ;
  sinon `php artisan migrate`.
- `php artisan realtime:sync` (triggers des tables publiées, déjà dans le dump mais à
  vérifier), `php artisan permission:cache-reset`, `php artisan optimize:clear`.
- Les fichiers (`storage/app`, objets MinIO) ne sont pas dans le dump : ils sont dans
  l'archive complète (`BACKUP_ONLY_DB=false`) ou dans le stockage objet, restaurés à part.
- Les mots de passe, jetons et secrets de webhooks sont chiffrés avec `APP_KEY` : la
  même clé est nécessaire.
- Le dump ne contient pas les rôles du cluster (`anon`, `authenticated`, `service_role`,
  créés par la migration `create_rls_foundations` du package rls) : sur un serveur neuf,
  les créer d'abord (`create role anon nologin noinherit`, etc.), sinon les `GRANT` du
  dump échouent et `psql` annule tout.

## Exercice de restauration (testé)

`apps/api/tests/Feature/Backup/BackupRestoreTest.php` répète l'exercice à chaque suite :
sauvegarde de la base de test (`backup:run --only-db` vers un disque de test), puis
`backup:restore latest --database=<base de test>_restore --drop` ; la base jetable doit
contenir les tables migrées et une ligne témoin écrite avant la sauvegarde, puis elle est
supprimée. Le test est ignoré (skipped) quand aucun `pg_dump` de la version majeure du
serveur n'est trouvé (`DB_DUMP_BINARY_PATH`, `PATH`, puis Laragon).

À la main, la même vérification contre une sauvegarde de production :

```bash
php artisan backup:restore latest --database=app_drill --drop
psql -d app_drill -c 'select max(created_at) from users'   # date cohérente avec l'archive
psql -d postgres -c 'drop database app_drill'
```

À faire après chaque changement de version majeure de PostgreSQL ou de `laravel-backup`,
et au moins une fois par trimestre.
