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

    'failed' => 'Essas credenciais não correspondem aos nossos registros.',
    'password' => 'A senha fornecida está incorreta.',
    'throttle' => 'Muitas tentativas de login. Por favor, tente novamente em :seconds segundos.',

    // Login
    'login_failed' => 'As credenciais fornecidas não correspondem aos nossos registros.',

    // Email verification
    'email_verify_success' => 'Seu email foi verificado com sucesso! Seu registro está completo.',
    'email_verify_failed' => 'Falha na verificação do email. O link pode ter expirado ou é inválido.',
    'account_inscription_success' => 'Solicitação de registro enviada com sucesso! Verifique seu email para ativar sua conta.',

    // Forgot password: same answer whether or not the account exists
    'reset_link_sent' => 'Se existir uma conta para este endereço, acabou de lhe ser enviado um link de redefinição da palavra-passe.',

    // :status of auth.otp_toggle
    'otp_status_enabled' => 'ativada',
    'otp_status_disabled' => 'desativada',

    // In-app notification sent to the user whose account is (un)blocked
    'account_blocked_notice' => 'A sua conta foi bloqueada.',
    'account_unblocked_notice' => 'A sua conta foi desbloqueada.',

    // CAPTCHA dos formulários públicos (packages/auth, middleware auth.captcha)
    'captcha_required' => 'Conclua a verificação.',
    'captcha_invalid' => 'A verificação falhou ou expirou. Tente novamente.',
    'captcha_unavailable' => 'O serviço de verificação está indisponível. Tente novamente mais tarde.',

    // Auth hooks (Studio > Hooks d'authentification).
    'hook_rejected' => 'O pedido foi recusado.',
    'hook_failed' => 'O serviço está temporariamente indisponível. Tente novamente mais tarde.',

];
