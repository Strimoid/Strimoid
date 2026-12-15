<?php

namespace Strimoid\Http\Controllers\Auth;

use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;
use Spatie\LaravelPasskeys\Actions\GeneratePasskeyRegisterOptionsAction;
use Spatie\LaravelPasskeys\Actions\StorePasskeyAction;
use Spatie\LaravelPasskeys\Models\Passkey;
use Spatie\LaravelPasskeys\Support\Config;
use Spatie\LaravelPasskeys\Support\Serializer;
use Strimoid\Http\Controllers\BaseController;
use Throwable;

class PasskeyController extends BaseController
{
    public function __construct(
        private readonly Redirector $redirector,
        private readonly ResponseFactory $responseFactory
    ) {
    }

    /**
     * Generate options for the browser to create a new passkey. Requires the
     * current password, so a stolen session can't be used to add a passkey.
     */
    public function options(Request $request): Response|JsonResponse
    {
        $validator = $this->getValidationFactory()->make($request->all(), [
            'name' => 'required|string|max:255',
            'password' => 'required|user_password',
        ]);

        if ($validator->fails()) {
            return $this->responseFactory->json(['errors' => $validator->errors()], 422);
        }

        $user = user();
        $options = Config::getAction(
            'generate_passkey_register_options',
            GeneratePasskeyRegisterOptionsAction::class
        )->execute($user, asJson: false);

        // Browsers refuse to create a second passkey on an authenticator which already has one
        $options->excludeCredentials = $user->passkeys
            ->map(fn (Passkey $passkey) => $passkey->data->getPublicKeyCredentialDescriptor())
            ->all();

        $options = Serializer::make()->toJson($options);
        $request->session()->put('passkey-registration-options', $options);

        return $this->responseFactory->make($options, 200, ['Content-Type' => 'application/json']);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->validate($request, [
            'name' => 'required|string|max:255',
            'credential' => 'required|json',
        ]);

        $options = $request->session()->pull('passkey-registration-options');

        if (!is_string($options)) {
            return $this->redirectToPasskeys()->with('danger_msg', __('passkeys.not_added'));
        }

        try {
            Config::getAction('store_passkey', StorePasskeyAction::class)->execute(
                user(),
                $request->input('credential'),
                $options,
                $request->getHost(),
                ['name' => $request->input('name')]
            );
        } catch (Throwable $exception) {
            report($exception);

            return $this->redirectToPasskeys()->with('danger_msg', __('passkeys.not_added'));
        }

        return $this->redirectToPasskeys()->with('success_msg', __('passkeys.added'));
    }

    public function destroy(string $passkey): RedirectResponse
    {
        user()->passkeys()->whereKey($passkey)->firstOrFail()->delete();

        return $this->redirectToPasskeys()->with('success_msg', __('passkeys.removed'));
    }

    private function redirectToPasskeys(): RedirectResponse
    {
        return $this->redirector->to(route('user_settings') . '#passkeys');
    }
}
