/**
 * Legal consent, shown like a cookie banner: a bar docked at the bottom that
 * leaves the page usable. No document content is embedded — links go to the
 * real pages.
 *
 * Both answers live in localStorage, so it asks once per browser and device:
 * Agree is remembered, and so is Not now. A new browser, a new machine or
 * cleared site data asks again. A form that needs the ticks (sign-up, invite,
 * onboarding) still has "Review the legal terms" to bring the banner back, and
 * the server refuses that form until they agree.
 */
(function () {
  var AGREED_KEY = 'tma.legalAccepted';
  var DISMISSED_KEY = 'tma.legalDismissed';

  function stored(key) {
    try {
      return window.localStorage.getItem(key) === '1';
    } catch (e) {
      // Private mode, blocked site data: fall back to asking every time.
      return false;
    }
  }

  function remember(key) {
    try {
      window.localStorage.setItem(key, '1');
    } catch (e) {
      /* Nothing to do: they simply get asked again next visit. */
    }
  }

  function setup(root) {
    if (!root || root.dataset.legalBound) return;
    root.dataset.legalBound = '1';

    var sheet = root.querySelector('[data-legal-sheet]');
    var agree = root.querySelector('[data-legal-agree]');
    var decline = root.querySelector('[data-legal-decline]');
    var reopen = root.querySelector('[data-legal-reopen]');
    var status = root.querySelector('[data-legal-status]');
    if (!sheet || !agree) return;

    var form = root.closest('form');
    var dismissed = stored(DISMISSED_KEY);

    function box(key) {
      return root.querySelector('[data-legal-check="' + key + '"]');
    }

    function openSheet() {
      // Out of the form's layout, so the bar can span the bottom of the page.
      if (sheet.parentElement !== document.body) document.body.appendChild(sheet);
      if (sheet.open) return;
      // show(), not showModal(): a banner, not a dialog that blocks the page.
      if (typeof sheet.show === 'function') sheet.show();
      else sheet.setAttribute('open', '');
    }

    function closeSheet() {
      if (!sheet.open && !sheet.hasAttribute('open')) return;
      if (typeof sheet.close === 'function') sheet.close();
      else sheet.removeAttribute('open');
    }

    function applyAgreed() {
      ['terms', 'privacy'].forEach(function (key) {
        var el = box(key);
        if (!el) return;
        el.checked = true;
        el.dispatchEvent(new Event('change', { bubbles: true }));
      });
      root.classList.add('is-agreed');
      root.dataset.agreed = '1';
      remember(AGREED_KEY);
      if (status) {
        status.textContent = 'You have agreed to the Terms of Service and Privacy Policy.';
      }
      closeSheet();
    }

    function formVisible() {
      if (!form) return true;
      if (form.hidden || form.hasAttribute('hidden')) return false;
      var style = window.getComputedStyle(form);
      return style.display !== 'none' && style.visibility !== 'hidden';
    }

    // data-legal-always: the banner covers the whole page, not one form branch
    // (sign-up consent applies to the provider buttons as much as the email
    // form, and the partial itself sits inside the hidden email form).
    var always = root.hasAttribute('data-legal-always');

    function syncVisibility() {
      if (root.dataset.agreed === '1' || dismissed) {
        closeSheet();
        return;
      }
      if (always || formVisible()) openSheet();
      else closeSheet();
    }

    // Already agreed on this device, or returning with old() ticks. The ticks
    // must be set here too: the form still validates them server-side, and
    // skipping the banner would otherwise submit an unticked form that fails.
    if (root.dataset.agreed === '1' || stored(AGREED_KEY) || (box('terms') && box('terms').checked && box('privacy') && box('privacy').checked)) {
      applyAgreed();
      return;
    }

    agree.addEventListener('click', applyAgreed);

    if (decline) {
      decline.addEventListener('click', function () {
        dismissed = true;
        remember(DISMISSED_KEY);
        closeSheet();
      });
    }

    if (reopen) {
      reopen.addEventListener('click', function () {
        dismissed = false;
        openSheet();
      });
    }

    if (form) {
      var observer = new MutationObserver(syncVisibility);
      observer.observe(form, { attributes: true, attributeFilter: ['hidden', 'style', 'class'] });
    }
    document.addEventListener('click', function (e) {
      if (e.target.closest('[data-show-email], [data-show-providers]')) {
        window.setTimeout(syncVisibility, 0);
      }
    });

    syncVisibility();
  }

  function boot() {
    document.querySelectorAll('[data-legal-consent]').forEach(setup);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }
})();
