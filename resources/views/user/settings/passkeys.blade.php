<div class="mt-4">
    <p>{{ trans('passkeys.description') }}</p>

    @if ($passkeys->isEmpty())
        <p class="text-muted">{{ trans('passkeys.none') }}</p>
    @else
        <table class="table">
            <thead>
            <tr>
                <th>{{ trans('passkeys.name') }}</th>
                <th>{{ trans('passkeys.added_at') }}</th>
                <th>{{ trans('passkeys.last_used') }}</th>
                <th></th>
            </tr>
            </thead>
            <tbody>
            @foreach ($passkeys as $passkey)
                <tr>
                    <td>{{ $passkey->name }}</td>
                    <td>@include('global.el.time', ['date' => $passkey->created_at])</td>
                    <td>
                        @if ($passkey->last_used_at)
                            @include('global.el.time', ['date' => $passkey->last_used_at])
                        @else
                            {{ trans('passkeys.never_used') }}
                        @endif
                    </td>
                    <td class="text-end">
                        {{ html()->form('DELETE', route('settings.passkeys.destroy', $passkey->getKey()))
                            ->class('passkey_remove_form')
                            ->data('confirm', trans('passkeys.remove_confirm'))
                            ->open() }}
                        <button type="submit" class="btn btn-sm btn-danger">{{ trans('passkeys.remove') }}</button>
                        {{ html()->form()->close() }}
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif

    {{ html()->form(action: route('settings.passkeys.store'))
        ->class(['form-horizontal', 'mt-5'])
        ->data('passkey-register')
        ->data('options-url', route('settings.passkeys.options'))
        ->data('error', trans('passkeys.not_added'))
        ->data('already-registered', trans('passkeys.already_registered'))
        ->open() }}

    <input type="hidden" name="credential">

    <div class="form-group row">
        <label for="passkey-name" class="col-lg-3 control-label">{{ trans('passkeys.name') }}</label>
        <div class="col-lg-6">
            <input type="text" name="name" id="passkey-name" class="form-control" maxlength="255" required
                   placeholder="{{ trans('passkeys.name_placeholder') }}" autocomplete="off">
            <div class="invalid-feedback"></div>
        </div>
    </div>

    <div class="form-group row">
        <label for="passkey-password" class="col-lg-3 control-label">{{ trans('passkeys.current_password') }}</label>
        <div class="col-lg-6">
            <input type="password" name="password" id="passkey-password" class="form-control" required
                   placeholder="{{ trans('passkeys.current_password') }}" autocomplete="current-password">
            <div class="invalid-feedback"></div>
        </div>
    </div>

    <div class="form-group">
        <div class="col-lg-6 offset-lg-3">
            <button type="submit" class="btn btn-primary">
                <i class="fa fa-key"></i>
                {{ trans('passkeys.add') }}
            </button>
            <p class="text-muted mt-2" data-passkey-unsupported hidden>{{ trans('passkeys.unsupported') }}</p>
        </div>
    </div>

    {{ html()->form()->close() }}
</div>
