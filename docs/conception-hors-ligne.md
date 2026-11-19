# Conception : fonctionnement hors ligne et synchronisation automatique

Document de conception, sans code. Il décrit ce qu'il faut construire pour que l'application continue de fonctionner quand Internet est coupé, puis se remette à jour toute seule au retour de la connexion. Première étape décidée : le hors ligne **par appareil** (un navigateur ou un téléphone qui travaille seul), pas encore par site.

Convention : tout ce qui est marqué **(à créer)** n'existe pas aujourd'hui. Tout ce qui n'a pas cette marque a été lu dans le code et est cité avec son chemin. Ce que je n'ai pas pu confirmer est marqué **non vérifié**.

---

## 1. Objectif et périmètre

### 1.1 Ce que l'on veut

Un utilisateur déjà connecté ouvre l'application sans réseau, consulte ses données, en crée ou en modifie. Ses changements sont gardés sur l'appareil. Quand le réseau revient, ils partent vers le serveur, les changements des autres arrivent, et l'écran se met à jour sans action de sa part. Comme dans DHIS2 : on peut travailler des jours sans réseau.

### 1.2 Version 1 : ce qui marche hors ligne

| Fonction | Hors ligne en v1 | Remarque |
| --- | --- | --- |
| Ouvrir l'application (coquille Angular) | Oui | Service worker (à créer). Aujourd'hui rien ne le permet : aucun service worker ni IndexedDB dans `apps/web`. |
| Rouvrir une session déjà ouverte | Oui, avec limite de durée | Voir 6.1. Le serveur reste juge au retour du réseau. |
| Lire les tables choisies | Oui | Copie locale remplie par la synchronisation. |
| Modifier une ligne existante | Oui | File d'attente locale, envoyée au retour du réseau. |
| Créer une ligne | Oui | Demande une solution d'identifiants (section 4). |
| Supprimer une ligne | Oui | Devient une « pierre tombale » côté serveur (3.6). |
| Voir ce qui est en attente, en échec, en conflit | Oui | Écran « centre de synchronisation » (section 7). |
| Recevoir les changements des autres | Non (évident) | Rattrapage automatique au retour du réseau. |

### 1.3 Version 1 : ce qui exige le réseau

| Fonction | Pourquoi | Comportement hors ligne |
| --- | --- | --- |
| Connexion (mot de passe, OTP, MFA, passkey, SSO) | Le serveur seul peut authentifier. | Bouton désactivé, message clair. |
| Inscription, invitation, réinitialisation de mot de passe | Même raison, plus envoi d'e-mails. | Idem. |
| Envoi de fichiers (Storage) | Taille, quota local, reprise. | Refusé en v1 (section 8). Mise en file possible plus tard. |
| Éditeur SQL, politiques RLS, base de données, sauvegardes, restauration (Studio) | Outils d'administration qui parlent à la base en direct. | Masqués ou désactivés. |
| GraphQL (`packages/graphql`) | Requêtes libres, pas de modèle de synchronisation. | Non couvert. |
| RPC (`/rest/v1/rpc/...`, recherche vectorielle) | Calcul côté serveur. | Non couvert. |
| Actions d'administration d'utilisateurs (bannir, changer un rôle) | Doivent prendre effet tout de suite. | Réseau obligatoire. |
| Présence, diffusion entre clients (salles temps réel) | Par nature en direct. | Indicateur « hors ligne ». |

### 1.4 Quelles tables synchroniser

On ne synchronise pas « toute la base ». On déclare une liste (fichier de configuration à créer, voir 1.4) de tables, chacune avec son mode (lecture seule ou lecture-écriture) et sa règle de conflit. Ressources actuellement exposées par la Data API, d'après `apps/api/config/rest.php` : `users`, `roles`, `permissions`, `categories`, `countries`, `menus`, `modules`. Les enregistrements de modules dynamiques passent par des routes dédiées (`apps/api/routes/api.php`, lignes `modules/{module:slug}/records`), pas par la Data API. Le chat passe par `/api/chat` et ses tables ne sont pas dans `config/rest.php`. **Conséquence : ni les enregistrements de modules ni le chat ne sont synchronisables sans travail supplémentaire** (voir section 9 et point à décider 3).

Proposition de départ :

| Table | Mode v1 | Raison |
| --- | --- | --- |
| `countries`, `categories` | Lecture, puis écriture | Petites, peu de conflits, bon terrain d'essai. |
| `menus`, `roles`, `permissions` | Lecture seule | Référentiels d'administration. |
| `users` | Lecture seule, sa propre ligne | Données sensibles ; la politique RLS ne montre déjà que la ligne de l'utilisateur d'après la migration du chat (`chat.profiles()` existe justement pour cela). |
| `module_records` | Lecture, puis écriture (étape ultérieure) | Cas d'usage « formulaires de terrain », le plus proche de DHIS2. À exposer d'abord. |
| `chat_*` | Hors v1 | Hors Data API, forte dimension temps réel. |

---

## 2. Ce qui existe déjà et peut servir

### 2.1 Serveur

| Élément | Chemin | Ce qu'il apporte |
| --- | --- | --- |
| Pipeline commun des opérations sur table | `packages/rest/src/Http/TablePipeline.php` | Middleware de la table, transaction unique, lecture sur réplique ou primaire. C'est le point d'entrée à réutiliser pour pull et push. |
| Lecture | `packages/rest/src/Operations/Reader.php` | `select()` applique la politique `viewAny`, les filtres, le tri, la clé primaire en départage stable. `targets()` ne garde que les lignes que l'appelant peut voir. |
| Écriture | `packages/rest/src/Operations/Writer.php` | `insert()` (avec `resolution=merge-duplicates` / `ignore-duplicates` et `on_conflict`), `update()`, `delete()` passent par les actions Orion : validation, policies, hooks identiques à `/api`. Une ligne en échec annule tout le lot (une seule transaction par requête). |
| Préférences `Prefer` | `packages/rest/src/Http/Preferences.php` | `return`, `count`, `resolution`, `max-affected`, `read=primary`. |
| RLS par requête | `packages/rls/src/RlsManager.php` | `BEGIN; SET LOCAL ROLE ...; set_config('request.jwt.claims', ...)` local à la transaction. `asUser()`, `as()`, `mirror()`. Rien ne fuit vers la requête suivante. |
| Journal de changements | `packages/realtime/database/migrations/2026_10_17_000000_create_realtime_outbox.php` | Table `realtime_outbox` : `id` (bigint auto), `table_schema`, `table_name`, `operation`, `row_key` (jsonb), `record`, `old_record`, `created_at`, `published_at`, `attempts`, `last_error`. |
| Déclencheur de capture | `packages/realtime/src/Schema/PublicationSchema.php` (`realtime.capture_changes()`) | SECURITY DEFINER, écrit dans l'outbox dans la transaction de l'écrivain (annulé avec elle). Retire les colonnes `hidden`. L'ancienne ligne se limite à la clé primaire sauf `REPLICA IDENTITY FULL`. |
| Visibilité par abonné | `packages/realtime/database/migrations/2026_11_13_170000_create_realtime_visible_keys.php` | Fonction SQL `realtime_visible_keys(table, colonne_clé, clés[], abonnés jsonb, rôle, réglage_claims)` : pour chaque abonné, prend son rôle et ses claims, relit la table sous RLS et renvoie les clés visibles. Idée directement réutilisable pour le balayage de visibilité (3.7). |
| Vérification de visibilité | `packages/realtime/src/Authorization/RlsVisibility.php` | Échec = « non visible » (fermé par défaut). |
| Écoute et diffusion | `packages/realtime/src/Listener/NotificationListener.php`, `Console/ListenCommand.php`, `Outbox/OutboxRepository.php` | `FOR UPDATE SKIP LOCKED`, livraison au moins une fois. |
| Contrôle d'accès commun | `config/rest.php` : `auth_middleware`, `rls_middleware` | À réutiliser tel quel pour les routes de synchronisation : mêmes barrières (`user.is.blocked`, `verified`, `otp.verified`). |
| Réplique de lecture | `packages/rest/src/Replica/ReadReplica.php` | Les lectures peuvent aller sur une réplique ; `Prefer: read=primary` force le primaire. |
| Sessions par appareil | `packages/auth/config/supabase-auth.php`, section `sessions` (`auth_sessions`) | Une ligne par connexion. À rapprocher d'un identifiant d'appareil de synchronisation. |
| Dépôt résumable TUS | `packages/storage` (`upload/resumable`, `ResumableUploadController`) | Base pour l'envoi différé de fichiers (section 8). |

### 2.2 Client Angular (`apps/web/src/app/core/`)

