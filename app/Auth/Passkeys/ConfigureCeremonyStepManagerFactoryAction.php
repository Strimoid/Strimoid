<?php

namespace Strimoid\Auth\Passkeys;

use Spatie\LaravelPasskeys\Actions\ConfigureCeremonyStepManagerFactoryAction as BaseAction;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;

/**
 * Only accepts passkey ceremonies performed on one of the configured origins,
 * instead of on any subdomain of the relying party ID.
 */
class ConfigureCeremonyStepManagerFactoryAction extends BaseAction
{
    public function execute(): CeremonyStepManagerFactory
    {
        $factory = parent::execute();
        $factory->setAllowedOrigins(config('passkeys.allowed_origins'));

        return $factory;
    }
}
