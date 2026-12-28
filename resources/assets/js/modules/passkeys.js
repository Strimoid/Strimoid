import {
  browserSupportsWebAuthn,
  browserSupportsWebAuthnAutofill,
  startAuthentication,
  startRegistration,
  WebAuthnAbortService
} from '@simplewebauthn/browser'
import bootbox from 'bootbox'

const axios = require('axios').default

// User closed the browser prompt, or the ceremony was replaced by a newer one
function isCancelled (error) {
  return ['AbortError', 'NotAllowedError'].includes(error.name)
}

function PasskeysModule () {
  $('body').on('submit', 'form.passkey_remove_form', this.confirmRemoval)

  if (!browserSupportsWebAuthn()) {
    $('form[data-passkey-register] [type=submit]').prop('disabled', true)
    $('[data-passkey-unsupported]').prop('hidden', false)

    return
  }

  // Server keeps one challenge per session, so options are requested one at a time
  this.optionsRequest = Promise.resolve()
  this.attempt = 0

  $('[data-passkey-login]').prop('hidden', false)

  $('body')
    .on('click', '[data-passkey-login]', (e) => this.signIn($(e.currentTarget), false))
    .on('submit', 'form[data-passkey-register]', (e) => {
      e.preventDefault()
      this.register($(e.currentTarget))
    })

  // Offer passkeys in the username field autofill of the login page and the login modal
  const pageButton = $('.main_col [data-passkey-login]').first()
  const modalButton = $('#login-modal [data-passkey-login]').first()

  if (pageButton.length) {
    this.autofill(pageButton)
  }

  $('#login-modal')
    .on('shown.bs.modal', () => this.autofill(modalButton))
    .on('hidden.bs.modal', () => {
      if (pageButton.length) {
        this.autofill(pageButton)
      } else {
        WebAuthnAbortService.cancelCeremony()
      }
    })
}

PasskeysModule.prototype.fetchOptions = function (url, data) {
  const request = this.optionsRequest.catch(() => {}).then(() => axios.post(url, data))
  this.optionsRequest = request

  return request.then((response) => response.data)
}

PasskeysModule.prototype.autofill = function (button) {
  browserSupportsWebAuthnAutofill().then((supported) => {
    if (supported) {
      this.signIn(button, true)
    }
  })
}

PasskeysModule.prototype.signIn = async function (button, autofill) {
  const attempt = ++this.attempt
  const loginForm = button.closest('form')

  try {
    const optionsJSON = await this.fetchOptions(button.data('options-url'))

    // A newer attempt has already replaced the challenge
    if (attempt !== this.attempt) {
      return
    }

    const credential = await startAuthentication({ optionsJSON, useBrowserAutofill: autofill })
    const remember = loginForm.find('[name=remember]').is(':checked')

    $('<form method="POST" hidden>')
      .attr('action', button.data('login-url'))
      .append($('<input type="hidden" name="_token">').val(loginForm.find('[name=_token]').val()))
      .append($('<input type="hidden" name="credential">').val(JSON.stringify(credential)))
      .append($('<input type="hidden" name="remember">').val(remember ? 'true' : 'false'))
      .appendTo('body')
      .get(0)
      .submit()
  } catch (error) {
    if (!autofill && !isCancelled(error)) {
      bootbox.alert(button.data('error'))
    }
  }
}

PasskeysModule.prototype.register = async function (form) {
  const button = form.find('[type=submit]')

  form.find('.is-invalid').removeClass('is-invalid')
  button.prop('disabled', true)

  try {
    const optionsJSON = await this.fetchOptions(form.data('options-url'), {
      name: form.find('[name=name]').val(),
      password: form.find('[name=password]').val()
    })

    const credential = await startRegistration({ optionsJSON })

    form.find('[name=credential]').val(JSON.stringify(credential))
    form.find('[name=password]').val('')
    form.get(0).submit()
  } catch (error) {
    button.prop('disabled', false)

    const errors = error.response && error.response.status === 422 && error.response.data.errors

    if (errors) {
      $.each(errors, (field, messages) => {
        form.find(`[name="${field}"]`)
          .addClass('is-invalid')
          .siblings('.invalid-feedback')
          .text(messages[0])
      })
    } else if (error.code === 'ERROR_AUTHENTICATOR_PREVIOUSLY_REGISTERED') {
      bootbox.alert(form.data('already-registered'))
    } else if (!isCancelled(error)) {
      bootbox.alert(form.data('error'))
    }
  }
}

PasskeysModule.prototype.confirmRemoval = function (e) {
  const form = this

  e.preventDefault()

  bootbox.confirm($(form).data('confirm'), function (result) {
    if (result) {
      form.submit()
    }
  })
}

export default PasskeysModule
