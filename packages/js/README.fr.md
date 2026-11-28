# @supabase-laravel/client

Bibliothèque cliente officielle JavaScript / TypeScript de **supabase-laravel**, équivalent de `@supabase/supabase-js` : mêmes formes (`{ data, error }`, `from().select().eq()`, `channel().on().subscribe()`, `storage.from()`), branchées sur l'API Laravel de ce dépôt. Indépendante de tout framework, **sans dépendance à l'exécution** (`fetch` et `WebSocket` natifs), ESM + CJS + `.d.ts`.

English: [README.md](./README.md)

| Service | Route | Point d'entrée |
| --- | --- | --- |
| Auth | `/auth/v1` | `client.auth` (mot de passe, lien magique, OTP SMS, SSO, passkeys, MFA, appareils, admin) |
| Données | `/rest/v1` | `client.from()`, `client.rpc()` (dialecte PostgREST) |
| Stockage | `/storage/v1` | `client.storage` (objets, buckets, URL signées, TUS) |
| Temps réel | socket Phoenix + `/realtime/v1` | `client.channel()` (`postgres_changes`, broadcast, présence) |
| GraphQL | `/graphql/v1` | `client.graphql()` |
| Paiements | `/api/payments` | `client.payments` |
| Synchronisation | `/sync/v1` | `client.sync` (pull / push minces) |

## Installation

```bash
npm install @supabase-laravel/client      # une fois publiée
# depuis le monorepo
cd packages/js && npm install && npm run build     # ou seulement : npm run build (utilise le TypeScript de apps/web)
```

Node 20+ ou navigateur récent. Le temps réel demande un `WebSocket` : global dans les navigateurs et Node 22+, sinon à fournir (paquet `ws`).

## Démarrage rapide

Navigateur :

```ts
import { createClient } from '@supabase-laravel/client';
import type { Database } from './database.types';

const supabase = createClient<Database>('https://api.example.com');

await supabase.auth.signInWithPassword({ email, password });
const { data, error } = await supabase.from('notes').select('id,title').eq('done', false).order('id').range(0, 9);
```

Node (session en mémoire, ou votre propre `storage`) :

```ts
import { createClient } from '@supabase-laravel/client';
import WebSocket from 'ws'; // seulement pour Node < 22

const supabase = createClient('https://api.example.com', {
  realtime: { WebSocket },
  auth: { storage: monStockageFichier }, // { getItem, setItem, removeItem }, défaut : mémoire
});
```

`createClient(url, cleOuOptions?, options?)`. L'en-tête `apikey` est envoyé si une clé est donnée (facultative sur cette plateforme). Options : `fetch`, `headers`, `auth` (`storage`, `storageKey`, `autoRefreshToken`, `persistSession`, `refreshMargin`), `realtime` (`WebSocket`, `heartbeatIntervalMs`, `timeout`, `reconnectAfterMs`, `channelNames`), `paths` (changer un préfixe).

Chaque méthode résout en `{ data, error }` et ne rejette jamais pour une erreur HTTP. `error` est un `ApiError` typé (`AuthError`, `RestError`, `StorageError`, `RealtimeError`, `GraphQLRequestError`, `PaymentError`, `SyncError`) avec `status` (0 = réseau), `code`, `message`, `hint`, `details`.

## Authentification

```ts
await supabase.auth.signInWithPassword({ email, password });
await supabase.auth.signUp({ email, password, options: { emailRedirectTo } }); // session: null avant confirmation
await supabase.auth.signInAnonymously();                            // une fois autorisé par un administrateur
await supabase.auth.resetPasswordForEmail(email, { redirectTo });
await supabase.auth.signInWithOtp({ email });                       // lien magique
await supabase.auth.signInWithOtp({ phone: '+33600000000' });       // code SMS
await supabase.auth.verifyOtp({ type: 'sms', phone, token });
await supabase.auth.verifyOtp({ type: 'magiclink', email, token });
await supabase.auth.verifyOtp({ type: 'invite', email, token, password }); // accepter une invitation
await supabase.auth.signInWithSSO({ domain: 'corp.test', redirectTo }); // redirige le navigateur
await supabase.auth.exchangeSsoCode(code);                          // sur la page de retour
await supabase.auth.passkeys.signIn({ email });                     // WebAuthn (navigateur)
await supabase.auth.passkeys.register({ friendlyName: 'Portable' });  // reauthenticate() d'abord
await supabase.auth.updateUser({ data: { plan: 'pro' } });            // USER_UPDATED ; email/password/phone : reauthenticate() d'abord
await supabase.auth.getUserIdentities();                              // { identities }

const { data } = await supabase.auth.getSession();
const sub = supabase.auth.onAuthStateChange((event, session) => { /* INITIAL_SESSION, SIGNED_IN, TOKEN_REFRESHED, USER_UPDATED, SIGNED_OUT, MFA_CHALLENGE_VERIFIED */ });
sub.data.subscription.unsubscribe();
await supabase.auth.signOut({ scope: 'global' }); // local | global | others
```

