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

- `storage_buckets` (id, name, owner_id, public, allow_member_uploads, file_size_limit, allowed_mime_types jsonb,
  timestamps)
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
| toutes | `s3/{bucket}/{clé}` : protocole S3 (voir « Compatibilité S3 ») | clé d'accès S3 (SigV4) |
| GET | `admin/policies` → `{tables: [{name, rls_enabled, rls_forced}], policies: [{table, name, command, permissive, roles, using, with_check}]}` (Studio, lecture seule de `pg_policies`) | admin (403 sinon) |

`object/list` ajoute `owner` (identifiant du propriétaire, `null` pour un dossier) à la forme Supabase : l'explorateur du
Studio l'affiche. `admin/policies` est lu sous le rôle de l'administrateur (aucun service role) : `pg_policies` et
`pg_class` sont lisibles par tous les rôles, la route n'expose que les tables du stockage.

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
  et inversement. Un objet illisible répond 404 (pas de divulgation d'existence). Une URL d'upload signée
  écrit au nom de son signataire, rechargé à l'usage : supprimé ou bloqué (`isBlocked()`, ou `isActive()`
  faux, sur le modèle utilisateur) depuis la signature, il ne peut plus écrire (400 / 403), et les règles
  du bucket sont revérifiées pour lui.
- Noms déjà pris : comme Supabase Storage (violation d'unicité → 409 `duplicate`,
  `src/storage/database/knex.ts`), un compte qui peut écrire dans le bucket reçoit 409 sur un nom déjà pris,
  y compris par un objet d'un autre qu'il ne voit pas (403 avec `x-upsert`). Fuite acceptée : les noms sont
  uniques par bucket, celui qui écrit apprend qu'un nom existe, pas son contenu. Là où il ne peut pas
  écrire, nom pris et nom libre répondent pareil (403 bucket visible, 404 sinon) ; un `PUT` (remplacement)
  d'un objet illisible répond 404 comme un objet absent.
- `POST object/list/{bucket}` sur un bucket invisible répond 404 comme un bucket inexistant (Supabase
  renvoie `[]` : ici bucket caché et bucket absent ne se distinguent pas).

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
suppression : admin ou propriétaire ; buckets : admin). Admin = rôle de `supabase-storage.admin_roles`
(`Contracts\AdminResolver`). Surcharger avec `Gate::policy(StorageObject::class, MaPolitique::class)` en
gardant `scopeReadable()` pour les listes.

Écriture (upload, `PUT`, upsert, copie, déplacement, TUS, URL d'upload signée) : un compte n'écrit que dans
un bucket qu'il voit **et** qui accepte ses dépôts (`BucketPolicy::upload`) : bucket dont il est
propriétaire, bucket ouvert aux dépôts des membres (`allow_member_uploads`, faux par défaut, fixé par un
admin via `POST/PUT bucket`), ou n'importe quel bucket pour un admin. Un bucket public n'ouvre que la
lecture. Un bucket ouvert aux membres leur est visible (ils en lisent les limites), pas les objets des
autres. Bucket invisible : 404 (`bucket_not_found`) ; visible mais fermé : 403. La destination d'une
copie / d'un déplacement suit la même règle ; un déplacement (et un renommage) exige en plus que la
source reste inscriptible : dans un bucket fermé après coup, un objet propre se lit, se supprime et se
copie ailleurs, mais ne se déplace plus (403). Pour un bucket applicatif où chaque membre dépose ses
fichiers (avatars, pièces jointes), créer le bucket avec `allow_member_uploads: true`.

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
  `canUpload` de supabase/storage. Le contexte de rôle (`current_user <> session_user`) est lu une fois
  par transaction, pas à chaque décision. Hors contexte de rôle (middleware absent,
  `RLS_ENABLED=false`), il refuse tout (le rôle de connexion verrait toutes les lignes), journalise un
  warning explicite et, avec `APP_DEBUG=true`, lève `Exceptions\MissingRoleContextException` (500 avec le
  message) au lieu de répondre 403 / 404 sans explication.
- Règle d'écriture dans la base : `WITH CHECK` des politiques `insert` et `update` de `storage_objects`
  = `exists` sur `storage_buckets` (propriétaire, `allow_member_uploads` ou admin), sous-requête elle-même
  filtrée par les politiques des buckets ; politique `storage_buckets_select_member_uploads` pour la
  visibilité des buckets ouverts.
- `Contracts\DatabaseContext` (`rls.context`) : le bucket visé par une lecture ou une suppression d'objet
  est lu comme `service_role` (Supabase lit le bucket en superuser), celui d'une écriture sous le rôle de
  l'appelant (il doit le voir) ; une URL d'upload signée écrit sous le rôle de son signataire. Le package ne dépend pas de packages/rls : apps/api fournit l'adaptateur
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
`authenticated` / `anon`, toujours en mode RLS), `BucketWriteAccess{Rls,Policy}Test` (règle d'écriture par
chaque chemin, dans les deux modes). Le reste de `tests/Feature/Storage` tourne dans le mode de
l'environnement : la suite est verte avec `SUPABASE_STORAGE_RLS=true` (défaut d'apps/api) comme avec
`=false` (une classe fixe son mode par `$storageRlsMode` de `StorageTestCase`).

