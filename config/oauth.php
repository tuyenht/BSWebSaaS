<?php

return [
    /*
     * OAuth2 provider metadata (endpoints + scopes + SMTP host) — the static, NON-secret
     * half. Client id/secret are entered per-tenant/platform in Settings and stored
     * AES-256-GCM encrypted (SecretCipher); they never live here.
     *
     * Two purposes have scopes at every provider that offers them:
     *   - 'login' : social sign-in (resolve a verified email → existing member).
     *   - 'email' : obtain a refresh token to SEND mail over XOAUTH2 (Gmail/MS/Yahoo).
     * 'connect' links an account to the signed-in member and 'signup' begins a new customer on the
     * sign-up host; both use the scopes of 'login'.
     * 'drive_pick' (Google) lets a member choose pictures in their Google Drive for the media library, with
     * a Google project and a start of its own (Admin\Support\Media\PictureSources): 'supports', what the shared
     * start and the sign-up page may begin, leaves it out.
     *
     * A purpose with no scopes of its own takes those of 'login', and one with no 'purpose_params' takes
     * 'authorize_params'.
     *
     * Per-provider quirks are config flags so the flow stays generic:
     *   token_auth   : 'body' (id/secret in form) | 'basic' (HTTP Basic — Yahoo).
     *   token_method : 'post' (default) | 'get' (Facebook).
     */
    'providers' => [
        'google' => [
            'label' => 'Google',
            'console_url' => 'https://console.cloud.google.com/apis/credentials',
            'authorize_url' => 'https://accounts.google.com/o/oauth2/v2/auth',
            'token_url' => 'https://oauth2.googleapis.com/token',
            'userinfo_url' => 'https://openidconnect.googleapis.com/v1/userinfo',
            'scopes' => [
                'login' => ['openid', 'email', 'profile'],
                'email' => ['openid', 'email', 'https://mail.google.com/'],
                // the files the person picks and no other; Google's picker takes this scope alone
                'drive_pick' => ['https://www.googleapis.com/auth/drive.file'],
            ],
            // access_type=offline + prompt=consent are required to receive a refresh_token.
            'authorize_params' => ['access_type' => 'offline', 'prompt' => 'consent'],
            // a purpose named here takes these instead: sign-up reads the account once and keeps no token,
            // and «Dùng email khác» must be able to reach another Google account.
            // A pick of pictures opens Google's file picker after the consent (trigger_onepick, which asks for
            // prompt=consent) and is over within the access token's hour, so it asks for no lasting access.
            'purpose_params' => [
                'signup' => ['prompt' => 'select_account'],
                'drive_pick' => [
                    'access_type' => 'online',
                    'prompt' => 'consent',
                    'trigger_onepick' => 'true',
                    'allow_multiple' => 'true',
                    'mimetypes' => 'image/jpeg,image/png,image/webp,image/gif,application/pdf',
                ],
            ],
            'token_auth' => 'body',
            'token_method' => 'post',
            'smtp' => ['host' => 'smtp.gmail.com', 'port' => 587, 'encryption' => 'tls'],
            'supports' => ['login', 'email', 'connect', 'signup'],
            'email_field' => 'email',
            'subject_field' => 'sub',
        ],
        'microsoft' => [
            'label' => 'Microsoft',
            'console_url' => 'https://entra.microsoft.com/#view/Microsoft_AAD_RegisteredApps/ApplicationsListBlade',
            'authorize_url' => 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize',
            'token_url' => 'https://login.microsoftonline.com/common/oauth2/v2.0/token',
            'userinfo_url' => 'https://graph.microsoft.com/oidc/userinfo',
            'scopes' => [
                'login' => ['openid', 'email', 'profile'],
                'email' => ['openid', 'email', 'offline_access', 'https://outlook.office.com/SMTP.Send'],
            ],
            'authorize_params' => [],
            'token_auth' => 'body',
            'token_method' => 'post',
            'smtp' => ['host' => 'smtp.office365.com', 'port' => 587, 'encryption' => 'tls'],
            'supports' => ['login', 'email', 'connect'],
            'email_field' => 'email',
            'subject_field' => 'sub',
        ],
        'yahoo' => [
            'label' => 'Yahoo',
            'console_url' => 'https://developer.yahoo.com/apps/',
            'authorize_url' => 'https://api.login.yahoo.com/oauth2/request_auth',
            'token_url' => 'https://api.login.yahoo.com/oauth2/get_token',
            'userinfo_url' => 'https://api.login.yahoo.com/openid/v1/userinfo',
            'scopes' => [
                'login' => ['openid', 'email', 'profile'],
                'email' => ['openid', 'email', 'mail-w'],
            ],
            'authorize_params' => [],
            // Yahoo requires the client credentials as an HTTP Basic header on token calls.
            'token_auth' => 'basic',
            'token_method' => 'post',
            'smtp' => ['host' => 'smtp.mail.yahoo.com', 'port' => 465, 'encryption' => 'ssl'],
            'supports' => ['login', 'email', 'connect'],
            'email_field' => 'email',
            'subject_field' => 'sub',
        ],
        'facebook' => [
            'label' => 'Facebook',
            'console_url' => 'https://developers.facebook.com/apps/',
            'authorize_url' => 'https://www.facebook.com/v19.0/dialog/oauth',
            'token_url' => 'https://graph.facebook.com/v19.0/oauth/access_token',
            'userinfo_url' => 'https://graph.facebook.com/me?fields=id,name,email',
            'scopes' => [
                'login' => ['email', 'public_profile'],
            ],
            'authorize_params' => [],
            'token_auth' => 'body',
            'token_method' => 'get',
            'supports' => ['login', 'connect'],
            'email_field' => 'email',
            'subject_field' => 'id',
        ],
    ],

    /*
     | The platform's own policy pages, which Google's consent screen and Facebook's app settings
     | ask for. The social sign-in settings offer them to copy and the console's front page links
     | them, each only when it is set (an empty env value leaves it out).
     */
    'legal' => [
        'privacy_url' => env('OAUTH_PRIVACY_URL', 'https://baoson.net/chinh-sach-bao-mat/'),
        'terms_url' => env('OAUTH_TERMS_URL', 'https://baoson.net/dieu-khoan-va-dieu-kien/'),
    ],
];
