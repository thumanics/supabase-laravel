# @supabase-laravel/client

Official JavaScript / TypeScript client of **supabase-laravel**, the counterpart of `@supabase/supabase-js`: same shapes (`{ data, error }`, `from().select().eq()`, `channel().on().subscribe()`, `storage.from()`), pointed at the Laravel API of this repository. Framework-agnostic, **zero runtime dependency** (native `fetch` and `WebSocket`), ESM + CJS + `.d.ts`.

Français : [README.fr.md](./README.fr.md)

| Service | Route | Entry point |
| --- | --- | --- |
| Auth | `/auth/v1` | `client.auth` (password, magic link, phone OTP, SSO, passkeys, MFA, devices, admin) |
| Data | `/rest/v1` | `client.from()`, `client.rpc()` (PostgREST dialect) |
| Storage | `/storage/v1` | `client.storage` (objects, buckets, signed URLs, TUS) |
| Realtime | Phoenix socket + `/realtime/v1` | `client.channel()` (`postgres_changes`, broadcast, presence) |
| GraphQL | `/graphql/v1` | `client.graphql()` |
| Payments | `/api/payments` | `client.payments` |
| Sync | `/sync/v1` | `client.sync` (thin pull / push) |

## Install

```bash
npm install @supabase-laravel/client      # once published
# from this monorepo
cd packages/js && npm install && npm run build     # or just: npm run build (uses apps/web's TypeScript)
```

Requires Node 20+ or a modern browser. Realtime needs a `WebSocket`: global in browsers and Node 22+, otherwise pass one (`ws` package).

## Quick start

Browser:

```ts
import { createClient } from '@supabase-laravel/client';
import type { Database } from './database.types';

const supabase = createClient<Database>('https://api.example.com');

await supabase.auth.signInWithPassword({ email, password });
const { data, error } = await supabase.from('notes').select('id,title').eq('done', false).order('id').range(0, 9);
```

Node (memory session, or your own `storage`):

```ts
import { createClient } from '@supabase-laravel/client';
import WebSocket from 'ws'; // only for Node < 22

const supabase = createClient('https://api.example.com', {
  realtime: { WebSocket },
  auth: { storage: myFileStorage }, // { getItem, setItem, removeItem }, default: memory
});
```

`createClient(url, apiKeyOrOptions?, options?)`. The `apikey` header is sent when a key is given (optional on this platform). Options: `fetch`, `headers`, `auth` (`storage`, `storageKey`, `autoRefreshToken`, `persistSession`, `refreshMargin`), `realtime` (`WebSocket`, `heartbeatIntervalMs`, `timeout`, `reconnectAfterMs`, `channelNames`), `paths` (change any prefix).

Every method resolves to `{ data, error }` and never rejects for an HTTP failure. `error` is a typed `ApiError` (`AuthError`, `RestError`, `StorageError`, `RealtimeError`, `GraphQLRequestError`, `PaymentError`, `SyncError`) with `status` (0 = network), `code`, `message`, `hint`, `details`.

## Auth

```ts
await supabase.auth.signInWithPassword({ email, password });
await supabase.auth.signUp({ email, password, options: { emailRedirectTo } }); // session: null until confirmed
await supabase.auth.signInAnonymously();                            // once an administrator allowed it
await supabase.auth.resetPasswordForEmail(email, { redirectTo });
await supabase.auth.signInWithOtp({ email });                       // magic link
await supabase.auth.signInWithOtp({ phone: '+33600000000' });       // SMS code
await supabase.auth.verifyOtp({ type: 'sms', phone, token });
await supabase.auth.verifyOtp({ type: 'magiclink', email, token });
await supabase.auth.verifyOtp({ type: 'invite', email, token, password }); // accept an invitation
await supabase.auth.signInWithSSO({ domain: 'corp.test', redirectTo }); // navigates in a browser
await supabase.auth.exchangeSsoCode(code);                          // on the redirect page
await supabase.auth.passkeys.signIn({ email });                     // WebAuthn (browser)
await supabase.auth.passkeys.register({ friendlyName: 'Laptop' });  // needs reauthenticate() first
await supabase.auth.updateUser({ data: { plan: 'pro' } });          // USER_UPDATED; email/password/phone need reauthenticate() first
await supabase.auth.getUserIdentities();                            // { identities }

const { data } = await supabase.auth.getSession();
const sub = supabase.auth.onAuthStateChange((event, session) => { /* INITIAL_SESSION, SIGNED_IN, TOKEN_REFRESHED, USER_UPDATED, SIGNED_OUT, MFA_CHALLENGE_VERIFIED */ });
sub.data.subscription.unsubscribe();
await supabase.auth.signOut({ scope: 'global' }); // local | global | others
```

