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

## Administration (Studio)

`{prefix}/admin`, derrière le middleware de `realtime.routes` et pour les rôles de
`realtime.admin_roles` (défaut `admin`, jamais un compte bloqué ou non vérifié) :

| Route | Rôle |
| --- | --- |
| `GET admin/publications` | tables publiées (`source` `config` ou `database`, événements du déclencheur, abonnés actifs) ; `meta.publishable` (tables encore publiables), `meta.rooms` (salles ouvertes) |
| `POST admin/publications {table, events?, visibility?, hidden?}` | publie une table : ligne dans `realtime_publications` et déclencheur, en une transaction (201) |
| `DELETE admin/publications/{table}` | retire une publication créée ainsi (204) ; 409 si elle vient de la config, 404 sinon |
| `GET admin/outbox/stats` | `pending`, `failed` (abandonnées après `max_attempts`), `published`, dernières erreurs (jamais la ligne capturée) |

Les publications de `config('realtime.publications')` sont en lecture seule et l'emportent sur
une ligne de `realtime_publications` de même table. Sont refusées (422) : `realtime_outbox`,
`realtime_subscriptions`, `realtime_publications`, une table absente du schéma, une table déjà
publiée, une colonne masquée inconnue, une table de `realtime.unpublishable` (jetons, sessions,
`migrations`, jobs, cache, tables `auth_*`, `otps`, webhooks… ; noms ou motifs `*`, jamais
proposée dans `meta.publishable`, ignorée si une ligne écrite à la main la nomme) et la
visibilité `table` sur une table dont les politiques RLS filtrent par ligne (RLS activé et une
politique SELECT autre que `using (true)`). Les colonnes sensibles sont toujours masquées, quoi
que dise la requête : les `$hidden` du modèle Eloquent de la table (`realtime.models`, modèles
des providers d'auth, `app/Models`) et toute colonne correspondant à `realtime.always_hidden`
(`password`, `remember_token`, tout nom contenant `password`, `secret` ou `token`) ; le
déclencheur ne les copie jamais dans l'outbox. Ces garde-fous ne s'appliquent pas aux
publications de la config, relues par un développeur. Le listener relit les publications
stockées au plus toutes les `realtime.publications_ttl` secondes (5 par défaut), pas à chaque
passe : pas de redémarrage après une publication. L'application pose les politiques RLS de
`realtime_publications` (`add_rls_policies_to_realtime_publications_table`). Tests :
`PublicationAdminTest`.

## Publier une table (opt-in)

Aucune table n'est publiée par défaut, comme la publication `supabase_realtime`.

```php
// config/realtime.php
'publications' => [
    'categories' => ['visibility' => 'table', 'can' => ['viewAny', App\Models\Category::class]],
    'users' => [
        'visibility' => 'row',
        'model' => App\Models\User::class,   // + $hidden du modèle : password, remember_token
        'hidden' => ['otp_enabled', 'otp_status_auth', 'session_normal', 'session_expiration', 'session_user_second', 'confirmed'],
    ],
    'notes' => ['events' => ['insert', 'update']],      // visibilité par ligne, pas de delete
],
```

| Option | Rôle |
| --- | --- |
| `events` | sous-ensemble de `insert`, `update`, `delete` ; le trigger n'est posé que pour ceux-là |
| `visibility` | `row` (défaut) : chaque changement est revérifié sous les claims de chaque abonné ; `table` : une diffusion pour tous les abonnés du canal de la table |
| `hidden` | colonnes que le trigger ne stocke **jamais** dans l'outbox (arguments du trigger, `TG_ARGV`) et que le payload ne porte jamais, en plus de celles sur lesquelles le rôle `authenticated` n'a pas de privilège `SELECT` ; relancer `realtime:sync` après l'avoir changée |
| `model` | classe Eloquent dont le `$hidden` s'ajoute à `hidden` |
| `can` | vérification Gate pour rejoindre `private-realtime.{table}` ; sans elle, privilège `SELECT` du rôle `authenticated` sur la table |

L'outbox n'est **jamais** accordée à `anon` / `authenticated` (refus par défaut du
package rls) : elle contient des lignes complètes (moins `hidden`). Le trigger est
`SECURITY DEFINER` pour écrire malgré tout quand l'écriture a lieu sous le rôle de
l'utilisateur (`/rest/v1` sous le middleware `rls`). `realtime_outbox` et
`realtime_subscriptions` ne peuvent pas être publiées (`InvalidArgumentException`) :
le trigger se déclencherait sur sa propre insertion, sans fin.

## Conception du filtrage RLS

Soketi ne sait pas qui a le droit de voir quoi ; la base, si. Deux modes :

1. **Visibilité par table** (`table`) : la politique `SELECT` est uniforme (`using (true)`
   pour `authenticated`, tables de référence). Rejoindre `private-realtime.{table}`
   est la seule vérification (`TableAccessAuthorizer` : compte vérifié non bloqué,
   `can` ou privilège `SELECT`), puis chaque changement part **une fois** sur ce canal.
2. **Visibilité par ligne** (`row`) : rejoindre `private-realtime.{table}` enregistre
   l'abonnement (utilisateur, table, socket) dans `realtime_subscriptions` — l'équivalent
   de `realtime.subscription` chez Supabase. Pour chaque changement, le consommateur
   recharge chaque abonné et vérifie que son compte est **encore actif** (vérifié, non
   bloqué : `AccountState::isActive`), `DELETE` compris, puis relit la ligne **sous le
   rôle `authenticated` et les claims de chaque abonné** (`Rls::asUser` →
   `select 1 from table where <clé primaire>`) et diffuse sur `private-realtime.user.{id}`,
   canal que seul cet utilisateur peut rejoindre. Une ligne invisible par la politique
   n'est donc jamais envoyée ; une erreur de privilège compte comme invisible (fermé par
   défaut). Les `DELETE`, dont la ligne n'existe plus, ne portent que la clé primaire et
   atteignent tous les abonnés actifs de la table, comme chez Supabase.

   En mode `row`, `old_record` ne porte **jamais** plus que la clé primaire, quelle que
   soit la `REPLICA IDENTITY` : l'ancienne ligne n'a été vérifiée contre la politique de
   personne (un `UPDATE` est vérifié sur sa nouvelle ligne, un `DELETE` ne peut pas l'être).
   L'envoyer livrerait au nouveau propriétaire d'une ligne transférée les données de
   l'ancien, ou la ligne supprimée entière à tous les abonnés.

   Limite connue : la visibilité est évaluée sur l'**état courant** de la ligne au moment
   du drain, pas sur la ligne capturée (même sémantique que le WAL de Supabase). Si une
   ligne est transférée à un autre propriétaire avant que son `INSERT` ou un `UPDATE`
   précédent ne soit drainé, cette entrée en attente, avec les données de l'ancien
   propriétaire, est livrée au propriétaire courant. La fenêtre est celle d'un lot ou
   d'un arrêt du listener ; gardez-le en marche (superviseur) et l'outbox courte.

Côté client, s'abonner à une table en mode `row` = rejoindre `private-realtime.{table}`
(enregistre l'abonnement) **et** `private-realtime.user.{id}` (reçoit les données) ;
le `RealtimeClient` Angular (`apps/web/src/app/core/realtime-client`) le fait en une seule
opération (`channel('x').on('postgres_changes', {table})`).

Le protocole Pusher ne signale pas la sortie d'un canal privé : un abonnement expire
après `subscriptions.ttl_minutes` (24 h) ; un client ré-autorise à chaque reconnexion.
Un abonnement périmé ne coûte qu'une vérification et une diffusion sur un canal que
personne n'écoute, jamais une fuite. Un compte bloqué ou redevenu non vérifié entre-temps
ne reçoit plus rien dès la diffusion suivante (état du compte relu à chaque diffusion) ;
le blocage purge en plus ses abonnements (`Realtime::forgetUser($id)`, appelé par
`App\Actions\Users\HandleBlockStatusChange` avec la révocation des jetons, quel que
soit le chemin qui bloque le compte). Limite du mode `table` : l'admission au canal est la seule
vérification, un socket déjà abonné y reste jusqu'à sa déconnexion (les tokens révoqués
au blocage empêchent toute ré-autorisation) ; réservez ce mode aux tables de référence.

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

`old_record` d'un `UPDATE`/`DELETE` : en visibilité `row`, la clé primaire seule, toujours ;
en visibilité `table`, la clé primaire, ou la ligne entière (moins `hidden`) si la table a
`alter table notes replica identity full`.

`commit_timestamp` garde le nom du payload Supabase (les clients et le futur
`RealtimeClient` lisent cette clé, renommer casserait le miroir) mais vaut
**l'instant de capture** : `clock_timestamp()` dans le trigger, pendant la transaction
de l'écriture, pas l'instant du commit. Une transaction longue est donc datée avant son
commit, et deux changements peuvent être ordonnés autrement par cet instant que par leur
commit ; l'ordre de livraison est celui des ids de l'outbox (ordre de réclamation).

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
  une passe ultérieure, jusqu'à `max_attempts`. Chaque diffusion s'exécute dans un
  savepoint : une erreur SQL (table publiée puis supprimée) est annulée jusqu'au
  savepoint, la transaction de réclamation reste valide et l'échec est enregistré au
  lieu d'être rejoué sans fin. Les lignes publiées sont purgées après
  `retention_minutes`, les abonnements après `ttl_minutes`.
- Un changement d'une table qui n'est plus déclarée est ignoré (et marqué publié).
- **Autres consommateurs** : le contrat `Contracts\ChangeConsumer` (`consume(OutboxEntry,
  Publication)`, `flush()`) reçoit chaque changement qui a passé le contrôle de publication,
  dans le savepoint de l'entrée et avant la diffusion, qu'il y ait des abonnés ou non ;
  `ChangeDispatcher::addConsumer()` l'enregistre (depuis un provider, via
  `afterResolving(ChangeDispatcher::class, …)`). Le package webhooks s'y branche ainsi ;
  un consommateur écrit des lignes et met des jobs en file `afterCommit()`, jamais de
  travail lent dans le drain.

