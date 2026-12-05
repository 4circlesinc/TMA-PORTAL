{{--
  Consent banner: a bar along the bottom of the page, like a cookie banner.
  Agree or Not now is remembered on this browser, so it asks once per device.

  Props (optional):
    $termsName   — form field for Terms (default: terms)
    $privacyName — form field for Privacy (default: privacy)
    $always      — show the banner for the whole page, not just while the
                   surrounding form is visible (sign-up: consent covers the
                   provider buttons too)
    $intro       — opening sentence, for surfaces where no account is created
    $status      — show the status line / reopen link under the form
                   (false on sign-in, which has no form to gate)
--}}
@php
  $termsName = $termsName ?? 'terms';
  $privacyName = $privacyName ?? 'privacy';
  $always = $always ?? false;
  $status = $status ?? true;
  $intro = $intro ?? 'To create an account you must agree to our legal terms.';
  $already = old($termsName) && old($privacyName);
@endphp
<div
  class="tma-legal-consent{{ $already ? ' is-agreed' : '' }}"
  data-legal-consent
  @if ($always) data-legal-always @endif
  @if ($already) data-agreed="1" @endif
>
  {{-- Server-validated fields; filled when they Agree. --}}
  <input type="checkbox" class="tma-legal-consent__input" name="{{ $termsName }}" value="1" data-legal-check="terms" tabindex="-1" aria-hidden="true" @checked(old($termsName))>
  <input type="checkbox" class="tma-legal-consent__input" name="{{ $privacyName }}" value="1" data-legal-check="privacy" tabindex="-1" aria-hidden="true" @checked(old($privacyName))>

  @if ($status)
    <p class="tma-legal-consent__status" data-legal-status>
      @if ($already)
        You have agreed to the Terms of Service and Privacy Policy.
      @else
        <button type="button" class="tma-legal-consent__reopen" data-legal-reopen>Review the legal terms</button>
      @endif
    </p>
  @endif

  <dialog class="tma-legal-consent__sheet" data-legal-sheet aria-labelledby="legal-consent-title">
    <p class="tma-legal-consent__copy">
      <strong id="legal-consent-title">Legal terms.</strong>
      {{ $intro }} By selecting Agree you accept our
      <a href="{{ url('/terms-of-service/') }}" target="_blank" rel="noopener noreferrer">Terms of Service</a>
      and
      <a href="{{ url('/privacy-policy/') }}" target="_blank" rel="noopener noreferrer">Privacy Policy</a>.
    </p>

    <div class="tma-legal-consent__actions">
      <button type="button" class="tma-legal-consent__btn tma-legal-consent__btn--ghost" data-legal-decline>
        Not now
      </button>
      <button type="button" class="tma-legal-consent__btn tma-legal-consent__btn--primary" data-legal-agree>
        Agree
      </button>
    </div>
  </dialog>
</div>
