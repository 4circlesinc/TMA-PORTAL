@extends('auth.layout')

@section('title', 'Sign In')

@section('body')
  <main class="tma-auth tma-auth--split">
    {{-- The mark used to sit in this corner as well. Two logos on one screen is
         one too many, and the full lockup in the panel beside it is the one that
         actually names the firm. --}}
    <section class="tma-auth__stage" aria-hidden="true">
      <img class="tma-auth__stage-art" src="/images/illustrations/Illustration28.svg" alt="" width="100" height="75">
    </section>

    <section class="tma-auth__panel" aria-labelledby="sign-in-title">
      <header class="tma-auth__brand">
        <a href="/" class="tma-auth__brand-link">
          <img src="/images/brand/tma/tma-logo-horizontal.png" alt="TM ANTOINE Partners">
        </a>
      </header>

      <div class="tma-auth__panel-body">
        <div class="tma-auth__intro">
          <h1 class="tma-auth__title" id="sign-in-title">Sign in</h1>
        </div>

        @if (request()->boolean('reset'))
          <div class="tma-auth__alert tma-auth__alert--success" role="status">
            <img src="/images/icons/phosphor/CheckCircle.svg" alt="" width="16" height="16" aria-hidden="true">
            <span>Password updated - sign in with your new password.</span>
          </div>
        @endif

        @if (session('status') === 'session-expired')
          <div class="tma-auth__alert tma-auth__alert--info" role="status">
            <img src="/images/icons/phosphor/ClockCountdown.svg" alt="" width="16" height="16" aria-hidden="true">
            <span>Please sign in again to keep using the portal.</span>
          </div>
        @endif

        @error('email')
          <div class="tma-auth__alert tma-auth__alert--error" role="alert">
            <img src="/images/icons/phosphor/WarningCircle.svg" alt="" width="16" height="16" aria-hidden="true">
            <span>{{ $message }}</span>
          </div>
        @enderror

        @if (session('social_error'))
          <div class="tma-auth__alert tma-auth__alert--error" role="alert">
            <img src="/images/icons/phosphor/WarningCircle.svg" alt="" width="16" height="16" aria-hidden="true">
            <span>{{ session('social_error') }}</span>
          </div>
        @endif

        <div class="tma-auth__social" data-auth-providers>
          <a class="tma-auth__social-btn" href="{{ route('social.redirect', 'google') }}">
            <img src="/images/icons/brands/Google16.svg" alt="" width="16" height="16" aria-hidden="true">
            <span>Sign in with Google</span>
          </a>
          <a class="tma-auth__social-btn" href="{{ route('social.redirect', 'microsoft') }}">
            <img src="/images/icons/brands/Microsoft16.svg" alt="" width="16" height="16" aria-hidden="true">
            <span>Sign in with Microsoft</span>
          </a>
          @if (\App\Support\Apple\AppleSignIn::configured())
            <a class="tma-auth__social-btn" href="{{ route('social.redirect', 'apple') }}">
              <img src="/images/icons/brands/Apple16.svg" alt="" width="16" height="16" aria-hidden="true">
              <span>Sign in with Apple</span>
            </a>
          @endif
          <button type="button" class="tma-auth__social-btn" data-show-email>
            <img src="/images/icons/phosphor/EnvelopeSimple.svg" alt="" width="16" height="16" aria-hidden="true">
            <span>Sign in with Email</span>
          </button>
        </div>

        <form class="tma-auth__form" method="POST" action="{{ route('login') }}" hidden data-auth-email>
          @csrf
          <button type="button" class="tma-auth__back" data-show-providers>
            <svg viewBox="0 0 256 256" fill="currentColor" aria-hidden="true"><path d="M224,128a8,8,0,0,1-8,8H59.31l58.35,58.34a8,8,0,0,1-11.32,11.32l-72-72a8,8,0,0,1,0-11.32l72-72a8,8,0,0,1,11.32,11.32L59.31,120H216A8,8,0,0,1,224,128Z"/></svg>
            <span>All sign in options</span>
          </button>
          <label class="tma-auth__field @error('email') tma-auth__field--error @enderror">
            <input class="tma-auth__input" type="email" name="email" placeholder="Email" autocomplete="username" aria-label="Email" value="{{ old('email') }}" required>
          </label>
          <label class="tma-auth__field tma-auth__field--password">
            <input class="tma-auth__input" type="password" name="password" placeholder="Password" autocomplete="current-password" aria-label="Password" required>
            <button type="button" class="tma-auth__toggle-pwd" data-toggle-password aria-label="Show password" aria-pressed="false">
              <img src="/images/icons/phosphor/EyeSlash.svg" alt="" width="16" height="16" aria-hidden="true">
            </button>
          </label>

          @include('auth.partials.turnstile')

          <div class="tma-auth__row-split">
            <span></span>
            <a class="tma-auth__forgot" href="{{ route('password.request') }}">Forgot password?</a>
          </div>

          <button type="submit" class="tma-auth__submit">Sign in</button>
        </form>

        <p class="tma-auth__alt-link">New to the portal? <a href="{{ route('register') }}">Create an account</a></p>

        {{-- Outside the sign-in form on purpose: that POST takes no terms or
             privacy fields, so the ticks must not be submitted with it. --}}
        @include('partials.legal-accept', [
          'always' => true,
          'status' => false,
          'intro' => 'To use the portal you must agree to our legal terms.',
        ])
      </div>

      <p class="tma-auth__copyright">&copy; {{ date('Y') }} TM ANTOINE Advisory</p>
    </section>
  </main>
@endsection

@push('scripts')
<script src="/js/legal-accept.js?v=10"></script>
<script>
  (function () {
    var providers = document.querySelector("[data-auth-providers]");
    var emailForm = document.querySelector("[data-auth-email]");
    var showEmail = document.querySelector("[data-show-email]");
    var showProviders = document.querySelector("[data-show-providers]");
    if (!providers || !emailForm || !showEmail || !showProviders) return;

    function toEmail(focus) {
      providers.hidden = true;
      emailForm.hidden = false;
      if (focus) {
        var first = emailForm.querySelector('input[name="email"]');
        if (first) first.focus();
      }
    }

    function toProviders() {
      emailForm.hidden = true;
      providers.hidden = false;
      showEmail.focus();
    }

    showEmail.addEventListener("click", function () { toEmail(true); });
    showProviders.addEventListener("click", toProviders);

    /* remember the choice so the fields are visible on the next visit -
       password managers can only autofill what they can see at load */
    emailForm.addEventListener("submit", function () {
      try { localStorage.setItem("tma.authMethod", "email"); } catch (e) {}
    });
    var prefersEmail = false;
    try { prefersEmail = localStorage.getItem("tma.authMethod") === "email"; } catch (e) {}

    if (location.hash === "#email") toEmail(true);
    else if (prefersEmail) toEmail(false);
    @if ($errors->any() || old('email'))
      toEmail(false);
    @endif
  })();
</script>
@endpush
