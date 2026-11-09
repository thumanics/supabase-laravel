# AuthClient

Client Angular de la brique auth (`packages/auth`), sur le modèle de `supabase.auth` de supabase-js, et **source de vérité de l'état de session** dans l'application.

Sources Supabase reprises :

- `onAuthStateChange` : https://supabase.com/docs/reference/javascript/auth-onauthstatechange
- API MFA (`mfa.enroll / challenge / verify / challengeAndVerify / unenroll / listFactors / getAuthenticatorAssuranceLevel`) : https://supabase.com/docs/reference/javascript/auth-mfa-api
- Niveaux `aal1` / `aal2` et TOTP : https://supabase.com/docs/guides/auth/auth-mfa et https://supabase.com/docs/guides/auth/auth-mfa/totp
- Synchronisation entre onglets : `BroadcastChannel` de `GoTrueClient` (supabase-js)

## Ce qui diffère de supabase-js, volontairement

La session du navigateur reste le **cookie HttpOnly Sanctum + jeton CSRF** (décision du programme, phase 2). Aucun jeton d'accès ni de rafraîchissement n'arrive dans JavaScript ni dans `localStorage`. `AuthSession` décrit donc l'**état** de la session (utilisateur, `aal`, second facteur en attente), pas ses identifiants. `TOKEN_REFRESHED` signifie « le serveur a reconfirmé la session ».

## Utilisation

```ts
const auth = inject(AuthClient);

auth.user();             // signal : utilisateur ou null
auth.status();           // 'loading' | 'signed_out' | 'mfa_pending' | 'signed_in'
auth.aal();              // 'aal1' | 'aal2' | null

auth.onAuthStateChange((event, session) => { /* INITIAL_SESSION, SIGNED_IN, SIGNED_OUT, ... */ });

const { data } = await auth.mfa.enroll({ factorType: 'totp' });   // data.totp.uri -> <vex-qr-code>
await auth.mfa.verify({ factorId: data!.id, code });              // 1er code : pas de challenge
await auth.mfa.challengeAndVerify({ factorId, code });            // facteur déjà vérifié
await auth.signOut({ scope: 'others' });                          // local | global | others
```

Toutes les méthodes renvoient `{ data, error }` (`AuthError` avec un `code` machine) et ne rejettent jamais pour une erreur HTTP.

## Où vit l'état

- Une seule lecture `GET /api/authenticate` (publique, 200 pour tous) donne l'état : `status`, `user`, `otp_pending`, `aal`, `mfa_required`.
- Les gardes (`authGuard`, `otpGuard`, `noAuthGuard`, `permissionGuard`) appellent `getSession()` : le serveur n'est interrogé que si l'état est inconnu (premier chargement, F5) ou invalidé.
- L'état est invalidé ou mis à jour par : la connexion (`AuthService.login`), le code OTP accepté, la vérification d'un facteur, le 403 `otp_required`, le 401 de session expirée (`ErrorInterceptor`), la déconnexion, et les autres onglets.

## Synchronisation entre onglets

`SIGNED_IN`, `SIGNED_OUT`, `USER_UPDATED` et `MFA_CHALLENGE_VERIFIED` sont diffusés sur le `BroadcastChannel` `supabase-laravel.auth`. Seul le nom de l'événement circule : l'onglet qui le reçoit redemande l'état au serveur (sauf `SIGNED_OUT`, appliqué directement puisque le cookie est commun). `provideAuthTabSync()` (`services/auth-tab-sync.ts`) fait suivre la navigation : déconnexion dans un onglet = retour à la connexion partout ; connexion ou second facteur validé ailleurs = ouverture de l'application.

## Écrans

- `/mfa` (`auth/mfa/mfa-challenge`) : second facteur de la connexion par application d'authentification. La page `/otp` y renvoie quand le compte a un facteur TOTP vérifié ; le code par e-mail reste possible (`/otp?method=email`) **seulement si le compte l'a aussi choisi** (réglage OTP ou facteur `email`) : pour un compte gardé par son application seule, l'API refuse `/api/send-otp` et `/api/verify-otp` (403 `email_otp_enabled: false`), le code envoyé dans la boîte mail ne remplace pas l'application (codes de secours pour un appareil perdu).
- Paramètres > « Application d'authentification (TOTP) » (`pages/settings/mfa-totp`) : ajout (QR code rendu sans librairie par `shared/qr-code`, clé secrète affichée), vérification, retrait.
- `MfaStepUpService` : `run(() => action())` ouvre le challenge aal2 quand l'API répond `aal2_required`, puis rejoue l'action.

## Ce qui reste à migrer

`AuthService` (`services/auth-service.ts`) est gardé pour la compatibilité : il recopie l'état du store dans ses anciens champs (`user`, `user$`, `response`, `Auth.userEmitter`) et garde ce qui n'est pas encore passé à l'AuthClient.

1. **Connexion, inscription, mot de passe oublié / réinitialisation, vérification d'e-mail** : encore sur `/api/login`, `/api/register`... à remplacer par `signInWithPassword()`, `signUp()`, `resetPasswordForEmail()`, `updateUser()` quand `packages/auth` exposera ces endpoints (`/auth/v1/token?grant_type=password`, `/auth/v1/signup`, `/auth/v1/recover`, `PUT /auth/v1/user`).
2. **Code OTP par e-mail** (`/api/send-otp`, `/api/verify-otp`, `/api/toggle-otp`) : à basculer sur le facteur `email` de `/auth/v1/factors` (challenge + verify) ; la page `/otp` pourra alors réutiliser `vex-mfa-challenge-form`.
3. **Déconnexion** : `AuthService.logout()` appelle encore `/api/logout` (qui oublie aussi le cookie « se souvenir de moi » et journalise), puis `AuthClient.notifySignedOut()`. À remplacer par `AuthClient.signOut()` quand `/auth/v1/logout` fera le même travail.
4. **Lecteurs de `AuthService.user` / `user$` / `response`** (menus, permissions, paramètres, minuteur d'inactivité, `ModuleRegistryService`, `Auth` statique) : à faire lire `AuthClient.user()` / `onAuthStateChange`, puis supprimer la recopie.
5. **`AuthService.authenticate()` / `resetAuthenticateCache()`** : dépréciés, délèguent à `refreshSession()` / `invalidate()`. Appelants restants : le minuteur d'inactivité d'`AppComponent` (`authenticate()`) ; la page de connexion, la page `/otp` et l'`ErrorInterceptor` (`resetAuthenticateCache()`), à faire appeler `AuthClient.invalidate()` directement.
6. **Écouteurs temps réel** : le `RealtimeClient` (`core/realtime-client`) est branché sur `onAuthStateChange` (connexion, sign-in Pusher, canaux `menus` et `global-backup-status`) ; les canaux historiques de `WebsocketService.initListeners` (`user.{id}`, `App.Models.User.{id}`, `presence-online-users`) restent démarrés par la recopie d'`AuthService`, voir `core/realtime-client/README.md`.
7. **Codes de secours, ré-authentification, liste des appareils** : `packages/auth` les expose (`/auth/v1/recovery-codes`, `/auth/v1/reauthenticate`, `/auth/v1/sessions`) ; `listSessions()` / `revokeSession()` / `signOut({ scope })` existent côté client, les écrans restent à faire.