PKCE: `createClient(url, { auth: { flowType: 'pkce' } })` sends a S256 `code_challenge` with `signUp`, `signInWithOtp({ email })`, `resetPasswordForEmail` and `signInWithOAuth` (now asynchronous, as in supabase-js) and keeps the verifier in `storage`. The link of the e-mail lands on the redirect URL with `?code=`: `await supabase.auth.exchangeCodeForSession(code)` opens the session (`PASSWORD_RECOVERY` for a recovery, then set the password).

The session (access JWT + rotating refresh token) lives in `localStorage` in browsers and in memory elsewhere. It is refreshed `refreshMargin` seconds (default 60) before it expires, by a timer and lazily by `getSession()`; concurrent refreshes share one request. A rejected refresh token ends the session (`SIGNED_OUT`); an unreachable server keeps it and retries.

MFA:

```ts
const { data: factor } = await supabase.auth.mfa.enroll({ factorType: 'totp' }); // factor.totp.uri -> QR code
await supabase.auth.mfa.challengeAndVerify({ factorId: factor.id, code });        // session becomes aal2
const { data: levels } = await supabase.auth.mfa.getAuthenticatorAssuranceLevel(); // { currentLevel, nextLevel }
```

Sensitive actions answer `reauthentication_required`: call `auth.reauthenticate({ password })` then retry. Administrators: `auth.admin.inviteUserByEmail`, `banUser`, `unbanUser`, `listUserSessions`, `signOutUser`, `resetUserFactors`.

## Queries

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
await supabase.from('notes').update({ done: true }).eq('id', 1);   // a filter is required
await supabase.from('notes').delete().eq('id', 1);                  // a filter is required
await supabase.rpc('match_documents', { query_text: 'cake', match_count: 5 }).select('id,similarity');
```

Filters: `eq neq gt gte lt lte like ilike in is not or and match filter`; modifiers: `order limit range single maybeSingle select abortSignal throwOnError`. The builder is a thenable: `await` sends it.

## Storage

```ts
const files = supabase.storage.from('docs');
await files.upload('a/b.txt', file, { upsert: true });
await files.uploadResumable('videos/big.mp4', file, { chunkSize: 6 * 1024 * 1024, onProgress, onUploadUrl }); // TUS
const { data: blob } = await files.download('a/b.txt');
await files.list('a', { limit: 50, sortBy: { column: 'name', order: 'asc' } });
await files.move('a/b.txt', 'c/b.txt');  await files.copy(...);  await files.remove(['c/b.txt']);
await files.createSignedUrl('a/b.txt', 3600);
files.getPublicUrl('logo.png', { transform: { width: 200 } });
await supabase.storage.createBucket('docs', { public: false });
```

`uploadResumable` creates the upload (`POST /upload/resumable`), then one `PATCH` per chunk; keep the URL from `onUploadUrl` and pass it as `uploadUrl` to resume after a failure (the client asks the server for the offset, and starts over if the upload expired). An `AbortSignal` stops it and terminates it on the server.

## Realtime

```ts
const room = supabase.channel('support-42')                         // room: presence + messages
  .on('presence', { event: 'sync' }, () => console.log(room.presenceState()))
  .on('broadcast', { event: 'chat' }, ({ payload, from }) => ...)
  .subscribe((status) => ...);                                        // SUBSCRIBED | CHANNEL_ERROR | TIMED_OUT | CLOSED
await room.track({ typing: true });
await room.send({ type: 'broadcast', event: 'chat', payload: { text: 'hi' } }); // REST relay

supabase.channel('notes', { kind: 'private' })                       // events broadcast by the API
  .on('postgres_changes', { event: 'INSERT', table: 'notes' }, ({ record }) => ...)
  .on('broadcast', { event: 'menus.updated' }, ...)
  .subscribe();
