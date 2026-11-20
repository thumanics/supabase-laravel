# supabase-laravel

Socle réutilisable Laravel + Angular + PostgreSQL, qui reprend la conception de
Supabase (RLS, auth, temps réel, stockage) en Laravel et Angular.

| Dossier | Contenu |
| --- | --- |
| `apps/api` | API Laravel (issue de ressurex-back-init) |
| `apps/web` | Front Angular (issu de ressurex-front-init) |
| `packages/rest` | API de données `/rest/v1` façon PostgREST, moteur Orion |
| `packages/auth` | `/auth/v1` : sessions par appareil, MFA (TOTP, e-mail, codes de secours), JWT ES256 + refresh rotatif, JWKS |
| `packages/rls` | Sécurité par ligne PostgreSQL : rôles, `auth.uid()`, middleware `rls`, helpers de politiques |
| `packages/storage` | `/storage/v1` : buckets, objets, URL signées, upload reprenable (TUS) |
| `packages/js` | Bibliothèque cliente JavaScript/TypeScript `@supabase-laravel/client` (auth, données, stockage, temps réel, GraphQL, paiements), sans dépendance |
| `docker-compose.yml` | Services de dev : PostgreSQL 18 + pgvector, Redis, MinIO, Mailpit, Soketi |

## Démarrer en local

```bash
docker compose up -d

cd apps/api
cp .env.example .env
composer install
php artisan key:generate
php artisan migrate --seed
php artisan supabase-auth:keys rotate     # première clé de signature des JWT
php artisan serve

cd ../web
npm install --legacy-peer-deps
npm start
```

- Mailpit : http://localhost:8025
- Console MinIO : http://localhost:9001 (minio / minio-secret)

## Tests

`php artisan test` dans `apps/api` utilise la base `app_test` du PostgreSQL local
(créer la base une fois : `docker compose exec postgres createdb -U postgres app_test`).