## Connexions d'un compte bloqué (Pusher user authentication)

Le client s'authentifie aussi en tant qu'**utilisateur** auprès de Soketi
(`pusher.signin()`, https://pusher.com/docs/channels/using_channels/user-authentication/) :
`POST /api/broadcasting/user-auth` (`Broadcast::userRoutes`, mêmes gardes que
`/api/broadcasting/auth` : `auth:sanctum`, `user.is.blocked`, `otp.verified`, compte vérifié)
signe `{id}` pour le socket. Le blocage d'un compte (`App\Actions\Users\HandleBlockStatusChange`)
appelle alors `Realtime::terminateConnections($id)` → `ConnectionTerminator`
(`PusherConnectionTerminator` : `POST /apps/{app}/users/{id}/terminate_connections` par le client
Pusher du broadcaster `realtime.terminate.connection`, défaut `pusher`), sous try/catch journalisé :
un Soketi injoignable ne laisse pas le compte débloqué. `REALTIME_TERMINATE_CONNECTION=null`
(phpunit.xml) branche `NullConnectionTerminator`. Tests : `UserAuthenticationTest`,
`TerminateConnectionsTest` (client Pusher sur un `MockHandler` Guzzle via `client_options.handler`).

## Présence et broadcast entre clients

`presence-realtime.room.{room}` : l'autorisation est une règle, `RoomAuthorizer::join($user, $room)`
renvoie les informations de présence (`realtime.rooms.member`, défaut `id`, `first_name`, `last_name`)
ou `false`. Le défaut (`AuthenticatedRoomAuthorizer`) est **fermé** : il admet un compte vérifié
non bloqué dans les seules salles listées dans `realtime.rooms.open` (noms exacts ou motifs `*`,
ex. `['lobby', 'support-*']`) et, tant que cette liste est vide, dans aucune ; remplacez-le
(`realtime.rooms.authorizer`) pour limiter une salle aux membres d'une conversation. La même règle
s'applique au relais serveur. L'application peut aussi déclarer ses propres canaux dans
`routes/channels.php`.

Messages entre clients : événements client Pusher (`channel.trigger('client-typing', …)`, Soketi
les refuse sauf `SOKETI_DEFAULT_APP_ENABLE_CLIENT_MESSAGES=true`), ou relais serveur
`POST /realtime/v1/broadcast {room, event, payload, socket_id}` → `202`, diffusé sur le canal de
la salle sous le nom `event` avec `{payload, from}` et sans l'émetteur (`socket_id`), après la même
règle d'admission.

## Diffusion depuis la base et relecture

Repris de [Broadcast from the Database](https://supabase.com/docs/guides/realtime/broadcast#broadcast-from-the-database)
et de Broadcast Replay.

```sql
-- Dans une fonction de déclencheur (SECURITY DEFINER, voir « Droits ») :
perform realtime.send(jsonb_build_object('id', NEW.id, 'status', NEW.status), 'order.saved', 'orders.' || NEW.user_id, true);
-- ou la ligne entière, forme {schema, table, operation, record, old_record} :
perform realtime.broadcast_changes('orders.' || NEW.user_id, TG_OP, TG_OP, TG_TABLE_NAME, TG_TABLE_SCHEMA, NEW, OLD);
```

- `realtime.send(payload jsonb, event text, topic text, private boolean default true)` écrit une ligne dans
  `realtime_broadcasts` **dans la transaction de l'appelant** (rien n'est envoyé après un rollback) et réveille
  `realtime:listen`, qui la relaie une fois par le broadcaster de l'application (événement
  `Events\DatabaseBroadcast`), sous le nom d'événement donné. Le payload est un objet JSON (256 Ko au plus).
