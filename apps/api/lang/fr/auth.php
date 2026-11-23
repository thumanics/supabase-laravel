<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Authentication Language Lines
    |--------------------------------------------------------------------------
    |
    | The following language lines are used during authentication for various
    | messages that we need to display to the user. You are free to modify
    | these language lines according to your application's requirements.
    |
    */

    'failed' => 'Ces identifiants ne correspondent pas à nos enregistrements.',
    'password' => 'Le mot de passe fourni est incorrect.',
    'throttle' => 'Trop de tentatives de connexion. Veuillez réessayer dans :seconds secondes.',

    // Login
    'login_failed' => 'Les identifiants fournis ne correspondent pas à nos enregistrements.',

    // Email verification
    'email_verify_success' => 'Votre email a été vérifié avec succès ! Votre inscription est terminée.',
    'email_verify_failed' => 'La vérification de l\'email a échoué. Le lien a peut-être expiré ou est invalide.',
    'account_inscription_success' => 'Demande d\'inscription soumise avec succès ! Veuillez vérifier votre email pour activer votre compte.',

    // Forgot password: same answer whether or not the account exists
    'reset_link_sent' => 'Si un compte existe pour cette adresse, un lien de réinitialisation du mot de passe vient de lui être envoyé.',

    // :status of auth.otp_toggle
    'otp_status_enabled' => 'activée',
    'otp_status_disabled' => 'désactivée',

    // In-app notification sent to the user whose account is (un)blocked
    'account_blocked_notice' => 'Votre compte a été bloqué.',
    'account_unblocked_notice' => 'Votre compte a été débloqué.',

    // CAPTCHA des formulaires publics (packages/auth, middleware auth.captcha)
    'captcha_required' => 'Veuillez effectuer la vérification.',
    'captcha_invalid' => 'La vérification a échoué ou a expiré. Veuillez réessayer.',
    'captcha_unavailable' => 'Le service de vérification est indisponible. Veuillez réessayer plus tard.',

    // Auth hooks (Studio > Hooks d'authentification).
    'hook_rejected' => 'La demande a été refusée.',
    'hook_failed' => 'Le service est momentanément indisponible. Veuillez réessayer plus tard.',

];
