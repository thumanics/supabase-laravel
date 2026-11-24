# Conception : hébergement d'applications au-dessus de supabase-laravel

Document de conception, sans code. Il répond à la demande de `advanced-features.md` : ajouter à la plateforme l'hébergement et le déploiement d'applications (Laravel, PHP, Node.js, Angular, React, Next.js, Vue, Python, images Docker), à la manière de Laravel Cloud, avec la souplesse d'infrastructure de Dokploy.

Convention, comme dans `conception-multi-projets.md` : ce qui est marqué **(à créer)** n'existe pas. Le reste a été lu dans le dépôt et est cité avec son chemin. Les faits extérieurs viennent de recherches web du 24/11/2026, citées au § 23. Ce qui n'a pas pu être confirmé est marqué **non vérifié**.

**Cadrage corrigé par rapport à la demande :**
- Le produit n'est pas Supabase mais **supabase-laravel** : une réimplémentation Laravel de Supabase (monorepo `apps/api`, `apps/web`, `packages/*`). « Ne pas réécrire Supabase » se lit donc : **construire un service séparé au-dessus de supabase-laravel**, piloté par son API de gestion `/platform/v1`, sans toucher à ses paquets.
- **Il n'y a pas d'Edge Functions** dans ce projet (`features-next.md` § 4 les classe hors cible). Les « fonctions » viendront du moteur d'hébergement (§ 13).
- Le propriétaire exploite déjà **Dokploy** (Traefik, Docker Swarm). L'étude compare donc trois plans d'exécution : piloter Dokploy ou Coolify par un pilote (driver), écrire un moteur maison, ou passer à Kubernetes / Nomad.
- Ce qui distingue l'offre n'est pas l'hébergement seul, mais **l'hébergement + un BaaS intégré** pensé pour les marchés africains (§ 15).

**Recommandation en une phrase** : un service « Déploiement » séparé, dans le monorepo, qui parle à supabase-laravel par `/platform/v1` et à un plan d'exécution par une interface de pilote ; premier pilote = **Dokploy**, pour des **clients de confiance** seulement ; moteur maison, bac à sable (gVisor, puis micro-VM) et inscription publique viennent ensuite, sans changer l'API ni l'écran.

---

## 1. Objectif et périmètre

Une **application** appartient à un **projet** (au sens de `conception-multi-projets.md`). Elle a un dépôt Git ou une image, un ou plusieurs **environnements** (production, préproduction), des **processus** (web, worker, planificateur), des **déploiements** historisés, des domaines, des variables et des limites de ressources.

Couverture des fonctionnalités demandées :

| Demande | Traitée au | Dans le MVP |
| --- | --- | --- |
| A. Hébergement d'applications | § 5, 6, 12 | Oui (Dockerfile, Railpack, statique) |
| B. Git et CI/CD | § 6, 8 | GitHub, déploiement au push, historique, retour arrière ; GitLab ensuite |
| C. Moteur d'exécution | § 5, 7, 8 | Par le pilote Dokploy ; moteur maison en phase 3 |
| D. Workers et planificateur | § 6 | Oui (processus `worker` et `scheduler`) |
| E. Mise à l'échelle automatique | § 8, 14 | Non : échelle manuelle et limites ; automatique en phase 3 |
| F. Réseau et domaines | § 8, 10 | Sous-domaine automatique, TLS, un domaine personnalisé |
| G. Supervision | § 8, 9 | Journaux de build et d'exécution, CPU / RAM instantanés ; centralisation en phase 2 |

**Hors périmètre de cette étude** : le code ; un hébergeur de bases de données généraliste (MySQL, MongoDB à la demande) ; un CDN mondial ; plusieurs régions.

## 2. Ce que l'existant impose et offre

« Code » = fichier ouvert et lu pour cette étude ; « présent » = fichiers vus dans le dépôt, contenu non relu ; « doc » = décrit dans un document du dépôt.

| Élément | Chemin | Source | Conséquence pour l'hébergement |
| --- | --- | --- | --- |
| Registre des projets, base par projet | `app/Projects`, `docs/conception-multi-projets.md` | présent + doc | Une application se rattache à un `ref` de projet. Le service de déploiement ne lit jamais le registre directement. |
| API de gestion `/platform/v1` | `routes/platform.php` | code | Servie sur l'hôte console seulement, clé `sl_plk_` ou session d'administrateur de plateforme. **Une clé donne tous les droits** : pas de clé par portée. |
| Console de plateforme | `apps/web/src/app/pages/console` | présent + doc | **Réservée à l'exploitant.** Il n'existe ni organisation, ni membre, ni espace client (étape 12 non faite). |
| Machine à états rejouable | `app/Platform/Provisioning/ProjectProvisioner.php`, table `project_operations` | présent + doc | Modèle à reprendre pour les déploiements (étapes rejouables, un seul exécutant, verrou par projet). |
| Limites et consommation | `PlatformLimits.php`, `Usage/ProjectUsageCollector.php` | présent + doc | À étendre : nombre d'applications, CPU, RAM, minutes de build. Pas de plans ni de facturation. |
| Clés d'API de projet | `ProjectApiKeys.php` (`sl_pk_`, `sl_sk_`) | présent + doc | À injecter dans l'application hébergée. **La clé secrète ne donne pas le rôle `service_role`** (reste à décider). |
| Rôle PostgreSQL du projet | `PostgresDatabaseProvisioner.php` | présent + doc | Propriétaire de sa base, sans limite de connexions par rôle. Une application hébergée qui ouvre des connexions directes peut épuiser le cluster. |
| Schéma `public` du projet | migrations de `apps/api` et des paquets (117 tables comptées sur une base migrée, dont `users`, `jobs`, `migrations`) | code | **Une application Laravel cliente ne peut pas lancer ses migrations dans la base du projet** : collision de tables. Il lui faut une base à elle (§ 12). |
| Coffre de secrets | `app/Services/Vault` | présent + doc | Modèle pour les secrets des applications (chiffrement, rotation de clé maîtresse). |
| Export de journaux | `app/Services/Studio/LogDrains` (HTTP, Loki, Sentry, S3) | présent + doc | Destinations et garde anti-SSRF réutilisables pour les journaux des applications. |
| Métriques et alertes | `Studio/Reports/PrometheusExporter.php`, `Studio/Alerts` | présent | Un export Prometheus et un évaluateur d'alertes existent côté projet. |
| Webhooks de base et tâches planifiées | `packages/webhooks`, `packages/cron` | présent + doc | Peuvent déjà appeler une URL HTTPS : une application hébergée devient une cible sans rien ajouter. |
| Branches de base | `app/Branches` | présent + doc | Base temporaire par branche : donne les environnements d'aperçu (phase 2). |
| CLI et schémas déclaratifs | `packages/cli` (binaire `supabase-laravel`), `/api/cli/v1`, `app/Declarative` | présent + doc | Authentifiée par jeton d'accès personnel. Point d'entrée naturel pour des commandes `deploy` (lancer, suivre, revenir en arrière) une fois `/deploy/v1` écrit ; le `schema diff` / `apply` peut servir d'étape `release` pour la base du projet. |
| Stockage S3, temps réel Phoenix | `packages/storage`, `production/realtime-phoenix` | présent + doc | Services du projet à exposer à l'application par variables d'environnement. |
| Paiement mobile, comptabilité | `app/Services/Payments/Gateways` (Wave, Orange Money, MTN MoMo), `app/Services/Accounting/SyscohadaChart.php` | présent | Livrés et testés (`features-next.md`, blocs E et G marqués faits) ; **jamais éprouvés avec les opérateurs réels** (comptes marchands Wave, Orange Money, MTN). |
| Image de production | `production/Dockerfile`, `production/etc/s6-overlay` (services `horizon`, `scheduler-worker`, `realtime-listener`, `db-migration`) | code (début du Dockerfile) + présent | Base d'un **modèle d'image Laravel** (web, worker, planificateur, migration au déploiement). |
| PostgreSQL haute disponibilité | `production/postgres-ha` (primaire, réplica, sauvegarde continue, restauration) | présent + doc | Sert le plan de contrôle. |
| Mode `registry` | `docs/deploiement.md` § 6, `apps/api/production/registry-check` | code | **Éprouvé le 24/11/2026** sur un serveur réel, sur une pile isolée (PostgreSQL 18, rôles sans superutilisateur, image de production) : étape 0.1 faite pour un serveur. Restent un locataire Phoenix réel, HTTPS derrière un proxy et plusieurs serveurs. |

