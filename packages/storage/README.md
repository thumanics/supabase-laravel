# supabase-laravel/storage

API de stockage à la Supabase (`/storage/v1`) pour Laravel : buckets publics et privés, objets sur
n'importe quel disque Flysystem (local, S3/MinIO), URL signées, upload résumable TUS, redimensionnement
d'images. Espace de noms `SupabaseLaravel\Storage`.

## Installation

Hors ligne (état actuel du monorepo) : entrée PSR-4 `SupabaseLaravel\Storage\` → `../../packages/storage/src/`
dans `apps/api/composer.json`, `StorageServiceProvider` dans `bootstrap/providers.php`, puis
`composer dump-autoload` et `php artisan migrate`. Plus tard, via dépôt `path` : `composer require supabase-laravel/storage:*@dev`
(auto-discovery du provider, retirer alors les deux lignes ci-dessus).

Configuration publiable : `php artisan vendor:publish --tag=supabase-storage-config`.

## Disque

`SUPABASE_STORAGE_DISK` (défaut `supabase-storage`) ; s'il n'existe pas dans `config/filesystems.php`, il
est déclaré par le provider : local (`storage/app/supabase-storage`) en test, S3/MinIO dès que
`SUPABASE_STORAGE_DRIVER=s3` ou `FILESYSTEM_DISK=s3` (variables `AWS_*` de `.env.example`, préfixe
`SUPABASE_STORAGE_S3_ROOT=storage`). Les clés sur le disque sont `objects/ab/<uuid-de-version>` : aucun
nom fourni par le client n'y apparaît, un déplacement ne touche qu'à la base, un écrasement écrit une
nouvelle version avant de supprimer l'ancienne.

## Tables

- `storage_buckets` (id, name, owner_id, public, file_size_limit, allowed_mime_types jsonb, timestamps)
- `storage_objects` (id uuid, bucket_id, name, owner_id, metadata jsonb {eTag, size, mimetype, cacheControl,
  lastModified…}, user_metadata jsonb, version uuid, last_accessed_at, timestamps ; unique (bucket_id, name))
- `storage_resumable_uploads` (état des uploads TUS)

## Routes (préfixe `storage/v1`, groupe `api`)

| Méthode | Chemin | Auth |
| --- | --- | --- |
| GET/POST | `bucket`, GET/PUT/DELETE `bucket/{id}`, POST `bucket/{id}/empty` | écriture : admin |
| POST / PUT | `object/{bucket}/{path}` (multipart champ `file` ou corps brut ; `x-upsert: true`) | oui |
| GET | `object/{bucket}/{path}`, `object/authenticated/…`, `object/info/…` | oui |
| GET | `object/public/{bucket}/{path}`, `object/info/public/…` | non (bucket public) |
| DELETE | `object/{bucket}` `{prefixes: [...]}`, `object/{bucket}/{path}` | oui |
| POST | `object/list/{bucket}` `{prefix, limit, offset, sortBy:{column, order}, search}` | oui |
| POST | `object/move`, `object/copy` `{bucketId, sourceKey, destinationKey, destinationBucket?}` | oui |
| POST | `object/sign/{bucket}/{path}` `{expiresIn, transform?}` → `{signedURL}` ; `object/sign/{bucket}` `{expiresIn, paths}` | oui |
| GET | `object/sign/{bucket}/{path}?token=…`, `render/image/sign/…` | non (jeton) |
| POST / PUT | `object/upload/sign/{bucket}/{path}` → `{url, token}` ; PUT `?token=` | création : oui ; PUT : jeton |
| GET | `render/image/{authenticated,public}/{bucket}/{path}?width&height&resize&quality` | selon le préfixe |
| OPTIONS/POST, HEAD/PATCH/DELETE | `upload/resumable`, `upload/resumable/{id}` (TUS 1.0.0) | oui |

Les mots `public, sign, authenticated, info, list, move, copy, upload, render` sont des identifiants de
bucket réservés. Les erreurs ont la forme Supabase `{"statusCode": "404", "error": "not_found", "message": …}`.

## Sécurité

- Taille : `file_size_limit` du bucket plafonné par `SUPABASE_STORAGE_MAX_FILE_SIZE` (50 Mo), vérifiée
  pendant la copie du flux (413).
- Type MIME réel lu par `finfo` (le type déclaré n'affine que `text/plain` → `text/csv`…) ; liste de refus
  globale (HTML, SVG, JS, XML, PHP, exécutables) ; `allowed_mime_types` avec jokers `image/*` (415).
- Noms : pas de `..`, `.`, segment vide, `/` initial ou final, antislash ni caractère de contrôle (400).
- Téléchargements en flux, `ETag` (md5) + `If-None-Match` → 304, `Cache-Control` `private|public, max-age`,
  `X-Content-Type-Options: nosniff`, CSP `sandbox` (sauf PDF).
- URL signées : JWT HS256 `{url, iat, exp}` (clé `SUPABASE_STORAGE_SIGNING_KEY` ou dérivée d'`APP_KEY`),
  durée max `SUPABASE_STORAGE_SIGNED_URL_MAX_TTL` (7 j). Un jeton de téléchargement ne permet pas d'écrire
  et inversement. Un objet illisible répond 404 (pas de divulgation d'existence).

## Upload résumable (TUS)

Même modèle que `FileUploadController` d'apps/api : chaque PATCH est un morceau borné
(`SUPABASE_STORAGE_CHUNK_MAX_BYTES`, 6 Mo) stocké sur le disque privé (`resumable/<id>/part_000000`),
assemblage sous verrou quand `Upload-Offset = Upload-Length`, détection MIME après assemblage, 10 uploads en
attente max par utilisateur, expiration 24 h (`php artisan supabase-storage:prune-uploads` à planifier).
`Upload-Metadata` : `bucketName`, `objectName`, `contentType`, `cacheControl` (comme Supabase) ; tus-js-client
/ Uppy doivent fixer `chunkSize` ≤ la limite.

## Autorisation et passage à la RLS

Toutes les décisions passent par `Contracts\StorageAuthorizer`. Par défaut `PolicyAuthorizer` interroge les
politiques Laravel `BucketPolicy` et `StorageObjectPolicy` (lecture : admin, propriétaire ou bucket public ;
création : utilisateur connecté ; écrasement/suppression/déplacement : admin ou propriétaire ; buckets :
admin). Admin = rôle de `supabase-storage.admin_roles` (`Contracts\AdminResolver`). Surcharger avec
`Gate::policy(StorageObject::class, MaPolitique::class)` en gardant `scopeReadable()` pour les listes.

### Mode RLS (actif dans apps/api)

`supabase-storage.rls.enabled` (`SUPABASE_STORAGE_RLS`, vrai dans `apps/api/config/supabase-storage.php`)
ajoute le middleware `rls` (package rls) aux routes authentifiées : leurs requêtes tournent sous
`SET LOCAL ROLE authenticated` + claims, et les politiques de `storage_buckets`, `storage_objects` et
`storage_resumable_uploads` décident (migration applicative
`apps/api/database/migrations/2026_10_16_110000_add_rls_policies_to_storage_tables.php`, mêmes règles que
`BucketPolicy` / `StorageObjectPolicy`). Repris de Supabase Storage
(https://supabase.com/docs/guides/storage/security/access-control).

- `RlsAuthorizer` fait confiance à la base pour les lectures (une ligne invisible répond 404) et teste
  chaque écriture contre les politiques dans un savepoint toujours annulé, comme `testPermission` /
  `canUpload` de supabase/storage. Hors contexte de rôle (middleware absent, `rls.enabled=false`), il
  refuse tout : le rôle de connexion verrait toutes les lignes.
- `Contracts\DatabaseContext` (`rls.context`) : le bucket visé par une opération sur objet est lu comme
  `service_role` (Supabase lit le bucket en superuser), une URL d'upload signée écrit sous le rôle de son
  signataire. Le package ne dépend pas de packages/rls : apps/api fournit l'adaptateur
  `App\Services\Storage\RlsDatabaseContext`.
- Routes publiques et URL signées : hors contexte utilisateur, sous le rôle de connexion (propriétaire
  des tables, RLS non forcée) ; le contrôleur vérifie le drapeau public ou la signature. La migration
  refuse de s'exécuter si le rôle de connexion n'est ni propriétaire ni superuser / BYPASSRLS.
- Suppressions : seules les lignes réellement supprimées (`DELETE ... RETURNING`) perdent leurs octets,
  après le commit de la transaction de la requête ; idem pour l'ancienne version d'un objet écrasé.
- Restreindre un bucket : ajouter une politique RESTRICTIVE, par exemple un dossier par utilisateur
  `create policy avatars_own_folder on storage_objects as restrictive for insert to authenticated
  with check (bucket_id <> 'avatars' or split_part(name, '/', 1) = (select auth.uid())::text)`.

Tests : `apps/api/tests/Feature/Storage/StorageRowLevelSecurityTest.php` (API et SQL direct sous
`authenticated` / `anon`), toute la suite `tests/Feature/Storage` tourne en mode RLS.

### Références d'objets

Le champ Formly `file` d'apps/web a un mode `storage` qui téléverse par le `StorageClient` et met dans
le formulaire une référence `{bucket, path, name, size, type}` au lieu du fichier. Côté API, aucune
entité ne consomme encore ces références (règle de validation « l'objet existe et appartient à
l'utilisateur », rattachement à l'entité, nettoyage des objets orphelins) : à écrire par entité.

## Transformations d'images

`Contracts\ImageTransformer` ; par défaut `GdImageTransformer` (ext-gd, pas d'intervention/image dans le
projet) : `resize` = cover | contain | fill, `quality` 20–100, dimension ≤ 2500, source ≤ 25 Mpx. Remplacer via
`supabase-storage.image_transformation.transformer` (Intervention, imgproxy…).

## Client Angular

`apps/web/src/app/core/storage-client/` : `StorageClient.from(bucket).upload/update/download/list/remove/move/copy/
createSignedUrl(s)/createSignedUploadUrl/uploadToSignedUrl/getPublicUrl/uploadResumable`, résultat `{data, error}`.

## Tests

`DB_DATABASE=app_test_storage php artisan test tests/Feature/Storage` (apps/api).
