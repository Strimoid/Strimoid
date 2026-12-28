{{-- Shown by resources/assets/js/modules/passkeys.js when the browser supports passkeys --}}
<button type="button" class="btn btn-secondary {{ $class ?? '' }}" hidden
        data-passkey-login
        data-options-url="{{ route('auth.passkey.options') }}"
        data-login-url="{{ route('auth.passkey.login') }}"
        data-error="{{ trans('passkeys.error') }}">
    <i class="fa fa-key"></i>
    {{ trans('passkeys.sign_in') }}
</button>