| Élément | Chemin | Ce qu'il apporte |
| --- | --- | --- |
| Client de la Data API | `data-client/data-client.service.ts`, `rest-query-builder.ts` | `from('table').select()...`, passe par `HttpClient` (cookie, XSRF, langue). C'est là qu'on branche lecture locale et file d'attente, sans changer le code des écrans. |
| Types générés | `data-client/database.types.ts` (via `php artisan rest:openapi --types=...`) | Base d'un numéro de version de schéma local (7.5). |
| Client d'authentification | `auth-client/auth-client.service.ts` | État de session (signaux), `onAuthStateChange`, `BroadcastChannel` entre onglets. La session est un **cookie HttpOnly Sanctum** : le client ne détient pas de jeton lisible. |
| Intercepteur d'erreurs | `interceptors/error.interceptor.ts` | Un 401 avec session connue appelle `notifySignedOut()`. Hors ligne l'erreur est de statut 0, à ne jamais confondre avec une déconnexion (à vérifier à l'implémentation). |
| Client temps réel | `realtime-client/realtime-client.service.ts`, `phoenix-echo.ts`, `realtime-channel.ts` | `connectionState$` (connecté / indisponible...), reprise automatique du socket. Le transport est Phoenix (Supabase Realtime), qui remplace Soketi. |
| Client Storage | `storage-client/` | Appels de fichiers, à encadrer hors ligne. |

### 2.3 Ce qui manque

- Aucun service worker, aucune base locale (IndexedDB), aucune bibliothèque de synchronisation dans `apps/web` (recherche faite dans `package.json` et `src/` : rien). Angular est en 22.2.5.
- Aucune notion d'idempotence côté serveur (recherche du mot dans `packages/` et `apps/api/app` : seule occurrence dans `PublicationSchema.php`, sans rapport).
- Aucune colonne de version de ligne. Les tables de la Data API ont presque toutes `created_at` / `updated_at` (`timestamps()` dans les migrations ; le détail table par table est **non vérifié**).
- Pas de suppression logique générale : seules `employees`, `modules`, `module_records` ont `softDeletes()` ; `chat_messages` a `deleted_at` posé à la main. Les autres tables suppriment pour de vrai.

---

## 3. Architecture retenue

### 3.1 Vue d'ensemble

```
 Écrans Angular
    |  (même API qu'aujourd'hui : db.from('table')....)
 DataClient  ->  couche hors ligne (à créer)
    |                |-- lecture : base locale (IndexedDB)
    |                '-- écriture : base locale + file d'attente (outbox client)
    |
 Moteur de synchronisation (à créer, dans le client)
    |-- PULL : « tout ce qui a changé et que je peux voir depuis le curseur X »
    '-- PUSH : « voici mes changements, rejouables sans risque »
    |
 Serveur : packages/sync (à créer)
    |-- journal de synchronisation sync_changes (à créer)
    |-- table des mutations déjà traitées sync_mutations (à créer)
    '-- réutilise TablePipeline, Reader, Writer, RLS
```

Principe directeur : **le serveur reste la source de vérité et le seul juge**. Le client ne « devine » rien : il garde une copie, une liste d'actions en attente, et il demande au serveur d'appliquer ou de refuser. Les règles de sécurité (RLS, validation, policies) sont celles d'aujourd'hui, pas des copies côté client.

### 3.2 Base locale : quelle technique

| Option | Avantages | Inconvénients |
| --- | --- | --- |
| **A. IndexedDB directe + une petite couche maison** (une classe d'une centaine de lignes autour de l'API native, transactions, index) | Aucune dépendance. Les besoins sont simples : tables clé-valeur indexées par clé primaire, une file d'attente, des métadonnées. | Il faut écrire et tester les migrations de version et la gestion des erreurs de quota. |
| B. `idb` (enveloppe d'environ 1 Ko autour d'IndexedDB, promesses) | Presque rien à ajouter, API plus agréable, très répandue. | Une dépendance de plus, mais minuscule. |
| C. Dexie | Requêtes, index composés, observabilité, migrations déclaratives. | Environ 30 Ko, plus de surface d'API à apprendre. |
| D. RxDB / PouchDB (avec protocole de réplication) | Réplication et conflits déjà là. | Lourd, impose son modèle de documents et son protocole ; ne parle pas à notre API Data ni à notre RLS sans adaptateur. Disproportionné ici. |
| E. SQLite WebAssembly (OPFS) | Vraies requêtes SQL locales. | Lourd, support navigateur plus inégal, complexité de build. À écarter en v1. |

**Recommandation : B (`idb`)**, avec un stockage organisé ainsi (tout **à créer**) :

- un magasin par table synchronisée, clé = clé primaire (nombre ou uuid) ;
- un magasin `outbox` (file d'attente, ordonnée par un numéro local croissant) ;
- un magasin `meta` (curseur par ensemble de tables, `epoch`, `schema_version`, dernier succès, identifiant de l'appareil, identifiant de l'utilisateur propriétaire des données) ;
- un magasin `conflicts`.

**Alternative** : A si l'on refuse toute dépendance ; C si, plus tard, on veut des requêtes locales riches (recherche, jointures simulées). Le choix est réversible : la couche est isolée derrière une interface.

Le filtrage et le tri des lectures locales ne reproduiront pas tout PostgREST (`ilike`, `or`, embeds...). En v1 la couche locale comprend un sous-ensemble : égalité, `in`, comparaison, tri, `limit`/`range`. Une requête hors sous-ensemble hors ligne répond une erreur explicite « non disponible hors ligne ». **Limite assumée.**

### 3.3 Brancher sans réécrire les écrans

`DataClient.from()` renvoie un `RestQueryBuilder` qui appelle `send()` (`data-client.service.ts`). On ajoute (à créer) un « transport » en amont de `send()` :

- lecture d'une table synchronisée : réponse servie **depuis la base locale** dans tous les cas (en ligne comme hors ligne), la synchronisation maintenant la copie à jour (modèle « local d'abord »). Pour une table non synchronisée : comportement actuel, erreur hors ligne ;
- écriture d'une table synchronisée : écrite dans la base locale **et** ajoutée à l'outbox, puis réponse immédiate `{data, error: null}` avec la ligne locale (optimiste) ;
- le même type de réponse (`RestResponse`) est conservé pour que les écrans ne changent pas.

Variante moins risquée pour l'étape 1 : lecture réseau d'abord, repli sur le local si échec. On passe au « local d'abord » à l'étape 2 quand la synchronisation incrémentale existe.

### 3.4 L'outbox côté client (file des actions en attente)

Une entrée = une mutation d'une ligne :

| Champ | Rôle |
| --- | --- |
| `mutation_id` | UUID créé sur l'appareil. Clé d'idempotence (6.4). |
| `seq_local` | Ordre d'enregistrement ; l'envoi respecte cet ordre. |
| `table`, `op` (`insert` / `update` / `delete`), `key` | Cible. |
| `values` | Champs envoyés (pour `update`, seulement ceux qui ont changé). |
| `base_values` | Valeurs d'origine de ces champs, telles que l'appareil les avait (sert à la fusion, section 5). |
| `base_version` | Version de la ligne vue par l'appareil (5.3). |
| `status` | `pending`, `sending`, `applied`, `failed`, `conflict`, `blocked`. |
| `queued_at` | Date locale, **informative seulement** (jamais utilisée pour décider côté serveur). |
| `depends_on` | Autres mutations dont celle-ci dépend (ex. créer une ligne enfant d'une ligne créée hors ligne). |

Règles :

1. Plusieurs modifications de la même ligne **sans** envoi entre elles sont fusionnées en une seule entrée (une création suivie de modifications reste une création ; une création suivie d'une suppression disparaît entièrement).
2. L'envoi se fait par lots dans l'ordre, jamais en parallèle pour une même ligne.
3. Une entrée en échec définitif n'est jamais supprimée en silence : elle passe en `failed` et apparaît dans le centre de synchronisation. Ses dépendantes passent en `blocked`.
4. L'outbox survit au rechargement de la page, à la fermeture du navigateur, au redémarrage.
5. Plusieurs onglets : un seul exécute la synchronisation à la fois (verrou `navigator.locks`, ou à défaut élection via `BroadcastChannel`, déjà utilisé par `auth-broadcast.ts`). Les autres écoutent.

### 3.5 Le curseur : pourquoi pas une date, pourquoi pas l'identifiant de l'outbox actuelle

**Les dates ne conviennent pas.** `updated_at` est posé par l'application au moment de l'écriture, pas au moment de la validation (commit). Deux appareils ont des horloges différentes, une transaction longue valide plus tard une ligne datée d'avant le dernier rattrapage de l'appareil : elle serait ratée pour toujours. De plus, certaines tables n'ont pas de date fiable (non vérifié), et une suppression ne laisse aucune date à lire.

**L'identifiant actuel de `realtime_outbox` ne convient pas non plus, pour trois raisons lues dans le code :**

1. `id` est un `bigIncrements` (migration `create_realtime_outbox`) attribué **à l'insertion par le déclencheur**, pas à la validation. Deux transactions concurrentes peuvent valider dans l'ordre inverse de leurs numéros : un lecteur qui a déjà vu le numéro 6 ne verra jamais le 5 validé après. Pour un fil d'événements « au mieux » c'est acceptable ; pour une copie locale qui doit être exacte, non.
2. Les lignes publiées sont **supprimées après 24 h** (`realtime.outbox.retention_minutes` = `60 * 24` dans `apps/api/config/realtime.php`). Un appareil hors ligne trois jours n'aurait plus rien à rattraper.
3. Les colonnes `hidden` sont retirées, l'ancienne ligne ne contient que la clé primaire en visibilité `row`, seules les tables « publiées » sont capturées, et la ligne porte un marquage `published_at` propre au diffuseur. Ce n'est pas un journal de réplication, c'est une file de diffusion.

**Recommandation : un journal dédié, `sync_changes` (à créer)**, alimenté par un déclencheur du même style que `realtime.capture_changes()` (SECURITY DEFINER, `search_path` vide, même transaction que l'écrivain) mais pensé pour la synchronisation :

| Colonne | Contenu |
| --- | --- |
| `seq` | numéro auto (bigint) |
| `xid` | identifiant de transaction (`xid8`, `pg_current_xact_id()`), version de PostgreSQL à confirmer (`xid8` demande PostgreSQL 13 ou plus : **non vérifié**) |
| `table_name`, `row_key` | quelle ligne |
| `op` | `I`, `U`, `D` |
| `row_version` | version de la ligne après le changement (5.3) |
| `changed_by` | utilisateur (pour ne pas se renvoyer à soi-même ce qu'on vient de pousser, optionnel) |
| `created_at` | date serveur |

Il ne stocke **pas** la ligne : au moment du pull, on relit la ligne courante sous RLS (3.6). C'est plus sûr (aucun contenu sensible dans le journal, pas de colonne `hidden` à gérer) et plus petit.

**Comment éviter de rater un changement validé en retard.** Le pull ne lit que les entrées dont la transaction est terminée : `xid < pg_snapshot_xmin(pg_current_snapshot())`, et il les trie par `(xid, seq)`. Le curseur est donc le couple `(xid, seq)` du dernier élément remis, encodé dans une chaîne opaque pour le client. Ainsi une transaction encore ouverte retarde l'avancement du curseur pour tout le monde au lieu d'être sautée. Explication pour le propriétaire : on ne remet au client que ce qui est définitivement écrit, dans un ordre qui ne peut plus être contredit.

**Durée de conservation du journal : 35 jours** (supérieure à la durée maximale d'une session, 30 jours : `sessions.max_lifetime_minutes` = 43200 et `refresh.ttl_minutes` = 43200 dans `packages/auth/config/supabase-auth.php`). Une commande de purge planifiée est à créer. Un curseur plus ancien que la plus vieille entrée conservée reçoit `410 cursor_expired` : le client refait une copie complète, **en gardant son outbox** (3.10).

**Époque (`epoch`).** `docs/RESTAURATION.md` décrit `backup:restore`, qui peut remettre la base dans un état passé : les séquences reculent, des curseurs deviennent faux. Une valeur `epoch` (table `sync_meta`, à créer) est renvoyée à chaque pull. Si elle change, le client abandonne sa copie et son curseur et refait une copie complète. `backup:restore` doit changer l'`epoch` à la fin (modification de `apps/api/app/Console/Commands/BackupRestoreCommand.php`, à créer ; **non vérifié** : si la restauration remplace aussi la table `sync_meta`, la valeur doit être générée hors base ou après restauration).

### 3.6 Le pull : « tout ce que je peux voir et qui a changé depuis X »

Route (à créer) `POST /sync/v1/pull`, sous les mêmes barrières que la Data API (`auth_middleware` + `rls_middleware` de `config/rest.php`).

Requête : `{ device_id, schema_version, cursor | null, tables: [...], limit }`.

Réponse :

```
{ epoch, schema_version_ok, next_cursor, has_more,
  changes: [ { table, key, op: "upsert" | "remove", row?, version } ] }
```

Déroulement côté serveur, sur le **primaire** (pas la réplique : un retard de réplication ferait manquer des changements derrière un curseur qui, lui, avance ; `Prefer: read=primary` et `ReadReplica` existent pour cela) :

1. lire dans `sync_changes` les entrées terminées après le curseur, pour les tables demandées, par paquets de `limit` (bornée, par exemple 500, comme `max_rows` = 1000 dans `config/rest.php`) ;
2. regrouper par `(table, clé)` : seule la dernière entrée compte ;
3. relire ces lignes **avec le même chemin que `GET /rest/v1/{table}`** (`Reader::select` avec un filtre `id in (...)`) sous le rôle et les claims de l'appelant : on obtient exactement ce que la Data API aurait montré, avec la même mise en forme (les `Resource` Orion peuvent renommer ou calculer des champs, voir le commentaire de `data-client.service.ts`) ;
4. une clé retrouvée devient `upsert` avec la ligne ; une clé **non retrouvée** devient `remove`.

L'étape 4 règle d'un coup deux cas : la suppression réelle (pierre tombale) et la ligne qui sort de la visibilité de l'appelant (RLS). Dans les deux cas la copie locale doit disparaître.

**Pierres tombales.** Une suppression réelle laisse son entrée `D` dans `sync_changes` (35 jours) : c'est elle qui dit « cette clé a disparu ». Pour les tables à suppression logique (`deleted_at`), la ligne est un `upsert` avec `deleted_at` renseigné ; le client la masque.

**Fuite d'information à connaître.** Un `remove` révèle qu'une clé a changé, même si l'appelant n'a jamais eu le droit de voir la ligne (clé et nom de table seulement). Supabase Realtime a le même comportement documenté pour les `DELETE` (`config/realtime.php` : « delete events are not filtered by RLS »). Acceptable pour des clés non devinables ; à surveiller pour des clés séquentielles qui trahissent un volume. À valider par le propriétaire.

**Colonnes.** Les colonnes que le rôle `authenticated` ne peut pas lire ne sortent pas (la lecture se fait sous ce rôle, c'est déjà le comportement de `Reader`).

**Copie initiale.** Un pull sans curseur : (a) le serveur note d'abord le curseur courant (`start_cursor`), (b) renvoie les lignes visibles table par table, paginées par clé (`Reader` trie déjà par clé primaire), (c) le client enchaîne ensuite un pull incrémental depuis `start_cursor`. Tout changement survenu pendant la copie est rejoué ensuite : le résultat est cohérent même si la copie dure plusieurs minutes.

### 3.7 La ligne qui sort de la visibilité sans que sa table change

Le cas difficile. Exemple : un utilisateur quitte un canal ; la table `chat_members` change, mais les milliers de lignes `chat_messages` de ce canal deviennent invisibles **sans qu'aucune de ces lignes ne soit modifiée**. Le journal n'a aucune entrée pour elles. Le pull de 3.6 ne peut pas le deviner.

Réponse en deux niveaux :

1. **Dépendances déclarées.** La configuration d'une table synchronisée liste les tables dont sa visibilité dépend (`depends_on_visibility`). Quand une entrée du journal touche une de ces tables, le serveur ajoute à la réponse l'indication `sweep: ["chat_messages"]`.
2. **Balayage de visibilité** (route à créer `POST /sync/v1/visible`) : le client envoie la liste des clés locales d'une table (par paquets de quelques milliers) et le serveur répond celles qui ne sont plus visibles, en relisant sous RLS (même principe que `realtime_visible_keys`, mais pour un seul abonné et à partir de clés fournies). Le client supprime ces lignes. Déclenché sur `sweep`, et en rattrapage complet au plus une fois par jour et après tout `410`.

Limites : le balayage coûte proportionnellement au nombre de lignes locales ; entre le changement et le balayage (au plus le temps du prochain pull) la ligne reste lisible localement, ce qui est sans conséquence nouvelle puisque l'utilisateur la possédait déjà sur l'appareil. Les tables dont la visibilité dépend d'autres tables sont **à recenser table par table avant de les rendre synchronisables** (c'est une raison de plus de laisser le chat hors v1).

### 3.8 Le push : envoyer un lot, sans risque de doublon

Route (à créer) `POST /sync/v1/push`.

Requête : `{ device_id, batch_id, mutations: [ { mutation_id, table, op, key, values, base_values, base_version } ] }`. Taille bornée (par exemple 100 mutations, 1 Mo), limitée en débit comme `throttle:chat-messages` l'est pour le chat.

Pour **chaque** mutation, dans l'ordre :

1. **Idempotence** : si `(utilisateur, device_id, mutation_id)` existe déjà dans `sync_mutations` (à créer), renvoyer le résultat enregistré **sans rien rejouer** (statut `duplicate` avec le résultat d'origine).
2. **Barrières** : table synchronisable en écriture ? colonnes autorisées ? (les `GRANT` par colonne de la migration du chat, ligne `update => ['name', 'topic', ...]`, sont déjà la liste de référence côté base.)
3. **Conflit** (section 5), sinon application.
4. **Application par le chemin existant** : `Writer::insert/update/delete` via `TablePipeline` sous `rls`, donc validation Form Request, policies et hooks identiques à la Data API ; la RLS de la base reste le dernier mot. Chaque mutation tourne dans sa propre sous-transaction (savepoint) pour qu'une erreur n'annule pas les autres, alors qu'aujourd'hui `Writer` annule tout le lot de la requête (`Writer.php`, commentaire de classe). Les erreurs sont traduites par `packages/rest/src/Exceptions/ErrorTranslator.php`. **Non vérifié** : que `Writer` et les hooks puissent être pilotés une ligne à la fois dans une boucle, avec capture de `HookResponded` par ligne (à prototyper en étape 3).
5. Écrire le résultat dans `sync_mutations` dans la même transaction que la mutation.

**Complication connue.** `Writer::storeEntity` passe par l'action `store` d'Orion : si le modèle ne déclare pas la clé primaire dans ses attributs remplissables, un `id` fourni par le client est ignoré (**non vérifié modèle par modèle**). La création hors ligne avec identifiant fourni (section 4) demande donc un chemin de création qui pose la clé après validation.

Réponse :

```
{ results: [ { mutation_id, status, ... } ] }
status ∈ applied | duplicate | conflict | rejected | gone | blocked
```

Détail des statuts en 5.4. Le code HTTP du lot est 200 dès que le lot a été lu : l'échec est **par mutation**. Un 4xx/5xx de lot signifie « rien n'a été traité, réessayer » (401, 403, 429, 503...).

### 3.9 RLS : sur le pull et sur le push

| Moment | Mécanisme | Garantie |
| --- | --- | --- |
| Pull | Relecture des lignes sous `SET LOCAL ROLE authenticated` + claims de l'appelant (`RlsManager::asUser`, via le middleware `rls`). | L'appareil ne reçoit jamais plus que `GET /rest/v1` ne lui aurait montré. |
| Push | Écriture sous le même rôle et les mêmes claims, par les actions Orion. | Impossible d'écrire plus que `POST/PATCH/DELETE /rest/v1` ne l'aurait permis. Les `WITH CHECK` et triggers de la base (ex. colonnes figées du chat) s'appliquent. |
| Balayage | Relecture sous RLS. | Idem. |

Point d'attention : la politique est évaluée **au moment du retour du réseau**, pas au moment où l'utilisateur a fait l'action. Une écriture faite hors ligne sur une ligne dont il a perdu l'accès entre-temps est refusée (`rejected`, code RLS). C'est voulu.

Le client ne reproduit aucune règle de sécurité : il peut afficher des boutons selon les droits connus, mais le serveur reste seul arbitre.

### 3.10 Conservation de l'outbox pendant une resynchronisation complète

Après `410 cursor_expired`, changement d'`epoch` ou changement de `schema_version` : la **copie** (lignes lues) est jetée et refaite ; l'**outbox** est conservée. Une fois la copie refaite, on rejoue l'outbox ; les mutations dont la base de départ a changé suivent les règles de conflit de la section 5. Les lignes créées localement sans accusé de réception sont réaffichées depuis l'outbox (surcouche) pour ne pas « disparaître » pendant la copie.

---

## 4. Identifiants : créer des lignes hors ligne

### 4.1 Le problème

Les clés primaires des tables exposées sont en majorité des **entiers auto-incrémentés** issus de `$table->id()` (`users`, `roles`, `categories`, `countries`, `menus`, `module_records`, `chat_members`... d'après `database.types.ts` et les migrations). Seuls `chat_channels`, `chat_messages` et `storage_objects` ont une clé `uuid` ; `chat_reads` a une clé composite `(channel_id, user_id)`. Un appareil hors ligne ne peut pas demander « le prochain numéro » au serveur, et il doit pourtant pouvoir créer une ligne, l'afficher, et créer d'autres lignes qui la référencent (clé étrangère).

### 4.2 Les options

| Option | Principe | Avantages | Inconvénients |
| --- | --- | --- | --- |
| **A. Clé UUID/ULID générée par le client** | La clé primaire est un identifiant aléatoire créé sur l'appareil. | Aucune collision, aucun remappage, déjà le modèle des tables du chat. Simple. | Les tables actuelles sont en entier : changer le type d'une clé primaire référencée partout est une migration lourde et risquée (clés étrangères en cascade, liens `*_id` dans le code, URLs, `database.types.ts`, jeux de données existants). Index plus gros et moins ordonné (limité par l'UUID v7, triable par date). |
| **B. Colonne `client_id` + correspondance serveur** | La ligne garde sa clé entière ; le client crée un identifiant temporaire (UUID) conservé dans une colonne `client_id` (unique par appareil). Le serveur attribue le vrai numéro et renvoie « temporaire -> définitif ». | Aucun changement de type de clé. | Il faut **remapper** : les lignes enfants créées hors ligne, les mutations en attente, la copie locale, les routes ouvertes à l'écran, tout ce qui contient le numéro temporaire. Source classique de bogues. Colonne en plus sur chaque table. |
| **C. Plages réservées par appareil** | Le serveur « prête » à l'appareil, en ligne, un bloc de numéros (ex. 100 par table) tirés de la séquence existante. Hors ligne l'appareil consomme son bloc. | Les clés restent des **entiers**, définitifs dès la création : pas de remappage, les clés étrangères hors ligne fonctionnent. Aucun changement de type. | Il faut un contrôle serveur (« ce numéro a bien été prêté à cet appareil »), gérer l'épuisement du bloc, accepter des trous dans la numérotation. Un bloc inutilisé est perdu (sans importance pour un `bigint`). |

### 4.3 Recommandation

**Hybride : C pour les tables existantes en entier, A pour toute nouvelle table.**

- **Tables existantes** : plages réservées. Table `sync_id_blocks` (à créer) : `(table_name, device_id, user_id, first_id, last_id, leased_at)`. Route à créer `POST /sync/v1/id-blocks` : le serveur avance la séquence de la taille du bloc (appel à `nextval` en série ou `setval` sur la séquence de la table ; mécanisme exact à choisir, **non vérifié**) et renvoie `[first_id, last_id]`. À l'accueil de la mutation `insert`, le serveur vérifie que la clé fournie appartient à un bloc prêté à **cet appareil et cet utilisateur** et qu'elle n'a jamais servi.
- **Nouvelles tables** : clé `uuid` (de préférence ordonnée dans le temps, comme `HasUuids` sur `Channel` et `Message`, dont la version d'UUID exacte est **non vérifiée**).
- **Épuisement** : le client redemande un bloc quand il lui reste moins de 20 % ; hors ligne et bloc vide, la création de cette table est désactivée avec un message « réservé pour votre appareil, reconnectez-vous ». Taille de départ proposée : 100 par table synchronisée en écriture.
- **Compatibilité** : aucune migration des colonnes existantes. Impact sur le schéma : tables `sync_id_blocks`, `sync_mutations`, `sync_changes`, `sync_meta`, `sync_devices` et, pour chaque table synchronisée en écriture, une colonne `row_version` (5.3) et un déclencheur. Sur une grosse table l'ajout de colonne avec valeur par défaut est rapide dans les PostgreSQL récents (version utilisée : **non vérifiée**).

**Pourquoi pas B ?** Le remappage touche l'interface et les files d'attente en cours de route ; on paie une complexité permanente pour éviter un coût (réserver des numéros) très faible. **Pourquoi pas A partout ?** La conversion des clés actuelles est la plus risquée de toutes les options et n'apporte rien de plus pour l'utilisateur.

### 4.4 Autres unicités

Une contrainte d'unicité fonctionnelle (ex. `employees.employee_code`, `chat_channels.direct_key`) peut être violée par deux appareils hors ligne. Le serveur répond `rejected` avec le code d'erreur de la base (23505, traduit par `ErrorTranslator`). L'écran demande à l'utilisateur de corriger la valeur : pas de résolution automatique.

---

## 5. Conflits

### 5.1 Ce qu'est un conflit

Un appareil modifie une ligne **depuis une version qui n'est plus la version courante du serveur**. Autres cas : la ligne a été supprimée ; la ligne n'est plus visible ; une contrainte d'unicité est violée ; la validation échoue (une règle a changé entre-temps).

### 5.2 Stratégies

| Stratégie | Principe | Quand l'utiliser | Risque |
| --- | --- | --- | --- |
| **Dernier qui écrit gagne (ordre du serveur)** | La mutation est appliquée telle quelle ; celle qui arrive en dernier l'emporte. L'ordre est celui de **réception par le serveur**, jamais l'heure de l'appareil. | Données sans enjeu : préférences, réglages personnels, marqueurs de lecture, texte libre non partagé. | Perte silencieuse de la modification de l'autre. |
| **Fusion champ par champ avec base** | Le client envoie, pour chaque champ modifié, la valeur de départ (`base_values`) et la nouvelle. Le serveur compare la valeur courante à la valeur de départ : identique -> appliqué ; différente -> conflit **sur ce champ seulement**. Les champs non touchés par les deux côtés se combinent. | Lignes d'enregistrement à plusieurs champs (fiches, formulaires, `module_records`). | Un peu plus de données à envoyer ; ne règle pas les règles métier entre champs (ex. total = somme). |
| **File de résolution manuelle** | Le serveur n'applique pas ; il renvoie les deux versions ; l'utilisateur choisit (garder la sienne, prendre l'autre, éditer). | Données importantes ou comptables, suppressions contestées. | Travail pour l'utilisateur ; l'application doit rester utilisable avec des conflits en attente. |
| Rejet si changé (verrou optimiste strict) | Toute différence de `base_version` = conflit. | Opérations qui ne se fusionnent pas. | Beaucoup de conflits pour rien sur des champs distincts. |

### 5.3 Comment le serveur sait qu'une ligne a changé

Colonne `row_version` (à créer, entier) sur chaque table synchronisée en écriture, incrémentée par le déclencheur à chaque `UPDATE`. Elle remplace la comparaison de dates (`updated_at` a une précision variable : 3 décimales dans les tables du chat, plus grossière ailleurs, et dépend de l'horloge de l'application). La version est renvoyée avec chaque ligne du pull ; l'outbox la mémorise (`base_version`). **La fusion par champ n'a pas besoin d'historique** : elle compare la valeur courante à `base_values`, ce qui évite de conserver les anciennes versions.

### 5.4 Réponse exacte du serveur à une mutation en conflit

Pas d'erreur HTTP : le lot répond 200 et chaque mutation porte son statut.

| `status` | Sens | Contenu |
| --- | --- | --- |
| `applied` | Appliquée (éventuellement après fusion). | `row` (ligne finale sous RLS), `version`, `merged_fields` (liste des champs fusionnés automatiquement, le cas échéant). |
| `duplicate` | Mutation déjà traitée (rejeu). | Le résultat d'origine, inchangé. |
| `conflict` | Au moins un champ a changé des deux côtés, ou la règle de la table exige une résolution manuelle. | `server_row` (version courante visible sous RLS), `server_version`, `base_version`, `conflicting_fields` (liste), `applied_fields` (ce qui a pu passer, vide en mode manuel). **Rien n'est écrit pour les champs en conflit.** |
| `gone` | La ligne n'existe plus (supprimée) ou n'est plus visible. | `reason` : `deleted` ou `not_visible`. Le client propose : abandonner, ou recréer (nouvelle clé du bloc). |
| `rejected` | Validation, politique, contrainte, droit insuffisant. | `code` (code d'erreur de `ErrorTranslator`), `message`, `errors` par champ (forme déjà utilisée par la Data API). Pas de nouvel essai automatique : l'utilisateur corrige ou abandonne. |
| `blocked` | Dépend d'une mutation précédente échouée. | `blocked_by` (`mutation_id`). |

Pour une suppression : si `row_version` a changé depuis `base_version`, c'est un `conflict` (l'utilisateur supprime une ligne que quelqu'un a modifiée depuis ; il confirme ou renonce). Modifier une ligne supprimée donne `gone`. Créer une ligne dont la clé existe déjà avec les mêmes valeurs est un `duplicate` fonctionnel (rejeu), avec des valeurs différentes c'est `conflict` (clé réutilisée, cas anormal à journaliser).

Que fait le client d'un `conflict` : il met la mutation en `conflict`, **n'efface pas** la modification locale, affiche la ligne avec un marqueur, et ajoute une entrée dans le centre de synchronisation avec les deux versions.

### 5.5 Recommandation par type de table

| Type de table | Exemples | Stratégie | Motif |
| --- | --- | --- | --- |
| Référentiels d'administration | `countries`, `categories`, `menus`, `roles`, `permissions` | Lecture seule hors ligne (v1) ; ensuite dernier qui écrit gagne pour `categories` | Peu de modifications simultanées, rôle admin ; les rôles et permissions ne doivent jamais être modifiés sur des données périmées. |
| Enregistrements métier à champs multiples | `module_records` (document `data` jsonb) | **Fusion par champ**, au niveau des clés de premier niveau de `data`, conflit manuel sinon | C'est le cœur de l'usage « terrain ». Le document jsonb est comparé clé par clé. |
| Création pure (journal, messages) | `chat_messages` insert | Insertion sans conflit (clé unique, idempotence) | Pas de version antérieure. |
| Édition de texte partagé | `chat_messages` update | Rejet si changé + proposition de recréer | Les triggers du chat figent certaines colonnes ; ne pas fusionner. |
| Compteurs et valeurs calculées | `reply_count`, `reactions` | **Jamais écrits par le client** : opérations dédiées (ajouter une réaction) | Un écrasement perdrait les actions des autres. Le chat les confie déjà à la base (« counters written by the database alone »). |
| Données de compte | `users` | Lecture seule | Sécurité (section 6). |
| Suppression | toutes | Conflit si la ligne a changé depuis | Éviter de supprimer ce qu'on n'a pas vu. |

Chaque table synchronisée déclare sa stratégie dans la configuration (sections 1.4 et 3.8) ; la stratégie par défaut est la plus prudente (rejet si changé).

---

## 6. Sécurité

### 6.1 Jetons et sessions expirés après des jours hors ligne

Ce qui existe (`packages/auth/config/supabase-auth.php`) :

| Paramètre | Valeur par défaut | Effet |
| --- | --- | --- |
| `jwt.ttl_seconds` | 3600 (1 h) | Jeton d'accès des clients non navigateur. |
| `refresh.ttl_minutes` | 43200 (30 jours) | Jeton de rafraîchissement. |
| `sessions.idle_timeout_minutes` | 10080 (7 jours) | Session refusée si inactive aussi longtemps. |
| `sessions.max_lifetime_minutes` | 43200 (30 jours) | Durée maximale absolue. |
| `idle_from_user_lifetime` | vrai | Pour les navigateurs, la durée d'inactivité vient de `users.session_normal` / `session_expiration`. |

Le navigateur de l'application n'utilise **pas** de JWT lisible : il utilise un cookie de session Sanctum HttpOnly (commentaire de `auth-client.service.ts`). Le client Angular ne peut donc ni lire ni prolonger un jeton ; il sait seulement ce que `GET /api/authenticate` lui a dit la dernière fois.

Conséquences et règles :

1. **Rouvrir hors ligne** : au démarrage sans réseau, `AuthClient` ne peut pas interroger le serveur. Il lit un instantané local de session (à créer : identifiant de l'utilisateur, rôles, date de dernière confirmation par le serveur). L'état est « session non confirmée ». Les gardes de routes acceptent cet état pour les routes hors ligne (à créer) ; pas pour les autres.
2. **Plafond hors ligne côté client** : `offline_max_days` (défaut 7, aligné sur `idle_timeout_minutes`). Passé ce délai sans confirmation, l'application verrouille l'accès aux données locales (écran « reconnectez-vous pour continuer »). Ce verrouillage est une barrière d'interface, **pas une protection** (voir 6.3).
3. **Retour du réseau avec session expirée** : le premier pull ou push reçoit 401. Le client **ne supprime rien** : il met la synchronisation en pause, affiche « session expirée, reconnectez-vous », conserve l'outbox. L'`error.interceptor.ts` qui appelle `notifySignedOut()` sur 401 doit être adapté pour ne pas effacer les données locales ni l'outbox dans ce cas (à créer).
4. **Reconnexion** : si l'utilisateur qui se reconnecte est le **même** (`user_id` enregistré dans `meta`), l'outbox repart. Si c'est **un autre**, les données locales et l'outbox du premier sont mises de côté, jamais envoyées sous la nouvelle identité ; l'écran propose de les exporter ou de les supprimer.
5. **Pas de connexion hors ligne** : aucun mot de passe vérifié localement (il faudrait stocker un secret ou une empreinte, avec ses risques) en v1.

### 6.2 Compte révoqué ou banni qui revient avec des écritures en attente

Les routes de synchronisation passent par les mêmes barrières que la Data API (`user.is.blocked`, `verified`, `otp.verified`, comptes bannis : refusés « at login and on refresh with the code `user_banned` » d'après `supabase-auth.php`). Donc :

- un compte bloqué ou banni reçoit 403 au premier pull/push : **aucune mutation n'est appliquée** ;
- le client passe en état « compte suspendu », conserve l'outbox sans l'envoyer, et affiche un message neutre (« contactez un administrateur ») ;
- un compte dont les **rôles ont changé** pendant l'absence : la RLS est évaluée au retour, les mutations non autorisées deviennent `rejected` ; les autres passent. C'est l'effet recherché.
- les données déjà présentes sur l'appareil d'un compte révoqué ne peuvent pas être retirées à distance si l'appareil ne revient jamais (limite honnête). À son retour, un pull renvoie des `remove` pour tout ce qui est devenu invisible, et une réponse « compte suspendu » déclenche l'effacement local (option réglable : effacer ou geler).

### 6.3 Données au repos sur un téléphone perdu

Ce qu'un navigateur permet et ne permet pas :

| Mesure | Protège contre | Ne protège pas contre |
| --- | --- | --- |
| Chiffrement du disque et verrouillage de l'appareil (système) | Vol d'un appareil verrouillé. | Appareil déverrouillé. **C'est la vraie protection** ; à exiger dans la politique d'usage. |
| Effacement des données locales à la déconnexion explicite | Prêt de l'appareil. | Perte de l'appareil en session ouverte. |
| Limiter ce qui est synchronisé (tables et colonnes déclarées, pas `users` au complet) | Réduit l'étendue d'une fuite. | Rien d'autre. |
| Chiffrer la base locale avec une clé WebCrypto **non extractable** stockée dans IndexedDB | Copie brute du dossier du navigateur sans le contexte. | Quelqu'un qui peut ouvrir l'application : la clé est utilisable depuis la page. Faux sentiment de sécurité. |
| Chiffrer avec une clé dérivée d'un **code (passphrase) saisi** à l'ouverture | Appareil déverrouillé mais application fermée ; vraie protection. | Perte du code = perte des données non synchronisées ; ajoute une saisie à chaque ouverture. |
| Purge à distance | Seulement si l'appareil revient en ligne. | Appareil jamais reconnecté. |

**Recommandation v1** : pas de chiffrement applicatif (il donnerait une fausse impression de sécurité sauf avec passphrase), mais : (1) liste blanche stricte des tables et colonnes synchronisées, (2) effacement à la déconnexion explicite et à un `401` « compte suspendu », (3) plafond hors ligne de 7 jours (6.1), (4) consigne écrite : chiffrement du disque et verrouillage obligatoires, (5) chiffrement par passphrase en option, étape ultérieure, si des données réellement sensibles sont synchronisées (propriétaire à trancher, point 7 de la section 10).

### 6.4 Rejeu et idempotence

- Chaque mutation porte un `mutation_id` (UUID) créé sur l'appareil. `sync_mutations` (à créer) garde `(user_id, device_id, mutation_id)` unique, le résultat, la date. Conservation 35 jours (même durée que le journal).
- Si la réponse se perd (coupure en plein envoi), le client renvoie le même lot : le serveur répond `duplicate` sans rien rejouer. C'est ce qui rend l'envoi sûr même sur réseau instable.
- `device_id` est créé à la première ouverture et déclaré (`sync_devices`, à créer : appareil, utilisateur, date, agent). Pas de lien avec `auth_sessions` en v1 (rapprochement **à étudier**) ; un appareil peut être « retiré » par un administrateur (ses envois sont alors refusés).
- `queued_at` n'est jamais utilisé pour décider d'un conflit ni d'une autorisation.
- Limites par lot et par minute ; si un appareil dépasse, 429 et `Retry-After`.
- Un lot mélangeant plusieurs utilisateurs est impossible : l'utilisateur est celui de la session, pas celui écrit dans le lot.

### 6.5 Quota du stockage local

- Le navigateur plafonne et peut **purger** les données d'un site (surtout sur mobile ; Safari efface les données de scripts de certains sites inutilisés pendant environ 7 jours : **non vérifié ici, à tester sur les appareils visés**). Demander `navigator.storage.persist()` dès que possible.
- `navigator.storage.estimate()` est lu à chaque démarrage : au-delà de 80 % du quota, le centre de synchronisation affiche un avertissement ; à 95 %, les nouvelles créations sont refusées (mieux vaut refuser que perdre).
- Plafonds par table dans la configuration (nombre de lignes, ancienneté), par exemple « les 30 derniers jours » pour un journal. Les lignes propres (déjà synchronisées, sans modification locale) sont évincées en premier ; **jamais** une ligne qui a une mutation en attente.
- L'outbox n'est jamais purgée automatiquement.

---

## 7. Expérience utilisateur

### 7.1 Ce que voit l'utilisateur hors ligne

- **Indicateur global** dans la barre supérieure : `En ligne`, `Hors ligne`, `Synchronisation...`, `À vérifier` (échecs ou conflits). La détection ne se fie pas seulement à `navigator.onLine` (peu fiable) : un échec réseau réel ou un sondage léger toutes les 30 s (`GET /sync/v1/ping`, à créer) décide.
- **Bandeau** discret : « Vous travaillez hors ligne. Dernière mise à jour : il y a 2 h. Vos changements seront envoyés au retour du réseau. »
- Les écrans qui dépendent de fonctions réseau (section 1.3) affichent le bouton désactivé avec le motif, pas une erreur technique.
- Les messages d'erreur réseau bruts (« Http failure response... ») ne s'affichent plus pour les tables synchronisées.

### 7.2 Marqueurs par ligne

| Marqueur | Sens |
| --- | --- |
| Rien | Synchronisée. |
| Horloge | Modification en attente d'envoi. |
| Triangle | Envoi refusé (`rejected`), à corriger. |
| Double flèche | Conflit à résoudre. |
| Cadenas | Bloquée par une autre mutation en échec. |

Les marqueurs viennent de l'outbox (une ligne a-t-elle une mutation `pending`/`failed`/`conflict`). Le même vocabulaire de couleur et d'icône que le reste de l'application ; accessibilité : le marqueur a toujours un libellé texte.

### 7.3 Le centre de synchronisation (écran `/sync`, à créer)

| Zone | Contenu |
| --- | --- |
| État | En ligne ou non, dernière synchronisation réussie, `epoch`, version de schéma, utilisateur. |
| En attente | Liste des mutations (table, action, résumé, date) avec « Envoyer maintenant ». |
| Échecs | Chaque mutation en échec : cause lisible, boutons Corriger / Réessayer / Abandonner. |
| Conflits | Les deux versions côte à côte, champ par champ, boutons Garder la mienne / Prendre celle du serveur / Éditer. |
| Stockage | Utilisation, quota, tables et nombre de lignes, bouton « Libérer de la place » (lignes propres seulement). |
| Maintenance | « Forcer une resynchronisation complète » (conserve l'outbox), « Vider les données locales » (avec avertissement : perte des changements non envoyés, avec export proposé). |

Un nombre de changements en attente s'affiche en pastille sur l'indicateur global, y compris sur l'écran de déconnexion : se déconnecter avec des changements en attente demande une confirmation.

### 7.4 Première ouverture

1. Obligatoirement **en ligne** (connexion, installation du service worker, copie initiale).
2. Écran de progression : « Préparation de votre espace de travail hors ligne » par table, avec le total approximatif (le serveur renvoie le nombre de lignes par table via la même logique que `Prefer: count`, déjà gérée par `Preferences`).
3. Tant que la copie initiale d'une table n'est pas finie, cette table est « non disponible hors ligne ». Aucune demi-copie n'est considérée comme complète (drapeau `ready` par table).
4. Aux ouvertures suivantes, l'application démarre depuis le local immédiatement (même en ligne), puis synchronise en arrière-plan.

### 7.5 Changement de schéma et mise à jour de l'application

Deux sortes de changements :

1. **Schéma du serveur** (nouvelle colonne, table retirée). Le serveur calcule un `schema_version` (empreinte des tables synchronisées et de leurs colonnes, issue du même générateur que `rest:openapi`, utilisé pour `database.types.ts`). Chaque pull l'envoie et renvoie `schema_version_ok`. En cas de différence : la **copie** est jetée et refaite (peu coûteux) ; l'**outbox** reste. Les mutations visant une colonne disparue passent en `failed` avec le motif « incompatible après mise à jour », à décider par l'utilisateur.
2. **Structure de la base locale** (version de l'application). `onupgradeneeded` d'IndexedDB avec des migrations numérotées : le magasin de copie peut être recréé ; **les magasins `outbox`, `conflicts` et `meta` ne sont jamais supprimés par une migration** et chaque évolution de leur format est une transformation testée (tests sur de vraies données d'anciennes versions).

Mise à jour de l'application (service worker) : la nouvelle version est préparée en arrière-plan ; le basculement est proposé à l'utilisateur (« Mise à jour disponible, recharger ») et **retardé tant qu'une synchronisation est en cours**. Un schéma local plus récent que l'application (retour à une ancienne version) force la copie à être refaite et refuse d'ouvrir l'outbox d'un format inconnu (message, aucune perte).

---

## 8. Fichiers et temps réel

### 8.1 Fichiers

Constat : `packages/storage` envoie les fichiers par `POST/PUT object/{bucket}/{path}` ou par le protocole TUS reprenable (`upload/resumable`), plafond de 50 Mo par défaut (`SUPABASE_STORAGE_MAX_FILE_SIZE`). L'objet est lié à des lignes par des métadonnées (`storage_objects`, et, dans le chat, la colonne `attachments`).

| Option | Description | Coût | Reco |
| --- | --- | --- | --- |
| **A. Refuser hors ligne** | Bouton « Joindre » désactivé avec le motif. | Aucun. | **v1.** |
| B. Mise en file d'un fichier | Le fichier (Blob) est stocké dans IndexedDB, envoyé au retour par TUS, puis la mutation qui le référence est libérée (`depends_on`). | Quota local (un fichier peut dépasser le quota), dépendances dans l'outbox, reprise après coupure (TUS le fait déjà). | Étape 7, avec plafond (ex. 10 Mo par fichier, 50 Mo au total) et refus au-delà. |
| C. Mettre le fichier en cache pour lecture hors ligne | Cache API par le service worker, par objet et par version. | URL signées qui expirent (`object/sign`) : cacher la ressource par son identifiant et sa version, pas par l'URL signée ; quota. | Optionnel : « Disponible hors ligne » choisi par l'utilisateur. |

Règle pour B : la mutation qui référence le fichier ne part qu'après l'envoi réussi ; si le fichier est refusé (taille, type : règles du bucket), la mutation passe en `failed` avec la cause. Sans identifiant définitif du fichier, aucun brouillon ne peut le référencer : on réserve un `uuid` côté client pour l'objet (la clé de `storage_objects` est déjà un `uuid`), **à valider** car le serveur génère aujourd'hui la version du fichier (`version uuid`).

### 8.2 Temps réel : reprendre sans rien manquer

Aujourd'hui (`realtime-client`, `README.md`) : un événement de changement arrive sur `private-realtime.user.{id}` ou `private-realtime.{table}`, filtré par RLS. Pusher-js (ou le transport Phoenix qui le remplace, **état non vérifié**) se reconnecte seul et réautorise les canaux (`connectionState$`). Rien ne dit quels événements ont été perdus pendant la coupure, et l'outbox est purgée après 24 h.

**Principe retenu : le temps réel ne transporte plus la donnée, il réveille la synchronisation.**

1. Un événement `postgres_changes` reçu pour une table synchronisée déclenche un pull incrémental (regroupé : un seul pull pour une rafale, après 300 ms de calme).
2. À **chaque** reprise de connexion (`connectionState$` passe à `connected`, évènement `online`, onglet redevenu visible, démarrage) : pull immédiat depuis le curseur, sans se poser la question de ce qui a été manqué.
3. Le curseur du journal (3.5) est la seule vérité : il n'y a **aucun trou possible**, puisque le pull relit tout ce qui est postérieur au curseur, qu'un événement temps réel ait été perdu ou non. La détection de trou devient inutile par construction.
4. En plus : pull de sécurité toutes les 5 minutes en ligne (l'intervalle est configurable ; les événements peuvent être perdus par le serveur aussi : `max_attempts` = 5 dans `config/realtime.php` met des changements « de côté » après 5 échecs).

Variante envisageable plus tard : ajouter `sync_cursor` dans la charge de l'événement (`PayloadBuilder.php`, contenu exact **non vérifié**) pour appliquer l'événement directement quand `cursor_précédent` est contigu et déclencher un pull sinon (détection de trou par comparaison). À éviter en v1 : plus rapide, mais deux chemins d'écriture dans la copie locale à garder cohérents.

Conséquence sur les tables en visibilité `row` : la charge de l'événement peut manquer de colonnes (retirées par `hidden`) ; avec le principe « l'événement réveille, le pull lit », ce problème disparaît.

---

## 9. Plan de livraison par étapes

Chaque étape est livrable et testable seule. La taille est une estimation grossière (S = quelques jours, M = 1 à 2 semaines, L = 3 semaines ou plus).

### Étape 1 : lecture seule hors ligne sur des tables de référence (M)

Résultat visible : on coupe le réseau, on rouvre l'application, on voit les listes `countries`, `categories` et le menu.

| Volet | Contenu |
| --- | --- |
| Front | Service worker Angular (`@angular/service-worker`, à ajouter) pour la coquille ; base locale `idb` ; couche de lecture dans `DataClient` en « réseau d'abord, repli sur le local » pour une liste blanche de tables ; instantané de session local dans `AuthClient` ; indicateur En ligne / Hors ligne ; `error.interceptor.ts` adapté (statut 0 n'est pas une déconnexion). |
| API | Aucun changement (on réutilise `GET /rest/v1/{table}` avec pagination ; copie complète à chaque retour). |
| Package | Aucun. |
| Test d'acceptation | (1) connexion, ouverture de `countries` ; (2) réseau coupé (mode avion simulé, test Playwright ou équivalent) ; (3) rechargement : l'application s'ouvre, la liste apparaît avec le bandeau « hors ligne » ; (4) réseau rétabli : la liste se met à jour d'un ajout fait entre-temps par un autre utilisateur. |
| Risque | **Moyen** : cache du service worker et ouverture hors ligne avec cookie HttpOnly (gardes de routes), mise à jour de l'application. |

### Étape 2 : journal de synchronisation et pull incrémental (L)

Résultat visible : les mêmes écrans, mais le rafraîchissement ne retélécharge plus tout ; une ligne supprimée ou devenue invisible disparaît de l'écran hors ligne au retour.

| Volet | Contenu |
| --- | --- |
| API / package | Nouveau `packages/sync` (à créer) : tables `sync_changes`, `sync_meta` (époque), déclencheur de capture avec `(xid, seq)`, route `POST /sync/v1/pull` (copie initiale, incrémental, `410 cursor_expired`), tâche de purge (35 jours), configuration des tables synchronisées ; `backup:restore` change l'époque. |
| Front | Moteur de pull, curseur dans `meta`, passage au « local d'abord » pour les tables synchronisées, pull déclenché par le temps réel (8.2) et par la reprise du réseau. |
| Test d'acceptation | Tests PHP : transaction longue validée en retard (aucun changement raté), suppression -> `remove`, ligne devenue invisible sous RLS -> `remove`, curseur trop vieux -> 410, changement d'époque. Test navigateur : A hors ligne 1 h, B crée/modifie/supprime, A revient : copie identique à `GET /rest/v1`. |
| Risque | **Élevé** : c'est la partie délicate (ordre de validation, RLS, durée de conservation). À prototyper d'abord sur une table. |

**Réalisé (étape 2) et écarts avec la conception ci-dessus (marqués ÉCART).**

- `packages/sync` (comme `packages/graphql`) : tables `sync_changes` et `sync_meta`, fonction `sync.capture_changes()` (SECURITY DEFINER), commandes `sync:install`, `sync:prune` (planifiée à 03:15), `sync:epoch`.
- Curseur : `(xid, seq)`, `xid` = `pg_current_xact_id()` (xid8) de l'écrivain ; une lecture ne remet que les entrées dont `xid < pg_snapshot_xmin(pg_current_snapshot())`, triées par `(xid, seq)`. Jeton opaque (base64url JSON) portant l'époque et une empreinte de la liste de tables.
- ÉCART : route `GET /sync/v1/pull?tables=&cursor=&limit=` (et non `POST`), lecture seule, la liste de tables est liée au curseur.
- ÉCART : curseur trop vieux ou autre époque : réponse **200** avec `resync: true` (et non `410`). « Trop vieux » = avant la marque `pruned_through` (dernière entrée supprimée par la purge), pas une date.
- Copie initiale : une page = une table, par clé primaire ; le curseur de reprise porte la position `(B, 0)` prise AVANT la première page (`B` = borne ci-dessus) ; la dernière page renvoie `has_more: true` pour imposer le rejeu depuis `B`. Un curseur au repos avance jusqu'à `(B, 0)` pour ne pas vieillir.
- ÉCART : l'époque est DÉRIVÉE (valeur de `sync_meta` + oid de la base + identifiants des restaurations `completed` de `database_restore_requests`, écrites par le compagnon APRÈS la restauration), car une restauration remet aussi `sync_meta` en arrière. `backup:restore --force` fait `sync:epoch --rotate`. `production/` n'est pas modifié.
- TRUNCATE d'une table : entrée `T`, `resync: true` (`reason: truncated`).
- ÉCART (revue de sécurité) : le mécanisme `removed` de 3.6 ne vaut que pour les tables déclarées `shared` dans `sync.tables` (tout appelant connecté voit toutes les lignes : référentiels). Pour une table `row_scoped` (défaut), la réponse ne nomme AUCUNE clé de ligne non renvoyée : seulement `upserts` (lignes visibles) et `sweep: true` quand la page contenait des clés supprimées ou non renvoyées ; le client demande alors lui-même à la Data API (`GET /rest/v1/{table}?select=<pk>&<pk>=in.(…)`, par 200, sur le primaire) lesquelles de SES clés existent encore et retire les autres (balayage, une fois par table et par cycle, dû tant qu'il n'a pas réussi). Cela anticipe le balayage de l'étape 6 côté client. L'autorisation d'index de la Data API est exécutée pour chaque table à chaque pull, même pour une page de seules suppressions.
- ÉCART : le curseur est signé (HMAC-SHA256 avec la clé de l'application, lié à l'appelant) ; un curseur absent de signature, altéré, d'un autre appelant, ou de position impossible, reçoit `resync: true` (`reason: invalid_cursor`). Index `(table_name, xid, seq)` sur le journal.
- Pas encore : `row_version`, `changed_by`, `depends_on_visibility`, balayage `/sync/v1/visible` (étape 6), push (étape 3). Un `removed` révèle la clé d'une ligne modifiée que l'appelant ne voit pas (limite déjà décrite en 3.6).
- Front : copie par table (magasin `rows`, état dans `meta` sous `sync:<table>`), lecture hors ligne depuis cette copie pour les requêtes simples (égalité, comparaisons, `in`, `is`, tri sur colonnes simples, `limit`/`offset`, `count`), sinon repli sur la copie par requête de l'étape 1. Le mode « local d'abord » en ligne n'est PAS fait : en ligne, le réseau répond toujours.

### Étape 3 : file d'attente et envoi idempotent pour modifier des lignes existantes (L)

Résultat visible : on modifie une catégorie hors ligne, le marqueur « en attente » apparaît, au retour du réseau il disparaît.

| Volet | Contenu |
| --- | --- |
| API / package | `POST /sync/v1/push`, table `sync_mutations`, `sync_devices`, passage par `TablePipeline` + `Writer` en sous-transaction par mutation, statuts `applied/duplicate/rejected/gone`, colonne `row_version` + déclencheur sur la table pilote, stratégie « dernier qui écrit gagne ». |
| Front | Outbox, fusion des modifications de la même ligne, verrou entre onglets, marqueurs par ligne, envoi automatique. |
| Test d'acceptation | Rejeu du même lot deux fois (aucun doublon) ; coupure au milieu d'un lot ; refus de validation conservé en `failed` ; compte sans droit -> `rejected` ; ordre de l'outbox respecté. |
| Risque | **Moyen** : piloter `Writer` ligne par ligne et capter les `HookResponded` (non vérifié). |

**Réalisé (étape 3) et écarts avec la conception ci-dessus (marqués ÉCART).**

- Seulement la MODIFICATION de lignes existantes. Ni création, ni suppression, ni fusion par champ, ni file de résolution manuelle (étapes 4 et 5).
- `POST /sync/v1/push`, corps `{"mutations": [{id, table, key, changes, base}]}` ; réponse 200 `{"results": [{id, status, ...}]}` avec `applied` (`row`, `noop`), `duplicate` (`outcome` : ce qui fut répondu la première fois), `conflict` (`columns`, `server`), `rejected` (`error` : `code`, `message`, `details`, `hint` de la Data API), `gone`. Un 4xx / 5xx de lot (401, 403, 413, 400, 429, 503) = rien n'est gardé.
- Chaque mutation passe par `TablePipeline` + `Reader::targets` + `Writer::update` (Form Request, policy, hooks, RLS) dans un SAVEPOINT propre ; un refus devient `rejected` sans défaire les autres. Une erreur serveur inattendue (5xx) abandonne le lot entier (503, mêmes identifiants au renvoi).
- ÉCART : pas de `sync_devices`, pas de `device_id` ni de `batch_id` (l'identifiant de mutation, un UUID, suffit à l'idempotence, et il est lié à l'utilisateur de la session). Pas de colonne `row_version` : le conflit se décide en comparant la valeur de base aux valeurs courantes des colonnes modifiées (la règle par défaut est le « rejet si changé », par colonne, au lieu de `base_version`).
- ÉCART : le registre `sync_mutations` (id uuid unique, user_id, table, clé, résultat json) enregistre aussi `conflict`, `rejected` et `gone` (un rejeu rend le même verdict) ; l'`applied` est écrit dans le savepoint de la mise à jour. Conservation 45 jours (`sync.push.retention_days`), purgée par `sync:prune`. Un identifiant d'un autre utilisateur, ou réutilisé pour une autre ligne, est `rejected` (`SYNC010`), jamais `duplicate`.
- Règle de conflit : colonne inchangée sur le serveur → appliqué ; déjà à la valeur voulue → `applied` + `noop` ; autre valeur → `conflict`, RIEN n'est écrit (aucune application partielle), la réponse porte les valeurs du serveur. `last_write_wins` (`true` ou liste de colonnes) dans `sync.push.tables.<table>` saute la vérification.
- Une table n'accepte les envois que si elle est dans `sync.push.tables` (lecture seule par défaut). Seule `categories` (pilote : petite table d'administration, `CategoryRequest` et `CategoryPolicy` existent) avec les colonnes `name`, `icon`, `navigation_type`, `order`. Une colonne hors de la liste modifiable du modèle (fillable, ni cachée, ni clé, ni horodatage) et de `columns` est REFUSÉE, jamais ignorée.
- Limites : 50 mutations, 256 Ko, 30 colonnes par mutation, 30 lots par minute et par compte (limiteur placé APRÈS l'authentification).
- Front : magasin `outbox` (migration 4, jamais vidé par une déconnexion, un changement d'utilisateur ou « vider la copie » sauf le bouton qui prévient), `OutboxService` (file, fusion des modifications d'une même ligne en gardant la base d'origine, retour en arrière), `PushService` (envoi en lots, mêmes identifiants après un échec réseau, attente exponentielle plafonnée à 5 min, rien onglet caché, jamais pendant `offlineSession` ni avec une déconnexion due, un onglet à la fois par `navigator.locks`), puis tirage. Un tirage ne reprend jamais une modification en attente (elle est superposée aux lignes reçues).
- Déconnexion voulue par la personne (menu utilisateur) : confirmation « N modifications non synchronisées seront perdues », puis abandon. Session terminée autrement (401, verrouillage, période hors ligne dépassée) : la file est conservée, liée à son utilisateur ; un autre utilisateur ne la voit ni ne l'envoie ; le même (ids comparés en texte) la retrouve et elle part.
- ÉCART : si une base plus récente (retour en arrière de l'application) contient une file non vide, l'ouverture est refusée au lieu de supprimer la base.

### Étape 4 : création hors ligne et suppressions (M)

Résultat visible : créer une catégorie hors ligne, l'utiliser dans une liste, la voir persister au retour.

| Volet | Contenu |
| --- | --- |
| API | `POST /sync/v1/id-blocks`, table `sync_id_blocks`, contrôle de la clé reçue, chemin de création qui pose la clé après validation, suppression logique ou `D` du journal. |
| Front | Réserve de clés par table, épuisement géré, dépendances (`depends_on`) dans l'outbox, suppression d'une création jamais envoyée. |
| Test d'acceptation | Deux appareils créent hors ligne dans leurs blocs, aucune collision ; création + modification + suppression avant envoi : aucune trace côté serveur ; création d'une ligne enfant d'une ligne elle-même créée hors ligne. |
| Risque | **Moyen** : séquence PostgreSQL et clé fournie par un appelant (modèles sans clé remplissable). |

**Réalisé (étape 4) et écarts avec la conception ci-dessus (marqués ÉCART).**

- Création et suppression hors ligne sur les tables listées dans `sync.push.tables.<table>.operations` (`update` seul par défaut). Pilote : `categories` (`update`, `insert`, `delete`, clé entière → plages réservées). Une table de test à clé UUID (`offline_items`, suppression logique) prouve le chemin UUID ; aucune table produit n'est ajoutée.
- ÉCART : `POST /sync/v1/reserve` `{table, count}` (et non `/id-blocks`), table `sync_id_blocks` `(user_id, table_name, ids bigint[], used_ids bigint[], created_at, expires_at)`. Pas de `device_id` : le bloc appartient au COMPTE de la session. La réponse nomme ce compte (`user`), le client la jette si ce n'est pas celui qu'il a capturé avant l'envoi.
- Pas de collision : chaque id vient de `nextval()` de la séquence de la table (atomique, jamais redonné, non annulé par un rollback). La séquence a déjà dépassé le bloc quand il est remis ; un insert en ligne reçoit une valeur plus grande. ÉCART : le bloc est une LISTE d'ids, pas un intervalle (un insert en ligne peut prendre une valeur entre deux des nôtres). Un id d'un bloc expiré est brûlé : le bloc est refusé après `expires_at` (60 jours, plus que la session maximale), puis supprimé par `sync:prune` ; la séquence ne recule jamais.
- Bornes : 100 ids par requête, 500 ids non dépensés par compte et par table, 1000 ids par 24 h, 10 requêtes par minute (limiteur après l'authentification), verrou consultatif par (compte, table) pour que deux requêtes ne passent pas ensemble les plafonds. Le droit `create` de la politique de la table est demandé AVANT de toucher la séquence. Ce que révèlent les ids : la position de la séquence (le nombre approximatif de lignes créées, y compris invisibles) ; limité aux comptes qui peuvent créer dans la table, aux plafonds ci-dessus, et acceptable pour des référentiels. Aucun point d'entrée ne liste les blocs. Une réponse perdue brûle son bloc (compté dans les plafonds).
- `insert` `{id, kind, table, key, values}` : la clé n'est jamais dans `values` (colonne clé refusée comme non modifiable). Une clé entière doit appartenir à un bloc non expiré DU COMPTE et non dépensé (un `UPDATE` verrouille la ligne du bloc : deux dépenses concurrentes s'attendent) ; toute autre situation (jamais réservé, à un autre, expiré, déjà dépensé) répond le même `SYNC050`. Une clé UUID doit être un UUID v4 ou v7 canonique ; une collision est un `rejected` (violation de clé), jamais un écrasement. La clé est posée par `Writer::insertWithKey` (écouteur `creating` du modèle, après le remplissage et les hooks, pour la seule ligne annoncée) : Form Request, politique, `fillable` et hooks sont ceux de `POST /rest/v1/{table}`. Un insert refusé défait aussi la dépense de l'id (savepoint) ; le client, lui, ne le remet pas dans sa réserve.
- `delete` `{id, kind, table, key, base?}` : visibilité d'abord (`gone` : absente ou invisible, une seule réponse), puis l'autorisation `delete` (`rejected` si la ligne est vue mais non supprimable), PUIS la comparaison de `base` (colonne différente ou non exposée → `conflict` avec la ligne du serveur, rien n'est supprimé). Suppression logique si le modèle l'utilise ; une ligne déjà dans la corbeille que l'appelant peut voir et supprimer répond `applied` + `noop`.
- Ordre : le lot est appliqué dans l'ordre reçu. Un `insert` en `rejected`/`conflict` marque sa clé : les mutations suivantes du même lot sur cette clé répondent `rejected` `SYNC070` (détails = id de l'insert), non enregistré au registre. `sync_mutations.kind` est ajouté ; un id rejoué sous un autre `kind` est `SYNC010`. Rejeu : `duplicate` avec le résultat d'origine, jamais une seconde ligne.
- Front : migration 5 (`idpool`), réserve par utilisateur et par table (`IdPoolService`, rechargée en ligne sous 20 ids et à la connexion, par blocs de 50), vidée avec la copie à la déconnexion et au changement d'utilisateur. Réserve vide hors ligne : la création échoue (`outbox.pool_empty`), aucun id inventé. Fusion : modification d'une ligne dont la création n'est pas partie → intégrée à la création ; suppression d'une ligne dont la création n'est pas partie → les deux disparaissent (l'id n'est pas rendu) ; modification(s) puis suppression → UNE suppression portant la base ORIGINALE ; suppression simple → base = colonnes scalaires de la ligne. Une création partie (`sending`) n'est pas annulable : la suite part derrière elle. Un refus de création retire la ligne optimiste et rejette ce qui en dépendait (`SYNC070`) ; un refus de suppression remet la ligne. Un conflit de suppression propose « Supprimer quand même » (renvoi sans base) ou « Garder la ligne du serveur ». `gone` sur une suppression vaut `applied`.
- Non vérifié ici : essai dans un vrai navigateur, ligne enfant d'une ligne créée hors ligne (`depends_on` explicite non fait : l'ordre de l'outbox et `SYNC070` suffisent pour la même clé), balayage d'une table `row_scoped` qui retirerait une ligne optimiste non encore envoyée (sans effet pour `categories`, table `shared`).

### Étape 5 : conflits, fusion par champ et centre de synchronisation (L)

Résultat visible : écran `/sync` complet ; deux appareils modifient la même ligne, le conflit s'affiche et se résout.

| Volet | Contenu |
| --- | --- |
| API | Fusion par champ (`base_values`), statut `conflict` avec `server_row` et `conflicting_fields`, stratégie déclarée par table. |
| Front | Écran « centre de synchronisation » (7.3), comparaison champ par champ, résolutions, export de l'outbox. |
| Test d'acceptation | Champs différents modifiés des deux côtés -> fusion automatique ; même champ -> conflit, aucune écriture ; suppression contre modification -> conflit ; résolution « garder la mienne » applique la valeur ; rien de perdu en cas d'abandon. |
| Risque | **Moyen** : surtout l'UX ; la logique serveur est simple une fois `base_values` en place. |

**Réalisé (étape 5) et écarts avec la conception ci-dessus (marqués ÉCART).**

- Fusion par champ sur la MODIFICATION (serveur), par colonne : valeur du serveur == `base` → appliquée ; déjà à la valeur voulue → rien à écrire (`unchanged`) ; autre valeur → conflit POUR CETTE COLONNE. Configuration `sync.push.tables.<table>` : `merge` (`strict`, défaut = tout ou rien comme avant ; `fields`), `merge_columns` (`[colonne => strict|fields]`, une colonne `strict` en conflit ramène tout le mutation en conflit), `groups` (`[[a, b]]` : un conflit sur un membre modifié par la mutation fait conflit de tout le groupe, rien n'en est écrit), `last_write_wins` inchangé. `sync.push.max_conflicts` (30) borne le détail renvoyé. `categories` passe en `merge: fields`.
- Réponse `merged` : `{status, applied: [colonnes écrites], unchanged: [colonnes déjà à la valeur voulue], conflicts: {colonne: {mine, server, exposed}}, row}`. Si rien ne peut être écrit : `conflict` (`columns`, `server`) qui porte en plus `conflicts`. `exposed: false` = la Resource ne montre pas la colonne à l'appelant : pas de valeur. Seul ce qui est écrit passe par le Form Request (une mise à jour partielle refusée → `rejected` en bloc, rien appliqué). L'autorisation `update` reste décidée AVANT toute comparaison. Registre : `merged` = `{status, applied, conflict_columns}` (noms de colonnes, jamais de valeur ni de ligne) ; un rejeu rend `duplicate` + `merged` avec `conflicts` et `row` relus pour l'appelant (ligne devenue invisible : `row: null`, `server: null`, `exposed: false`), sans rien réappliquer.
- ÉCART : `CategoryRequest::updateRules` met `name` en `sometimes` (avant : `required`, donc un PATCH de l'icône seule était déjà refusé en 422 par la Data API). Sans cela une fusion qui n'écrit que `icon` serait toujours refusée.
- Appareil : une réponse `merged` retire de l'entrée les colonnes appliquées (`changes`/`base` ne gardent que les conflits, `merged` = colonnes passées, `server` = valeurs du serveur), met la ligne locale à celle du serveur avec le reste de la modification posé dessus, et note l'envoi dans l'historique. Résoudre (`OutboxService.resolve`) : par colonne « la mienne », « celle du serveur » ou une valeur saisie (colonnes de `OUTBOX_COLUMN_TYPES` seulement, même contrôle côté serveur) ; une colonne qui prend la valeur du serveur quitte la mutation ; ce qui reste part en UNE nouvelle mutation (nouvel id) dont la `base` est la valeur du serveur affichée. Les colonnes d'un groupe (`OUTBOX_GROUPS`, à garder identique à la config) prennent le même côté, jamais une valeur saisie. Une colonne que le serveur ne montre pas ne peut être réglée que « celui du serveur ». Ligne devenue inaccessible : abandon seulement.
- Centre de synchronisation (`sync-center.component.ts`, dans l'écran Synchronisation) : compteurs (en attente, en envoi, fusionnés avec conflits, conflits, refusés, envoyés récemment), listes, motif de refus en phrase traduite (`rejection-messages.ts`, repli sur le message du serveur, interpolé jamais en HTML), « Réessayer » (envoi immédiat d'une entrée en attente qui a échoué sur le réseau ; remise en file sous un nouvel id d'un refus transitoire : `SYNC090`, `40001`, `40P01`, `55P03`, `57014`, `53300`, jamais une création), « Abandonner » avec confirmation, pastille « à traiter » sur l'entrée des réglages et sur le lien du bandeau. Historique : magasin `history` (migration 6, plafond 50 par utilisateur, valeurs courtes sans objets, vidé avec la copie, lié à l'utilisateur).
- ÉCART : pas d'écran `/sync` séparé ni d'export de l'outbox (le centre est la section de l'écran Synchronisation existant) ; pas de zones Stockage / Maintenance nouvelles. Une suppression en conflit garde le comportement de l'étape 4 (supprimer quand même / garder la ligne du serveur). Les conflits « stricts » (tables non fusionnantes) se règlent aussi colonne par colonne.
- Non vérifié ici : essai dans un vrai navigateur ; le groupe n'est testé qu'avec une configuration de test (aucun groupe en production) ; un groupe dont un membre n'est pas dans la mutation n'est pas protégé (la base de ce membre est inconnue).

### Étape 6 : sécurité de bout en bout et visibilité transitive (M)

Résultat visible : expiration propre, compte suspendu, effacement local, quota.

| Volet | Contenu |
| --- | --- |
| API | Balayage `POST /sync/v1/visible` et `depends_on_visibility`, retrait d'un appareil, limites de débit, réponse « compte suspendu ». |
| Front | Plafond hors ligne, verrouillage, gestion du 401 sans perte, reconnexion d'un autre utilisateur, effacement sur compte suspendu, surveillance du quota, `storage.persist()`. |
| Test d'acceptation | Session expirée avec 20 mutations en attente puis reconnexion : toutes envoyées ; autre utilisateur : rien envoyé ; compte banni : rien appliqué, données effacées selon réglage ; sortie de visibilité par changement d'une table liée : lignes retirées au balayage. |
| Risque | **Moyen** : nombreux cas limites ; test sur appareils réels (quota, purges mobiles). |

**Réalisé (étape 6) et écarts avec la conception ci-dessus (marqués ÉCART).**

- Compte qui change pendant l'absence. Serveur : le middleware `RefusalReason` (packages/sync, placé AVANT `rest.errors`) ajoute `reason` (`blocked`, `banned` + `banned_until`, `signed_out`, `forbidden`) et l'en-tête `X-Sync-Refusal` à tout 401/403 de `pull`, `push` et `reserve` ; rien n'est appliqué, inscrit au registre ni réservé (testé). Appareil (`AccountStateService`, `account-state.ts`) : `blocked` / `banned` effacent la copie, l'instantané de session, la réserve d'identifiants, l'historique ET la file de cet utilisateur, terminent la session ici et affichent UN message (`offline.account.*`) avec le nombre de modifications supprimées ; ces modifications ne sont ni conservées lisibles, ni jamais envoyées plus tard. ÉCART avec 6.2 : pas d'option « geler » ni d'export avant effacement (point 8 de la section 10 : effacement). `signed_out` (401) : inchangé (étape 3), l'intercepteur termine la session, la copie part, la file reste liée à son utilisateur. `forbidden` sur un pull d'une table : `revokeTable` retire ses lignes, son état, ses identifiants, et passe ses modifications en `rejected` (`table_forbidden`) ; les autres tables continuent. Aucune boucle : un envoi suspendu (`paused`) n'est plus relancé par l'effet de la file, un compte suspendu n'est plus tiré ni poussé.
- Balayage de visibilité (tables `row_scoped`) : le pull porte `visibility` par table et `server_time` ; le balayage part sur `sweep` ET au moins toutes les 6 h (`SWEEP_INTERVAL_MS`, temps de confiance), par paquets de 200 clés, 10 requêtes au plus par table et par passage (`SWEEP_MAX_CHUNKS`), reprise exacte (`sweepAfter`, écrit avec chaque paquet), arrêt sur 429/5xx. Il ne demande pas, et le magasin refuse de supprimer (`keepLive`), une ligne qui a une modification en file (création optimistique non envoyée comprise) : c'est la modification qui décide. ÉCART : pas de route `POST /sync/v1/visible` ni de `depends_on_visibility` : le contrôle passe par la Data API avec les droits de l'appelant (déjà le cas depuis l'étape 2), borné côté client et par le limiteur `api` (120 par minute et par compte). Fixture réelle : `offline_notes` (RLS `auth.uid() = owner_id`), test de bout en bout `SyncRowScopedSweepTest`.
- Stockage : `StorageBudgetService`. Budget 40 Mo de copie (20 Mo par table), mesuré par table ; `estimate()` / `persist()` (demandé une fois, bouton dans le centre) ; au-delà de 80 % du budget ou du quota du navigateur, ou sur `QuotaExceededError`, ordre fixe : copies par requête et réponses HTTP, historique, puis tables les moins récemment utilisées (une table dont chaque ligne porte une modification en file est sautée) ; JAMAIS la file, la réserve d'identifiants, le drapeau de déconnexion due ni l'instantané. Une table abandonnée n'est pas recopiée avant 1 h. À 95 % du quota (ou budget plein) les nouvelles écritures hors ligne sont refusées. File plafonnée à 500 modifications et 5 Mo (une modification d'une ligne déjà en file s'y joint) : « trop de modifications en attente, reconnectez-vous ». Historique : 50 par utilisateur et 30 jours. Bloc « Stockage » dans le centre de synchronisation.
- Temps : `ServerClock`. Référence = `server_time` des réponses de pull, push et reservation, puis `performance.now()` (monotone) ; enregistrée toutes les 30 s et au masquage de la page ; au rechargement, le temps écoulé de l'horloge de l'appareil n'est ajouté que s'il est positif. S'en servent : copies par table et par requête (7 jours), instantané de session, réserve d'identifiants (expiration du serveur, 60 jours), âge des modifications, intervalle de balayage. Une modification en file depuis plus de 45 jours (`OUTBOX_STALE_DAYS`, rétention du registre) n'est jamais envoyée toute seule : « trop ancienne », « envoyer quand même » ou abandon. Limites : horloge avancée = fenêtres raccourcies (sens sûr) ; temps réel écoulé page fermée avec une horloge fausse non compté avant le prochain contact avec le serveur ; un appareil qui n'a jamais joint le serveur n'a que son horloge. Le serveur reste juge de la session et de chaque identifiant.
- Hygiène d'appareil partagé : les magasins vidés avec la copie sont dérivés de la liste des magasins (`KEPT_WITH_COPY` = `meta` et `outbox` seulement) : un magasin ajouté plus tard est vidé par défaut ; test sur la base ouverte. Le cache du service worker ne garde aucune réponse d'API (chemins, `.json` hors `/assets/`, `Cache-Control: no-store|private`), testé. Aucun secret persisté : liste blanche de l'instantané + filtre de noms, testé. Les entrées de file d'un ancien format sont normalisées à la lecture ; les files d'AUTRES utilisateurs de plus de 90 jours sont supprimées à la connexion.
- Limites d'abus : trois limiteurs distincts après authentification (`sync` 120, `sync-push` 30, `sync-reserve` 10 par minute et par compte, en plus de `api`) ; le limiteur du pull passe APRÈS l'authentification (il était avant) ; `sync:prune` (planifié) couvre journal, registre et blocs d'identifiants, un test par table ; `php artisan sync:status [--json]`.
- Centre de synchronisation : une suppression refusée ou en attente montre le nom de la ligne (colonne `name`, `title`, `label`...) et le motif, plus la liste de toutes les colonnes vides.
- Revue de sécurité de l'étape 6 : un refus de compte n'efface que la copie de l'utilisateur POUR QUI la requête est partie (utilisateur et compteur d'effacement capturés avant l'envoi, y compris dans l'intercepteur) ; l'intercepteur ne lit une suspension que sur l'API de l'application (`isTrustedTarget`) ; seule une modification vraiment sur le point de partir (en attente ou en envoi, pas trop ancienne) protège sa ligne d'un balayage ou d'un allègement : un conflit ou une modification trop ancienne ne la fige plus, la ligne part avec le serveur et l'entrée devient « ligne plus accessible » (abandon seulement) ; `localStorage` / `sessionStorage` : les clés personnelles (`local-state.ts`) sont retirées avec la copie, le reste est une liste blanche testée ; le service worker ne garde ni réponse redirigée ni navigation non HTML.
- Non fait / non vérifié : essai dans un vrai navigateur ; `server_time` n'est pas dans la réponse de `/api/authenticate` (le premier pull suit la connexion) ; retrait d'un appareil par un administrateur (`sync_devices` n'existe pas) ; chiffrement par code ; Safari / mobile (éviction) non essayés.

### Étape 7 : fichiers, enregistrements de modules et chat (M à L)

Résultat visible : joindre un fichier hors ligne (jusqu'à un plafond), remplir un formulaire de module hors ligne.

| Volet | Contenu |
| --- | --- |
| API / package | Exposer les enregistrements de modules au mécanisme de synchronisation (aujourd'hui routes dédiées : `routes/api.php`) ; décision sur le chat (3 options en section 10) ; TUS pour la file de fichiers. |
| Front | Files de fichiers en IndexedDB avec plafonds, dépendances avec les mutations, option « disponible hors ligne ». |
| Test d'acceptation | Fichier de 5 Mo mis en file puis envoyé après reprise ; reprise après coupure en cours d'envoi ; fichier trop gros refusé avec message. |
| Risque | **Élevé** : adapter des modules qui n'utilisent pas la Data API, quotas locaux. |

**Réalisé (étape 7) et écarts avec la conception ci-dessus (marqués ÉCART).** Faits : les enregistrements de modules (A) et la reprise du temps réel (C). Pas faits : la file de fichiers et la lecture de fichiers hors ligne (B), le chat (D). Voir « État final » : tout a été fait ensuite (fichiers hors ligne, puis chat hors ligne).

*Enregistrements de modules (A).*

- Choix : option (1), mais sans passer par la Data API. `module_records` est une table synchronisée « servie par l'application » : `packages/sync` gagne un contrat `SyncSource` (`Source/SyncSource.php`, registre `sync.sources`, table => classe) que `TableReader`, `PushService`, `ReservationService` et `SyncTables` consultent AVANT le registre de la Data API ; `App\Sync\ModuleRecordsSource` l'implémente. Le journal, le curseur signé, le registre (`sync_mutations`), les blocs d'identifiants, le contrôle de lot, la limite de débit et les réponses (`applied`, `merged`, `conflict`, `rejected`, `gone`, `duplicate`) sont ceux des autres tables. Raison : exposer `module_records` dans `rest.resources` ouvrirait `/rest/v1/module_records` en écriture, contournant `ModuleRecordValidator` ; l'option (2) (adaptateur sur l'appareil) ferait juger l'appareil au lieu du serveur et dupliquerait outbox, registre et fusion.
- Même juge que les routes : `App\Services\Modules\ModuleRecordAccess` (extrait de `ModuleRecordController`, que le contrôleur utilise maintenant) décide module activé, rôles, module géré, action `create` / `edit` / `delete` du module, créateur ou administrateur ; `ModuleRecordValidator` valide le document RÉSULTANT. La RLS de `module_records` s'applique en plus (tout tourne sous le rôle de l'appelant). Test de parité : la même charge est acceptée ou refusée, avec les mêmes champs nommés, par la route et par le push.
- ÉCART : une ligne voyage À PLAT : `id`, `module_id`, `created_by`, `created_at`, `updated_at` et une colonne `data__<clé du champ>` par champ que le module DÉCLARE maintenant. Une mutation nomme ces mêmes colonnes : le contrôle de conflit, la fusion par colonne (`merge: fields`) et la résolution de l'étape 5 s'appliquent donc aux CLÉS du document, jamais au JSON entier ; deux personnes qui modifient des champs différents d'un même enregistrement fusionnent. Une clé que le schéma ne déclare plus n'est jamais envoyée. Une valeur peut être une liste de valeurs simples (multi-sélection, 100 éléments au plus, seulement pour les tables de `sync.sources`).
- Visibilité : `row_scoped` (la visibilité d'un enregistrement suit les rôles et l'état du module : jamais la même pour tous) ; le pull ne nomme aucune clé qu'il ne renvoie pas, le balayage est fait par l'appareil. ÉCART : la table n'étant pas dans la Data API, le balayage passe par `GET /sync/v1/visible?table=&keys=` (200 clés, limiteur `sync`, réservé aux tables de `sync.sources`, 404 sinon), qui ne répond que sur les clés demandées. ÉCART : pas de pull « par module » : tous les enregistrements des modules que le compte peut ouvrir sont copiés (budget de la copie : 20 Mo par table, étape 6) ; la copie d'un module fermé à un rôle disparaît au balayage (testé).
- Écriture : création (`insert`) avec une clé de la réserve (`POST /reserve {table: module_records}`, autorisé si au moins un module laisse créer) ; le module est donné par `scope` (le slug), le créateur est le compte ; modification et suppression par la clé. Un module supprimé, désactivé, fermé au rôle ou non géré : réponse unique « module plus disponible » (`SYNC080`) pour une création, `gone` pour un enregistrement ; un champ retiré ou renommé pendant l'absence refuse la mutation entière en nommant les champs (`SYNC081`) ; un type changé est jugé par le nouveau type (`PT422`). L'autorisation (action du module, créateur ou administrateur) est décidée AVANT toute comparaison. Le registre ne garde aucune valeur d'enregistrement (testé).
- Appareil : `module_records` est dans `OFFLINE_TABLES` (pull, balayage, budget, centre de synchronisation) ; `OutboxService.submit` met en file une modification qui ne vient pas de la Data API (même plafond, même fusion, mêmes ids réservés) ; `ModuleRecordsOffline` (core/modules) : lecture locale (filtres et tris sur clés DÉCLARÉES, recherche texte, pagination) quand le réseau échoue ou hors ligne, écritures de la page module mises en file sous les mêmes conditions que `categories` (réseau d'abord ; file si le réseau échoue ou si l'enregistrement attend déjà). Avant un lot qui contient un enregistrement de module, `PushService` relit le manifeste (changement de rôle ou de champs) et refuse sur l'appareil, avec la raison, une création pour un module que le serveur ne liste plus. La réserve d'ids de `module_records` n'est demandée qu'à un compte qui a un module où il peut créer (sinon le serveur répondrait 403 à chaque connexion). Le centre de synchronisation montre le nom du champ, pas `data__champ`.
- Limites connues : une suppression ne protège pas un champ multi-sélection (la base d'une suppression ne garde que les valeurs simples) ; une modification en file n'est pas re-testée localement contre le nouveau schéma (c'est le serveur qui juge) ; en ligne avec des modifications en attente, la liste du réseau ne montre pas encore les enregistrements non envoyés ; les clés de champ de plus de 57 caractères ne sont pas synchronisées (limite des noms de colonnes d'une mutation) ; la recherche locale ignore la casse alors que la route la respecte. Le déclencheur du journal doit être posé sur `module_records` : `php artisan sync:install module_records` (la migration du paquet le fait à sa création) ; sans lui, rien n'arrive.

*Reprise du temps réel (C).*

- `RealtimeWakeService` : le temps réel ne transporte plus la donnée, il réveille le pull. Retour du socket (`connected` après une coupure) : pull immédiat de toutes les tables ; événement `postgres_changes` d'une table PUBLIÉE : un pull de cette table après 300 ms de calme. L'événement n'est jamais appliqué à la copie ; les abonnements suivent la session (retirés à la déconnexion et au changement d'utilisateur) et un événement d'une autre session est ignoré. Déjà là avant : pull à la reprise du réseau (`online`), à la visibilité de l'onglet, au démarrage et toutes les 5 minutes.
- ÉCART : aucune table synchronisée n'est PUBLIÉE pour le temps réel (`realtime.publications` ne contient que les tables du chat) : s'abonner à une table non publiée serait refusé à chaque connexion. La liste `SYNC_WAKE_TABLES` est donc vide. Pour réveiller sur `categories` ou `module_records` : publier la table (`realtime.publications` + `php artisan realtime:sync`, visibilité `row` pour `module_records`), puis l'ajouter à cette liste. Sans cela le rattrapage repose sur le retour du socket, la reprise du réseau, la visibilité et l'intervalle : aucun trou possible, un retard d'au plus 5 minutes en ligne.

*Fichiers (B et C) : voir la fin de cette section ("Fichiers hors ligne"), qui remplace la version 1 décrite ci-dessous.* Version 1, conservée pour mémoire : *Fichiers (B) : version 1 de la section 8.1 (option A), ÉCART avec l'étape 7.* L'envoi d'un fichier sans réseau est refusé proprement (`StorageFileApi.upload` / `uploadResumable`, code `offline_upload`, message « rien n'a été envoyé et aucun fichier n'a été gardé ») : pas de perte silencieuse. Non faits : la file de fichiers (Blob en IndexedDB, dépendance avec la mutation qui le référence, plafonds, reprise TUS) et la lecture hors ligne d'octets déjà ouverts (« disponible hors ligne », budget séparé). Ils demandent un magasin IndexedDB de plus (migration 7, vidé avec la copie), un second budget dans `StorageBudgetService`, une dépendance explicite entre un envoi de fichier et une mutation (aujourd'hui l'ordre de l'outbox et `SYNC070` ne valent que pour la même clé), et un champ `file` de module qui envoie par le point d'entrée du stockage : une passe dédiée.

*Fichiers hors ligne (B et C), réalisés.*

- Rien à ajouter au serveur : l'objet est déjà nommé par l'appareil (`<dossier>/<uuid>-<nom>`, unicité vérifiée par `ObjectStore::assertCanWrite`, jamais d'écrasement d'un objet d'autrui) ; la référence d'un fichier est donc `bucket/nom`, pas l'`id` de `storage_objects` (que le serveur génère) ni la `version`. Le serveur juge chaque envoi (RLS, plafond et types du bucket). Seul ajout : le bucket `module-files` (migration `create_module_files_bucket`, privé, envois des membres, 10 Mo), car le champ `file` d'un module n'utilisait pas le stockage ; il y envoie maintenant (`module-field.mapper`) et l'enregistrement garde le texte `module-files/<nom>` (`module-file-value.ts`).
- **B, file d'envoi** : IndexedDB version 7, deux magasins neufs (`uploads`, `files`), aucune donnée existante touchée. `uploads` (Blob, utilisateur, état `pending` / `sending` / `failed`, emplacement TUS, octets confirmés) vit et meurt avec l'outbox (`KEPT_WITH_COPY`, vidé par `clearOutbox`, un compte suspendu, une déconnexion confirmée). `UploadQueueService.upload()` remplace l'envoi direct dans le champ `file` : en ligne comme avant, hors ligne ou serveur injoignable le fichier est gardé. Plafonds configurables (`OFFLINE_FILES_CONFIG`) : 10 Mo par fichier, 50 Mo au total par utilisateur, et refus si `navigator.storage.estimate()` laisse moins de 20 Mo libres ou si le budget est plein, avec un message clair (rien n'est gardé). Au retour du réseau `PushService` envoie d'abord les fichiers (TUS, reprise à l'emplacement gardé, nouvel envoi si le serveur a oublié l'upload ; un 409 `duplicate` de taille identique après une réponse perdue vaut « fait »), puis l'outbox.
- **Dépendance** : `OutboxEntry.dependsOn` (ids d'envois). Une écriture qui nomme un fichier encore sur l'appareil passe par la file même en ligne ; `takeBatch` ne la libère qu'une fois l'envoi terminé (et supprimé). **Échec** : un refus du serveur (400, 403, 404, 405, 413, 415, 422) met le fichier en `failed` (message du serveur, octets supprimés) et refuse les changements dépendants (`upload_failed`, modification annulée dans la copie) ; l'abandon par la personne fait de même (`upload_cancelled`). Réseau, 5xx, 429, session : le fichier reste en file, reprise avec attente croissante.
- **C, disponible hors ligne** : `OfflineFilesService`, magasin `files` (vidé avec la copie), clé (bucket, nom), `version` de `object/info` ; jamais une URL signée (`isPlainObjectRef` les refuse). Ouvert hors ligne depuis l'appareil ; en ligne, version comparée puis relecture si elle a changé (et retrait si 403 / 404) ; vérification de tout au retour du réseau ; éviction du moins récemment utilisé au-delà de 200 Mo (configurable). Bascule « Disponible hors ligne » et « Ouvrir » sous le champ `file`.
- Centre de synchronisation : « Fichiers en attente d'envoi » (nom, taille, avancement, état, réessayer / annuler / fermer) et « Fichiers disponibles hors ligne » (taille, retirer) ; le résumé du stockage ajoute les deux totaux.
- Les pièces jointes du chat passent maintenant par cette file (voir « Chat (D), réalisé » : le message attend son fichier). Pas fait : la bascule C n'existe que dans le champ `file` (la page documents n'utilise pas le client de stockage) ; non essayé dans un vrai navigateur hors ligne ni avec une vraie coupure TUS.

*Chat (D), réalisé : le chat hors ligne.*

- **Choix : points d'accès dédiés, pas une `SyncSource`.** Raisons. (1) Le serveur garde LES règles du chat sans rien dupliquer : la même `StoreMessageRequest`, `ResolveAttachments`, `NotifyMentions`, le même limiteur `throttle:chat-messages` (un push de `/sync/v1` aurait son propre limiteur et un contrat colonne par colonne qui ne dit rien des mentions, des pièces jointes résolues, des fils ni de la citation), la RLS et les colonnes figées de la base. (2) Une `SyncSource` aurait demandé un déclencheur de journal sur `chat_messages` (qui réécrit la ligne à chaque réaction : une entrée par réaction), un aplatissement de chaque message en colonnes, une copie générique de TOUS les messages visibles (le contrat ne sait pas dire « les 200 derniers par canal »), un balayage par clés, et une fusion par colonne qui n'a pas de sens pour un texte (un message modifié ailleurs n'est pas un conflit à résoudre). (3) Ce qui sert vraiment est réutilisé : IndexedDB (`offline-store`, `OfflineCache.commit` et son garde de propriétaire), la file d'envoi de fichiers (`UploadQueueService`, dépendance), `PushService` (verrou, reprise après coupure, attente croissante), le centre de synchronisation, le résumé du stockage, l'effacement à la déconnexion. (4) L'idempotence n'a pas besoin d'un registre : une colonne `client_id` (unique par auteur) suffit. La clé primaire, elle, est toujours celle du serveur : l'id range l'historique et avance les marqueurs de lecture, un appareil qui la choisirait pourrait antidater un message (45 jours) et le rendre « déjà lu » pour ceux qui ont lu après lui.
- **Serveur** (`apps/api`, une migration additive : `chat_messages.client_id`) :
  - `POST /api/chat/channels/{channel}/messages` accepte un `client_id` facultatif : un UUID (toute version, aucune fenêtre de date : il ne range plus rien). L'`id` du message est TOUJOURS fabriqué par le serveur (UUID v7 à la réception). Le `client_id` est gardé dans `chat_messages.client_id` (migration `add_chat_message_client_id`, index unique partiel `(user_id, client_id)`, non modifiable par `authenticated` : hors de la liste des colonnes de `UPDATE`). Premier envoi : 201. Même `client_id`, même compte, même canal : **200 et le même message**, sans second message ni seconde notification de mention (réponse perdue, ou deux envois qui se croisent : l'insertion est dans un point de sauvegarde, la violation de clé est relue). Même `client_id` pour **un autre canal** du même compte : **409**. Le `client_id` d'un autre compte ne rencontre jamais celui-ci (l'unicité est par auteur) : rien ne révèle l'existence d'un message de quelqu'un d'autre. L'appartenance au canal est vérifiée AVANT tout, y compris pour le rejeu (un compte retiré du canal reçoit 404 / 403, pas son ancien message). L'ancien nom `id` est accepté comme synonyme de `client_id` pendant une version (les messages déjà en file sur des appareils partent encore) ; la réponse porte `client_id`.
  - `GET …/messages?changed_since=&changed_after=` : le rattrapage. Tout message du canal, réponses comprises, écrit ou modifié (texte, suppression, réaction, épingle) après `(updated_at, id)`, du plus ancien changement au plus récent, par pages (`meta.has_more`), sous la RLS de l'appelant ; `changed_after` départage les changements simultanés (aucune perte, aucun doublon). L'instant est lié avec son décalage horaire (une date nue serait lue dans le fuseau de la session de la base). `with_cursor=1` sur une page ordinaire dit où commencera le rattrapage suivant (`meta.cursor` = le dernier changement du canal, LU AVANT la page) : le curseur vient des lignes, jamais d'une horloge.
  - `MessageResource` gagne `updated_at` (millisecondes). Le marqueur de lecture reste `POST …/read` : il ne recule jamais (c'est la règle « le dernier gagne » : l'id le plus récent l'emporte, dans n'importe quel ordre d'arrivée).
- **Appareil** (`core/offline/chat-offline*.ts`). IndexedDB passe à la **version 8** : trois magasins neufs, rien d'existant touché. `chat_channels` (les canaux dont le compte est membre, avec le curseur de rattrapage de chacun) et `chat_messages` (les messages récents, index par canal) sont des COPIES (vidées avec la copie : déconnexion, changement de compte). `chat_queue` est la FILE (`KEPT_WITH_COPY` : gardée comme l'outbox pour son utilisateur, vidée par `clearOutbox`, par un compte suspendu, par une déconnexion confirmée ; comptée dans `purgeForeignOutbox`). Le résumé du stockage compte les trois (`measure().chat`).
  - **Lire hors ligne** : l'écran garde ce qu'il reçoit (liste des canaux, pages de messages, changements temps réel, fils). Hors ligne ou serveur injoignable, il lit la copie : 200 messages par canal et 30 jours au plus (`CHAT_OFFLINE_CONFIG`), les réponses d'un message gardé viennent avec lui. Remonter plus loin que la copie dit « Les messages plus anciens demandent le réseau » (aucune requête inutile). Épingles lues dans la copie. Réactions et épinglage demandent le réseau et le disent.
  - **Écrire hors ligne** : un message reçoit tout de suite un `client_id` (UUID v7 fabriqué avec l'heure du serveur, `ServerClock`), s'affiche « en attente » (icône horloge) sous cet identifiant, APRÈS tout ce que le serveur tient (`overlayMessages` : un message ne s'affiche jamais deux fois, la copie du temps réel qui porte le même `client_id` remplace l'attente avant même que la file se vide ; la fusion de l'écran dédoublonne par `id` ET par `client_id`). En ligne, il part tout de suite avec ce même `client_id` ; si le réseau lâche en route, il est mis en file SOUS CE MÊME `client_id`. Quand le serveur répond, l'entrée en attente est remplacée par le message du serveur (autre `id`), et tout ce qui visait le message en attente (modification, suppression, marqueur de lecture, réponse, citation) est réorienté vers l'id du serveur. Une réponse du serveur qui REFUSE (422...) est rendue au compositeur, rien n'est mis en file. Modifier ou supprimer son propre message : mis en file de même ; un message jamais envoyé prend la modification dans son texte, et sa suppression l'efface sans rien envoyer ; une modification en attente est remplacée par la suivante. Les règles sont celles du serveur (auteur seul, pas de fenêtre de modification dans le chat aujourd'hui, un message supprimé ne se modifie plus).
  - **Ordre et échecs** : `PushService` envoie les fichiers d'abord, puis la file du chat, dans l'ordre d'écriture. Une entrée qui ne peut pas partir MAINTENANT (serveur occupé, 429, 5xx, fichier pas encore monté) retient les entrées de SON canal derrière elle (l'ordre d'une conversation est gardé) et laisse les autres canaux passer ; une coupure réseau arrête tout et garde l'entrée telle quelle. Un refus définitif (403 retiré du canal, 404 canal ou message disparu, 409 id pris, 422 texte refusé, fichier refusé) met l'entrée en **« non envoyé »** avec la raison, **jamais réessayée seule** : « Réessayer » ou « Supprimer » (dans la conversation et dans le centre de synchronisation). 429 / 5xx : `maxAttempts` (5) essais, puis « non envoyé ». Une suppression de message disparu (404) ou un marqueur de lecture refusé valent « fait ».
  - **Pièces jointes** : `ChatFilesService.upload` passe par `UploadQueueService.upload` (seau `chat-attachments`, chemin `{canal}/{uuid}-{nom}` comme avant). Le message nomme le fichier ; il ne part qu'une fois le fichier monté (il attend tant que le fichier est dans la file d'envoi) ; un fichier refusé met le message en « non envoyé » (`upload_failed`). Le serveur juge chaque envoi (seau, taille, appartenance).
  - **Rattrapage** (`ChatOfflineService.catchUp`, lancé avec chaque synchronisation : retour du réseau, visibilité, toutes les 5 minutes, après un envoi de la file) : une fois le chat ouvert sur l'appareil, il relit la liste des canaux (un canal que le compte a quitté, ou dont il a été retiré, est **balayé avec tous ses messages** : le balayage de visibilité de 3.7, ici sans clés à envoyer puisque la liste du serveur fait foi), puis pour chaque canal lit les changements depuis le dernier vu, par pages de 100 (5 pages au plus, puis relecture des derniers messages du canal si tout a changé). Un 403 / 404 en cours de route balaie le canal. L'écran ouvert prend la copie par fusion sur l'id : ni doublon ni trou (testé), un canal quitté se ferme.
  - **Lu / non lu** : lire un canal hors ligne met le compteur à zéro dans la copie et met en file UN marqueur par canal (le plus récent) ; il part au retour du réseau, le serveur n'avançant jamais un marqueur en arrière.
  - **Centre de synchronisation** : « Discussions en attente » (canal, nature, début du texte en texte brut, état, raison, Réessayer / Supprimer). Le résumé du stockage ajoute « Discussions : taille ».
- **Limites connues** : (1) les réactions, les épingles, la création et la modification de canaux, les membres, la recherche restent EN LIGNE ; (2) une modification mise en file suppose que le message est encore au même auteur et non supprimé : sinon « non envoyé » ; (3) les compteurs « non lus » d'un canal sont ceux du serveur au dernier rattrapage, mis à zéro à la lecture : les messages reçus pendant la coupure ne sont pas comptés avant le retour du réseau ; (4) un message écrit hors ligne se range à l'heure où le serveur le reçoit (l'historique est ordonné par id, fait par le serveur) : en attente il est montré à la fin, dans l'ordre d'écriture, et il ne se glisse jamais avant des messages que d'autres comptes ont envoyés pendant la coupure ; (5) l'aperçu d'une image jointe hors ligne est celui de l'icône (l'objet n'existe pas encore côté serveur) ; (6) le compteur de réponses d'un message est corrigé localement quand une réponse arrive au rattrapage, le serveur le recompte à la prochaine lecture du message ; (7) la journalisation du serveur ne reçoit jamais un texte de message (aucun changement : ce chemin n'a pas de journal) et rien du chat n'est écrit dans la console de l'application ; (8) non essayé dans un vrai navigateur hors ligne ni avec une vraie coupure en cours d'envoi.

---

## 10. Points à décider par le propriétaire

1. **Quelles données doivent marcher hors ligne en premier ?** Recommandation : référentiels (`countries`, `categories`) pour les étapes 1 à 4 ; les enregistrements de modules en étape 7 car c'est le cas d'usage « terrain », mais il faut d'abord les exposer au mécanisme.
2. **Durée maximale hors ligne.** Recommandation : 7 jours, alignée sur `sessions.idle_timeout_minutes`. Plus long (jusqu'à 30 jours) suppose de relever cette limite côté serveur et d'accepter un risque plus grand sur un appareil perdu.
3. **Le chat est-il dans le périmètre ?** Il utilise `/api/chat` (hors Data API) et une visibilité transitive complexe. Recommandation initiale : non en v1. **Décision prise ensuite : oui**, en dernier, par des points d'accès dédiés (voir « Chat (D), réalisé »).
4. **Identifiants.** Recommandation : plages réservées pour les tables existantes, UUID pour les nouvelles (section 4.3). Alternative : tout nouveau en UUID et pas de création hors ligne sur les tables à entier.
5. **Règle de conflit par défaut.** Recommandation : rejet si changé (prudent), fusion par champ pour les enregistrements de modules, dernier qui écrit gagne seulement pour des préférences personnelles. Le propriétaire doit valider la liste table par table.
6. **Bibliothèque de base locale.** Recommandation : `idb` (minuscule). Alternative : IndexedDB brute (zéro dépendance) ou Dexie (plus confortable, plus lourd).
7. **Chiffrement des données sur l'appareil.** Recommandation v1 : aucun chiffrement applicatif, liste blanche de colonnes, effacement à la déconnexion, chiffrement du disque exigé. Chiffrement par code saisi : à ajouter si des données de santé, financières ou personnelles sensibles sont synchronisées. À trancher avant d'ajouter des tables sensibles.
8. **Que faire des données d'un compte suspendu sur l'appareil ?** Recommandation : effacement automatique au retour du réseau, avec export des changements non envoyés proposé avant (si l'administrateur l'autorise). Alternative : gel sans effacement.
9. **Durée de conservation du journal.** Recommandation : 35 jours (supérieure à la session maximale de 30 jours). Plus court force des recopies complètes plus souvent ; plus long coûte du stockage.
10. **Envoi de fichiers hors ligne.** Recommandation : refusé en v1, mis en file avec plafond en étape 7. À confirmer si les photos prises sur le terrain sont indispensables dès le début.

---

## 11. Ce que cette conception ne couvre pas

- **Hors ligne par site** (un serveur local qui continue de servir plusieurs postes d'un même lieu quand la liaison avec le serveur central est coupée, avec réplication vers lui). Décision explicite : étape ultérieure. Ce document pose pourtant les bases (journal avec curseur, idempotence, époque) dont ce mode aura besoin ; il demandera en plus la réplication logique PostgreSQL ou un second système de synchronisation, et la gestion de conflits entre sites.
- **Application mobile native** (Android, iOS) : ici l'application Angular dans le navigateur ou en application web installée (PWA). Un client natif aurait besoin d'un stockage local propre (SQLite) et réutiliserait seulement le protocole `/sync/v1`.
- **Multi-locataire** (plusieurs organisations dans une base) : non traité ; la RLS actuelle est supposée suffire à isoler les utilisateurs. Une isolation par organisation demanderait de l'inclure dans les claims et dans la configuration des tables.
- **Édition collaborative simultanée du même texte** (type éditeur partagé) : hors sujet, nécessiterait des structures de fusion dédiées (CRDT).
- **GraphQL, RPC, recherche vectorielle, SQL, Studio** hors ligne.
- **Connexion hors ligne** (vérification locale d'un mot de passe).
- **Pare-feu contre les mauvais appareils** (attestation de l'appareil, détection de modification de l'application) : au-delà de la politique d'accès par session et par appareil.
- **Garantie contre la perte de données par le navigateur** : le navigateur peut purger le stockage local ; la conception limite le risque (`persist()`, alerte), elle ne l'élimine pas. Les modifications non envoyées d'un appareil effacé sont perdues.

### Points non vérifiés à confirmer au démarrage de l'étape concernée

| Point | Étape |
| --- | --- |
| Version de PostgreSQL en production (`xid8`, `pg_current_snapshot()` demandent 13 ou plus). | 2 |
| Modèles sans clé primaire remplissable (insertion avec clé fournie). | 4 |
| `Writer` et hooks utilisables ligne par ligne avec sous-transaction. | 3 |
| Cheminement exact de `backup:restore` (même base ou base renommée) pour l'`epoch`. | 2 |
| Présence de `updated_at` sur chaque table envisagée (utile seulement pour l'affichage, plus pour la synchronisation). | 1 |
| Transport temps réel effectivement utilisé (Soketi ou Phoenix) et contenu de la charge d'événement. | 2 |
| Comportement des gardes de routes Angular sans réseau au démarrage. | 1 |
| Politique d'éviction des données sur les navigateurs mobiles visés. | 6 |

---

## État final

| Étape | État | Ce qui reste |
| --- | --- | --- |
| 1. Lecture seule hors ligne, référentiels | Fait | Essai sur appareils réels (Safari, mobile). |
| 2. Journal et pull incrémental | Fait | Essai dans un vrai navigateur. |
| 3. File d'attente et envoi idempotent (modification) | Fait | Essai dans un vrai navigateur. |
| 4. Création et suppression hors ligne | Fait | Ligne enfant (`depends_on` explicite) non faite. |
| 5. Conflits, fusion par champ, centre de synchronisation | Fait | Pas d'écran `/sync` séparé ni d'export de la file. |
| 6. Sécurité de bout en bout | Partiel | Retrait d'un appareil par un administrateur (`sync_devices`), chiffrement par code. |
| 7. Enregistrements de modules | Fait | Essai dans un vrai navigateur ; `sync:install module_records` sur la base installée. |
| 7. Fichiers | Fait (file d'envoi TUS avec plafonds et dépendance, lecture hors ligne par objet et version) | Essai dans un vrai navigateur et avec une vraie coupure ; pièces jointes du chat ; bascule dans d'autres écrans. |
| 7. Reprise du temps réel | Fait pour le retour du socket ; événements prêts mais non branchés (aucune table publiée) | Publier les tables voulues, les lister dans `SYNC_WAKE_TABLES`. |
| 7. Chat | Fait : lecture hors ligne (200 messages et 30 jours par canal), écriture en file avec id choisi sur l'appareil (idempotent côté serveur), modifications et suppressions de ses messages, pièces jointes par la file de fichiers, rattrapage par canal avec balayage des canaux quittés, marqueurs de lecture, centre de synchronisation, stockage, effacement. Points d'accès dédiés (pas de `SyncSource`) | Essai dans un vrai navigateur et avec une vraie coupure ; réactions, épingles, gestion des canaux hors ligne ; compteurs de non lus pendant la coupure. |