## 3. Étude de faisabilité (livrable 1)

**Verdict : faisable par étapes, à condition de séparer deux régimes de confiance.**

| Régime | Qui exécute du code | Isolation nécessaire | Faisable quand |
| --- | --- | --- | --- |
| **1. Confiance** : installation chez un client (self-hosted), ou hébergement géré pour des clients sous contrat | L'entreprise elle-même, ou des clients connus | Conteneurs Docker durcis, réseaux séparés, limites de ressources | MVP |
| **2. Public** : inscription libre, code inconnu | N'importe qui | Bac à sable noyau (gVisor) ou micro-VM (Kata, Firecracker), builds isolés, filtrage de sortie, lutte contre l'abus | Phase 4, après audit |

La demande dit « isolation stricte » pour le mode géré. **Le MVP ne doit pas la promettre** : un conteneur Docker partage le noyau de l'hôte.

Ce qui rend le projet faisable :
- Le plus dur côté données est fait : isolation par base, provisionnement rejouable, limites, sauvegardes, clés.
- Dokploy sait déjà construire (Dockerfile, Nixpacks, Railpack, Buildpacks Heroku et Paketo, statique), déployer sur des serveurs distants, poser Traefik et les certificats, limiter CPU et RAM, répliquer sur Swarm, et il expose tout cela par API (§ 23, sources D1 à D3).
- L'équipe maîtrise Laravel et Angular : le plan de contrôle reste dans cette pile.

Limites techniques à accepter :
- **Pas de mise à l'échelle automatique native** dans Swarm ni, à notre connaissance, dans Dokploy (**non vérifié**) : il faut une boucle de contrôle maison.
- **Pas de mise en veille à zéro** (Laravel Cloud réveille en moins de 500 ms, source L1) : hors de portée sans proxy d'activation ; non prévu.
- **Volumes persistants** : liés à un serveur ; une application avec disque local ne se réplique pas. Règle : état dans la base et le stockage S3 du projet.
- **Latence** : aucun des grands hébergeurs à bas coût relevés n'a de site en Afrique de l'Ouest (**non vérifié** au-delà des sources A1 à A3).
- **Dépendance à Dokploy** tant que le pilote maison n'existe pas.

## 4. Les trois options de plan d'exécution

