# supabase-laravel/rest

Data API façon Supabase : `/rest/v1/{table}` parle le dialecte PostgREST de
supabase-js, et **Orion fait le travail** : chaque table exposée est servie par
son contrôleur Orion (policies, Form Requests, hooks, resources, listes
blanches `filterableBy()` / `sortableBy()` / `includes()`).

## Installation (monorepo)

```json
"repositories": [{ "type": "path", "url": "../../packages/*" }],
"require": { "supabase-laravel/rest": "*@dev" }
```

```bash
composer update supabase-laravel/rest
php artisan vendor:publish --tag=rest-config   # config/rest.php
```

## Exposer une table

L'exposition est explicite : une table absente de `rest.resources` répond 404
(`PGRST205`).

```php
'resources' => [
    // un contrôleur Orion existant
    'categories' => App\Http\Controllers\CategoryController::class,
    // avec options
    'menus' => [
        'controller' => App\Http\Controllers\ManageMenuController::class,
        'middleware' => ['invalidate.menu.cache'],  // middleware propres à la table
        'parameter' => 'menu',                       // paramètre de route Orion (défaut : singulier)
    ],
    // ou un modèle + sa policy (contrôleur Orion généré)
    'countries' => [
        'model' => App\Models\Country::class,
        'policy' => App\Policies\CountryPolicy::class,
        'filterable' => ['country_code'], 'sortable' => ['country_name'],
        'includes' => [], 'max_limit' => 100,
        'public' => true,   // lecture anonyme possible (la policy décide toujours)
    ],
],
```

Pour filtrer, trier ou embarquer une colonne/relation, ajoutez-la à
`filterableBy()`, `sortableBy()` ou `includes()` du contrôleur Orion : sinon
l'API répond une erreur (jamais d'ignorance silencieuse). La clé primaire et
`keyName()` sont toujours filtrables et triables.

## Ce qui est pris en charge

- `select=id,alias:col,*,rel(col,sous_rel(*))` (relations Eloquent, liste blanche `includes()`) ;
- filtres `eq neq gt gte lt lte like ilike in is` (+ `not.`), clés répétées,
  `or=(...)`, `and=(...)`, `not.or=(...)` ;
- opérateurs tableaux / jsonb / ranges `cs cd ov sl sr nxl nxr adj`
  (`tags=cs.{a,b}`, `meta=cs.{"k":1}`, `period=ov.[1,5)`), plein texte
  `fts plfts phfts wfts` avec configuration optionnelle
  (`body=fts(english).mot`), expressions régulières `match imatch`,
  `isdistinct` ; tous acceptent `not.` et les groupes `or=(...)` / `and=(...)`
  (`or=(a.eq.1,b.cs.{x,y})` ; un range s'y écrit entre guillemets :
  `period.ov."[1,5)"`) ;
- ressources embarquées : `rel!inner(...)` (ne garde que les parents qui ont
  un enfant correspondant), indice `table!relation(...)`, filtres
  `rel.col=eq.x` / `rel.or=(...)`, `rel.order=col.desc`, `rel.limit=N` (par
  parent, relations « à plusieurs ») ;
- `order=col.desc.nullslast,col2`, `limit`, `offset`, en-tête `Range: 0-9`,
  `Prefer: count=exact|planned|estimated` → `Content-Range: 0-9/42` (206 si partiel) ;
