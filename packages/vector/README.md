# supabase-laravel/vector

Vecteurs « à la Supabase » pour Laravel sur PostgreSQL : extension **pgvector**,
colonnes et index d'embeddings depuis les migrations, fournisseurs d'embeddings
(`fake`, Ollama, serveur compatible OpenAI) et **embeddings recalculés par un job
quand une ligne change**. La recherche par similarité est servie par le package
rest (`POST /rest/v1/rpc/match_{table}`), ce package lui fournit le plongement
de `query_text`.

Sources Supabase reprises :
[Vector columns](https://supabase.com/docs/guides/ai/vector-columns)
(`create extension vector`, colonne `vector(n)`),
[Vector indexes](https://supabase.com/docs/guides/ai/vector-indexes)
(HNSW / IVFFlat, classes d'opérateurs par métrique),
[Semantic search](https://supabase.com/docs/guides/ai/semantic-search)
(fonction `match_documents(query_embedding, match_threshold, match_count)`,
similarité cosinus `1 - (embedding <=> query)`),
[Automatic embeddings](https://supabase.com/docs/guides/ai/automatic-embeddings)
(embedding recalculé de façon asynchrone après l'écriture, uniquement quand le
texte source a changé).

## Ce que fournit le package

| Élément | Détail |
| --- | --- |
| Migration `create_vector_extension` | `create extension if not exists vector` quand le serveur l'embarque ; sinon avertissement dans le journal et l'application migre quand même (colonnes vector et recherche indisponibles) |
| `Vector::isAvailable()`, `isInstalled()`, `install()`, `installedVersion()` | état de l'extension sur la connexion |
| `$table->vector('embedding', 1536)` (Laravel) + `$table->hnswIndex('embedding', 'cosine', m:, efConstruction:)`, `$table->ivfflatIndex('embedding', 'l2', lists:)` | index pgvector depuis un Blueprint ; métriques `cosine` (`<=>`), `l2` (`<->`), `inner_product` (`<#>`) |
| Contrat `EmbeddingProvider` : `embed(array $texts): array<list<float>>` | drivers `fake` (hash → vecteur normalisé, déterministe, sans réseau), `ollama` (`POST {url}/api/embed`), `openai` (`POST {url}/embeddings`, Bearer, tout serveur compatible) ; `EmbeddingManager::extend()` pour un autre |
| `config('vector.tables')` | tables embarquées : colonnes sources → colonne `vector`, colonne de hash, dimension, driver |
| Listener `eloquent.saved: *` → job `RefreshEmbedding` (`ShouldQueue`, file `embeddings`) | recalcul après commit quand une ligne est créée ou qu'une colonne source change |
| `php artisan vector:sync [table] [--force] [--queue] [--chunk=]` | rattrapage des lignes écrites en SQL, seedées ou dont le fournisseur avait échoué |
| `QueryTextEmbedder` (contrat `SupabaseLaravel\Rest\Contracts\QueryEmbedder`) | plonge `query_text` de `rpc/match_{table}` avec le driver de la table |

## Installation (monorepo)

Entrée PSR-4 `SupabaseLaravel\Vector\` → `../../packages/vector/src/` dans
`apps/api/composer.json`, `VectorServiceProvider` dans `bootstrap/providers.php`,
`config/vector.php` dans l'application (défauts et toutes les options :
`packages/vector/config/vector.php`). Requiert PostgreSQL avec pgvector
(image `pgvector/pgvector:pg18` du `docker-compose.yml`) et le package rls (le
job écrit sous le rôle `service_role`).

```bash
php artisan migrate                              # create extension if not exists vector
php artisan queue:work --queue=embeddings        # la file dédiée des jobs
```

## Déclarer une table embarquée

1. La colonne et son index, dans une migration :

```php
Schema::table('documents', function (Blueprint $table): void {
    $table->vector('embedding', 1536)->nullable();
    $table->string('embedding_hash', 64)->nullable();
    $table->hnswIndex('embedding', 'cosine');        // ou ivfflatIndex('embedding', 'cosine', lists: 100)
});
```

2. Les colonnes sources, dans `config/vector.php` :

```php
'default' => env('VECTOR_DRIVER', 'fake'),           // fake | ollama | openai | nom d'une entrée de `drivers`
'tables' => [
    'documents' => [
        'sources' => ['title', 'content'],           // jointes par `separator` ("\n\n")
        'column' => 'embedding',
        'hash_column' => 'embedding_hash',           // sha256 du texte source
        'dimensions' => 1536,                        // celle de la colonne et du modèle
        'provider' => null,                          // null = `default`
        'key' => 'id',
    ],
],
```

Le listener réagit à tout `saved` Eloquent (donc aux écritures `/rest/v1`, qui
passent par Orion) : ligne créée, ou une colonne de `sources` modifiée
(`wasChanged`). Le job est dispatché **après le commit** de la transaction de la
requête ; une écriture annulée ne recalcule rien. Le job relit la ligne sous le
rôle `service_role` (la RLS ne doit pas la cacher), hache les sources, ne fait
rien si le hash stocké est identique, écrit `NULL` quand toutes les sources sont
vides, sinon demande le vecteur au driver, vérifie sa dimension et écrit vecteur
+ hash par une requête directe (aucun événement de modèle, donc pas de boucle).
Les lignes écrites par SQL ou seeder sont rattrapées par `vector:sync`. Un échec
du fournisseur (réseau, statut HTTP) est rejoué 3 fois avec backoff ; un vecteur
de mauvaise dimension est une erreur de configuration (colonne ≠ modèle) : le job
échoue immédiatement (`failed_jobs`), sans nouvelle tentative.

Pourquoi un listener Eloquent plutôt que l'outbox du package realtime : l'outbox
est opt-in par table et ne porte que les colonnes visibles au rôle courant ; un
recalcul d'embedding doit suivre toute écriture Eloquent, y compris sur une
table non publiée en temps réel, et relire la ligne complète sous le rôle de
service. Les deux restent indépendants (règle 1 : liaison par contrat seulement).

## Fournisseurs d'embeddings

| Driver | Configuration | Appel |
| --- | --- | --- |
| `fake` | `VECTOR_FAKE_DIMENSIONS` (64) | aucun réseau : sac de mots haché, vecteur L2-normalisé, même texte → même vecteur, mots partagés → vecteurs proches |
| `ollama` | `OLLAMA_URL`, `OLLAMA_EMBEDDING_MODEL` (`nomic-embed-text`), `OLLAMA_TIMEOUT` | `POST {url}/api/embed {model, input: [...]}` → `{embeddings: [[...]]}` |
| `openai` | `OPENAI_BASE_URL`, `OPENAI_API_KEY`, `OPENAI_EMBEDDING_MODEL` (`text-embedding-3-small`), `OPENAI_EMBEDDING_DIMENSIONS`, `OPENAI_TIMEOUT` | `POST {url}/embeddings {model, input, encoding_format, dimensions?}` → `{data: [{index, embedding}]}` ; vLLM, LM Studio, llama.cpp, LiteLLM parlent ce format |

Une réponse en erreur, incomplète ou non numérique lève `EmbeddingException`
(le job réessaie 3 fois : 10 s, 60 s, 300 s). Aucune dépendance ajoutée : le
client HTTP de Laravel.

## Administration (Studio)

`vector.routes` (`prefix` `vector/v1`, `middleware`) et `vector.admin_roles` (défaut `admin`) :

| Route | Rôle |
| --- | --- |
| `GET vector/v1/admin/status` | extension pgvector (`available`, `installed`, `version`), fournisseur actif (nom, modèle, dimension ; jamais la clé), file, tables de `vector.tables` avec `rows` / `embedded` / `missing` |
| `POST vector/v1/admin/tables/{table}/reindex {force?}` | met en file un `RefreshEmbedding` par ligne (202) ; 404 hors `vector.tables`, 409 sans pgvector ou paquet désactivé |

Tout ce qui vient de la config est en lecture seule. Tests : `VectorAdminTest`.

## Recherche sémantique

Servie par le package rest : `POST /rest/v1/rpc/match_{table}` avec
`query_text` (plongé ici) ou `query_embedding`, `match_threshold`, `match_count`,
`column`, `metric` ; voir `packages/rest/README.md`, section « RPC : recherche
par similarité ». La requête passe par le middleware `rls` comme toute autre :
une ligne cachée par une politique n'apparaît jamais.

## Tests

`apps/api/tests/Feature/Vector` (base dédiée **avec pgvector**, par exemple
`pgvector/pgvector:pg18` ; sur un serveur sans l'extension les tests qui en
dépendent sont marqués *skipped* et la suite reste verte) : extension installée
par la migration et idempotente, SQL des colonnes et index (`hnsw`, `ivfflat`,
paramètres, classes d'opérateurs), lecture des colonnes `vector` et de leur
dimension ; driver `fake` déterministe et normalisé, drivers Ollama et OpenAI
(requête, en-tête, ordre des réponses, erreurs) ; listener : job dispatché sur
la file `embeddings` à la création et au changement d'une colonne source
seulement, rien pour une écriture annulée ou une table non déclarée ; job :
vecteur et hash écrits sous le rôle de service, aucun recalcul à hash
identique, `--force`, sources vides → `NULL`, ligne absente, dimension refusée
avant toute écriture, `vector:sync`, package désactivé ; bout en bout sur la
table d'exemple `vector_articles` (`title` + `content` → `embedding vector(64)`,
politique propriétaire) : insertion par `/rest/v1` → job → `rpc/match_...`
renvoie la ligne attendue en premier avec sa `similarity`, la ligne d'un autre
membre n'apparaît jamais, vecteur, seuil, métrique `l2`, filtres, `select=`,
objet unique, erreurs au format PostgREST.