- Un sujet privé `orders.5` est le canal `private-orders.5` : c'est ce nom que rejoint le client
  (`channel('orders.5', { kind: 'private' })`) et c'est la règle déclarée dans `routes/channels.php`
  (`Broadcast::channel('orders.{id}', …)`) qui décide qui le rejoint, comme pour tout canal privé (jeton de
  sujets du serveur Phoenix, `/broadcasting/auth` en Pusher). Aucune autorisation parallèle n'est créée.
  `private = false` garde le nom tel quel (canal public, jamais relu).
- **Droits** : `EXECUTE` est retiré à `PUBLIC` et accordé aux seuls rôles de `realtime.broadcast.execute_roles`
  (défaut `service_role`, jamais `anon`). Les fonctions sont `SECURITY DEFINER`, `search_path = ''`. Un
  déclencheur exécuté par une écriture sous `authenticated` (`/rest/v1`) doit donc appeler `realtime.send`
  depuis une fonction `SECURITY DEFINER` ; une fonction ordinaire échoue (42501) et annule l'écriture. Ajouter
  `authenticated` à la liste laisserait tout compte connecté écrire sur n'importe quel sujet par le SQL qu'il
  peut exécuter. `realtime_broadcasts` n'est accordée ni à `anon` ni à `authenticated` et ne peut pas être publiée.
