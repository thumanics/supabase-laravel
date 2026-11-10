# supabase-laravel/webhooks

Webhooks de base de données « à la Supabase » pour Laravel sur PostgreSQL :
chaque changement validé (INSERT, UPDATE, DELETE) d'une table **publiée** devient
un `POST` HTTP signé HMAC-SHA256 vers l'URL d'un webhook, avec tentatives à
backoff, historique des livraisons et rejeu manuel.

Source Supabase reprise :
[Database Webhooks](https://supabase.com/docs/guides/database/webhooks)
(un webhook = table + événements + URL ; payload `type`, `table`, `schema`,
`record`, `old_record`). Supabase déclenche ses hooks par un trigger et
`pg_net` ; ici le trigger de capture est celui du package realtime et la
livraison est un job Laravel. La signature est notre ajout (Supabase n'envoie
que des en-têtes fixes) ; elle reprend le schéma documenté par Stripe
(`t=<timestamp>,v1=<hmac>`, timestamp signé avec le corps).

## Ce que fournit le package

| Élément | Détail |
| --- | --- |
| Migration `create_webhooks_tables` | `webhooks` (nom, table, événements, URL, secret chiffré au repos, en-têtes, timeout, activé) et `webhook_deliveries` (une ligne par tentative : statut, code HTTP, corps tronqué, erreur, durée, planification) |
| Migration `add_rls_policies_to_webhook_tables` | RLS selon le patron `add_rls_policies_*` du package rls : rôles de `webhooks.admin_roles` (`auth.has_role()`) seulement, `service_role` tout, `anon` rien |
| `ChangeWebhookConsumer` | second consommateur de l'outbox realtime (`ChangeConsumer`, branché sur `ChangeDispatcher::addConsumer()`) : crée la livraison et met le job en file **après commit** de la transaction de réclamation |
| `DeliverWebhook` (job, file `webhooks.delivery.queue`) et `WebhookDeliverer` | une tentative : signature, `POST`, enregistrement du résultat, tentative suivante (nouvelle ligne + job retardé) après `backoff[n-1]` jusqu'à `max_attempts` |
| `Signature::sign()` / `Signature::verify()` | `X-Webhook-Signature: t=<unix>,v1=<hex HMAC-SHA256(secret, "t.corps")>` ; vérification à temps constant avec tolérance (300 s) |
| `UrlPolicy` et règle `WebhookUrl` | anti-SSRF : https obligatoire hors local, pas d'identifiants dans l'URL, pas d'adresse loopback / privée / link-local (métadonnées cloud) / CGNAT / multicast, pas de littéral numérique non canonique (`127.1`, `0x7f.0.0.1`, `0177.0.0.1` : curl les connecte à 127.0.0.1), pas de `localhost`, `*.local`, `*.internal`, nom sans point ; résolution DNS optionnelle (hôte sans réponse : refusé) ; redirections jamais suivies ; vérifié à l'enregistrement **et** avant chaque envoi |
| `/api/webhooks` (CRUD admin) | voir plus bas ; Gate `manage-webhooks` (rôles `admin_roles`) |
| `php artisan webhooks:prune [--days=]` | purge des livraisons terminées plus vieilles que `retention_days` (planifiée à 03:00 dans `routes/console.php`) |
| `php artisan webhooks:sweep [--minutes=]` | remet en file les livraisons `pending` dont le job a été perdu (worker tué, entrée de file perdue : `DeliverWebhook` ne fait qu'une tentative), `scheduled_at` plus vieux que `delivery.stale_after` minutes (15) ; planifiée toutes les dix minutes par le package |

## Installation (monorepo)

Entrée PSR-4 `SupabaseLaravel\Webhooks\` → `../../packages/webhooks/src/` dans
`apps/api/composer.json`, `WebhooksServiceProvider` dans `bootstrap/providers.php`,
config publiée dans `apps/api/config/webhooks.php`. Le package realtime doit être
actif : la capture des changements est la sienne
(`config/realtime.php` `publications`), un webhook ne peut viser qu'une table
publiée et que des événements que sa publication capture.

```bash
php artisan migrate            # webhooks, webhook_deliveries, RLS
php artisan realtime:listen    # ou realtime:listen --drain (cron) : c'est lui qui alimente les webhooks
php artisan queue:work --queue=webhooks   # livraisons HTTP (jobs retardés pour les tentatives)
```

Variables : `WEBHOOKS_ENABLED`, `WEBHOOKS_REQUIRE_HTTPS`, `WEBHOOKS_ALLOW_PRIVATE_URLS`,
`WEBHOOKS_RESOLVE_DNS`, `WEBHOOKS_QUEUE`, `WEBHOOKS_QUEUE_CONNECTION`, `WEBHOOKS_TIMEOUT`,
`WEBHOOKS_MAX_ATTEMPTS`, `WEBHOOKS_RETENTION_DAYS`. Les clés sont commentées dans
`config/webhooks.php`.

## Flux

1. Une écriture validée sur une table publiée remplit `realtime_outbox` (trigger du package realtime, dans la transaction de l'écriture : un rollback ne laisse rien).
2. `realtime:listen` réclame l'entrée ; `ChangeDispatcher` vérifie la publication puis appelle chaque `ChangeConsumer` : `ChangeWebhookConsumer` charge les webhooks actifs de la table (cache par passe de drain), ignore ceux qui n'écoutent pas l'événement, insère une livraison `pending` par webhook et met `DeliverWebhook` en file `afterCommit()`.
3. Le job signe le corps (octets exacts envoyés, `JSON_UNESCAPED_SLASHES|UNICODE`), envoie le `POST` sans suivre les redirections, enregistre code, corps (2000 octets), durée, erreur.
4. 2xx = `succeeded`. Sinon `failed` et, s'il reste des tentatives et que ce n'est pas un rejeu manuel, nouvelle ligne `pending` (même `event_id`, `attempt + 1`, `scheduled_at` = maintenant + backoff) et job retardé.

Un webhook désactivé ou une URL devenue interdite (changement DNS, politique durcie) : livraison `failed` sans requête ni nouvelle tentative.

## Payload et en-têtes

```json
{"type": "INSERT", "table": "realtime_notes", "schema": "public",
 "record": {"id": 1, "user_id": 7, "title": "Hello"},
 "old_record": null}
```

`old_record` est la clé primaire de l'ancienne ligne (la ligne entière avec
`REPLICA IDENTITY FULL`), comme Supabase. Les colonnes `hidden` de la
publication n'atteignent jamais l'outbox, donc jamais un webhook. Le reste de la
ligne est envoyé tel quel : un webhook est une intégration serveur à serveur
configurée par un administrateur, pas un abonné filtré par la RLS.

En-têtes : `Content-Type: application/json`, `User-Agent`, `X-Webhook-Id`
(identifiant du changement, commun aux tentatives), `X-Webhook-Attempt`,
`X-Webhook-Event`, `X-Webhook-Table`, `X-Webhook-Signature`, plus les en-têtes
personnalisés du webhook (jamais ceux-là, refusés à la validation).

Vérification côté récepteur (PHP) :

```php
[$t, $v1] = [/* t= et v1= de l'en-tête */];
$expected = hash_hmac('sha256', $t.'.'.$rawBody, $secret);
$ok = hash_equals($expected, $v1) && abs(time() - (int) $t) <= 300;
```

`Signature::verify($secret, $rawBody, $header)` fait exactement cela.

## API d'administration

Préfixe `webhooks.routes.prefix` (`api/webhooks`), middleware `webhooks.routes.middleware`
+ `can:manage-webhooks`. Format d'erreur : celui de l'application (422 avec `errors` par champ).

| Route | Rôle |
| --- | --- |
| `GET /api/webhooks` | liste (sans secret) |
| `POST /api/webhooks` | `{name, table, events[], url, secret?, enabled?, headers?, timeout_seconds?}` → 201, **le secret n'est montré que dans cette réponse** (généré : 32 octets hex) |
| `GET /api/webhooks/{id}` | détail (sans secret) |
| `PUT /api/webhooks/{id}` | champs partiels ; `secret` donné = rotation, renvoyé une fois ; `headers: null` efface |
| `DELETE /api/webhooks/{id}` | 204, historique supprimé en cascade |
| `GET /api/webhooks/{id}/deliveries?status=&from=&to=&per_page=` | historique paginé, du plus récent au plus ancien (sans payload ni corps de réponse) |
| `GET /api/webhooks/{id}/deliveries/{delivery}` | une tentative avec payload et corps de réponse |
| `POST /api/webhooks/{id}/deliveries/{delivery}/replay` | rejeu manuel immédiat (même payload, `manual: true`, jamais retenté automatiquement) → 202 |
| `GET /api/webhooks/tables` | tables publiées (config/realtime.php) et événements que chacune capture, pour le formulaire du studio |
| `POST /api/webhooks/{id}/test` | envoi de test immédiat (enveloppe réelle, `test: true`, `manual: true`, jamais retenté ; refusé « The webhook is disabled. » si le webhook est désactivé ; limité à 10 par minute, 429 au-delà) → 202 |

Validation (`WebhookRequest`) : table dans `realtime.publications`, événements
⊆ ceux capturés par la publication, URL selon `UrlPolicy`, en-têtes
`[A-Za-z0-9-]` sans CR/LF et hors en-têtes réservés, timeout 1 à 60 s.

## Tests

`apps/api/tests/Feature/Webhooks` : livraison d'un INSERT avec payload façon
Supabase et signature vérifiable (corps altéré, autre secret, signature
périmée refusés) ; `old_record` sur UPDATE/DELETE ; événement non écouté, table
sans webhook, webhook désactivé, écriture annulée (rollback) : rien ;
tentatives avec backoff jusqu'au succès ou jusqu'à `max_attempts`, erreur de
connexion comptée, délai du job de reprise ; URL revérifiée avant l'envoi ;
purge ; API : administrateur seul (401/403), secret montré une fois et chiffré
en base, politique d'URL (13 cas refusés), table publiée et événements
capturés, rotation du secret, historique et rejeu, isolement sous RLS.
