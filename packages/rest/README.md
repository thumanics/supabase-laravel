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
- `order=col.desc.nullslast,col2`, `limit`, `offset`, en-tête `Range: 0-9`,
  `Prefer: count=exact` → `Content-Range: 0-9/42` (206 si partiel) ;
- `Accept: application/vnd.pgrst.object+json` (objet unique, sinon 406 `PGRST116`) ;
- POST (objet ou tableau, `columns=`), PATCH et DELETE filtrés (sans filtre :
  400 `21000`), `Prefer: return=minimal|representation`, `max-affected=N`,
  upsert `Prefer: resolution=merge-duplicates|ignore-duplicates` + `on_conflict=` ;
- une transaction par requête ; erreurs `{code, details, hint, message}`.

Non pris en charge (erreur `PGRST100`) : filtres/ordre/limite sur ressource
embarquée, `!inner` et indices de FK, spread `...`, casts `::`, chemins JSON,
agrégats, plein texte et opérateurs tableaux/ranges, RPC, CSV, `PUT`.

## Authentification et RLS

`auth_middleware` (routes privées), `public_middleware` (tables `public`) et
`rls_middleware` (ajouté partout, ex. `['rls']` : transaction + `SET LOCAL ROLE`
+ `request.jwt.claims`) se règlent dans `config/rest.php`.