- **Qui l'emporte** : le serveur Supabase Realtime (Phoenix) installe des fonctions de même nom et de même
  signature, qui écrivent dans sa table `realtime.messages`. La migration les **remplace** : ici toute
  diffusion passe par l'application (règles des canaux, conservation pour la relecture). Si le serveur rejoue
  ses migrations après coup, `php artisan realtime:sync` réinstalle celles du package. Les fonctions du
  package portent un commentaire marqueur ; le `down()` ne supprime que celles-là.
- **Relecture** : `GET /realtime/v1/replay?topic=orders.5&since=<ms epoch ou date ISO>&limit=25` →
  `{data: {topic, messages: [{id, event, payload, relayed_at}], server_time}}` : les `limit` derniers messages
  (défaut 25, plafond `realtime.broadcast.replay.max_limit`, 100) **déjà relayés** depuis `since` sur CE canal
  privé, jamais ceux d'un autre sujet ni d'un canal public. Avant de répondre, la règle du canal est rejouée
  pour le compte (`Contracts\TopicAuthorizer`, défaut `ChannelTopicAuthorizer` : les callbacks de canal du
  broadcaster par défaut ; refus si aucun ne correspond, s'il renvoie faux, ou si le compte est bloqué / non
  vérifié) : 403, identique pour un canal refusé et un canal inconnu. La fenêtre ne remonte jamais au-delà de
  la conservation.
- **Conservation et purge** : `realtime.broadcast.retention_days` (`REALTIME_BROADCAST_RETENTION_DAYS`, 3 jours),
  `php artisan realtime:prune-broadcasts` (planifié chaque jour dans `routes/console.php` d'apps/api).
- Chaque message relayé porte son identifiant sous la clé réservée `__id` : le client JS
  (`packages/js`, option `replay: { since, limit }` d'un canal privé) la retire, l'expose dans `meta.id` et
  écarte ce qu'il a déjà reçu, en direct ou par relecture. Il relit à chaque (re)connexion du canal, depuis
  l'endroit où il s'était arrêté.
- Limites : livraison *au moins une fois* (comme l'outbox) ; un message relayé pendant qu'aucun listener ne
  tournait est relayé à son redémarrage ; seuls les messages envoyés par `realtime.send` sont relisibles
  (pas les événements diffusés par l'API, comme chez Supabase).

Tests : `apps/api/tests/Feature/Realtime/DatabaseBroadcastTest.php`, `packages/js/test/realtime.test.mjs`.

## Tests

`apps/api/tests/Feature/Realtime` (base dédiée) : capture dans la même transaction et
disparition au rollback, `old_record` selon `REPLICA IDENTITY`, événements opt-in, colonnes
`hidden` jamais stockées, tables du package refusées à la publication, outbox hors de portée
des rôles utilisateur, `realtime:sync` ; diffusion aux seuls abonnés autorisés (table
`realtime_notes` à politique propriétaire, table `users` membre/administrateur), `old_record`
limité à la clé en mode `row` malgré `REPLICA IDENTITY FULL` (DELETE, transfert de propriété),
compte bloqué ou non vérifié exclu à chaque diffusion, colonnes cachées, DELETE à tous,
idempotence, reprise après échec, entrée empoisonnée (table supprimée) laissée de côté,
table dépubliée ; autorisation des canaux via `/api/broadcasting/auth`, salles fermées par
défaut, relais de salle, purge des abonnements au blocage ; bout en bout avec une seconde
connexion qui committe pendant que le listener attend (réveil par `NOTIFY`), drain après
arrêt, timeout.