PKCE : `createClient(url, { auth: { flowType: 'pkce' } })` envoie un `code_challenge` S256 avec `signUp`, `signInWithOtp({ email })`, `resetPasswordForEmail` et `signInWithOAuth` (désormais asynchrone, comme dans supabase-js) et garde le vérificateur dans `storage`. Le lien de l'e-mail revient sur l'URL de redirection avec `?code=` : `await supabase.auth.exchangeCodeForSession(code)` ouvre la session (`PASSWORD_RECOVERY` pour une récupération, puis choisir le mot de passe).

La session (JWT d'accès + refresh token rotatif) vit dans `localStorage` côté navigateur, en mémoire ailleurs. Elle est renouvelée `refreshMargin` secondes (60 par défaut) avant l'expiration, par un minuteur et à la demande par `getSession()` ; les renouvellements simultanés partagent une seule requête. Un refresh token refusé met fin à la session (`SIGNED_OUT`) ; un serveur injoignable la conserve et réessaie.

MFA :

```ts
const { data: factor } = await supabase.auth.mfa.enroll({ factorType: 'totp' }); // factor.totp.uri -> QR code
await supabase.auth.mfa.challengeAndVerify({ factorId: factor.id, code });        // la session passe en aal2
const { data: levels } = await supabase.auth.mfa.getAuthenticatorAssuranceLevel(); // { currentLevel, nextLevel }
```

Les actions sensibles répondent `reauthentication_required` : appelez `auth.reauthenticate({ password })` puis recommencez. Administrateurs : `auth.admin.inviteUserByEmail`, `banUser`, `unbanUser`, `listUserSessions`, `signOutUser`, `resetUserFactors`.

## Requêtes

```ts
const { data, count } = await supabase
  .from('users')
  .select('id, first_name, roles(name)', { count: 'exact' })
  .ilike('first_name', 'a%')
  .in('status', ['active', 'invited'])
  .or('is_blocked.is.null,is_blocked.eq.false')
  .order('last_name', { ascending: false, nullsFirst: false })
  .range(0, 9);

await supabase.from('notes').insert({ title: 'x' }).select().single();
await supabase.from('notes').upsert({ id: 1, title: 'y' }, { onConflict: 'id' });
await supabase.from('notes').update({ done: true }).eq('id', 1);   // un filtre est obligatoire
await supabase.from('notes').delete().eq('id', 1);                  // un filtre est obligatoire
await supabase.rpc('match_documents', { query_text: 'gâteau', match_count: 5 }).select('id,similarity');
```

Filtres : `eq neq gt gte lt lte like ilike in is not or and match filter` ; modificateurs : `order limit range single maybeSingle select abortSignal throwOnError`. Le constructeur est un « thenable » : `await` envoie la requête.

## Stockage

```ts
const files = supabase.storage.from('docs');
await files.upload('a/b.txt', file, { upsert: true });
await files.uploadResumable('videos/gros.mp4', file, { chunkSize: 6 * 1024 * 1024, onProgress, onUploadUrl }); // TUS
const { data: blob } = await files.download('a/b.txt');
await files.list('a', { limit: 50, sortBy: { column: 'name', order: 'asc' } });
await files.move('a/b.txt', 'c/b.txt');  await files.copy(...);  await files.remove(['c/b.txt']);
await files.createSignedUrl('a/b.txt', 3600);
files.getPublicUrl('logo.png', { transform: { width: 200 } });
await supabase.storage.createBucket('docs', { public: false });
```

`uploadResumable` crée l'envoi (`POST /upload/resumable`) puis un `PATCH` par morceau ; conservez l'URL reçue par `onUploadUrl` et repassez-la en `uploadUrl` pour reprendre après un échec (le client demande le décalage au serveur, et repart de zéro si l'envoi a expiré). Un `AbortSignal` l'arrête et le termine côté serveur.

## Temps réel

```ts
const room = supabase.channel('support-42')                         // salle : présence + messages
  .on('presence', { event: 'sync' }, () => console.log(room.presenceState()))
  .on('broadcast', { event: 'chat' }, ({ payload, from }) => ...)
  .subscribe((status) => ...);                                        // SUBSCRIBED | CHANNEL_ERROR | TIMED_OUT | CLOSED
await room.track({ typing: true });
await room.send({ type: 'broadcast', event: 'chat', payload: { text: 'salut' } }); // relais REST

supabase.channel('notes', { kind: 'private' })                       // événements diffusés par l'API
  .on('postgres_changes', { event: 'INSERT', table: 'notes' }, ({ record }) => ...)
  .on('broadcast', { event: 'menus.updated' }, ...)
  .subscribe();
await supabase.removeChannel(room);

supabase.channel('orders.7', { kind: 'private', replay: { since: dernierePassage, limit: 50 } })   // relecture
  .on('broadcast', { event: 'order.saved' }, ({ payload, meta }) => ...)   // meta = { id, replayed, relayedAt? }
  .subscribe();
```

`replay` (canaux privés seulement) : à chaque connexion et reconnexion du canal, les messages envoyés depuis la base (`realtime.send`) et relayés depuis `since` (ms epoch, date ISO ou `Date`) sont demandés à `GET /realtime/v1/replay` et livrés du plus ancien au plus récent (un message en direct peut arriver pendant la demande), avec `meta.replayed = true` ; un message déjà reçu (en direct ou relu) est écarté par son identifiant. Le serveur revérifie la règle du canal et plafonne `limit`.

Fonctionnement : un seul socket Phoenix (battement de cœur 25 s, reconnexion avec attente de 1 / 2 / 5 / 10 s, les canaux se rejoignent seuls). L'API accorde un jeton de courte durée et la liste des canaux privés que le compte peut rejoindre (`POST /api/broadcasting/phoenix`) ; il est renouvelé avant son terme et avant chaque reconnexion. `postgres_changes` rejoint `private-realtime.{table}` et `private-realtime.user.{id}` (lignes permises par la RLS). Les canaux attendent (`status: 'waiting'`) tant que personne n'est connecté et rejoignent à la connexion suivante.

## GraphQL, paiements, synchronisation

```ts
const { data, errors, error } = await supabase.graphql('query { notes { id title } }');
const { data: created } = await supabase.payments.create({ provider: 'mtn_momo', amount: 5000, currency: 'XAF', phone }, { idempotencyKey: 'commande-42-essai-1' });
await supabase.payments.refresh(created.payment.id);  await supabase.payments.waitForCompletion(created.payment.id);
await supabase.sync.pull(['notes'], { cursor });      await supabase.sync.push(mutations, user);
```

## Générer les types

```bash
cd apps/api && php artisan rest:openapi --types=../../mon-app/src/database.types.ts
```

`createClient<Database>(url)` type alors les lignes, insertions et mises à jour de `from('notes')` (`typetests/check.ts` montre ce qui est vérifié). Sans cela, `from<Ligne>('table')` prend un type de ligne explicite.

## Différences avec supabase-js

- **`updateUser({ email, password, phone, data })`** : une nouvelle adresse ne remplace l'actuelle qu'une fois suivi le lien qui lui est envoyé ; pas d'`emailRedirectTo` (la page du lien est configurée côté serveur). Les comptes se créent aussi par invitation (`auth.admin.inviteUserByEmail`, puis `verifyOtp({ type: 'invite' })`) ou par l'application.
- **Sessions par jeton.** L'app Angular utilise le cookie de session HttpOnly ; cette bibliothèque utilise des jetons (`/auth/v1/token`), comme un client mobile. Sans session, aucun en-tête `Authorization` n'est envoyé (la clé anonyme n'est jamais envoyée en Bearer).
- **Sous-ensemble de l'API de données.** Filtres, `order`, `limit`, relations embarquées dans `select`, `count`, upserts : oui. Filtres sur ressource embarquée, `!inner`, agrégats, plein texte et opérateurs tableaux/intervalles : non (`PGRST100`). `rpc()` ne sert que les fonctions virtuelles de similarité `match_{table}`.
- **Temps réel** à la façon de la plateforme : canaux `kind: 'room' | 'private'`, messages entre clients par le relais REST (un client ne publie pas sur le socket), présence native.
- Pas de synchronisation de session entre onglets, pas de `detectSessionInUrl`, pas de file hors ligne (l'app Angular a la sienne dans `core/offline`).
- En plus : `payments`, `sync`, `graphql()` renvoie `{ data, errors, error }`, `auth.admin`.

## Construire et tester

```bash
npm run build       # ESM (dist/esm) + CJS (dist/cjs) + types (dist/types) avec tsc
npm run typecheck   # inclut les vérifications du typage de Database
npm test            # build + typecheck + node:test (fetch simulé / faux WebSocket, sans réseau)
```

TypeScript vient de `packages/js/node_modules` ou, dans ce monorepo, de `apps/web/node_modules` ; rien n'est ajouté à `apps/web`.

## Migrer `apps/web` plus tard

L'application n'est pas refactorée. Une migration remplacerait, service par service : `core/data-client` par `client.from()` (même API de constructeur ; l'enrobage RxJS devient `from(promise)`), `core/storage-client` par `client.storage`, `core/realtime-client` par `client.channel()` (en gardant `WebsocketService` pour les canaux historiques), et `core/auth-client` en dernier, car l'app repose sur le cookie de session et la couche hors ligne (`core/offline`) enveloppe le client de données : on la branche via l'option `fetch` (un `fetch` personnalisé peut servir le cache hors ligne et mettre les écritures en file).
