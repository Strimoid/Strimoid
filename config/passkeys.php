<?php

use Spatie\LaravelPasskeys\Models\Passkey;
use Strimoid\Auth\Passkeys\ConfigureCeremonyStepManagerFactoryAction;
use Strimoid\Models\User;

$relyingPartyId = env('PASSKEYS_RP_ID', parse_url((string) config('app.url'), PHP_URL_HOST));
$allowedOrigins = env('PASSKEYS_ORIGINS', 'https://' . $relyingPartyId . ',' . config('app.url'));

return [

    /*
    |--------------------------------------------------------------------------
    | Relying Party
    |--------------------------------------------------------------------------
    |
    | Passkeys are bound to the relying party ID: a domain which has to be equal
    | to, or a registrable suffix of, the domain users sign in on. Changing it
    | makes every passkey that was registered before unusable.
    |
    */

    'relying_party' => [
        'name' => config('app.name'),
        'id' => $relyingPartyId,
        'icon' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Allowed Origins
    |--------------------------------------------------------------------------
    |
    | Comma separated origins (scheme://host[:port]) on which passkeys may be
    | registered and used. Defaults to the relying party domain over HTTPS and
    | to the application URL, which allows http://localhost in development.
    |
    */

    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', $allowedOrigins)))),

    'actions' => [
        'configure_ceremony_step_manager_factory' => ConfigureCeremonyStepManagerFactoryAction::class,
    ],

    'models' => [
        'passkey' => Passkey::class,
        'authenticatable' => User::class,
    ],

];
