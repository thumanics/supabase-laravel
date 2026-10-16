# supabase-laravel/realtime

Temps réel « à la Supabase » pour Laravel sur PostgreSQL, diffusé par **Soketi**
(protocole Pusher, driver `pusher` de `config/broadcasting.php`) :

- **Changements de la base** (`postgres_changes`) : une outbox transactionnelle
  remplie par un trigger `AFTER INSERT/UPDATE/DELETE` sur les tables publiées,
  dans la transaction de l'écriture, réveil du consommateur par `LISTEN/NOTIFY`,
  diffusion **filtrée par les politiques RLS** : seuls les abonnés autorisés à
  voir la ligne la reçoivent.
- **Présence et broadcast entre clients** : canaux `presence-realtime.room.{room}`
  autorisés par règle, relais serveur `POST /realtime/v1/broadcast`.

Sources Supabase reprises :
[Postgres Changes](https://supabase.com/docs/guides/realtime/postgres-changes)
(publication opt-in, `old_record` limité à la clé primaire sans `REPLICA IDENTITY FULL`,
DELETE non filtré par la RLS), [walrus](https://github.com/supabase/walrus)
(table `realtime.subscription`, relecture de la ligne sous les claims de chaque
abonné, colonnes limitées aux privilèges du rôle),
[Database Webhooks](https://supabase.com/docs/guides/database/webhooks#payload)
(forme du payload), [Broadcast](https://supabase.com/docs/guides/realtime/broadcast),
[Presence](https://supabase.com/docs/guides/realtime/presence),
[Authorization](https://supabase.com/docs/guides/realtime/authorization).

## Ce que fournit le package

| Élément | Détail |
| --- | --- |
| Migration `create_realtime_outbox` | tables `realtime_outbox`, `realtime_subscriptions` ; schéma `realtime` et fonction trigger `realtime.capture_changes()` (SECURITY DEFINER) ; triggers des tables déclarées dans la config |
| `Realtime::publish('table', ['insert', 'update'])`, `Realtime::unpublish()`, `Realtime::published()` | installation du trigger depuis une migration (après `Schema::create()`) |
| `php artisan realtime:sync [--prune]` | applique `config('realtime.publications')` (triggers des tables existantes) |
| `php artisan realtime:listen [--drain] [--timeout=] [--interval=]` | consommateur : `LISTEN`, drain au démarrage, à chaque `NOTIFY` et toutes les `interval` secondes |
| Canaux (`routes/channels.php` du package) | `private-realtime.{table}`, `private-realtime.user.{id}`, `presence-realtime.room.{room}` |
| `POST /realtime/v1/broadcast` | `{room, event, payload?, socket_id?}` relayé aux autres membres de la salle (202) |
| Contrats | `Visibility` (lien avec le package rls), `TableAccessAuthorizer`, `RoomAuthorizer` |

## Installation (monorepo)

Entrée PSR-4 `SupabaseLaravel\Realtime\` → `../../packages/realtime/src/` dans
`apps/api/composer.json`, `RealtimeServiceProvider` dans `bootstrap/providers.php`
(auto-discovery avec le dépôt `path`), config publiée dans `apps/api/config/realtime.php`.

```bash
php artisan migrate                 # outbox, subscriptions, fonction trigger, triggers déclarés
php artisan realtime:sync           # après chaque changement de realtime.publications
php artisan realtime:listen         # sous supervisor ; --timeout=3600 pour un redémarrage régulier
```

Variables : `REALTIME_ENABLED`, `REALTIME_CONNECTION`, `REALTIME_NOTIFY_CHANNEL`,
`REALTIME_DRAIN_INTERVAL`. La diffusion utilise `BROADCAST_CONNECTION=pusher`
(`PUSHER_HOST`/`PUSHER_PORT` de Soketi).

## Publier une table (opt-in)

Aucune table n'est publiée par défaut, comme la publication `supabase_realtime`.

```php
// config/realtime.php
'publications' => [
    'categories' => ['visibility' => 'table', 'can' => ['viewAny', App\Models\Category::class]],
    'users' => ['visibility' => 'row', 'hidden' => ['password', 'remember_token']],
    'notes' => ['events' => ['insert', 'update']],      // visibilité par ligne, pas de delete
],
```

| Option | Rôle |
| --- | --- |
| `events` | sous-ensemble de `insert`, `update`, `delete` ; le trigger n'est posé que pour ceux-là |
| `visibility` | `row` (défaut) : chaque changement est revérifié sous les claims de chaque abonné ; `table` : une diffusion pour tous les abonnés du canal de la table |
| `hidden` | colonnes retirées du payload, en plus de celles sur lesquelles le rôle `authenticated` n'a pas de privilège `SELECT` |
| `can` | vérification Gate pour rejoindre `private-realtime.{table}` ; sans elle, privilège `SELECT` du rôle `authenticated` sur la table |

L'outbox n'est **jamais** accordée à `anon` / `authenticated` (refus par défaut du
package rls) : elle contient des lignes complètes. Le trigger est `SECURITY DEFINER`
pour écrire malgré tout quand l'écriture a lieu sous le rôle de l'utilisateur
(`/rest/v1` sous le middleware `rls`).

## Conception du filtrage RLS

Soketi ne sait pas qui a le droit de voir quoi ; la base, si. Deux modes :

1. **Visibilité par table** (`table`) : la politique `SELECT` est uniforme (`using (true)`
   pour `authenticated`, tables de référence). Rejoindre `private-realtime.{table}`
   est la seule vérification (`TableAccessAuthorizer` : compte vérifié non bloqué,
   `can` ou privilège `SELECT`), puis chaque changement part **une fois** sur ce canal.
2. **Visibilité par ligne** (`row`) : rejoindre `private-realtime.{table}` enregistre
   l'abonnement (utilisateur, table, socket) dans `realtime_subscriptions` — l'équivalent
   de `realtime.subscription` chez Supabase. Pour chaque changement, le consommateur
   relit la ligne **sous le rôle `authenticated` et les claims de chaque abonné**
   (`Rls::asUser` → `select 1 from table where <clé primaire>`) et diffuse sur
   `private-realtime.user.{id}`, canal que seul cet utilisateur peut rejoindre.
   Une ligne invisible par la politique n'est donc jamais envoyée ; une erreur de
   privilège compte comme invisible (fermé par défaut). Les `DELETE`, dont la ligne
   n'existe plus, ne portent que la clé primaire et atteignent tous les abonnés
   de la table, comme chez Supabase.

Côté client, s'abonner à une table en mode `row` = rejoindre `private-realtime.{table}`
(enregistre l'abonnement) **et** `private-realtime.user.{id}` (reçoit les données) ;
le futur `RealtimeClient` Angular le fera en une seule opération.

Le protocole Pusher ne signale pas la sortie d'un canal privé : un abonnement expire
après `subscriptions.ttl_minutes` (24 h) ; un client ré-autorise à chaque reconnexion.
Un abonnement périmé ne coûte qu'une vérification et une diffusion sur un canal que
personne n'écoute, jamais une fuite.

Le payload est filtré colonne par colonne : seules celles que `authenticated` peut
`SELECT` (`has_column_privilege`), moins `hidden`, sont envoyées, dans l'ordre de la table.

## Payload

Événement `postgres_changes` (configurable) :

```json
{"type": "INSERT", "schema": "public", "table": "notes",
 "commit_timestamp": "2026-10-17T10:00:00.123456Z",
 "record": {"id": 42, "user_id": 7, "title": "…"},
 "old_record": null}
```

`old_record` d'un `UPDATE`/`DELETE` : la clé primaire seule, ou la ligne entière si
la table a `alter table notes replica identity full`.

## Outbox et consommateur

- `realtime_outbox` : `table_schema`, `table_name`, `operation`, `row_key`, `record`,
  `old_record`, `created_at`, `published_at`, `attempts`, `last_error`.
- `realtime:listen` ouvre une connexion dédiée pour `LISTEN` (une souscription `NOTIFY`
  n'est prise qu'au commit), draine l'outbox au démarrage puis à chaque `NOTIFY` et au
  plus tard toutes les `interval` secondes : rien n'est perdu si le processus était arrêté,
  un `NOTIFY` manqué ne fait que retarder. `--drain` traite ce qui attend et sort (cron, tests).
- Chaque lot est réclamé avec `FOR UPDATE SKIP LOCKED` et marqué `published_at` dans la
  même transaction : plusieurs listeners ne diffusent jamais deux fois le même changement.
  Livraison *au moins une fois* : un crash entre la diffusion et le marquage rejoue le changement.
- Une diffusion qui échoue incrémente `attempts` (avec `last_error`) et est reprise par
  une passe ultérieure, jusqu'à `max_attempts`. Les lignes publiées sont purgées après
  `retention_minutes`, les abonnements après `ttl_minutes`.
- Un changement d'une table qui n'est plus déclarée est ignoré (et marqué publié).

## Présence et broadcast entre clients

`presence-realtime.room.{room}` : l'autorisation est une règle, `RoomAuthorizer::join($user, $room)`
renvoie les informations de présence (`realtime.rooms.member`, défaut `id`, `first_name`, `last_name`)
ou `false`. Le défaut (`AuthenticatedRoomAuthorizer`) admet tout compte vérifié non bloqué dans
toute salle ; remplacez-le (`realtime.rooms.authorizer`) pour limiter une salle aux membres d'une
conversation. L'application peut aussi déclarer ses propres canaux dans `routes/channels.php`.

Messages entre clients : événements client Pusher (`channel.trigger('client-typing', …)`, Soketi
les refuse sauf `SOKETI_DEFAULT_APP_ENABLE_CLIENT_MESSAGES=true`), ou relais serveur
`POST /realtime/v1/broadcast {room, event, payload, socket_id}` → `202`, diffusé sur le canal de
la salle sous le nom `event` avec `{payload, from}` et sans l'émetteur (`socket_id`), après la même
règle d'admission.

## Tests

`apps/api/tests/Feature/Realtime` (base dédiée) : capture dans la même transaction et
disparition au rollback, `old_record` selon `REPLICA IDENTITY`, événements opt-in, outbox
hors de portée des rôles utilisateur, `realtime:sync` ; diffusion aux seuls abonnés autorisés
(table `realtime_notes` à politique propriétaire, table `users` membre/administrateur),
colonnes cachées, DELETE à tous, idempotence, reprise après échec, table dépubliée ;
autorisation des canaux via `/api/broadcasting/auth` et relais de salle ; bout en bout
avec une seconde connexion qui committe pendant que le listener attend (réveil par `NOTIFY`),
drain après arrêt, timeout.