### Références d'objets

Le champ Formly `file` d'apps/web a un mode `storage` qui téléverse par le `StorageClient` et met dans
le formulaire une référence `{bucket, path, name, size, type}` au lieu du fichier. Le bucket visé doit
accepter les dépôts des membres (`allow_member_uploads: true`) ou appartenir à l'utilisateur, sinon
l'upload répond 403 / 404. Le champ affiche aussi une valeur posée après sa création (`patchValue` d'un
formulaire d'édition), conserve les références d'un autre bucket (mode `multiple`), suit l'ordre de
FilePond et annule la requête (TUS : arrêt et `DELETE` de l'upload) quand l'upload est annulé
(`signal` du `StorageClient`).

Côté API, une entité consomme ces références ainsi (première entité branchée : la photo de profil,
`users.photo`, par `/api/users` et `/rest/v1/users`) :

- `Rules\StorageObjectRef` (`StorageObjectRef::make()->inBuckets(...)->mimeTypes(['image/*'])->maxSize(...)`)
  : la valeur a la forme `{bucket, path, ...}`, l'objet existe dans ce bucket et appartient à l'appelant,
  lu sous son rôle (`Contracts\DatabaseContext::asUser`, donc sous les politiques RLS quel que soit le
  chemin, /api ou /rest/v1) : un objet d'un autre compte, inconnu, ou vu seulement parce que le bucket est
  public répond 422 sur le champ (aucune divulgation d'existence). Un administrateur ne rattache que ses
  propres objets.
- `Concerns\HasStorageObjects` + `Contracts\LinksStorageObjects` sur le modèle : `syncStorageObjects('photo',
  [$ref], $user)`, `storageObject('photo')`, `storageObjectRefs('photo')`, `detachStorageObjects()`.
  Table de liaison polymorphe `storage_object_links` (object_id, linkable_type/id, field, position,
  created_at, detached_at) plutôt qu'une colonne jsonb par entité : un seul endroit pour trouver les
  objets que plus personne ne référence, clé étrangère qui suit l'objet, horodatage `detached_at` qui
  dit depuis quand un objet est orphelin, et un seul jeu de politiques RLS (migration applicative
  `add_rls_policies_to_storage_object_links_table` : le lien suit son objet, propriétaire ou admin,
  service_role tout). L'entité peut garder une colonne simple (`users.photo` = `bucket/path`) pour les
  listes et `/rest/v1`, le lien fait foi. Remplacement : l'ancien lien reçoit `detached_at`
  (l'objet devient orphelin), l'objet remplaçant obtient son lien, dans la transaction de l'écriture.
  La suppression (dure) du modèle détache ses objets.
- `php artisan storage:prune-orphans [--bucket=… --hours=N --dry-run]` (planifié toutes les heures dans
  `routes/console.php` d'apps/api) : supprime, sous le rôle service, les objets des buckets
  `supabase-storage.links.pruned_buckets` (`SUPABASE_STORAGE_PRUNED_BUCKETS`, liste vide par défaut : un
  bucket non listé n'est jamais purgé, ses objets peuvent vivre sans lien) sans lien actif, dont le dépôt
  ou le dernier détachement date de plus de `links.orphan_ttl_hours` (`SUPABASE_STORAGE_ORPHAN_TTL_HOURS`,
  24). Lignes puis octets, via `ObjectStore::delete`.
- `UsersResource` renvoie `photo` (URL de téléchargement, publique ou `object/authenticated`) et
  `photo_ref` (la référence à redonner au champ `file`).

Tests : `tests/Feature/Storage/StorageObjectLinksTest.php` (/api, /rest/v1, remplacement, purge, SQL direct).

## Compatibilité S3 (`/storage/v1/s3`)

Point d'accès au protocole S3 pour les outils des clients (rclone, aws-cli, logiciels de sauvegarde) :
adressage **par chemin** (`/{bucket}/{clé}`), signature **AWS SigV4** dans l'en-tête `Authorization` ou dans une
URL présignée, région `SUPABASE_STORAGE_S3_REGION` (`us-east-1`), réponses et erreurs XML S3. Désactivable par
`SUPABASE_STORAGE_S3=false`.

```ini
# rclone.conf
[plateforme]
type = s3
provider = Other
access_key_id = SL…
secret_access_key = …
endpoint = https://api.example.org/storage/v1/s3
region = us-east-1
force_path_style = true
```

```bash
aws configure set default.s3.addressing_style path
aws --endpoint-url https://api.example.org/storage/v1/s3 --region us-east-1 s3 ls s3://docs/
aws --endpoint-url https://api.example.org/storage/v1/s3 --region us-east-1 s3 presign s3://docs/rapport.pdf --expires-in 3600
```

| Opération | Détail |
| --- | --- |
| ListBuckets | les seuls buckets de la clé |
| ListObjectsV2 (et V1) | `prefix`, `delimiter`, `max-keys` (≤ 1000), `continuation-token`, `start-after`, `encoding-type=url` ; ordre des octets |
| HeadBucket, GetBucketLocation | |
| HeadObject, GetObject | `Range` (une plage, 206), `If-None-Match` (304), `x-amz-meta-*` |
| PutObject | corps brut ou `aws-chunked` (morceaux signés ou non, en-têtes de fin ignorés) ; `Content-MD5` vérifié s'il est donné |
| CopyObject | `x-amz-copy-source` ; la source doit être dans le périmètre de la clé ; `x-amz-metadata-directive: REPLACE` est ignoré (les métadonnées de la source sont copiées) |
| DeleteObject, DeleteObjects | 1000 clés au plus, corps XML de 1 Mo au plus, sans DOCTYPE |
| Multipart | Create, UploadPart, Complete, Abort, ListParts ; identifiant lié à la clé d'accès, au bucket et au nom |

Répondent `NotImplemented` : ListMultipartUploads, UploadPartCopy, ACL, versions, étiquettes, cycle de vie… La
création et la suppression de buckets (`AccessDenied`) restent dans le studio. L'adressage par sous-domaine
(virtual-host) et la session S3 par JWT utilisateur de Supabase ne sont pas repris.

**Clés d'accès.** Créées par un administrateur dans Studio › Stockage › Accès S3 (`/api/studio/storage/s3-keys`
d'apps/api : session fraîche exigée, jamais avec un jeton d'accès, journalisé sans le secret). Le secret est
affiché **une seule fois**, chiffré dans le coffre (`App\Services\Vault`, nom `storage.s3.<identifiant>`), jamais
en colonne ; la table `storage_s3_keys` ne porte que le périmètre et l'état. Une clé est limitée à une liste de
buckets, en lecture seule ou en lecture-écriture, avec une expiration facultative ; la révoquer détruit son
secret. Le package ne connaît que le contrat `Contracts\S3CredentialResolver` (`supabase-storage.s3.resolver`) :
sans résolveur, aucune clé n'existe.

**Une clé S3 agit comme le service, pas comme un utilisateur** : dans ses buckets, elle lit et écrit tous les
objets **sans passer par les politiques RLS** des objets (ni `BucketPolicy` / `StorageObjectPolicy`), et les
objets qu'elle écrit n'ont pas de propriétaire. Hors de ses buckets, tout est refusé (`AccessDenied`, que le
bucket existe ou non) : cible, source d'une copie, chaque clé d'une suppression groupée. Une clé en lecture
seule est refusée sur toute écriture (envoi, copie, suppression, multipart, URL présignée d'envoi). Ne donnez
une clé que pour des buckets dont tout le contenu peut être confié à son détenteur.

**Mêmes règles d'écriture que le reste du stockage** : chaque objet est écrit par `Support\ObjectStore` (même
disque, mêmes métadonnées, taille maximale du bucket, type MIME réel et liste de refus, noms). Les parties d'un
envoi multipart attendent sous `s3-multipart/<id>/` ; leur total ne dépasse jamais la taille maximale du
bucket, 20 envois en attente au plus par clé, expiration 24 h (`supabase-storage:prune-uploads`, planifié chaque
jour dans apps/api, purge aussi les envois TUS expirés).

**Signature et rejeu.** Portée `<date>/<région>/s3/aws4_request` ; `host` et tout en-tête `x-amz-*` présent
doivent être signés (un `x-amz-copy-source` ajouté en route est refusé) ; comparaison à temps constant ;
`x-amz-content-sha256` hexadécimal vérifié sur les octets reçus. Horloge : 15 minutes de tolérance
(`RequestTimeTooSkewed` au-delà), une URL présignée vaut de sa date à son expiration (7 jours au plus) : une
requête capturée ne se rejoue pas hors de cette fenêtre. Une erreur inattendue répond `InternalError` sans
message, chemin ni clé de disque.

**Déploiement.** La signature couvre le chemin et l'hôte tels que le client les envoie : le proxy doit
transmettre l'en-tête `Host` d'origine et ne pas réécrire le chemin ; le serveur web ne doit pas rediriger les
chemins finissant par `/` sous `/storage/v1/s3` (la règle `.htaccess` par défaut de Laravel le fait sous Apache).

Tests : `apps/api/tests/Feature/Storage/S3CompatibilityTest.php` (exemples de signature publiés par AWS,
chaque opération, périmètre, lecture seule, multipart, plages, `aws-chunked`),
`apps/api/tests/Feature/Studio/StorageS3KeysTest.php`.

## Transformations d'images

`Contracts\ImageTransformer` ; par défaut `GdImageTransformer` (ext-gd, pas d'intervention/image dans le
projet) : `resize` = cover | contain | fill, `quality` 20–100, dimension ≤ 2500, source ≤ 25 Mpx. Remplacer via
`supabase-storage.image_transformation.transformer` (Intervention, imgproxy…).

## Client Angular

`apps/web/src/app/core/storage-client/` : `StorageClient.from(bucket).upload/update/download/list/remove/move/copy/
createSignedUrl(s)/createSignedUploadUrl/uploadToSignedUrl/getPublicUrl/uploadResumable`, `StorageClient.listPolicies()`
(admin), résultat `{data, error}`. L'explorateur de fichiers du Studio (`apps/web/src/app/pages/studio/storage/`,
route `/index/studio/storage`) est bâti uniquement sur ce client.

## Tests

`DB_DATABASE=app_test_storage php artisan test tests/Feature/Storage` (apps/api).
