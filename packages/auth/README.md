# supabase-laravel/auth

Authentification « à la Supabase » pour Laravel : sessions par appareil (aal1/aal2),
facteurs MFA (TOTP, code e-mail, codes de secours), jetons ES256 courts + refresh
rotatif avec détection de réutilisation, JWKS et rotation des clés, contrôle HIBP,
réauthentification, journal d'audit et événements Laravel équivalents aux hooks Supabase.

Aucune dépendance tierce : ES256 via `ext-openssl`, TOTP (RFC 6238) et base32 maison.

## Installation (monorepo)

`apps/api/composer.json` charge le package en PSR-4 (`SupabaseLaravel\Auth\` →
`../../packages/auth/src/`) et `bootstrap/providers.php` enregistre
`SupabaseLaravel\Auth\AuthServiceProvider`. Pour une installation en dépôt `path`
classique : `composer require supabase-laravel/auth:*@dev` (le provider est auto-découvert).

```bash
php artisan migrate                       # auth_sessions, auth_mfa_*, auth_refresh_tokens, auth_signing_keys, auth_audit_log…
php artisan vendor:publish --tag=supabase-auth-config
php artisan supabase-auth:keys rotate     # première clé ES256 (sinon générée à la demande)
```

Variables utiles : `AUTH_SESSION_IDLE_MINUTES`, `AUTH_SESSION_MAX_MINUTES`, `AUTH_JWT_TTL`,
`AUTH_JWT_ISSUER`, `AUTH_REFRESH_TTL_MINUTES`, `AUTH_HIBP_ENABLED`, `AUTH_REAUTH_WINDOW_MINUTES`,
`AUTH_MAGIC_LINK_REDIRECT`, `AUTH_EXTERNAL_PROVIDERS`.

## Ce que le package pose sur chaque requête `/api/*` et `/auth/v1/*`

Le middleware `AuthenticateSession` (groupe `api`) charge la ligne `auth_sessions` de la
requête (cookie de session Laravel ou JWT Bearer), refuse une session révoquée, inactive
trop longtemps ou arrivée en fin de vie (401 `session_expired`), met à jour `last_seen_at`
et expose les attributs du contrat d'équipe :

| Attribut | Valeur |
| --- | --- |
| `auth.session_id` | id de la ligne `auth_sessions` |
| `auth.aal` | `aal1` (mot de passe) ou `aal2` (second facteur vérifié pour CETTE session) |
| `auth.mfa_required` | `true` si le compte possède un facteur vérifié (ou `users.otp_enabled`) |

Côté application : `SecondFactorSession` considère `auth.aal === 'aal2'` comme validé et
`auth.mfa_required` comme « gate OTP », si bien qu'un compte TOTP reste bloqué par
`EnsureOtpIsVerified` tant que sa session n'est pas aal2. Le code e-mail existant
(`/api/verify-otp`) élève lui aussi la session (`AuthSessions::elevateCurrent`).

Le guard `supabase-jwt` est ajouté à `sanctum.guard` : `auth:sanctum` accepte le cookie,
un JWT ES256 du package ou un personal access token Sanctum.

## Endpoints (`/auth/v1`)

| Méthode | Route | Rôle |
| --- | --- | --- |
| POST | `/token?grant_type=password` | `{email, password, device_name?}` → `access_token`, `refresh_token`, `aal`, `mfa_required`, `user` |
| POST | `/token?grant_type=refresh_token` | rotation ; réutilisation hors fenêtre de 10 s → session révoquée (401) |
| GET | `/.well-known/jwks.json` | clés `current`, `previous`, `standby` |
| GET | `/user` | utilisateur, `session_id`, `aal`, facteurs |
| GET | `/sessions` · DELETE `/sessions/{id}` | mes appareils ; révocation d'un seul |
| POST | `/logout?scope=local\|global\|others` | déconnexion |
| GET/POST | `/factors` | liste / enrôlement (`factor_type`: `totp`, `email`, `webauthn`) |
| POST | `/factors/{id}/challenge` · `/factors/{id}/verify` | défi puis `{challenge_id, code}` → aal2 (nouveaux jetons pour un client token) |
| DELETE | `/factors/{id}` | désenrôlement (`auth.aal2`) |
| POST | `/recovery-codes` · `/recovery-codes/verify` | génération (`auth.aal2` + `auth.reauth`) ; consommation à usage unique |
| POST | `/reauthenticate` | `{password}` ou `{factor_id, code}` → ouvre la fenêtre `auth.reauth` |
| DELETE | `/admin/users/{id}/factors` | réinitialisation par un admin (`role:admin` + `auth.reauth`) |
| POST | `/admin/invite` | `{email, role?, first_name?, last_name?}` → compte non confirmé + lien d'invitation à usage unique (`invite.ttl_minutes`, 24 h) ; réinviter une adresse en attente remplace le lien ; adresse déjà active → 422 `already_registered` (admin + `auth.reauth`) |
| GET | `/admin/users/{id}/sessions` | appareils d'un compte (admin) |
| DELETE | `/admin/users/{id}/sessions/{sid}` · `/admin/users/{id}/sessions` | révocation d'un appareil / de tous (admin + `auth.reauth`) |
| POST | `/admin/users/{id}/ban` · `/admin/users/{id}/unban` | `{duration}` (`30m`, `1h`, `24h`, `7d`, ou minutes) → `users.banned_until`, sessions révoquées, événement `UserBanned` ; levée du ban (admin + `auth.reauth`) |
| POST | `/magiclink` · `/verify` | lien magique (jeton haché, usage unique) → cookie de session ou jetons ; `/verify` accepte aussi `{type: invite, token, email, password?}` (acceptation d'une invitation : e-mail confirmé, mot de passe choisi, session ouverte) |
| GET | `/admin/settings` | réglages d'auth effectifs + `meta` (défauts de la config, clés surchargées, fournisseurs disponibles), admin seulement |
| PUT/PATCH | `/admin/settings` | mise à jour partielle (`signup_enabled`, `password_min_length`, `mfa_required_for_admins`, `session_idle_minutes`, `session_max_minutes`, `jwt_ttl_seconds`, `refresh_ttl_minutes`, `external_providers`), validée, journalisée (`settings_updated`) ; `reset: [clés]` supprime la surcharge (retour à la valeur de la config / `.env`, prioritaire sur une valeur envoyée pour la même clé) ; exige `auth.reauth` (403 `reauthentication_required` sinon) |
| POST | `/magiclink` · `/verify` | lien magique (jeton haché, usage unique) → cookie de session ou jetons |
| GET | `/authorize?provider=` · `/callback/{provider}` | squelette Socialite (501 tant qu'aucun résolveur n'est lié) |

Alias de middleware : `auth.session`, `auth.aal2`, `auth.reauth[:minutes]`, `auth.signup` (403 `signup_disabled` quand les inscriptions sont fermées), `auth.admin[:write]` (garde de l'administration des comptes : `routes.admin_middleware`, plus `auth.reauth` pour une écriture).

Clé de service (Supabase `service_role`) : sur `/admin/users*`, `/admin/generate_link`, `/admin/invite`, les sessions et les facteurs d'un compte, une requête sans utilisateur que l'application reconnaît comme son serveur (contrat `Contracts\ServiceCaller`, lié par l'application ; non lié : jamais) passe sans rôle, second facteur ni `auth.reauth`, peut viser un autre administrateur (comme GoTrue) et le journal d'audit enregistre `by: service_role`. Les fournisseurs SSO et les réglages restent réservés à un administrateur.

Suppression douce (`DELETE /admin/users/{id}` avec `should_soft_delete=true`, comme GoTrue) : la ligne reste avec `users.deleted_at` (colonne, pas le trait `SoftDeletes`), adresse et numéro remplacés par une empreinte, mot de passe, noms et métadonnées effacés, identités, facteurs, codes de secours, passkeys, liens et flux PKCE supprimés, sessions révoquées, compte banni ; il n'apparaît plus dans l'administration, ne se connecte plus par aucune voie et son adresse est libre pour une nouvelle inscription.

Réglages d'auth modifiables à chaud (https://supabase.com/docs/guides/auth/general-configuration) : table `auth_settings` (une ligne par clé surchargée), cache (`settings.cache_ttl_seconds`), appliqués à la config par le middleware `ApplyAuthSettings` en tête du groupe `api`, donc pris en compte dès la requête suivante. Limites connues : les surcharges ne sont pas appliquées en console ni dans les jobs (ils lisent la config) ; « inscriptions fermées » (`auth.signup`) ne couvre que les routes qui portent l'alias : le callback OAuth délègue au resolver `supabase-auth.external.resolver` de l'application, qui doit appeler `AuthSettings::signupEnabled()` avant de créer un compte ; `session_idle_minutes` ne s'applique pas aux connexions navigateur d'un utilisateur qui a sa propre durée (`users.session_normal` / `session_expiration`). Avec « MFA obligatoire pour les administrateurs », le code par e-mail n'est proposé qu'à l'administrateur sans facteur vérifié.

Claims du JWT : `iss`, `aud`, `sub` (id ou `uuid` selon `jwt.subject`), `role=authenticated`,
`email`, `session_id`, `aal`, `iat`, `exp`, `jti`. L'événement `CustomizingAccessToken`
permet d'en ajouter (hook « custom access token »).

## Commandes

- `supabase-auth:keys list|generate|rotate` — standby → current → previous → retired.
- `supabase-auth:prune --days=30` — purge des sessions révoquées, jetons consommés, défis.

## Événements

`SessionStarted`, `SessionElevated`, `SessionRevoked`, `FactorEnrolled`, `FactorVerified`,
`FactorUnenrolled`, `FactorsReset`, `RecoveryCodeUsed`, `TokenIssued`, `TokenRefreshed`,
`RefreshTokenReuseDetected`, `Reauthenticated`, `MagicLinkRequested`, et les miroirs des
hooks Supabase : `CustomizingAccessToken` (claims mutables), `PasswordVerificationAttempt`
et `MfaVerificationAttempt` (`$event->reject('…')`).

Journal : table `auth_audit_log` (`login`, `login_failed`, `logout`, `session_revoked`,
`session_expired`, `mfa_*`, `recovery_code_used`, `token_issued`, `token_refreshed`,
`token_reuse_detected`, `reauthenticated`, `password_reset`, `magic_link_*`, `invite_sent`,
`invite_accepted`, `user_banned`, `user_unbanned`).

### Administration des comptes (`auth.admin` de supabase-js)

- **Invitation** — reprend [`auth.admin.inviteUserByEmail`](https://supabase.com/docs/reference/javascript/auth-admin-inviteuserbyemail) :
  colonnes `users.invited_by` / `users.invited_at`, jeton dans `auth_one_time_tokens` (type `invite`, haché), lien vers
  `invite.redirect` (`AUTH_INVITE_REDIRECT`, par défaut `{FRONTEND_URL}/auth/invite`). Un compte est « invité » tant que son
  e-mail n'est pas vérifié, « accepté » ensuite. Événements `UserInvited`, `InvitationAccepted`.
- **Bannissement temporaire** — reprend `ban_duration` de [`auth.admin.updateUserById`](https://supabase.com/docs/reference/javascript/auth-admin-updateuserbyid) :
  colonne `users.banned_until`. Un compte banni reçoit `403 {code: user_banned, banned_until}` à la connexion
  (`/token`, `/verify`, login de l'application), au rafraîchissement et sur toute requête authentifiée (`AuthenticateSession`).
  La fin du ban est une comparaison de date (`Support\AccountBan`), aucun job ne vide la colonne. `is_blocked` (blocage
  permanent de l'application) reste un interrupteur distinct. L'application écoute `UserBanned` pour fermer ce qui lui
  appartient (jetons Sanctum, connexions temps réel).
- **Sessions** — `SessionRevokedByAdmin` est émis après chaque révocation par un administrateur.

## Règle de validation

`SupabaseLaravel\Auth\Rules\NotPwnedPassword` (HIBP, k-anonymat, `Add-Padding`). Désactivée
par `AUTH_HIBP_ENABLED=false` ; en test, utiliser `Http::fake()`.

## Prochaines étapes

- Socialite : lier `supabase-auth.external.resolver` (closure `(provider, identity, request)`)
  qui crée/relie l'utilisateur et ouvre la session ; installer `laravel/socialite`.
- WebAuthn : implémenter `SupabaseLaravel\Auth\Contracts\WebAuthnFactor` et activer
  `AUTH_WEBAUTHN_ENABLED`.
- QR code TOTP : le package renvoie l'URI `otpauth://` ; le rendu QR est laissé au client.
- Front Angular : écran de saisie TOTP (`/auth/v1/factors/{id}/challenge` + `verify`) ; en
  attendant, un compte TOTP peut toujours s'élever par le code e-mail de l'application.
- `broadcasting/auth` n'est pas dans le groupe `api` : les attributs n'y sont pas posés.
