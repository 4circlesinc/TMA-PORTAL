(function () {
  'use strict';

  function syncToolbarSearch(scope, state) {
    var wrap = scope && scope.querySelector('.tma-dash__toolbar-search');
    if (!wrap) return;
    wrap.classList.toggle('tma-dash__toolbar-search--focused', !!(state.searchFocused || state.search));
    wrap.classList.toggle('tma-dash__toolbar-search--has-value', !!state.search);
    wrap.classList.toggle('tma-dash__toolbar-search--loading', !!state.searchLoading);
  }

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  /*
   * The one search bar: the design system's (the documentation demo), drawn
   * the way the page toolbars already draw it. The hint is the placeholder,
   * never a label above it. Any dialog, picker or panel uses this instead of
   * a bare input, so every search box in the portal looks and behaves alike.
   *
   *   TMADashSearchChrome.html({ placeholder: 'Search people', attrs: 'data-x', value: '', cls: '' })
   *
   * `attrs` lands on the <input> (the data-* hooks its page listens to),
   * `cls` on the wrapper (tma-search-bar--block fills a dialog's width).
   */
  function html(opts) {
    opts = opts || {};
    var placeholder = opts.placeholder || 'Search';
    var value = opts.value == null ? '' : String(opts.value);
    return '<div class="tma-dash__toolbar-search tma-search-bar' + (value ? ' tma-dash__toolbar-search--has-value' : '') +
      (opts.cls ? ' ' + opts.cls : '') + '" role="search">' +
      '<img src="images/icons/tma/Search-16.svg" alt="" aria-hidden="true">' +
      '<input type="search" class="tma-dash__search-input' + (opts.inputCls ? ' ' + opts.inputCls : '') + '"' +
      ' placeholder="' + esc(placeholder) + '" aria-label="' + esc(opts.label || placeholder) + '"' +
      ' value="' + esc(value) + '" autocomplete="off" spellcheck="false"' + (opts.attrs ? ' ' + opts.attrs : '') + '>' +
      '<button type="button" class="tma-dash__search-clear" data-search-bar-clear aria-label="Clear search">' +
      '<img src="images/icons/tma/Xcircle.svg" alt=""></button>' +
      '</div>';
  }

  function barOf(el) {
    return el && el.closest ? el.closest('.tma-search-bar') : null;
  }

  function paint(bar) {
    var input = bar && bar.querySelector('.tma-dash__search-input');
    if (!input) return;
    bar.classList.toggle('tma-dash__toolbar-search--has-value', input.value !== '');
    bar.classList.toggle('tma-dash__toolbar-search--focused', document.activeElement === input || input.value !== '');
  }

  // One set of listeners for every bar html() drew, wherever and whenever.
  document.addEventListener('input', function (e) { paint(barOf(e.target)); }, true);
  document.addEventListener('focusin', function (e) { paint(barOf(e.target)); }, true);
  document.addEventListener('focusout', function (e) {
    var bar = barOf(e.target);
    // After focus has actually moved, so activeElement is the new one.
    if (bar) setTimeout(function () { paint(bar); }, 0);
  }, true);
  document.addEventListener('click', function (e) {
    var clear = e.target.closest && e.target.closest('[data-search-bar-clear]');
    if (clear) {
      var bar = barOf(clear);
      var input = bar && bar.querySelector('.tma-dash__search-input');
      if (!input) return;
      e.preventDefault();
      input.value = '';
      // The page's own listener hears an ordinary edit and redraws its list.
      input.dispatchEvent(new Event('input', { bubbles: true }));
      input.focus();
      paint(bar);
      return;
    }
    var hit = barOf(e.target);
    if (hit && e.target.tagName !== 'INPUT') {
      var field = hit.querySelector('.tma-dash__search-input');
      if (field) field.focus();
    }
  });

  window.TMADashSearchChrome = {
    syncToolbar: syncToolbarSearch,
    html: html,
  };
})();