- `Accept: application/vnd.pgrst.object+json` (objet unique, sinon 406 `PGRST116`) ;
- POST (objet ou tableau, `columns=`), PATCH et DELETE filtrés (sans filtre :
  400 `21000`), `PUT ?id=eq.N` (upsert d'une ligne),
  `Prefer: return=minimal|headers-only|representation`, `max-affected=N`,
  upsert `Prefer: resolution=merge-duplicates|ignore-duplicates` + `on_conflict=` ;
- RPC : fonctions SQL déclarées dans `rest.functions` (`POST`, `GET`/`HEAD`
  pour les fonctions stables) et `match_{table}` ;
- `Accept-Profile` / `Content-Profile` parmi `rest.schemas` ;
- une transaction par requête ; erreurs `{code, details, hint, message}`.

Non pris en charge (erreur `PGRST100`) : `offset` et `select` sur ressource
embarquée, tri du parent par une ressource embarquée, filtre embarqué sur un
PATCH/DELETE, spread `...`, casts `::`, chemins JSON, agrégats, modificateurs
`eq(any)` / `like(all)`, `is.unknown`, CSV. Fonction non déclarée : 404 `PGRST202`.

### Opérateurs hors Orion

Orion ne connaît que les opérateurs de base. Un filtre de premier niveau qui
utilise (à n'importe quelle profondeur) un opérateur étendu est appliqué par
`Query/FilterCompiler` sur la requête du contrôleur, **en plus** de ses scopes
et des filtres Orion, après les mêmes contrôles : la colonne existe et figure
dans `filterableBy()`. Le nom de colonne passe par la grammaire (identifiant
entre guillemets), la valeur est toujours un paramètre lié dont PostgreSQL
déduit le type d'après la colonne (`{a,b}` vaut pour un `text[]`, un `int[]` ;
`{"k":1}` pour un `jsonb`). La configuration de `fts(config)` est validée
(`[A-Za-z_][A-Za-z0-9_]*`) puis liée (`cast(? as regconfig)`) ; elle
s'applique à la requête (`to_tsquery`) : sur une colonne `text`, le document
est analysé avec le `default_text_search_config` du serveur — préférez une
colonne `tsvector`. Les conditions de base d'un groupe compilé ne passent pas
par un éventuel hook de filtre du contrôleur Orion. Les groupes
compilés respectent `orion.search.max_nested_depth`. `match`/`imatch`
exécutent l'expression régulière du client : gardez un `statement_timeout`.

### Ressources embarquées

- `rel!inner(...)` : `whereHas` sur la relation, avec les filtres de l'embed ;
  la sous-requête tourne sous le rôle de l'appelant, la RLS s'y applique.
- `table!relation(...)` : l'indice est le **nom de la relation Eloquent** à
  suivre (là où PostgREST attend une contrainte de FK), et elle doit mener à
  la table nommée : `gap_posts!reviews(title)`, `auteur:users!author(*)`. La clé
  de sortie est l'alias, sinon le nom écrit avant le `!`.
- `rel.col=...`, `rel.order=...` : la colonne doit exister sur la table liée
  et figurer dans `filterableBy()` / `sortableBy()` de la table demandée sous
  la forme `relation.colonne` (convention Orion) ; la clé de la table liée est
  toujours acceptée. Sans `!inner`, le filtre ne restreint que les lignes
  embarquées. Un chemin absent de `select=` : 400 `PGRST108`.
- `rel.limit=N` : limite par parent (fonction fenêtre d'Eloquent), refusée sur
  une relation « à un ».

### `PUT`, `headers-only`, `count`

- `PUT /{table}?id=eq.N` : le filtre doit être exactement `clé=eq.valeur`
  (405 `PGRST105`), sans `limit`/`offset` (400 `PGRST114`), et le corps porter
  la même clé (400 `PGRST115`). La ligne visible par l'appelant est mise à
  jour (action Orion `update`), sinon insérée avec cette clé (action `store`) ;
  une ligne existante mais invisible n'est jamais écrasée (409 `23505`).
  Écart avec PostgREST : une colonne absente du corps garde sa valeur.
- `Prefer: return=headers-only` : pas de corps ; `Location:
  /rest/v1/{table}?id=eq.N` après l'insertion d'une seule ligne.
- `Prefer: count=planned` : estimation du planificateur
  (`EXPLAIN (FORMAT JSON)` de la requête filtrée, avec ses paramètres liés,
  sous le rôle de l'appelant : la requête est planifiée, pas exécutée).
  `count=estimated` : compte exact jusqu'à `rest.max_rows`, estimation au-delà.
  Seul un total exact déclenche le 416. Hors PostgreSQL : compte exact.

### Schémas (`Accept-Profile`, `Content-Profile`)

`rest.schemas` (défaut `['public']`, le premier est le schéma par défaut) liste
les schémas adressables ; `GET`/`HEAD` lisent `Accept-Profile`, les autres
verbes `Content-Profile`. L'en-tête ne fait que **choisir parmi les tables et
fonctions déclarées** (option `schema` de l'entrée) : une valeur hors liste
n'atteint aucun SQL (406 `PGRST106`), le `search_path` n'est jamais modifié, et
seul un schéma de la liste (identifiant simple) qualifie l'appel d'une fonction. La réponse porte
`Content-Profile` quand l'appelant en a choisi un. Limite : un nom de table
n'est déclaré qu'une fois (pas deux tables homonymes dans deux schémas).

## RPC : fonctions SQL (`/rest/v1/rpc/{fonction}`)

Comme les tables, l'exposition est explicite (`rest.functions`) :

```php
'functions' => [
    'search_posts' => [
        'arguments' => ['term' => 'text', 'tags' => 'text[]', 'max'], // noms, ou nom => type SQL
        'optional' => ['max'],        // arguments qui ont un DEFAULT
        'volatility' => 'stable',     // 'volatile' (défaut) : POST seulement ; 'stable' | 'immutable' : GET aussi
        'returns' => 'setof',         // 'scalar' (défaut) | 'setof' | 'void'
        'columns' => ['id', 'title'], // setof : colonnes utilisables par select=, les filtres et order=
        'public' => false,            // true : appelable sans compte (rôle anon)
        'schema' => 'public',         // un des rest.schemas
    ],
],
```

- `POST rpc/f` avec un objet JSON d'arguments ; `GET rpc/f?arg=..` (et `HEAD`)
  pour les fonctions `stable`/`immutable` (sinon 405 `PGRST101` ; le catalogue
  est relu : une fonction `VOLATILE` déclarée stable est refusée en GET) ;
  `Prefer: params=single-object` passe le corps entier comme unique argument.
- Arguments inconnus ou obligatoires manquants : 404 `PGRST202`. Un tableau
  JSON devient un tableau PostgreSQL, sauf si le type déclaré est `json`/`jsonb`.
- Résultat : `scalar` → la valeur JSON (`to_json`), `setof` → un tableau
  (`json_agg`), `void` → 204. Le JSON est construit par PostgreSQL.
- `setof` : `limit`, `offset`, `Range` (plafond `rest.max_rows`) toujours ;
  `select=col,alias:col`, filtres (tous les opérateurs) et `order=` sur les
  `columns` déclarées (sinon 400 ; colonne non déclarée : 400 `42703`) ; objet
  unique (`application/vnd.pgrst.object+json`). `Prefer: count` et l'embarquement
  ne sont pas pris en charge.

**Sécurité.** Le nom dans l'URL ne fait que choisir une déclaration : schéma,
fonction, arguments, types et colonnes viennent de la configuration (validés
comme identifiants simples) et toute valeur est un paramètre lié. L'appel
s'exécute dans la transaction du middleware `rls`, donc sous le rôle de
l'appelant (`anon` / `authenticated`) et ses claims : une fonction
`SECURITY INVOKER` obéit à la RLS et le rôle doit avoir `EXECUTE` (PostgreSQL
l'accorde à `PUBLIC` par défaut : révoquez-le sur ce que vous n'exposez pas à
tous). Sans rôle commuté (`session_user = current_user` : pas de middleware
`rls`, RLS désactivée), l'appel est refusé (403 `42501`) sauf
`'role_switch' => false`. Une fonction `SECURITY DEFINER` s'exécute avec les
droits de son propriétaire : à déclarer en connaissance de cause. Toujours sur
le primaire. Une fonction déclarée l'emporte sur un `match_{table}` homonyme.

## RPC : recherche par similarité (`POST /rest/v1/rpc/match_{table}`)

Repris de la recherche sémantique de Supabase
(https://supabase.com/docs/guides/ai/semantic-search) : la fonction SQL
`match_documents(query_embedding, match_threshold, match_count)` appelée par
`supabase.rpc('match_documents', {...})`. Ici la fonction est **virtuelle** : il
en existe une par table exposée qui possède une colonne `vector` (pgvector), sans
rien à écrire en SQL. Pourquoi un endpoint RPC plutôt qu'un paramètre de requête
(`order=embedding.similarity(...)`) : c'est l'appel que font déjà supabase-js et
la doc Supabase (même nom, mêmes arguments), un vecteur de 1536 nombres n'a pas
sa place dans une URL, et PostgREST réserve de toute façon `rpc/` aux fonctions.
La réponse garde tout le reste du dialecte : `select=`, filtres, `Range`,
`Prefer: count=exact`, objet unique, format d'erreur.

```http
POST /rest/v1/rpc/match_documents?select=id,title,similarity&topic=eq.food
{"query_text": "gâteau au chocolat", "match_count": 5, "match_threshold": 0.7}
```

| Argument | Rôle |
| --- | --- |
| `query_embedding` | vecteur de requête (tableau de nombres finis, dimension de la colonne) |
| `query_text` | texte plongé côté serveur par le contrat `QueryEmbedder` (fourni par `packages/vector`) ; au plus `rest.rpc.query_text_max_length` caractères (8000) ; exclusif avec `query_embedding` ; sans package vector : 501 `PT501` |
| `match_threshold` | similarité minimale (strictement supérieure), optionnel |
| `match_count` | nombre de lignes (défaut 10, plafonné par `max_limit` / `rest.max_rows`) |
| `column` | colonne `vector` à comparer, obligatoire seulement si la table en a plusieurs |
| `metric` | `cosine` (défaut, `<=>`, similarité `1 - distance`), `l2` (`<->`, `1 / (1 + distance)`), `inner_product` (`<#>`, `-distance`) |

La requête passe par le pipeline de la table (middleware `rls`, policy Orion,
scopes, filtres de la query string) puis ajoute `where <col> is not null`,
`order by <col> <op> query`, `limit match_count` : une ligne cachée par une
politique RLS n'apparaît jamais. Chaque ligne porte une colonne calculée
`similarity` (projetable par `select=`). `order=` est refusé (`PGRST100`) :
les lignes viennent triées par similarité. Erreurs : table sans colonne vector,
nom inconnu ou argument inconnu → 404 `PGRST202` ; argument invalide → 400
`22023` avec `details` = JSON `{argument: [messages]}` ; mauvaise dimension →
400 `22000`. Table d'exemple et scénario complet : `apps/api/tests/Feature/Vector`.

**Coût et déni de service.** Chaque `query_text` part chez le fournisseur
d'embeddings (facturé au jeton) et la fonction d'une table `public` est joignable
sans compte. Le texte est plafonné (`rest.rpc.query_text_max_length`, 8000
caractères, 400 `22023` au-delà) mais le limiteur `api` de l'application exempte
les invités : **un throttle est attendu devant `rpc/` pour les tables publiques**.
Le package n'a pas de middleware propre à `rpc/` ; ajoutez par exemple
`'throttle:60,1'` à `rest.public_middleware` (toutes les routes publiques) ou
placez un limiteur dédié devant la route `rest.public.rpc` dans l'application.
Il n'est pas activé par défaut : `throttle:60,1` compte par adresse IP et
l'application ne configure pas de proxy de confiance (derrière Traefik, tous
les clients partagent l'adresse du proxy : un seul budget global, cf.
`AppServiceProvider::configureRateLimiting()`).

## Authentification et RLS

`auth_middleware` (routes privées), `public_middleware` (tables `public`) et
`rls_middleware` (ajouté partout, ex. `['rls']` : transaction + `SET LOCAL ROLE`
+ `request.jwt.claims`) se règlent dans `config/rest.php`.

## Catalogue d'administration (Studio)

Ce que le Table Editor de Supabase Studio lit par postgres-meta
(https://supabase.com/docs/guides/database/tables), pour l'éditeur de tables
d'`apps/web` (`pages/studio/tables`). Réservé aux rôles de `rest.admin_roles`
(`['admin']` par défaut) : routes sous `rest.auth_middleware`, puis
`AdminRequest` (401 sans session, 403 `42501` pour tout autre compte ou un
compte bloqué).

- `GET /rest/v1/admin/tables` → `{data: [{name, table, public, primary_key,
  columns: [{name, type, data_type, array, nullable, default, generated,
  max_length, enum_values, primary_key, writable, upsert_only, filterable,
  sortable}]}]}` : toutes les tables de `rest.resources`, colonnes d'une ligne
  seulement (les attributs `$hidden` du modèle n'apparaissent jamais).
- `GET /rest/v1/admin/tables/{table}/policies` → `{data: {name, table,
  rls_enabled, rls_forced, policies: [{name, command, permissive, roles, using,
  check}]}}`, lu dans `pg_class` et `pg_policies` ; table non exposée : 404
  `PGRST205`.

Lecture seule. Les lignes passent toujours par `/rest/v1/{table}`, sous le rôle
et les politiques RLS de l'administrateur : aucun rôle de service côté navigateur.

## OpenAPI et types TypeScript

Repris de PostgREST (https://docs.postgrest.org/en/stable/references/api/openapi.html)
et de `supabase gen types` (https://supabase.com/docs/guides/api/rest/generating-types).

```bash
php artisan rest:openapi                                  # document OpenAPI 3.1 sur la sortie standard
php artisan rest:openapi --output=storage/openapi.json    # ... dans un fichier
php artisan rest:openapi --types=../web/src/app/core/data-client/database.types.ts
```

- Source : `rest.resources` + `information_schema` de PostgreSQL (colonnes, types,
  nullabilité, clés primaires ; libellés d'enum via `pg_enum`). Seules les tables
  exposées sont décrites ; la commande les décrit toutes (`ignore-privileges`), à
  lancer sur une base de développement ou de CI migrée.
- Par table : `GET` (`select`, filtres sur les colonnes `filterableBy()` + clés,
  `or`/`and`, `order` sur `sortableBy()`, `limit`, `offset`, `Range`,
  `Prefer: count`, objet unique), `POST` (objet ou tableau, `columns`,
  `on_conflict`, `Prefer: return|resolution|max-affected`), `PATCH`, `DELETE` ;
  erreurs au format PostgREST (`#/components/schemas/Error`).
- Ligne (`Row`) : colonnes de la table moins les attributs `$hidden` du modèle
  (le mot de passe n'apparaît pas). `Insert`/`Update` : colonnes assignables en
  masse (`$fillable`/`$guarded`, ce qu'Orion écrit réellement) plus la clé
  primaire. Quand le modèle ne l'assigne pas en masse (cas de `id`), elle ne
  sert qu'à l'upsert (`Prefer: resolution` + `on_conflict`, `upsert()` côté
  Angular) pour retrouver la ligne existante : un insert simple ou un update
  l'ignore (Eloquent `fill()`), la base attribue la clé. Le document le dit
  dans la `description` de la propriété, les types dans un commentaire JSDoc
  et dans leur en-tête. Une Resource qui renomme ou calcule des champs n'est
  pas reflétée : passer alors un type explicite à `from<T>()`.
- `json`/`jsonb` : schéma sans `type` (toute valeur JSON, `null` compris), que
  la colonne soit nullable ou non : une colonne `NOT NULL` peut contenir le
  littéral JSON `null`, que la réponse transporte comme un `NULL` SQL. Côté
  TypeScript, `Json` inclut déjà `null`.
- Types TypeScript au format de supabase (`Database['public']['Tables'][t]`
  avec `Row`/`Insert`/`Update`, helpers `Tables<>`, `TablesInsert<>`,
  `TablesUpdate<>`) ; sortie déterministe (tri par nom, fins de ligne LF
  imposées par le `.gitattributes` racine), vérifiée en CI : régénération
  puis comparaison avec le fichier commité.

`GET /rest/v1/` sert le même document, comme la racine de PostgREST en
`openapi-mode = follow-privileges` (`rest.openapi_mode`, ou `disabled`) :
un appelant anonyme ne voit que les tables `public` que la policy lui laisse
lister, un appelant connecté les tables dont la policy lui accorde `viewAny`.
« Connecté » veut dire : qui franchit les gardes des routes privées
(`rest.auth_middleware`, rejouées par `PrivateRouteGates`). Un compte dont
l'e-mail n'est pas vérifié reçoit donc le document anonyme (ses routes privées
lui répondent 400) ; un compte bloqué ou en attente de son second facteur est
refusé dès `public_middleware` (403).
Ce point d'entrée lit `information_schema` avec la connexion de l'application
(pas de middleware RLS, qui changerait ce que le catalogue montre), puis filtre.