await supabase.removeChannel(room);

supabase.channel('orders.7', { kind: 'private', replay: { since: lastSeenAt, limit: 50 } })   // Broadcast Replay
  .on('broadcast', { event: 'order.saved' }, ({ payload, meta }) => ...)   // meta = { id, replayed, relayedAt? }
  .subscribe();
```

`replay` (private channels only): at each join and rejoin, the messages sent from the database (`realtime.send`) that were relayed since `since` (epoch ms, ISO date or `Date`) are fetched from `GET /realtime/v1/replay` and delivered oldest first (a live message may arrive while the request is in flight) with `meta.replayed = true`; a message already received (live or replayed) is dropped by its id. The server checks the rule of the channel again and caps `limit`.

How it works: one Phoenix socket (heartbeat 25 s, reconnection with 1 / 2 / 5 / 10 s backoff, channels rejoin by themselves). The API grants a short-lived token and the list of private topics the account may join (`POST /api/broadcasting/phoenix`); it is renewed before it ends and before every reconnection. `postgres_changes` joins `private-realtime.{table}` and `private-realtime.user.{id}` (rows allowed by RLS). Channels wait (`status: 'waiting'`) while nobody is signed in, and join again at the next sign-in.

## GraphQL, payments, sync

```ts
const { data, errors, error } = await supabase.graphql('query { notes { id title } }');
const { data: created } = await supabase.payments.create({ provider: 'mtn_momo', amount: 5000, currency: 'XAF', phone }, { idempotencyKey: 'order-42-attempt-1' });
await supabase.payments.refresh(created.payment.id);  await supabase.payments.waitForCompletion(created.payment.id);
await supabase.sync.pull(['notes'], { cursor });      await supabase.sync.push(mutations, user);
```

## Generating types

```bash
cd apps/api && php artisan rest:openapi --types=../../my-app/src/database.types.ts
```

`createClient<Database>(url)` then types `from('notes')` rows, inserts and updates (`typetests/check.ts` shows what is checked). Without it, `from<Row>('table')` takes an explicit row type.

## Differences with supabase-js

- **`updateUser({ email, password, phone, data })`**: a new address only replaces the current one once the link mailed to it is followed; no `emailRedirectTo` (the server's link page is configured). Accounts are also created by invitation (`auth.admin.inviteUserByEmail`, then `verifyOtp({ type: 'invite' })`) or by the application.
- **Bearer sessions.** The Angular app uses the HttpOnly cookie session; this library uses tokens (`/auth/v1/token`), like a mobile client. Without a session no `Authorization` header is sent (the anon key is never sent as a Bearer).
- **Data API subset.** Filters, `order`, `limit`, embedded relations in `select`, `count`, upserts: yes. Filters on embedded resources, `!inner`, aggregates, full-text and array/range operators: no (`PGRST100`). `rpc()` serves the virtual `match_{table}` similarity functions only.
- **Realtime** talks through the platform: `kind: 'room' | 'private'` channels, messages between clients go through the REST relay (clients cannot publish on the socket), presence is native.
- No cross-tab session sync, no `detectSessionInUrl`, no offline queue (the Angular app has one in `core/offline`).
- Extras: `payments`, `sync`, `graphql()` return `{ data, errors, error }`, `auth.admin`.

## Build and tests

```bash
npm run build       # ESM (dist/esm) + CJS (dist/cjs) + types (dist/types) with tsc
npm run typecheck   # includes the Database typing checks
npm test            # build + typecheck + node:test (mock fetch / fake WebSocket, no network)
```

TypeScript is taken from `packages/js/node_modules` or, in this monorepo, from `apps/web/node_modules`; nothing is added to `apps/web`.

## Migrating `apps/web` later

The app is not refactored. A migration would replace, service by service: `core/data-client` by `client.from()` (same builder API; the RxJS wrapper becomes `from(promise)`), `core/storage-client` by `client.storage`, `core/realtime-client` by `client.channel()` (keeping `WebsocketService` for the legacy channels), and `core/auth-client` last, because the app relies on the cookie session and the offline layer (`core/offline`) wraps the data client: plug it in with the `fetch` option (a custom `fetch` can serve the offline cache and queue the writes).
