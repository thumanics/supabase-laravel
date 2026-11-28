# Fonctionnalités à intégrer

Comparaison avec la page officielle des fonctionnalités de Supabase
(https://supabase.com/features, 89 fonctionnalités, lue le 19/11/2026) et
choix de ce qui vaut la peine d'être ajouté à cette pile.

Critères de priorité : utilité pour les projets visés (applications métier,
institutions, collecte terrain, installation chez le client), effort, et
écart avec Supabase sur ce qui compte pour un client.

Légende des tailles : **S** quelques jours, **M** une à deux semaines,
**L** plus de deux semaines.

---

## 1. Ce que la pile a déjà (pour mémoire)

| Domaine | Déjà en place |
|---|---|
| Base de données | PostgreSQL, API REST, API GraphQL, règles d'accès par ligne, rôles et permissions, extensions (pgvector), tâches planifiées, webhooks, sauvegardes et restauration à un instant donné, réplica de lecture, file de tâches (Redis/Horizon) |
| Authentification | e-mail et mot de passe, lien magique, connexion par SMS, second facteur (TOTP, code e-mail), passkeys, connexion sociale (OAuth), SSO SAML et OpenID Connect, clés de signature publiées (JWKS), captcha, hooks d'authentification, serveur OAuth 2.1, fournisseurs OpenID Connect génériques, jetons d'émetteurs tiers |
| Temps réel | Postgres changes, broadcast, présence, autorisation des canaux (serveur Phoenix de Supabase) |
| Stockage | fichiers, miniatures, envoi reprenable (resumable uploads) |
| Vecteurs | base vectorielle, génération d'embeddings en file d'attente |
| Studio | éditeur de tables, éditeur SQL, éditeur de règles d'accès, réglages d'authentification, page Base de données (réplica, sauvegardes, stockages distants, restauration) |
| En plus de Supabase | **mode hors ligne avec synchronisation** (consultation, création, modification, suppression, fusion champ par champ, centre de synchronisation), écrans métier sans code (modules), installation sur site |

---

## 2. À intégrer en priorité (forte valeur, effort raisonnable)

| # | Fonctionnalité Supabase | Pourquoi pour vous | Taille |
|---|---|---|---|
| 1 | **Captcha** sur connexion, inscription, mot de passe oublié | Protège les formulaires publics des robots ; demandé par toute administration. Turnstile ou hCaptcha, auto-hébergeable. **Statut : fait (preuve de travail intégrée, Turnstile ou hCaptcha).** | S |
| 2 | **Modèles d'e-mails** modifiables dans le studio | Chaque client veut ses textes, son logo, sa langue, sans redéploiement. **Statut : fait (Studio › Modèles d'e-mails).** | S |
| 3 | **Usurpation d'identité (User Impersonation)** dans le studio | Le support voit l'application « comme » un utilisateur pour reproduire un problème, en respectant ses droits. Journalisé. **Statut : fait (Studio › Voir en tant que).** | M |
| 4 | **Conseiller sécurité et performance** | Liste les tables sans règle d'accès, les index manquants, les colonnes sensibles exposées. Rassure un client avant la mise en production. **Statut : fait (Studio › Conseiller).** | M |
| 5 | **Modèles de règles d'accès** (Policy Templates) | Ajouter « chacun ne voit que ses lignes » ou « lecture publique » en un clic dans l'éditeur de règles existant. **Statut : fait (modèles dans l'éditeur de règles).** | S |
| 6 | **Connexions en cours** (Database Connections) | Voir les requêtes qui tournent et arrêter celle qui bloque, depuis le studio. **Statut : fait (Studio › Connexions).** | S |
| 7 | **Rapports et métriques** | Tableau de santé : requêtes lentes, taille des tables, erreurs de l'API, volume du temps réel. **Statut : fait (Studio › Rapports).** | M |
| 8 | **Exports de journaux** (Log Drains) | Envoyer les journaux vers Grafana Loki, Sentry ou un fichier S3 : exigé pour l'exploitation chez un client. **Statut : fait (Studio › Journaux externes : HTTP, Loki, Sentry, S3).** | M |
| 9 | **Restrictions réseau** et **SSL obligatoire** | Limiter les adresses autorisées à joindre la base, imposer le chiffrement : cases cochées dans tout cahier des charges public. **Statut : fait (variables `POSTGRES_ALLOWED_CIDRS` et `POSTGRES_SSL` de la pile PostgreSQL, état lisible dans Studio › Base de données).** | S |
| 10 | **Coffre de secrets (Vault)** | Stocker les clés d'API des intégrations (paiement mobile, SMS) chiffrées en base, pas dans des fichiers. **Statut : fait (Studio › Coffre de secrets).** | M |
| 11 | **Jetons d'accès personnels limités** | Jetons à portée restreinte (projet, droits, durée) pour les scripts et intégrations des clients. **Statut : fait (jetons limités par droits, tables, buckets, adresses et durée).** | S |

## 3. À intégrer ensuite (valeur réelle, effort plus lourd)

| # | Fonctionnalité Supabase | Pourquoi pour vous | Taille |
|---|---|---|---|
| 12 | **Hooks d'authentification** | Personnaliser l'inscription ou la connexion (ajouter un rôle selon le domaine, refuser un pays) sans toucher au code du paquet. **Statut : fait (Studio › Hooks d'authentification : avant inscription, claims du jeton d'accès, après connexion, envoi des e-mails et des SMS ; fonction PostgreSQL sous rôle dédié avec délai maximal, ou webhook https signé façon Standard Webhooks ; échec ouvert ou fermé par hook ; bouton de test).** | M |
| 13 | **Fournisseurs d'identité personnalisés** et **authentification tierce** | Accepter les jetons d'un système d'identité existant d'un ministère ou d'une banque. Le SSO OpenID Connect en couvre déjà une partie. **Statut : fait (Studio › Fournisseurs d'identité : connexion OpenID Connect générique avec bouton « Se connecter avec … », et émetteurs de jetons tiers acceptés par l'API de données et le stockage sous les règles d'accès par ligne ; le temps réel n'accepte pas encore ces jetons).** | M |
| 14 | **Serveur OAuth 2.1** | Faire de la plateforme le fournisseur d'identité commun à plusieurs applications d'un même client. Fort intérêt pour les institutions. **Statut : fait (serveur d'autorisation OAuth 2.1 pour les clients tiers et MCP, Studio › Applications OAuth).** | L |
| 15 | **Concepteur visuel de schéma** et **sélecteur de clés étrangères** | Créer tables et relations à la souris : rend la plateforme utilisable par un non-développeur. **Statut : fait (Studio › Tables, onglet Schéma : diagramme des tables du schéma public avec leurs relations, cartes déplaçables et mémorisées, zoom et recherche ; création de table avec la sécurité par ligne activée, ajout, renommage et suppression de colonne, ajout et suppression de clé étrangère avec le sélecteur table cible puis colonne cible ; désactivé par défaut, `STUDIO_SCHEMA_WRITES=true` pour l'ouvrir ; les tables de la plateforme restent en lecture seule ; dans l'éditeur de lignes, une colonne de clé étrangère propose les lignes de la table cible). Une nouvelle table n'est servie par `/rest/v1` qu'une fois déclarée dans `rest.resources` et ouverte aux rôles dans `rls.grants`.** | M |
| 16 | **Schémas déclaratifs et CLI** | Décrire la base en fichiers SQL versionnés, générer les migrations, déployer depuis le terminal. **Statut : fait (commandes `schema:dump`, `schema:diff [--write]`, `schema:apply` : le schéma `public` en fichiers SQL, un par table, plus les fonctions et les règles d'accès ; les fichiers ne sont exécutés que dans une base jetable, sous un rôle sans droit ailleurs, après une liste blanche d'instructions de définition ; la différence et la migration viennent des catalogues, comme pour les branches, avec les mêmes accords ; `--write` produit une migration Laravel ; CLI `supabase-laravel` dans `packages/cli`, sans dépendance : `login`, `whoami`, `link`, `projects`, `db dump | diff | push`, `branches`, `gen types`, par jeton d'accès personnel d'administrateur avec les portées `schema:read`, `schema:write`, `branches`). Restent : vues, déclencheurs et types personnalisés dans la comparaison ; `deploy` (déploiement de l’application) est hors périmètre ; `functions list | new | deploy | delete` : voir Deno Edge Functions.** | L |
| 17 | **Branches de base de données** | Tester un changement de schéma sur une copie avant la production. **Statut : fait (Studio › Branches et commandes `branches:*` : une branche est une base PostgreSQL à elle, sous un rôle à elle sans droit sur les autres bases, copiée par `pg_dump` / `pg_restore` — schéma seulement par défaut, avec données sur demande — ou par `CREATE DATABASE … TEMPLATE` quand personne n'est connecté à la source ; l'éditeur SQL, le concepteur de schéma et les règles RLS basculent sur une branche par l'en-tête `X-Branch`, réservé à la session d'un administrateur, le reste de l'application restant sur la base principale ; différences lisibles et migration SQL générée depuis les catalogues ; fusion du schéma seul, dans une transaction, après sauvegarde automatique, ré-authentification et confirmation, refusée si la source a changé sans accord explicite ; expiration et purge planifiée `branches:prune`). Reste : vues, déclencheurs et types personnalisés dans la comparaison, création en tâche de fond pour les grosses bases.** | L |
| 18 | **Broadcast depuis la base** et **relecture du broadcast** | Diffuser un message temps réel depuis un déclencheur SQL ; relire les messages manqués d'un canal privé (utile après une coupure, en complément du hors-ligne). **Statut : fait (fonctions SQL `realtime.send()` et `realtime.broadcast_changes()` relayées par `realtime:listen` ; relecture `GET /realtime/v1/replay` soumise à la règle du canal privé, messages conservés 3 jours ; option `replay` du client JavaScript).** | M |
| 19 | **Envoi de stockage compatible S3** | Permettre aux outils S3 des clients (sauvegarde, rclone) de lire et écrire dans le stockage de la plateforme. **Statut : fait (point d'accès `/storage/v1/s3` : signature AWS SigV4 en en-tête et en URL présignée, objets, listes, copie, suppression groupée, envoi multipart ; Studio › Stockage › Accès S3 : clés limitées à des buckets, lecture seule ou lecture-écriture, secret affiché une fois et gardé dans le coffre).** | M |
| 20 | **API de gestion** | Créer et configurer des projets par programme : prérequis du multi-projets et de l'hébergement mutualisé. **Statut : partiel (API restreinte `/platform/v1` : projets, domaines, origines, création et suppression différée de projets, migration, suivi des opérations, clés d'API des projets, limites, consommation, sauvegardes, réglages d'installation ; session d'administrateur de plateforme en plus des clés). Restent plans et facturation, domaines personnalisés vérifiés, organisations, clés par portée.** | L |
| 21 | **Bibliothèques clientes** (JavaScript d'abord, puis Flutter) | Nécessaires dès que des tiers développent sur la plateforme ; Flutter pour les applications mobiles de terrain. **Statut : JavaScript fait (`packages/js`, `@supabase-laravel/client`) ; Flutter retiré par décision du propriétaire.** | L |
| 22 | **Serveur MCP** | Brancher des outils d'IA (assistants, agents) sur la plateforme avec les droits de l'utilisateur. Différenciant et peu coûteux une fois l'API de gestion faite. **Statut : fait (serveur MCP avec les droits de l'utilisateur, autorisé par OAuth 2.1).** | M |
| 23 | **Assistant IA dans le studio** | Écrire une requête SQL, une règle d'accès ou un module en langage naturel. **Statut : fait (bouton « Assistant IA » dans l'éditeur SQL, l'éditeur de règles et les modules ; fournisseur OpenAI ou compatible, ou Ollama, réglé dans Studio › Configuration › IA, clé gardée dans le coffre ; seule la structure des tables est envoyée, jamais de données ni de colonnes masquées ; l'assistant propose, il n'exécute rien ; réservé aux administrateurs, quota par jour, journalisé).** | M |

## 4. Peu prioritaire ou hors cible

| Fonctionnalité Supabase | Raison |
|---|---|
| Fonctions Edge (Deno), middleware, invocations régionales | Les traitements serveur se font déjà dans Laravel (contrôleurs, tâches, files). Utile seulement pour des clients qui veulent déployer leur propre code sans toucher au socle ; à reconsidérer avec le multi-projets. |
| Pool de connexions (Supavisor, poolers dédiés) | Pertinent à fort trafic seulement ; PgBouncer peut être ajouté à la pile Docker le jour où il manque. |
| Pipelines vers l'analytique, buckets analytiques (Iceberg), buckets vectoriels | Volumes de données sans rapport avec les projets visés. |
| OrioleDB, Terraform, PrivateLink, domaines personnalisés gérés | Propres à une plateforme cloud gérée ; en installation sur site, le client gère son domaine et son réseau. |
| Authentification Web3 (Ethereum, Solana) | Aucune demande sur les marchés visés. |
| Conformité SOC 2 | Certification d'entreprise, pas une fonctionnalité ; à envisager pour l'hébergement mutualisé. |
| CDN et CDN intelligent | Un cache Nginx ou un CDN externe suffit ; à traiter au déploiement. |

---

## 5. Au-delà de Supabase (propres à vos marchés)

Ces points ne sont pas sur la page de Supabase mais renforcent ce qui vous
distingue.

| # | Fonctionnalité | Pourquoi | Taille |
|---|---|---|---|
| A | **Écran « Modules »** : activer ou couper chaque brique (GraphQL, temps réel, SMS, hors ligne…) et masquer les menus correspondants | Adapter la plateforme à chaque client sans toucher au code. | M |
| B | **Multi-projets** : plusieurs clients isolés sur une même installation | Condition de l'abonnement et de l'hébergement mutualisé. **Statut : ✅ fait (étapes 1 à 11 de `docs/conception-multi-projets.md` : contexte de projet, registre, résolution par l'hôte, files et planificateur par projet, provisionnement `projects:create` / `migrate` / `suspend` / `delete` / `purge`, données de référence semées à la création (rôles, permissions, menus, sans aucun compte) et premier administrateur du projet `projects:admin:create` ; stockage, URL signées, temps réel et auth par projet, clés d'API `projects:key:*` ; administrateurs de plateforme avec second facteur obligatoire `platform:admin:create`, console `/console` sur l'hôte console, réglages par portée et limites par projet (briques autorisées, stockage, comptes) ; sauvegarde chiffrée et restauration ciblée `projects:backup` / `projects:restore`, consommation quotidienne `projects:collect-usage`). L'étape 12 (API de gestion complète, plans et facturation, domaines personnalisés vérifiés) relève du n° 20.** | L |
| C | **Fichiers hors ligne** : file d'envoi et consultation des fichiers déjà ouverts | Complète le mode hors ligne (étape 7 non terminée). | M |
| D | **Messagerie hors ligne** | Idem, pour les équipes de terrain. | M |
| E | **Paiement mobile** (Wave, Orange Money, MTN…) comme brique native | Indispensable pour coopératives, microfinance, écoles ; barrière forte pour un concurrent étranger. | L |
| F | **Envoi de SMS par passerelle locale** (déjà commencé : téléphone Android) finalisé et supervisé | SMS à bas coût sans agrégateur. | S |
| G | **Export et rapports réglementaires** (SYSCOHADA, formats des bailleurs) | Valeur directe pour la comptabilité et la collecte terrain. | L |

---

## 6. Ordre recommandé

1. **Sécurité et exploitation visibles d'un client** : 1 (captcha), 9 (réseau, SSL), 4 (conseiller), 6 (connexions), 8 (journaux), 7 (métriques).
2. **Confort d'administration** : 2 (modèles d'e-mails), 5 (modèles de règles), 3 (usurpation), 10 (coffre), 11 (jetons).
3. **Différenciation** : A (écran Modules), C et D (hors ligne complet), E (paiement mobile).
4. **Plateforme ouverte** : B (multi-projets), 20 (API de gestion), 21 (bibliothèques clientes), 22 (MCP), puis 14 (serveur OAuth).

Les points 1 et 2 se font en quelques semaines et rendent la plateforme
présentable dans un appel d'offres ; le point 3 crée l'avance sur la
concurrence ; le point 4 prépare l'hébergement en abonnement.

---

## 7. Inventaire complet par catégorie

Les 89 fonctionnalités de la page Supabase, dans ses huit catégories, avec
l'état dans cette pile. Les mentions Beta / Alpha sont celles de Supabase.

Légende : ✅ en place · 🟡 partiel ou équivalent · ⬜ à faire · ➖ hors cible
(propre à une plateforme cloud gérée ou sans demande sur vos marchés).
Le numéro renvoie aux tableaux des sections 2 à 4.

### Authentification (17)

| Fonctionnalité | État | Remarque |
|---|---|---|
| Auth Hooks (Beta) | ✅ | cinq hooks (inscription, claims du jeton, connexion, e-mails, SMS), fonction PostgreSQL ou webhook signé, écran studio (n° 12) |
| Captcha protection | ✅ | preuve de travail intégrée, Turnstile ou hCaptcha (n° 1) |
| Custom Identity Providers | ✅ | fournisseur OpenID Connect générique configurable dans le studio, bouton sur la page de connexion (n° 13) |
| Email Templates | ✅ | modifiables dans le studio, par langue (n° 2) |
| Email login | ✅ | |
| JWT Signing Keys | ✅ | clés publiées (JWKS), commande de gestion des clés ; en multi-projets, trousseau et JWKS propres à chaque projet (point B) |
| Multi-Factor Authentication | ✅ | TOTP, code e-mail, passkeys |
| OAuth 2.1 Server (Public Beta) | ✅ | serveur d'autorisation pour les clients tiers et MCP (n° 14) |
| Passwordless login via Magic Links | ✅ | |
| Phone logins | ✅ | Twilio, journal, passerelle Android |
| Server SDK (Public Beta) | ⬜ | dépend des bibliothèques clientes (n° 21) |
| Server-side Auth (Beta) | ✅ | natif : l'authentification est déjà côté serveur (Laravel) |
| SSO with SAML | ✅ | SAML 2.0 et OpenID Connect |
| Social sign-in | ✅ | OAuth (Socialite) |
| Third-Party Authentication | 🟡 | émetteurs JWT de confiance (Firebase, Auth0, Clerk, Cognito…) pour l'API de données et le stockage ; pas encore pour le temps réel (n° 13) |
| User Impersonation (Public Beta) | ✅ | « Voir en tant que » dans le studio, journalisé (n° 3) |
| Web3 Authentication | ➖ | |

### Base de données (24)

| Fonctionnalité | État | Remarque |
|---|---|---|
| Authorization via Row Level Security | ✅ | avec éditeur de règles |
| Auto-generated GraphQL API | ✅ | Lighthouse, mêmes règles d'accès que REST |
| Auto-generated REST API | ✅ | |
| Branching | ✅ | branches de base de données : copie, bascule du Studio, différences et fusion du schéma (n° 17) |
| Cron (Beta) | ✅ | |
| Custom domains | ➖ | géré au déploiement |
| Database Connections | ✅ | requêtes en cours, annulation et arrêt depuis le studio (n° 6) |
| Database Webhooks (Beta) | ✅ | |
| Database backups | ✅ | sauvegardes, restauration à un instant donné, stockages distants |
| Declarative Schemas | ✅ | `schema:dump`, `schema:diff --write`, `schema:apply` ; tables, colonnes, contraintes, index, règles d'accès, droits et fonctions ; vues, déclencheurs et types personnalisés non comparés (n° 16) |
| Dedicated Poolers | ➖ | |
| Foreign Data Wrappers | ⬜ | possible par extension PostgreSQL, sans écran |
| MCP Server | ✅ | avec les droits de l'utilisateur, autorisé par OAuth 2.1 (n° 22) |
| Network restrictions | ✅ | réseaux autorisés (`POSTGRES_ALLOWED_CIDRS`) de la pile PostgreSQL, règles lisibles dans le studio (n° 9) |
| OrioleDB (Public Beta) | ➖ | |
| Postgres Extensions | ✅ | pgvector, pgcrypto… |
| Postgres Roles | 🟡 | rôles et permissions applicatifs ; pas d'écran pour les rôles PostgreSQL |
| Postgres database | ✅ | PostgreSQL 18 |
| Queues (Public Alpha) | 🟡 | files Redis/Horizon pour le serveur ; pas de file exposée aux développeurs |
| Read replicas | ✅ | lectures REST et GraphQL envoyées au réplica |
| SSL enforcement | ✅ | chiffrement imposé par défaut (`POSTGRES_SSL=require`), état lisible dans le studio (n° 9) |
| Supabase Pipelines (Public Alpha) | ➖ | |
| Terraform provider (Public Alpha) | ➖ | |
| Vector database | ✅ | |

### Fonctions (4)

| Fonctionnalité | État | Remarque |
|---|---|---|
| Deno Edge Functions | ✅ | `/functions/v1/{nom}` relayé par l’API vers l’image officielle `supabase/edge-runtime` (compose optionnel `apps/api/production/edge-functions`, profil `functions` en pré-production) ; `verify_jwt` par fonction (utilisateur ou clé du projet), corps et en-têtes transmis tels quels ; Studio › Edge Functions (éditeur, déploiement, appel de test), CLI `functions list | new | deploy | delete`, `client.functions.invoke()` ; en multi-projets, le code d’un projet vit sous `_projects/<ref>/`. Pas de journaux d’exécution dans le Studio (sortie du conteneur) ; non vérifié contre un vrai conteneur (docs/deploiement.md § 5 sexies) |
| Persistent Storage | ➖ | |
| Regional invocations | ➖ | |
| Supabase Middleware | ➖ | |

### Plateforme (20)

| Fonctionnalité | État | Remarque |
|---|---|---|
| Agent Skills | ⬜ | suit le serveur MCP (n° 22) |
| CLI | ✅ | `packages/cli` (`supabase-laravel`) : connexion par jeton, schémas déclaratifs, branches, types TypeScript ; pas encore publiée sur npm ; fonctions edge (`functions list | new | deploy | delete`) ; `deploy` hors périmètre (n° 16) |
| Client Library – Flutter | ➖ | retiré par décision du propriétaire (n° 21) |
| Client Library – JavaScript | ✅ | `packages/js` (`@supabase-laravel/client`) : auth, données, stockage (TUS), temps réel, GraphQL, paiements ; pas encore publiée sur npm (n° 21) |
| Client Library – Python (Beta) | ➖ | |
| Client Library – Swift | ➖ | |
| Enterprise-Managed Authorization for MCP | ➖ | |
| Local development (Public Alpha) | ✅ | Docker et environnement local |
| Logs & Analytics | 🟡 | journal d'activité et écran des journaux ; pas d'analyse (n° 7) |
| Management API | 🟡 | API `/platform/v1` (projets, domaines, origines, création asynchrone, suppression différée, migration, opérations, clés d'API, limites, consommation, sauvegardes), par clé de plateforme ou session d'administrateur avec second facteur ; pas de plans ni de facturation (n° 20) |
| Native runtime for local development (Public Alpha) | ➖ | |
| Parallel local projects (Public Alpha) | ➖ | |
| Personal Access Tokens | ✅ | jetons limités par droits, tables, buckets, adresses et durée (n° 11) |
| PrivateLink (Beta) | ➖ | |
| Reports & Metrics | ✅ | écran Rapports : trafic de l'API, base, tâches, temps réel (n° 7) |
| Role-Based Access Control | ✅ | |
| SOC 2 Compliance | ➖ | |
| Supabase AI Assistant (Public Alpha) | ✅ | assistant du studio : requête SQL, règle d'accès, module ; il propose et n'exécute rien (n° 23) |
| Supavisor (Public Beta) | ➖ | |
| Vault (Public Alpha) | ✅ | secrets chiffrés, versionnés et journalisés (n° 10) |

### Temps réel (7)

| Fonctionnalité | État | Remarque |
|---|---|---|
| Broadcast | ✅ | serveur Phoenix de Supabase |
| Broadcast Authorization (Public Beta) | ✅ | règles sur `realtime.messages` |
| Broadcast Replay (Public Alpha) | ✅ | relecture des messages manqués d'un canal privé, fenêtre et limite bornées (n° 18) |
| Broadcast from the Database (Public Beta) | ✅ | `realtime.send()` et `realtime.broadcast_changes()` depuis un déclencheur (n° 18) |
| Postgres changes | ✅ | |
| Presence | ✅ | |
| Presence Authorization (Public Beta) | ✅ | |

### Stockage (8)

| Fonctionnalité | État | Remarque |
|---|---|---|
| Analytics Buckets (Iceberg, Public Alpha) | ➖ | |
| Content Delivery Network | ➖ | au déploiement |
| File storage | ✅ | compartiments, URL signées |
| Image transformations | 🟡 | miniatures ; pas de redimensionnement à la demande |
| Resumable uploads | ✅ | |
| S3 compatibility | ✅ | point d'accès `/storage/v1/s3` (SigV4, multipart), clés limitées à des buckets (n° 19) |
| Smart Content Delivery Network | ➖ | |
| Vector Buckets (Public Alpha) | ➖ | |

### Studio (7)

| Fonctionnalité | État | Remarque |
|---|---|---|
| Foreign Key Selector | ✅ | dans le concepteur de schéma (table cible, colonne cible, action à la suppression) et dans l'éditeur de lignes (recherche des lignes de la table cible) (n° 15) |
| Health Check Advisors | 🟡 | état des services sur le tableau de bord ; pas d'analyse des erreurs |
| Log Drains | ✅ | HTTP, Loki, Sentry, S3 (n° 8) |
| Policy Templates | ✅ | modèles dans l'éditeur de règles (n° 5) |
| Security & Performance Advisor | ✅ | conseiller calculé à partir du catalogue de la base (n° 4) |
| SQL Editor | ✅ | lecture seule par défaut, sur le réplica |
| Visual Schema Designer | ✅ | Studio › Tables › Schéma : diagramme, création de tables, colonnes et relations, sécurité par ligne activée à la création (n° 15) |

### Vecteurs (2)

| Fonctionnalité | État | Remarque |
|---|---|---|
| AI Integrations | ✅ | fournisseurs d'embeddings et de génération de texte configurables (OpenAI ou compatible, Ollama) (n° 23) |
| Automatic Embeddings | ✅ | génération en file d'attente |

### Bilan

| État | Nombre |
|---|---|
| ✅ en place | 56 |
| 🟡 partiel ou équivalent | 7 |
| ⬜ à faire | 3 |
| ➖ hors cible | 23 (dont les 4 fonctions Edge, reportées, et la bibliothèque Flutter, retirée) |
| **Total** | **89** |

Sur les 66 fonctionnalités pertinentes pour vos marchés (hors ➖), 56 sont en
place et 7 en partie : la pile couvre plus des quatre cinquièmes de ce que
Supabase propose d'utile, sans compter le mode hors ligne que Supabase n'a pas.
Les 3 restantes sont classées par priorité dans la section 3.
