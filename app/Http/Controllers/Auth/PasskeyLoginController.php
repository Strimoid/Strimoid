<?php

namespace Strimoid\Http\Controllers\Auth;

use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;
use Spatie\LaravelPasskeys\Actions\FindPasskeyToAuthenticateAction;
use Spatie\LaravelPasskeys\Actions\GeneratePasskeyAuthenticationOptionsAction;
use Spatie\LaravelPasskeys\Support\Config;
use Strimoid\Http\Controllers\BaseController;
use Strimoid\Models\User;
use Throwable;

class PasskeyLoginController extends BaseController
{
    public function __construct(
        private readonly Guard $guard,
        private readonly Redirector $redirector,
        private readonly ResponseFactory $responseFactory
    ) {
    }

    /**
     * Generate a challenge for the browser to sign with one of user's passkeys.
     * The action keeps it in the session, so it can be checked when signing in.
     */
    public function options(): Response
    {
        $options = Config::getAction(
            'generate_passkey_authentication_options',
            GeneratePasskeyAuthenticationOptionsAction::class
        )->execute();

        return $this->responseFactory->make($options, 200, ['Content-Type' => 'application/json']);
    }

    public function login(Request $request): RedirectResponse
    {
        $options = $request->session()->pull('passkey-authentication-options');
        $credential = $request->input('credential');
        $user = null;

        if (is_string($options) && is_string($credential)) {
            try {
                $passkey = Config::getAction('find_passkey', FindPasskeyToAuthenticateAction::class)
                    ->execute($credential, $options);

                $user = $passkey?->authenticatable;
            } catch (Throwable) {
                // Malformed credential, treated as an invalid passkey
            }
        }

        // Same requirements as for signing in with a password
        if (!$user instanceof User || !$user->is_activated || $user->removed_at || $user->blocked_at) {
            return $this->redirector->route('login_form')->with('warning_msg', __('passkeys.invalid'));
        }

        $this->guard->login($user, $request->boolean('remember'));
        $request->session()->regenerate();

        return $this->redirector->intended('');
    }
}
