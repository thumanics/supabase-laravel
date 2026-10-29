# RealtimeClient

Client Angular de la brique temps réel (`packages/realtime`, Soketi en protocole Pusher), sur le modèle de `supabase.channel()` de supabase-js, et **lié à la session de l'`AuthClient`**.

Sources Supabase reprises :

- `channel().on().subscribe()`, `removeChannel`, `removeAllChannels` : https://supabase.com/docs/reference/javascript/subscribe
- `postgres_changes` : https://supabase.com/docs/guides/realtime/postgres-changes
- `broadcast` (`send`, relais REST) : https://supabase.com/docs/guides/realtime/broadcast
- `presence` (`track`, `untrack`, `presenceState`) : https://supabase.com/docs/guides/realtime/presence
- Pusher user authentication (`signin`, `terminate_connections`) : https://pusher.com/docs/channels/using_channels/user-authentication/

## Ce qui diffère de supabase-js, volontairement

- `on()` renvoie un **Observable** ; s'y abonner rejoint le canal, se désabonner le quitte quand plus personne n'écoute. Pas de `subscribe((status) => ...)` : `channel.status$` donne `closed | waiting | subscribing | subscribed | channel_error`, et une souscription refusée (403 de `/api/broadcasting/auth`) fait **échouer** l'Observable avec une `RealtimeError` (`code: 'subscription_error'`).
- Un seul socket (`REALTIME_ECHO`, `realtime-echo.ts`), partagé avec le `WebsocketService` historique.

## Utilisation

```ts
const realtime = inject(RealtimeClient);

// Changements de la base (table publiée dans config/realtime.php)
realtime.channel('notes')
  .on<Note>('postgres_changes', { event: 'INSERT', table: 'notes' })   // event: '*' par défaut
  .pipe(takeUntilDestroyed())
  .subscribe(({ type, record, old_record }) => ...);

// Salle : présence + messages entre clients
const room = realtime.channel('support-42');                 // presence-realtime.room.support-42
room.on('presence', { event: 'sync' }).subscribe((state) => ...);   // { [id]: [{ id, first_name, ...état tracké }] }
room.on('presence', { event: 'join' }).subscribe(({ key, newPresences }) => ...);
room.on<{ text: string }>('broadcast', { event: 'chat' }).subscribe(({ payload, from }) => ...);
await room.send({ type: 'broadcast', event: 'chat', payload: { text: 'hi' } });   // POST /realtime/v1/broadcast
await room.track({ typing: true });  await room.untrack();
room.presenceState();

// Canal privé applicatif (événement diffusé par l'API)
realtime.channel('menus', { kind: 'private' }).on('broadcast', { event: 'menus.updated' });   // private-menus
realtime.channel('global-backup-status', { kind: 'private' }).on('broadcast', { event: '*' });

realtime.removeChannel(room);  realtime.removeAllChannels();
realtime.userId();             // signal : id de l'utilisateur dont les canaux sont ouverts
realtime.connectionState$;     // état pusher-js : connected, unavailable...
```

`send`, `track`, `untrack` renvoient `{ data, error }` (`RealtimeError` avec `code` machine et `details` par champ) et ne rejettent jamais pour une erreur HTTP.

## Comment c'est câblé

- **`postgres_changes` {table}** : rejoint `private-realtime.{table}` (enregistre l'abonnement côté serveur, `realtime_subscriptions`) **et** `private-realtime.user.{id}` (reçoit les lignes que les politiques RLS autorisent) en une opération, comme le demande `packages/realtime/README.md` (« Conception du filtrage RLS »). Le client n'a pas à connaître la visibilité de la table : en mode `row` le changement arrive sur le canal utilisateur, en mode `table` sur le canal de la table ; il est filtré sur `table`, `schema` et `type`. Le canal utilisateur est partagé entre tous les canaux (compte de références).
- **Salle** (`kind: 'room'`, défaut) : un seul canal Pusher `presence-realtime.room.{topic}` pour la présence et les messages. Les messages partent par le relais `POST /realtime/v1/broadcast` avec le `socket_id` (l'émetteur ne se reçoit pas, comme `self: false`). L'état `track()` n'existe pas dans le protocole Pusher (les infos d'un membre sont fixées à l'autorisation) : il voyage par le relais sous les événements `realtime.presence.track` / `realtime.presence.untrack`, est fusionné dans `presenceState()` par `from`, et renvoyé à chaque nouveau membre (`pusher:member_added`) pour qu'il le connaisse.
- **Canal applicatif** (`kind: 'private'`) : `private-{topic}`, charge brute de l'événement Laravel (`event: '*'` pour un événement sans `broadcastAs()`, dont le nom est la classe).

## Cycle de vie lié à la session

`RealtimeClient` écoute `AuthClient.onAuthStateChange` :

- `INITIAL_SESSION` / `SIGNED_IN` avec une session ouverte (second facteur satisfait, compte non bloqué) : `pusher.connect()`, **sign-in Pusher** (`/api/broadcasting/user-auth`, mêmes gardes que `/api/broadcasting/auth`), puis les canaux ayant des observateurs rejoignent.
- `SIGNED_OUT` (ou session fermée : OTP en attente, compte bloqué) : tous les canaux quittent, membres oubliés, socket déconnecté, `signin_requested` remis à zéro. Les observateurs restent abonnés (`status: 'waiting'`) et rejoignent au prochain `SIGNED_IN`, sous le nouvel id.
- Coupure réseau : pusher-js se reconnecte et ré-autorise chaque canal (ce qui ré-enregistre les abonnements par ligne) ; `connectionState$` l'expose.
- Blocage côté serveur : `HandleBlockStatusChange` appelle `Realtime::terminateConnections($id)` (API Pusher `terminate_connections`) ; le socket est coupé et ne peut plus se ré-authentifier.

## Ce qui a été migré, ce qui reste dans `WebsocketService`

Migré sur le `RealtimeClient` :

- `menus` (`MenuRealtimeService`) : `channel('menus', { kind: 'private' }).on('broadcast', { event: 'menus.updated' })`, filtre `exclude_user_id` sur `AuthClient.user()`.
- `global-backup-status` (`BackupComponent`) : `channel('global-backup-status', { kind: 'private' }).on('broadcast', { event: '*' })`.

Reste dans `WebsocketService` (même socket, canaux non `realtime.*`, à migrer quand leurs lecteurs passeront aux signaux) :

- `user.{id}` : notifications applicatives (`new.user.notification`), compteur de la cloche.
- `App.Models.User.{id}` : statut de blocage (`user.block.status.updated`) et progression des jobs (`user-jobs.status-updated`, persistance `localStorage`).
- `presence-online-users` : utilisateurs en ligne (`onlineUsers$`, `isUserOnline()`), règle dans `routes/channels.php` de l'application. Une migration vers `channel('online-users')` demanderait d'ouvrir une salle du package (`realtime.rooms.open`).
- Son démarrage est encore commandé par la recopie d'`AuthService` (`initListeners` / `disconnectListeners`) ; le `RealtimeClient` et lui écoutent le même `changes$`, l'ordre n'importe pas (pusher-js met en attente une souscription faite hors connexion).

Restes connus : pusher-js reste chargé par le `<script>` CDN d'`index.html` (`window.Pusher`), alors que `pusher-js` est une dépendance npm ; `ng test` reste cassé (`karma-coverage-istanbul-reporter` absent), les specs tournent avec une config Karma temporaire hors dépôt.