| Critère | 1. Piloter Dokploy (ou Coolify) | 2. Moteur maison (agent + Docker + Traefik + BuildKit) | 3. Kubernetes (k3s) ou Nomad |
| --- | --- | --- | --- |
| Délai jusqu'à un premier déploiement client | Semaines | Mois | Mois, plus la montée en compétence |
| Déjà exploité par le propriétaire | **Oui** | Non | Non |
| Builds, certificats, serveurs distants, retour arrière | Fournis | À écrire | Fournis par l'écosystème, à assembler |
| Mise à l'échelle automatique | Non (boucle maison par l'API) | À écrire | Native dans Kubernetes |
| Bac à sable par application | Non par service Swarm : `docker service create` n'a pas d'option `--runtime` ; contournement par `default-runtime` sur des nœuds dédiés, **non vérifié** sur les versions actuelles (G2) | Oui (choix du runtime par conteneur) | Oui (`RuntimeClass`) |
| Frontière entre locataires | **Aucune** : failles inter-organisations en 2025-2026 dans Dokploy (CVE-2026-72863) et dans Coolify (CVE-2026-34592, CVE-2026-57498 ; S1 à S5) | Celle que nous écrivons | Espaces de noms + politiques réseau, à durcir |
| Licence | Dokploy : Apache 2.0, sauf le dossier `/proprietary` (SSO, SCIM, rôles sur mesure, journal d'audit, marque blanche, authentification devant les applications), sous licence commerciale (D4, D5). Coolify : Apache 2.0 (C1) | La nôtre | Kubernetes : Apache 2.0. **Nomad : BSL 1.1, non open source** ; la licence interdit d'offrir Nomad lui-même, hébergé ou embarqué, en concurrence des versions payantes de l'éditeur (N1) |
| Risque principal | Changement d'API ou de modèle chez l'éditeur | Coût et lenteur | Complexité d'exploitation pour une petite équipe |

**Dokploy ou Coolify ?**

| | Dokploy | Coolify |
| --- | --- | --- |
| Déjà en place chez le propriétaire | Oui | Non |
| API | `/api`, clé dans l'en-tête `x-api-key`, Swagger intégré ; groupes application, domaine, déploiement, serveur, registre, retour arrière, aperçus, planifications, Swarm (D1, D2) | REST `/api/v1`, jeton `Bearer` lié à une équipe, à activer sur une installation privée (C2, C3) |
| Répliques | Swarm (`replicas`, limites CPU / RAM, politique de mise à jour) (D2) | Multi-serveurs par SSH ; prise en charge de Swarm **non vérifiée** |
| Serveurs de build séparés | Oui, pour les applications (pas pour Compose) ; demande un registre d'images (D3) | **Non vérifié** |
| Pile | TypeScript | Laravel / PHP : plus lisible pour l'équipe |
| Version | **Non vérifié** (la page du dépôt n'affichait pas la version) | **Non vérifié** (v4 bêta ou v5) |

**Décision recommandée** : option 1 avec **Dokploy** pour le MVP, derrière une interface de pilote ; option 2 en phase 3, quand le bac à sable, la mise à l'échelle automatique ou l'indépendance deviennent nécessaires ; option 3 seulement sur demande d'un client ou au-delà d'une vingtaine de serveurs. Coolify reste le pilote de repli si Dokploy change de licence ou d'API.

**Règles d'usage de Dokploy, non négociables :**
1. Le service de déploiement est **son seul client**. Aucun compte Dokploy n'est donné à un client. Son interface n'est jamais exposée : pas de marque blanche, donc pas de besoin du dossier propriétaire.
2. Son tableau de bord et son API ne sont joignables que depuis le réseau privé du plan de contrôle.
3. Version figée ; mise à jour seulement après passage de la suite de tests de contrat du pilote.
4. Nos tables sont la source de vérité. Dokploy est un exécutant que l'on peut reconstruire à partir d'elles.

## 5. Architecture cible (livrable 2)

Trois étages :

1. **Plan de contrôle (Control Plane)** : la **gestion** de supabase-laravel (registre, `/platform/v1`, console) + le **service Déploiement** (à créer). Il décide, n'exécute aucun code client.
2. **Pilote** : traduit « construire », « déployer », « changer d'échelle », « lire les journaux » pour un plan d'exécution donné.
3. **Plan d'exécution (Data Plane)** : serveurs de build et d'exécution. Ils continuent de servir les applications si la gestion (console, service Déploiement, Dokploy) tombe.

**Attention : supabase-laravel a deux rôles.** Le même `apps/api` porte la gestion **et** le **BaaS d'exécution** (auth, REST, GraphQL, stockage, temps réel de chaque projet). Ce second rôle est sur le chemin des requêtes des applications hébergées : il appartient de fait au plan d'exécution et doit être aussi disponible qu'elles. À terme, deux déploiements de la même image : l'un sert l'hôte console, l'autre les hôtes des projets (§ 10).

Principes :
- **Le service Déploiement est indépendant** : application Laravel à part (`apps/deploy`, à créer), sa propre base, ses propres files. Il n'importe aucune classe de `apps/api`. supabase-laravel fonctionne sans lui.
- **Sens unique des dépendances** : Déploiement appelle `/platform/v1` ; supabase-laravel n'appelle jamais Déploiement.
- **Une seule API publique** : `/deploy/v1` (à créer), servie sur l'hôte console par le même proxy (même origine que `/platform/v1`, la console n'ayant pas de CORS). Tout ce que fait l'écran passe par elle.
- **Identité** : le service Déploiement n'a pas de comptes. Le cookie de session de la console est limité au chemin `/platform/v1` : il n'atteint pas `/deploy/v1`. Choix proposé : la console demande à supabase-laravel un **jeton court signé** (à créer, sous `/platform/v1/auth`, quelques minutes, portant le membre, son organisation et ses rôles), que le service vérifie avec la clé publique de la plateforme, sans appel réseau. Les scripts utilisent une clé à portée. Alternatives : élargir le chemin du cookie et faire valider chaque requête par supabase-laravel (plus simple, mais chaque appel dépend du socle) ; faire relayer `/deploy/v1` par `apps/api` (contraire à l'indépendance voulue).
- **Même produit pour les deux modes** : l'installation chez un client est une plateforme à un seul exploitant ; le mode géré ajoute organisations, plans et facturation. Ce qui change est le profil d'isolation, pas le code.
- **Domaine séparé pour les applications clientes** : `*.apps-exemple.com`, un domaine enregistré **différent** de celui de la console et des projets (`*.exemple.com`). Une application cliente ne peut ainsi ni lire ni poser un cookie de la plateforme.

### Interface du pilote (à créer)

| Capacité | Rôle | Dokploy (MVP) | Moteur maison (phase 3) |
| --- | --- | --- | --- |
| Préparer l'application | Créer l'application et son réseau | `application.create`, projet Dokploy par projet | Réseau Docker par application |
| Construire | Source + méthode -> image étiquetée | `saveBuildType`, `deploy` | BuildKit sur serveur de build |
| Publier une version | Image + variables + processus | `saveEnvironment`, `deploy` | Agent : tirer l'image, démarrer, vérifier, basculer |
| Changer d'échelle | Répliques, CPU, RAM | `application.update` (`replicas`, `cpuLimit`, `memoryLimit`) | Agent |
| Revenir en arrière | Republier une image précédente | Groupe `rollback` et registre de retour ; **point d'entrée exact non vérifié** | Republier l'étiquette précédente |
| Domaines | Hôte -> application, certificat | Groupe `domain` | Fichier ou API de Traefik |
| Journaux | Flux de build et d'exécution | **À vérifier par essai** (API ou lecture Docker sur le serveur) | Agent -> collecteur |
| Métriques | CPU, RAM, réseau par conteneur | Supervision par serveur ; **détail non vérifié** | cAdvisor |
| Tâche ponctuelle | Commande de version (migration) | Groupe `schedule` ou commande de démarrage ; **à vérifier** | Conteneur éphémère |
| Supprimer | Retirer application, domaines, volumes | `application.delete` | Agent |

Le pilote annonce ses capacités (`autoscaling`, `sandbox`, `previews`…). L'écran masque ce que le pilote en place ne sait pas faire.

## 6. Modèle de données du service Déploiement (base `deploy`, à créer)

| Table | Colonnes principales |
| --- | --- |
| `apps` | `id`, `project_ref`, `organization_id`, `name`, `slug`, `framework` détecté, `build_method` (`dockerfile`, `railpack`, `static`, `image`), `repo_id`, `root_directory`, statut |
| `environments` | `app_id`, `name` (`production`, `staging`, `preview-<n>`), `branch`, `auto_deploy`, `server_id`, `driver_ref` (identifiant chez le pilote) |
| `processes` | `environment_id`, `type` (`web`, `worker`, `scheduler`, `release`), `command`, `port`, `replicas_min`, `replicas_max`, `cpu`, `memory`, `health_path` |
| `deployments` | `environment_id`, `commit_sha`, `image_ref`, `status` (`queued`, `building`, `releasing`, `live`, `failed`, `rolled_back`, `superseded`), `step`, `error`, `requested_by`, dates. Machine à états rejouable, comme `project_operations`. |
| `env_vars` | `environment_id`, `key`, `ciphertext`, `kind` (`plain`, `secret`, `linked` = fourni par le projet), version |
| `domains` | `environment_id`, `host` (unique), `kind` (`platform`, `custom`), `verification_token`, `verified_at`, état du certificat |
| `git_connections`, `repos` | fournisseur, identifiant d'installation, dépôt ; jamais de jeton à longue durée en clair |
| `servers` | `name`, `role` (`build`, `run`), `driver`, `driver_ref`, `region`, `trust_profile` (`trusted`, `sandboxed`), capacité, état |
| `build_logs`, `events` | pointeurs vers les journaux (stockage S3), événements d'audit |
| `usage_daily` | par application et par jour : secondes de CPU réservées, Mo-heures, minutes de build, octets sortants |

Types de processus : `web` reçoit le trafic ; `worker` est un processus permanent sans port (file Laravel, Horizon, worker Node ou Python) ; `scheduler` lance la commande planifiée ; `release` s'exécute une fois avant la bascule (migrations). Chaque type a son échelle et ses limites : c'est le « scaling indépendant des workers » demandé. PHP-FPM, Laravel Octane, FrankenPHP et Horizon ne sont que des choix d'image et de commande pour ces processus : aucun traitement particulier dans le moteur.

## 7. Diagramme (livrable 3)

```mermaid
flowchart TB
  dev[Développeur] -->|git push| git[GitHub / GitLab]
  user[Utilisateur final] -->|HTTPS| proxy

  subgraph CP[Plan de contrôle]
    console[Console Angular<br/>hôte console]
    api[supabase-laravel<br/>/platform/v1]
    dep[Service Déploiement<br/>/deploy/v1]
    reg[(Base plateforme<br/>registre)]
    ddb[(Base deploy)]
    q[Redis : files]
    console --> api
    console --> dep
    dep -->|clé de plateforme à portée| api
    api --> reg
    dep --> ddb
    dep --> q
  end

  git -->|webhook signé| dep
  dep --> drv{{Pilote}}

  subgraph DP[Plan d'exécution]
    dok[Dokploy<br/>réseau privé]
    build[Serveur de build<br/>Railpack / BuildKit]
    registry[(Registre d'images privé)]
    subgraph run[Serveurs d'exécution - Swarm]
      proxy[Traefik + certificats]
      web[web x N]
      wk[worker]
      sch[scheduler]
    end
    dok --> build --> registry --> run
    dok --> run
    proxy --> web
  end

  drv -->|MVP| dok
  drv -.->|phase 3 : agent maison| run

  subgraph BaaS[Services du projet - supabase-laravel]
    pg[(PostgreSQL<br/>base par projet + base applicative)]
    s3[Stockage S3]
    rt[Temps réel Phoenix]
    auth[Auth / REST / GraphQL]
  end
  web --> auth
  web --> pg
  wk --> pg
  web --> s3
  run -->|journaux, métriques| obs[Loki + Prometheus]
  obs --> dep
```

## 8. Découpage des services et responsabilités (livrable 4)

| Service | Plan | Responsabilités | Ne fait jamais |
| --- | --- | --- | --- |
| **supabase-laravel** (`apps/api`) | Contrôle | Registre, projets, bases, clés, limites, consommation BaaS, console, comptes de plateforme | Exécuter du code client ; connaître Dokploy |
| **Service Déploiement** (`apps/deploy`, à créer) | Contrôle | Applications, environnements, déploiements, secrets, domaines, webhooks Git, quotas de calcul, boucle de mise à l'échelle, facturation du calcul | Lire le registre en base ; garder un jeton Git à longue durée |
| **Console** (`apps/web`, pages `console`) | Contrôle | Écrans exploitant ; **espace client à créer** (applications, déploiements, journaux, métriques) | Appeler Dokploy |
| **Pilote** (bibliothèque du service Déploiement) | Frontière | Traduire les ordres ; annoncer ses capacités | Porter une règle métier |
| **Dokploy** (MVP) | Exécution | Build, déploiement, Traefik, certificats, Swarm | Authentifier un client |
| **Agent maison** (phase 3, à créer) | Exécution | Sur chaque serveur : reçoit des ordres signés, pilote Docker, remonte état et journaux | Accepter une connexion entrante du client |
| **Serveurs de build** | Exécution | Cloner, construire, pousser au registre ; jetables | Exécuter une application ; détenir un secret d'exécution |
| **Registre d'images** | Exécution | Images par application, rétention pour le retour arrière | Être public |
| **Traefik** | Exécution | Routage par hôte, TLS, limites de débit | Servir la console sur les mêmes nœuds en mode public |
| **Observabilité** | Exécution | Collecte des journaux et métriques, étiquetés par application | Être interrogée directement par un client |

**Parcours d'un déploiement** (les dix étapes de la demande) :
1. Le client relie son dépôt (application GitHub de la plateforme).
2. Il choisit le dépôt et la branche ; le service lit quelques fichiers (`composer.json`, `artisan`, `package.json`, `angular.json`, `next.config.*`, `requirements.txt`, `Dockerfile`) pour **détecter le cadre**.
3. Il propose méthode de build, commandes, processus et port.
4. Le client choisit CPU et RAM (tailles prédéfinies, bornées par son plan).
5. Il règle ses variables ; celles du projet lié sont proposées d'office (§ 12).
6. Déploiement : `queued` -> build sur serveur de build -> image au registre -> processus `release` -> démarrage des nouveaux conteneurs -> contrôle de santé -> bascule du trafic -> arrêt des anciens.
7. Sous-domaine et certificat posés ; domaine personnalisé après vérification DNS.
8. Journaux, métriques et historique dans l'espace client.

**Mises à jour et migrations** : mise à jour progressive (nouveau conteneur sain avant l'arrêt de l'ancien) ; la commande `release` échoue = le déploiement s'arrête, l'ancienne version reste en service. Le retour arrière republie l'image précédente ; **il ne défait pas une migration de base** : l'écran le dit, et propose une sauvegarde du projet (`projects:backup`, existant) avant un déploiement marqué « migration risquée ».

## 9. Comparaison des technologies (livrable 5)

| Décision | Choix recommandé | Avantages | Inconvénients | Alternatives et quand les prendre |
| --- | --- | --- | --- | --- |
| Service de gestion | Laravel séparé (`apps/deploy`), base PostgreSQL à lui | Même pile, mêmes outils de test, machine à états déjà éprouvée | Un service de plus à déployer | Module dans `apps/api` : plus rapide mais lie le socle au moteur (contraire à la recommandation 2 du propriétaire). Go : binaire unique, utile pour l'agent seulement |
| Exécution | Docker Engine | Connu, partout, exigé par la demande | Noyau partagé | containerd seul : utile sous Kubernetes, sans gain ici |
| Orchestration | Swarm (via Dokploy), puis agent maison | Simple, déjà en place ; Mirantis annonce un support jusqu'en 2030 (O1) | Peu d'évolution chez Docker ; pas de mise à l'échelle automatique ; pas de runtime par service | **k3s** si un client l'exige ou au-delà d'une vingtaine de serveurs. **Nomad écarté** : BSL 1.1, non open source (N1), contraire à la contrainte « composants open source » |
| Proxy | Traefik | Déjà posé par Dokploy sur chaque serveur ; configuration dynamique par étiquettes Docker ou fichier ; ACME intégré (P1) | Certificats par instance ; partage entre nœuds à organiser | **Caddy** si les domaines personnalisés se comptent par milliers : certificat à la demande avec point de contrôle `ask` et stockage partagé (P2). **Envoy** : demande un plan de contrôle xDS, sans intérêt à cette taille |
| Build | **Railpack** par défaut, **Dockerfile** s'il existe, **statique** pour Angular / React / Vue | Railpack remplace Nixpacks, passé en maintenance (B1, B2) ; s'appuie sur BuildKit ; proposé par Dokploy et Coolify | Jeune ; détection Laravel **à confirmer par essai** | Buildpacks Paketo (norme CNCF, images plus lourdes) ; Nixpacks seulement pour l'existant. Un **modèle d'image Laravel** maison, tiré de `production/Dockerfile`, couvre le cas principal sans dépendre de la détection |
| Moteur de build | BuildKit, sur serveurs dédiés | Cache, builds parallèles, secrets de build | Mode sans privilèges encore délicat (B3) | Kaniko / Buildah sous Kubernetes |
| Registre | Registre privé auto-hébergé (Distribution, Zot ou Harbor) | Nécessaire au multi-serveurs et au retour arrière | Stockage à purger | Registre du fournisseur Git : simple, mais dépendance externe |
| Git | Application GitHub, puis GitLab | Jetons d'installation courts, webhooks signés, droits par dépôt | Une application à déclarer par installation privée | Clé de déploiement par dépôt (simple, manuelle) ; jeton personnel (à éviter) |
| Files | Redis du plan de contrôle pour le service ; **par application** : file en base ou Valkey dédié par environnement | Pas de Redis partagé entre clients | Un conteneur de plus par application | Valkey mutualisé à préfixes : refusé (pas d'isolation) |
| Métriques | Prometheus + cAdvisor + node-exporter | Standard ; `PrometheusExporter.php` existe côté projet | Mémoire à surveiller | VictoriaMetrics si la rétention grossit |
| Journaux | Loki, alimenté par un collecteur (Alloy ou collecteur OpenTelemetry) | Destination Loki déjà gérée par `LogDrains` ; intégré à Grafana | Plus gourmand que VictoriaLogs dans les mesures publiées (M1, bancs d'essai d'un seul auteur) | VictoriaLogs si la mémoire manque ; OpenTelemetry comme **format** de collecte dans tous les cas |
| Tableaux | Écrans de la console ; Grafana pour l'exploitant seul | Le client ne quitte pas le produit | Écrans à écrire | Grafana multi-organisations exposé aux clients : refusé (surface d'attaque) |
| Certificats | Let's Encrypt : **joker DNS-01** pour les sous-domaines, HTTP-01 par domaine personnalisé | Limite de 50 certificats par domaine enregistré et par semaine (T1) : le joker l'évite | DNS-01 demande l'API du fournisseur DNS | ZeroSSL ou autorité interne en installation privée sans Internet |
| Stockage des artefacts | Stockage S3 de la plateforme (`packages/storage` ou MinIO) | Déjà là | — | — |
| Bac à sable | Aucun en régime 1 ; **gVisor** en phase 3 ; **micro-VM** (Kata, Firecracker) en phase 4 | Progressif | gVisor : compatibilité des appels système et surcoût d'entrées-sorties ; micro-VM : KVM requis, donc machines physiques ou virtualisation imbriquée (G1) | Une machine virtuelle par client : simple, sûr, cher ; bon choix pour un gros client |

## 10. Infrastructure et déploiement (livrable 6)

| Palier | Composition | Pour qui |
| --- | --- | --- |
| **0. Un serveur** | supabase-laravel, service Déploiement, Dokploy, Traefik, PostgreSQL, Redis, registre, builds et applications sur la même machine | Démonstration, installation chez un petit client. Un build lourd ralentit tout : limiter CPU et RAM des builds. |
| **1. Deux à trois serveurs** | 1 contrôle (gestion **et BaaS d'exécution** + Dokploy + registre + PostgreSQL), 1 à 2 exécution (Traefik + applications ; builds sur le serveur de contrôle ou un serveur à part) | MVP géré, clients de confiance. Le serveur de contrôle reste un point unique pour le BaaS et les bases : accepté au MVP, dit au client. |
| **2. Cinq serveurs et plus** | 2 contrôle (gestion, BaaS d'exécution et service Déploiement sans état, doublés derrière le proxy), PostgreSQL primaire + réplica (`production/postgres-ha`), 1 build jetable, 3 exécution en Swarm, 1 observabilité, stockage S3 à part | Offre gérée payante |
| **3. Régime public** | Palier 2 + groupe de nœuds « bac à sable » réservé, réseau de build coupé du reste, sortie filtrée | Inscription libre |

**Installation chez un client (mode 1)** : un fichier Compose et une commande d'installation posent le palier 0 ; mêmes images que le mode géré ; `PROJECTS_MODE=registry` ; un seul exploitant, pas de facturation. Dokploy est installé par son script officiel et relié par sa clé d'API ; à terme, l'agent maison retire cette dépendance.

**Hébergement géré (mode 2)** : palier 1 puis 2 ; organisations, plans, facturation ; le plan d'exécution peut aussi être **le serveur du client** enregistré comme serveur distant (« apportez votre serveur ») : la plateforme pilote, le client paie sa machine. C'est le modèle de Dokploy et de Coolify, et il contourne la question de l'isolation.

**Réseau** : DNS `*.apps-exemple.com` vers les nœuds d'exécution (plusieurs enregistrements A, puis adresse flottante ou répartiteur du fournisseur) ; réseau privé entre plans (WireGuard si les serveurs sont chez des hébergeurs différents) ; Dokploy joint ses serveurs par SSH, pas par l'API Docker distante (D6) : aucun port Docker ouvert.

**Haute disponibilité** : les applications tournent sans la gestion (console, service Déploiement, Dokploy). Elles ne tournent **pas** sans le BaaS d'exécution ni sans PostgreSQL si elles s'en servent : ce sont eux qu'il faut doubler en premier (palier 2). Une application à deux répliques sur deux nœuds survit à la perte d'un nœud si le DNS ou le répartiteur retire le nœud mort. Dokploy est un point unique **pour déployer**, pas pour servir. Le plan de contrôle se restaure depuis PostgreSQL (sauvegarde continue existante).

**Scalabilité horizontale** : ajouter un serveur d'exécution = l'enregistrer chez le pilote ; le placement choisit le serveur le moins chargé qui a le bon profil de confiance. Limite attendue : un Swarm de quelques dizaines de nœuds se gère sans difficulté ; au-delà, **non vérifié**.

## 11. Sécurité et isolation (livrable 7)

| Sujet | Régime 1 (MVP) | Régime 2 (public) |
| --- | --- | --- |
| **Exécution du code client** | Utilisateur non root, toutes capacités retirées, `no-new-privileges`, pas de mode privilégié, **jamais le socket Docker**, pas de montage de l'hôte, limites CPU / RAM / processus | En plus : gVisor sur nœuds dédiés, puis micro-VM ; un client ne partage un nœud qu'avec des charges du même profil |
| **Réseau** | Un réseau par application ; un réseau privé par projet relie ses applications entre elles par nom de service, sans passer par Internet ; seul Traefik y entre ; pas d'accès au réseau du plan de contrôle ni aux autres bases | En plus : sortie filtrée (métadonnées de l'hébergeur, plages privées, SMTP 25), débit sortant limité |
| **Build non fiable** | Un Dockerfile exécute du code arbitraire : builds sur serveur dédié, sans secret d'exécution, limites de temps et de taille | Constructeur éphémère par build (détruit ensuite), sans cache partagé entre clients, réseau restreint |
| **Secrets** | Chiffrés dans la base `deploy` avec une clé propre au service (modèle du coffre) ; affichés une fois ; injectés au démarrage ; jamais dans les journaux (réutiliser l'idée de `LogRedactor`) | Clé par organisation ; rotation ; secrets de build séparés des secrets d'exécution |
| **Jetons Git** | Jetons d'installation courts, demandés au moment du build ; webhook vérifié par signature | Idem |
| **Chaîne d'approvisionnement** | Images de base épinglées par condensat ; versions de Dokploy, Traefik, Railpack figées ; registre privé | Analyse des images (Trivy ou équivalent), signature des images, inventaire des composants |
| **Quotas** | Par plan : applications, répliques, CPU, RAM, minutes de build, builds simultanés, domaines | En plus : vérification du compte (téléphone, paiement) avant tout build |
| **Données** | L'application reçoit **ses** identifiants seulement. Base applicative à part (§ 12). Rôle PostgreSQL dédié, sans privilège de cluster, avec **limite de connexions** (à ajouter au provisionneur) | PgBouncer obligatoire ; base sur un cluster séparé de celui de la plateforme |
| **Plan de contrôle** | Dokploy et registre sur réseau privé ; clé de plateforme **à portée** pour le service Déploiement (à créer : aujourd'hui une clé a tous les droits) ; second facteur déjà obligatoire pour l'exploitant | Audit externe ; journal d'audit séparé (`platform_audit_log` non fait) ; programme de divulgation |
| **Domaines** | Domaine des applications distinct de celui de la plateforme ; domaine personnalisé seulement après preuve DNS ; un hôte libéré est retiré du proxy | Demande d'inscription à la liste des suffixes publics ; détection d'hameçonnage ; procédure de retrait |
| **Abus** | Sans objet (clients connus) | Minage, envoi de courrier indésirable, relais : détection CPU soutenue, blocage des ports, suspension (réutiliser la suspension de projet) |

Faits à garder en tête : les deux outils étudiés ont eu des failles donnant à un membre authentifié un accès hors de son organisation, jusqu'à la racine de l'hôte pour Dokploy avant la 0.29.13 (S1 à S5 ; numéros de version tirés de bases de vulnérabilités, à confirmer sur les avis officiels). **Aucun des deux ne doit jamais porter de comptes clients.**

## 12. Lien entre application hébergée et projet

C'est le différenciateur technique : une application déployée reçoit un backend complet sans configuration.

| Variable injectée (noms à fixer) | Contenu | Existant |
| --- | --- | --- |
| URL du projet | `https://<ref>.exemple.com` | Registre |
| Clé publiable, clé secrète | `sl_pk_…`, `sl_sk_…` créées pour l'application | `ProjectApiKeys` ; la portée de la clé secrète reste à décider |
| JWKS, émetteur | Pour vérifier les jetons des utilisateurs dans l'application | `ProjectKeyManager` |
| Point d'accès S3 et clé | Seau dédié à l'application | Accès S3 (n° 19) |
| Temps réel | Adresse du locataire Phoenix | Étape 8 ; création du locataire **non automatisée** |
| Base applicative | Hôte, base, rôle, mot de passe | **À adapter** : même provisionneur, base et rôle distincts de ceux du projet |

**Deux façons d'utiliser les données, à proposer à la création :**
1. **Front + BaaS** (Angular, React, Vue, Next.js) : l'application parle à l'API du projet avec `@supabase-laravel/client`. Pas de base applicative. C'est le cas le plus simple et le plus proche de Supabase + Vercel.
2. **Backend complet** (Laravel, Node, FastAPI) : l'application a **sa propre base** sur le même cluster, créée par le provisionneur existant, et utilise l'auth, le stockage et le temps réel du projet par leurs API. Ses migrations ne touchent jamais le schéma du socle.

Sans code supplémentaire : les webhooks de base (`packages/webhooks`), les tâches planifiées (`packages/cron`) et les hooks d'authentification (webhook HTTPS signé) peuvent viser l'URL de l'application hébergée.

## 13. Fonctions sans Edge Functions

supabase-laravel n'a pas de fonctions Edge et n'en aura pas dans son socle. Proposition, en phase 3 :
- Une **fonction** est une petite application du moteur : un dossier `functions/<nom>` du dépôt, construit avec une image modèle (Node, Deno ou PHP), un processus `web` à faibles ressources.
- Elle est servie sur `https://<ref>.exemple.com/functions/v1/<nom>` : le proxy route vers le conteneur après vérification du jeton avec le JWKS du projet.
- Elle reçoit les variables du § 12. Elle peut être appelée par un webhook de base, une tâche planifiée ou un hook d'authentification.
- Pas d'exécution « à la périphérie » ni de démarrage à froid en millisecondes : ce sont des conteneurs permanents de petite taille. La mise en veille demanderait un proxy d'activation (**piste non étudiée**).

## 14. Mise à l'échelle et coûts

- **Phases 1 et 2** : échelle manuelle (répliques, CPU, RAM par type de processus), redémarrage automatique et contrôles de santé par Swarm.
- **Phase 3** : boucle dans le service Déploiement. Toutes les 30 secondes, elle lit CPU, mémoire et longueur de file ; elle appelle `changer d'échelle` entre `replicas_min` et `replicas_max`, avec délai de stabilisation pour éviter les oscillations. Les workers s'ajustent sur la longueur de la file, pas sur le CPU.
- **Pics de trafic** : la capacité des nœuds est fixe ; l'ajout automatique de serveurs chez un hébergeur est une phase 4.
- **Maîtrise des coûts** : tailles prédéfinies, réservation = limite (pas de surréservation au début), plafond de dépense par organisation, suspension des environnements d'aperçu inactifs, purge des images et des caches de build.

## 15. Comparaison avec les concurrents

Prix relevés le 24/11/2026, en dollars, à revérifier avant tout usage commercial.

| | Modèle | Processus permanents, workers | Mise à l'échelle auto | Installation privée | BaaS intégré | Prix indicatifs |
| --- | --- | --- | --- | --- | --- | --- |
| **Laravel Cloud** | Géré, sur AWS Graviton | Oui : processus de fond, planificateur, grappes de workers, files gérées | Oui (jusqu'à 10x en Growth, illimité en Business), veille à zéro | Non | Bases MySQL, PostgreSQL sans serveur (Neon), Valkey, stockage (R2), Reverb ; pas d'auth ni de RLS | 5, 20, 200 $/mois + usage ; Flex 1 Go ≈ 0,018 $/h ; 10 à 250 domaines selon le plan (L1) |
| **Vercel** | Géré, fonctions | Fonctions à la demande ; produits Workflows, Queues, Cron ; conteneurs permanents **non vérifié** | Oui | Non | Non (partenaires) | Hobby 0 $, Pro 20 $/mois + usage (V1) ; durée maximale d'une fonction **non vérifiée** |
| **Railway** | Géré, conteneurs à l'usage | Oui | Verticale à l'usage ; horizontale **non vérifiée** | Non | Bases en un clic | 5 et 20 $/mois ; 20 $/vCPU et 10 $/Go de RAM par mois, facturés à la seconde (R1) |
| **Render** | Géré, tailles fixes | Oui (workers, cron) | Oui (plans supérieurs, **détail non vérifié**) | Non | PostgreSQL, clé-valeur | 0,5 CPU / 512 Mo : 7 $ ; 1 CPU / 2 Go : 25 $ ; 2 CPU / 4 Go : 85 $/mois ; espace de travail Pro 25 $, peut-être antérieur au changement de plans d'avril 2026 (E1, E2) |
| **Coolify** | Logiciel libre, vos serveurs | Oui | Non | Oui | Non (catalogue de services en un clic) | Gratuit en installation privée |
| **Dokploy** | Logiciel à cœur libre, vos serveurs | Oui (Swarm) | Non (**non vérifié**) | Oui | Non | Gratuit en installation privée ; fonctions d'entreprise sous licence |
| **Cette plateforme** | Installation privée d'abord, géré ensuite | Oui | Phase 3 | **Oui** | **Oui : auth, RLS, REST, GraphQL, temps réel, stockage S3, vecteurs, hors ligne, paiement mobile, SYSCOHADA** | À définir |

**Où l'offre peut gagner** : aucun concurrent ne réunit hébergement, BaaS et installation privée. Pour les marchés visés s'ajoutent :
- **le mode hors ligne** avec synchronisation (`packages/sync`), absent de Supabase ;
- **le paiement mobile** (Wave, Orange Money, MTN ; passerelles présentes dans le dépôt, non éprouvées en conditions réelles) comme brique, et pour **facturer la plateforme elle-même** en monnaie locale, là où la carte bancaire internationale exclut la plupart des clients ;
- **la comptabilité SYSCOHADA** et les exports réglementaires (même réserve) ;
- **l'hébergement dans le pays ou chez le client** (administrations, banques, microfinance), que les plateformes gérées ne proposent pas ;
- un interlocuteur et une documentation en français et en portugais.

**Où elle ne gagnera pas** : réseau mondial, veille à zéro, démarrage en millisecondes, catalogue de bases. Il ne faut pas se battre sur ces points.

## 16. Réutilisable, à adapter, à créer

| Sans modification | À adapter | À créer |
| --- | --- | --- |
| Registre, base par projet, `ProjectContext` | Clés de plateforme **par portée** (étape 12) | Service Déploiement (`apps/deploy`) et API `/deploy/v1` |
| Provisionnement, suspension, purge, sauvegardes | Organisations, membres, **espace client** dans la console (aujourd'hui exploitant seul) | Interface de pilote + pilote Dokploy |
| Clés d'API de projet, JWKS par projet | `PlatformLimits` : limites de calcul ; `ProjectUsageCollector` : consommation de calcul | Application GitHub, réception des webhooks, détection du cadre |
| Stockage S3, temps réel, auth, REST, GraphQL | Provisionneur : base applicative, limite de connexions par rôle | Modèle d'image Laravel (depuis `production/Dockerfile`), modèles statique et Node |
| Webhooks de base, tâches planifiées, hooks d'auth (comme déclencheurs) | Portée de la clé secrète (`service_role` ou non) | Écrans : assistant de création, déploiements, journaux en direct, métriques, domaines, variables |
| PostgreSQL haute disponibilité | `LogDrains` : source « application » | Vérification DNS des domaines personnalisés, certificat joker |
| Paiement mobile (pour la facturation) | Création automatique du locataire Phoenix | Plans, facturation, plafond de dépense |
| Branches de base (pour les aperçus) | Alertes : métriques d'application | Phase 3 : agent, pilote Docker, boucle de mise à l'échelle, fonctions |
| Supervision des bases dans le Studio (Rapports, Connexions, Conseiller) | — | — |
| MCP (outils en lecture) | MCP : outils « lister et déployer une application » | Phase 4 : bac à sable, constructeurs éphémères, lutte contre l'abus |

## 17. Hypothèses du propriétaire que cette étude conteste

| Hypothèse | Avis | Pourquoi |
| --- | --- | --- |
| « Faire évoluer Supabase » | Corrigé | Le socle est supabase-laravel ; il n'a ni fonctions Edge ni couche containerd à réutiliser. |
| « Concurrencer Laravel Cloud » | À resserrer | Frontalement, non : infrastructure AWS, veille à zéro, équipe dédiée. Sur le créneau « backend intégré + installation privée + marchés africains », oui. |
| « Une vraie plateforme multi-technologies » dès le départ | Réduire | Trois chemins soignés (Laravel, front statique, Node) et le Dockerfile pour tout le reste. Chaque cadre « détecté » est un engagement de support. |
| « Son propre moteur Compute » dès le départ | Reporter | Dokploy, déjà exploité, fournit build, proxy, certificats et serveurs distants. Le moteur maison se justifie par le bac à sable, la mise à l'échelle et l'indépendance, pas avant. |
| « Isolation stricte » en mode géré | Conditionnel | Vraie seulement avec gVisor ou micro-VM. Le MVP sert des clients de confiance et le dit. |
| « Étudier Firecracker » | Phase 4 | KVM requis ; hors de portée d'un serveur virtuel ordinaire. gVisor est l'étape intermédiaire. |
| « Nomad » comme option | Écarter | Licence BSL, non open source : contraire à la contrainte « composants open source ». |
| « Mise à l'échelle automatique » comme besoin central | Relativiser | Les applications visées (métier, institutions, collecte) ont un trafic stable. Limites, redémarrage et échelle manuelle d'abord. |
| « Dashboard : interface existante » | Incomplet | La console actuelle est celle de l'exploitant. L'espace client, les organisations et les plans sont à créer. |
| « Queue : Redis » | Préciser | Jamais de Redis partagé entre clients : file en base, ou Valkey par environnement. |
| « Self-hosted = même produit que le géré » | D'accord, avec une réserve | Même code, mais deux profils d'isolation et deux niveaux d'exploitation. |
| « Simplicité de Dokploy » | Nuancer | Dokploy est un outil pour un exploitant unique ; ce n'est pas une frontière entre clients. |

## 18. Ressources (livrable 8)

Ordres de grandeur. Les prix des hébergeurs ont fortement bougé en 2026 (H1) : **tout montant est à revérifier**.

**Serveurs**

| Palier | Machines | Capacité estimée | Coût mensuel indicatif |
| --- | --- | --- | --- |
| 0 | 1 × 8 vCPU / 16 Go | Démonstration, 5 à 10 petites applications à côté de la plateforme | Quelques dizaines d'euros chez un hébergeur européen à bas coût (**non vérifié**) |
| 1 | 1 × 4 vCPU / 8 Go (contrôle) + 2 × 8 vCPU / 32 Go (exécution) | Environ 60 petites applications (web 512 Mo + worker 256 Mo, 25 % de réserve, sans surréservation) | Une à quelques centaines d'euros (**non vérifié**) |
| 2 | 2 contrôle + 2 PostgreSQL + 1 build + 3 exécution (16 vCPU / 64 Go) + 1 observabilité + stockage | 120 à 180 petites applications, perte d'un nœud tolérée à 120 | Plusieurs centaines à un millier d'euros (**non vérifié**) |
| 3 | Palier 2 + nœuds « bac à sable » (machines physiques si micro-VM) | Selon la demande | À chiffrer en phase 4 |

Repère de prix de vente : 1 vCPU / 2 Go se vend 25 $/mois chez Render et environ 40 $/mois à l'usage chez Railway ; une instance 1 Go de Laravel Cloud revient à environ 12 $/mois si elle tourne en continu (calcul à partir de L1, R1, E1).

**Hébergement en Afrique** : des régions existent en Afrique du Sud (Google à Johannesbourg, AWS au Cap) et une offre régionale annonce Lagos (A1 à A3) ; rien de vérifié pour Abidjan ou Dakar. Tant que ce n'est pas tranché, l'argument « données dans le pays » repose sur l'installation chez le client.

**Équipe**

| Phase | Profils | Durée indicative |
| --- | --- | --- |
| 0 et 1 (MVP) | 1 développeur Laravel / Angular confirmé, à l'aise avec Docker (méthode actuelle du dépôt, assistée par agent) + le propriétaire pour l'exploitation | 5 à 6 mois seul (somme des tailles du § 19 : phase 0 ≈ 5 à 7 semaines, phase 1 ≈ 15 à 18 semaines) ; 3 à 4 mois à deux, les étapes 0.1 / 0.3 et 1.3 / 1.6 se menant en parallèle |
| 2 | Le même + 1 développeur front à temps partiel | 10 à 12 semaines |
| 3 | + 1 ingénieur système (agent en Go ou PHP, réseau, observabilité) | 3 à 4 mois |
| 4 | + sécurité (audit externe), astreinte à 2 personnes au minimum, support | Continu ; ne pas ouvrir avant |

Coûts annexes : nom de domaine dédié aux applications, fournisseur DNS avec API, audit de sécurité avant le régime public, licence Dokploy **seulement** si une fonction du dossier propriétaire devenait nécessaire (non prévu).

## 19. Roadmap (livrable 9) et MVP (livrable 10)

**S** quelques jours, **M** une à deux semaines, **L** plus de deux semaines.

| # | Étape | Taille | Critère de fin |
| --- | --- | --- | --- |
| **Phase 0 — Préalables** | | | |
| 0.1 | Mode `registry` éprouvé en préproduction (`deploiement.md` § 6) | M | Deux projets créés, isolés, sauvegardés, restaurés sur un vrai serveur |
| 0.2 | Organisations, membres, clés de plateforme par portée (étape 12 réduite) | L | Une clé limitée à un projet est refusée sur un autre ; un membre ne voit que son organisation |
| 0.3 | Essais techniques : API Dokploy de bout en bout (créer, construire, déployer, lire les journaux, revenir en arrière) ; accès Git ; Railpack sur une application Laravel et une application Angular | M | Compte rendu : ce que l'API fait, ne fait pas, et les contournements |
| **Phase 1 — MVP** | | | |
| 1.1 | Service Déploiement : modèle, machine à états, API `/deploy/v1`, interface de pilote | L | Un déploiement interrompu reprend à l'étape suivante ; suite de tests de contrat du pilote |
| 1.2 | Pilote Dokploy | L | La suite de contrat passe sur un Dokploy réel |
| 1.3 | Application GitHub, webhook, détection du cadre, modèles d'image (Laravel, statique, Node) | L | Un `git push` déclenche un déploiement ; un webhook mal signé est refusé |
| 1.4 | Variables et secrets, lien au projet, base applicative | M | Une application Laravel migre sa base et lit un fichier du stockage du projet sans réglage manuel |
| 1.5 | Sous-domaine, certificat joker, un domaine personnalisé vérifié | M | Domaine non vérifié refusé ; certificat posé sans intervention |
| 1.6 | Espace client : assistant, déploiements, journaux, retour arrière, ressources | L | Parcours complet dans un navigateur, sans ligne de commande |
| 1.7 | Limites de calcul par organisation | S | Dépassement refusé avec un message clair |
| **Phase 2 — Exploitation** | | | |
| 2.1 | Multi-serveurs, serveur de build, registre, placement | L | Perte d'un nœud d'exécution sans coupure d'une application à deux répliques |
| 2.2 | Journaux et métriques centralisés, alertes, export | L | Journal d'une application retrouvé après redémarrage ; alerte reçue |
| 2.3 | GitLab, environnements d'aperçu avec branche de base | L | Une demande de fusion donne une URL et une base temporaires, purgées à la fermeture |
| 2.4 | Consommation, plans, facturation par paiement mobile | L | Facture mensuelle produite et réglée en monnaie locale |
| **Phase 3 — Moteur** | | | |
| 3.1 | Agent et pilote Docker maison | L | La suite de contrat passe sans Dokploy |
| 3.2 | Mise à l'échelle automatique | M | Montée et descente sous charge sans oscillation |
| 3.3 | Nœuds gVisor, filtrage de sortie | L | Tests d'évasion connus échoués ; applications de référence compatibles |
| 3.4 | Fonctions | M | Fonction appelée par un webhook de base avec jeton vérifié |
| **Phase 4 — Régime public** | | | |
| 4.1 | Micro-VM, constructeurs éphémères, lutte contre l'abus, audit externe | L | Rapport d'audit sans point critique ouvert |
| 4.2 | Pilote Kubernetes, plusieurs régions | L | Sur demande seulement |

### MVP (phases 0 et 1)

**Périmètre** : hébergement géré ou privé pour **clients de confiance**, sur un à trois serveurs, piloté par Dokploy.
- Sources : dépôt GitHub (application de la plateforme) ou image Docker.
- Builds : Dockerfile, Railpack, site statique ; modèles Laravel (php-fpm + Nginx par défaut ; FrankenPHP ou Octane par simple changement de commande), Node, front Angular / React / Vue.
- Environnements `production` et `staging`, une branche chacun, déploiement au push.
- Processus `web`, `worker`, `scheduler`, `release` ; répliques et tailles réglées à la main ; contrôle de santé ; redémarrage automatique.
- Variables et secrets ; variables du projet lié ; base applicative.
- Sous-domaine automatique en HTTPS ; un domaine personnalisé vérifié.
- Historique, journaux de build et d'exécution, retour arrière en un clic, CPU et RAM instantanés.
- Tout par l'API `/deploy/v1` ; écrans dans la console.

**Exclu** : inscription libre et code non fiable ; mise à l'échelle automatique et veille à zéro ; GitLab ; aperçus ; journaux et métriques historisés ; facturation ; fonctions ; Redis géré ; volumes persistants ; Kubernetes ; plusieurs régions ; moteur maison.

**Démonstration de fin de MVP** :
1. Créer un projet, puis une application Laravel depuis un dépôt GitHub en moins de dix minutes, sans ligne de commande.
2. L'application répond en HTTPS sur son sous-domaine, authentifie un utilisateur du projet, écrit dans sa base, envoie un fichier au stockage du projet, traite une tâche en file et une tâche planifiée.
3. Un `git push` redéploie sans coupure ; un déploiement cassé laisse l'ancienne version en service ; le retour arrière prend moins d'une minute.
4. Un front Angular lié au même projet est en ligne en un parcours.
5. L'application d'un second projet ne peut joindre ni la base, ni le réseau, ni les secrets du premier (test écrit).
6. Arrêter le service Déploiement et Dokploy ne coupe aucune application (le BaaS d'exécution et PostgreSQL, eux, doivent rester en service).

## 20. Risques

| Risque | Gravité | Probabilité | Parade |
| --- | --- | --- | --- |
| Évasion de conteneur ou accès entre clients | Critique | Faible en régime 1, élevée en public sans bac à sable | Deux régimes ; pas d'inscription libre avant la phase 4 ; durcissement dès le MVP |
| Faille de Dokploy exploitée | Critique | Moyenne (précédents 2025-2026) | Seul client = notre service ; réseau privé ; version figée ; veille des avis |
| Changement d'API, de licence ou de rythme de Dokploy | Élevée | Moyenne | Interface de pilote, tests de contrat, Coolify en repli, moteur maison en phase 3 |
| L'API de Dokploy ne couvre pas un besoin (journaux, tâche ponctuelle, retour arrière) | Moyenne | Moyenne | Essai 0.3 avant tout engagement ; repli par SSH sur le serveur |
| Mode `registry` défaillant en conditions réelles | Élevée | Moyenne (jamais éprouvé) | Phase 0.1 obligatoire |
| Build malveillant (vol de secret, minage) | Élevée | Faible en régime 1 | Serveur de build séparé, sans secret d'exécution, limites de temps |
| Épuisement des connexions PostgreSQL par une application | Élevée | Moyenne | Limite par rôle, PgBouncer, base applicative séparée |
| Voisin bruyant | Moyenne | Élevée | Limites CPU / RAM, pas de surréservation, placement |
| Périmètre trop large | Élevée | Élevée | MVP à trois chemins ; exclusions écrites |
| Coût de support d'une offre gérée (astreinte) | Élevée | Élevée | Commencer par l'installation privée et « apportez votre serveur » |
| Limites de certificats Let's Encrypt | Moyenne | Moyenne | Joker DNS-01 ; HTTP-01 pour les seuls domaines personnalisés |
| Migration de base irréversible après retour arrière | Élevée | Moyenne | Processus `release`, sauvegarde avant déploiement, avertissement à l'écran |
| Hameçonnage sur les sous-domaines | Moyenne | Faible en régime 1 | Domaine distinct, clients connus ; procédure de retrait en phase 4 |
| Latence depuis l'Afrique de l'Ouest | Moyenne | Élevée | Installation dans le pays ; mesurer avant de promettre |
| Dépendance à une seule personne | Élevée | Élevée | Documents de conception, tests de contrat, runbooks d'exploitation |

## 21. Analyses demandées au § 6 de la demande : où les trouver

| Point demandé | Section |
| --- | --- |
| Ce que la pile possède, ce qu'il faut développer | § 2, § 16 |
| Composants réutilisables sans modification | § 16 |
| Fonctionnalités demandant une nouvelle architecture | § 5, § 6, § 16 (colonne « à créer ») |
| Limites techniques | § 3 |
| Risques de sécurité des conteneurs multi-utilisateurs | § 11, § 20 |
| Isolation des applications et des données | § 11, § 12 |
| Coûts d'infrastructure | § 14, § 18 |
| Scalabilité horizontale, haute disponibilité | § 10, § 14 |
| Mises à jour et migrations | § 8 |
| Offre gérée multi-locataire | § 3, § 10, § 11 |
| Comparaison avec les concurrents | § 4, § 15 |

## 22. Recommandation finale

1. **Ne pas écrire de moteur d'exécution maintenant.** Écrire le service Déploiement et son interface de pilote ; brancher Dokploy.
2. **Commencer par la phase 0** : sans mode `registry` éprouvé, organisations et clés à portée, rien de ce qui suit ne tient.
3. **Vendre d'abord l'installation privée et l'hébergement de clients connus**, avec le backend intégré comme argument. Ne pas ouvrir d'inscription libre avant le bac à sable et un audit.
4. **Trois chemins soignés** (Laravel, front statique, Node) plutôt que neuf cadres à moitié pris en charge.
5. **Garder la porte ouverte** : interface de pilote, tests de contrat, tables propres comme source de vérité. Le moteur maison, gVisor, Kubernetes et les fonctions s'ajoutent sans changer l'API ni les écrans.

**Points à trancher par le propriétaire :**
- Régime visé la première année : clients de confiance seulement, ou inscription libre ?
- Pilote du MVP : Dokploy (recommandé) ou Coolify ?
- Service Déploiement dans ce monorepo (`apps/deploy`, recommandé) ou dans un dépôt à part ?
- Nom de domaine dédié aux applications, et fournisseur DNS avec API pour le certificat joker.
- La clé secrète d'un projet donne-t-elle `service_role` ? (ouvert depuis l'étape 9)
- Base applicative séparée par défaut (recommandé), ou accès direct à la base du projet ?
- Où héberger l'offre gérée : Europe, Afrique du Sud, ou dans le pays du client ?
- Modèle de prix : forfait par taille (comme Render) ou à l'usage (comme Railway et Laravel Cloud) ? Le forfait est plus simple à facturer par paiement mobile.
- Licence du service Déploiement : ouverte comme le socle, ou réservée ?

## 23. Sources (consultées le 24/11/2026)

Dokploy
- D1. API, authentification `x-api-key`, groupes : https://docs.dokploy.com/docs/api
- D2. Référence « application » (méthodes de build, limites, répliques, Swarm, registres) : https://docs.dokploy.com/docs/api/reference-application
- D3. Serveurs distants, serveurs de build : https://docs.dokploy.com/docs/core/remote-servers
- D4. Licence (Apache 2.0 hors `/proprietary`) : https://github.com/Dokploy/dokploy/blob/canary/LICENSE.MD et https://github.com/Dokploy/dokploy/blob/canary/LICENSE_PROPRIETARY.md
- D5. Fonctions d'entreprise : https://docs.dokploy.com/docs/core/enterprise
- D6. Guide de durcissement : https://docs.dokploy.com/docs/core/guides/production-hardening

Coolify
- C1. Dépôt et licence : https://github.com/coollabsio/coolify
- C2. Autorisation de l'API : https://coolify.io/docs/api-reference/authorization
- C3. Référence de l'API : https://coolify.io/docs/api-reference

Sécurité des deux outils
- S1. CVE-2026-72863 (Dokploy) : https://osv.dev/vulnerability/CVE-2026-72863
- S2. Failles Coolify 2025-2026 : https://thehackernews.com/2026/01/coolify-discloses-11-critical-flaws.html
- S3. Contournement entre équipes dans Coolify : https://solidpoint.net/blog/coolify-cross-tenant-authorization-bypass
- S4. CVE-2026-34592 (Coolify) : https://www.sentinelone.com/vulnerability-database/cve-2026-34592/
- S5. CVE-2026-57498 (Coolify) : https://www.sentinelone.com/vulnerability-database/cve-2026-57498/

Concurrents
- L1. Laravel Cloud, plans et prix : https://laravel.com/cloud/docs/pricing
- V1. Vercel, prix : https://vercel.com/pricing
- R1. Railway, plans et tarifs : https://docs.railway.com/pricing/plans
- E1. Render, prix : https://render.com/pricing.md
- E2. Render, nouveaux identifiants de plans : https://render.com/docs/compute-plans-update

Build
- B1. Nixpacks en maintenance : https://github.com/railwayapp/nixpacks
- B2. Railpack : https://blog.railway.com/p/introducing-railpack
- B3. Builds sans privilèges : https://kubernetes.web.cern.ch/blog/2025/06/19/rootless-container-builds-on-kubernetes/

Isolation
- G1. Comparaisons Kata, Firecracker, gVisor (blogs d'éditeurs, à prendre comme indicatifs) : https://northflank.com/blog/kata-containers-vs-firecracker-vs-gvisor
- G2. gVisor avec Docker : https://gvisor.dev/docs/user_guide/quick_start/docker/ ; runtime et Swarm : https://forums.docker.com/t/docker-swarm-with-gvisor/140846 ; runtimes alternatifs : https://docs.docker.com/engine/daemon/alternative-runtimes/

Orchestration, proxy, certificats
- O1. Swarm, support Mirantis : https://www.mirantis.com/blog/mirantis-guarantees-long-term-support-for-swarm/
- N1. Licence de Nomad : https://raw.githubusercontent.com/hashicorp/nomad/v1.7.5/LICENSE et https://hashicorp.com/license-faq
- P1. Traefik, configuration dynamique : https://doc.traefik.io/traefik/reference/routing-configuration/dynamic-configuration-methods/
- P2. Caddy, certificat à la demande : https://caddyserver.com/docs/automatic-https
- T1. Let's Encrypt, limites : https://letsencrypt.org/docs/rate-limits/

Observabilité, hébergeurs
- M1. VictoriaLogs et Loki : https://truefoundry.com/blog/victorialogs-vs-loki
- H1. Hausses de prix Hetzner en 2026 : https://www.tomshardware.com/tech-industry/hetzner-to-raise-prices-by-up-to-37-percent-from-april-1
- A1. Région Google de Johannesbourg : https://techcrunch.com/2024/01/31/googles-first-africa-cloud-region-now-operational/
- A2. Offre régionale à Lagos : https://tech.africa/africloud-opens-its-lagos-region-nigeria-joins-lisbon-and-johannesburg/
- A3. Azure en Afrique du Sud (état actuel non vérifié) : https://azure.microsoft.com/fr-fr/blog/microsoft-opens-first-datacenters-in-africa-with-general-availability-of-microsoft-azure/

**Non vérifié, à confirmer avant décision** : versions courantes de Dokploy et de Coolify ; point d'entrée exact du retour arrière et de la lecture des journaux dans l'API de Dokploy ; prise en charge de Swarm par Coolify ; détection de Laravel par Railpack ; `default-runtime` gVisor avec Swarm sur les versions actuelles de Docker ; durée maximale des fonctions Vercel ; mise à l'échelle horizontale de Railway et de Render ; prix absolus des serveurs ; offres d'hébergement à Abidjan et à Dakar ; fournisseur HTTP de Traefik v3 ; état en conditions réelles des passerelles de paiement mobile du dépôt.
