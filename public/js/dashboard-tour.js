/*
 * The Dashboard tour, on the shared spotlight (spotlight-tour.js).
 *
 * Shown the first time someone opens the redesigned Dashboard, and it cannot
 * be skipped: no Skip link, Escape does nothing, and it is only recorded as
 * seen (dashboardTourSeen on the account) once the last step is done, so a
 * reload part way through starts it again. The lit control stays clickable,
 * so the reader does the real thing. Tutorial in the Dashboard menu replays it.
 *
 * Global: window.TMADashboardTour
 */
(function () {
  'use strict';

  var MENU = '[data-action="dash-actions"]';
  var LOOK_MS = 500;
  var started = false;

  function dashboardShowing() {
    var view = document.querySelector('.tma-dash__view[data-view="dashboard"]');
    return !!view && !view.hidden && !!view.querySelector('.tma-portal-home-grid');
  }

  function click(selector) {
    var el = document.querySelector(selector);
    if (el) el.click();
  }

  // The header menu, open; a step after a reader closed it opens it again.
  function menuOpen() {
    if (!document.querySelector('.tma-dash-actions')) click(MENU);
  }

  function customizeOpen() {
    if (document.querySelector('.tma-customize:not(.tma-dash-actions)')) return;
    menuOpen();
    click('.tma-dash-actions [data-da-customize]');
  }

  // Both panels shut, so the next step lights the page itself.
  function panelsClosed() {
    if (document.querySelector('.tma-customize:not(.tma-dash-actions)')) {
      document.body.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
    }
    if (document.querySelector('.tma-dash-actions')) click(MENU);
  }

  function xsrf() {
    var m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : '';
  }

  function markSeen() {
    fetch('/me/preferences', {
      method: 'PUT',
      credentials: 'same-origin',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-XSRF-TOKEN': xsrf(),
        'X-Requested-With': 'XMLHttpRequest',
      },
      body: JSON.stringify({ dashboardTourSeen: true }),
    }).catch(function () { /* not recorded: it is shown again next visit */ });
  }

  function classic() {
    var dash = document.querySelector('.tma-dash');
    return !!dash && !dash.classList.contains('tma-dash--floating');
  }

  // Classic keeps the old greeting row: its buttons, not the header's menu.
  function classicSteps() {
    var row = '.tma-portal-hello__actions ';
    return [
      {
        title: 'Welcome to your Dashboard',
        body: '<p>Here is a quick tour. It takes about a minute.</p>',
        nextLabel: 'Start',
      },
      {
        target: '.tma-dash__cards',
        optional: true,
        title: 'Your numbers',
        body: '<p>These cards count your work for the period you pick.</p>',
        placement: 'bottom',
      },
      {
        target: row + '[data-today-dropdown]',
        optional: true,
        title: 'Period',
        body: '<p>Pick Today, Week, Month or Year. Your numbers follow.</p>',
        placement: 'bottom',
      },
      {
        target: row + '[data-home-edit]',
        optional: true,
        title: 'Edit Dashboard',
        body: '<p>Choose which widgets show and put them in your order.</p>',
        placement: 'bottom',
      },
      {
        target: row + '[data-send-feedback]',
        optional: true,
        title: 'Send feedback',
        body: '<p>Something wrong, or an idea? Tell us here. The team reads every message.</p>',
        placement: 'bottom',
      },
      {
        target: row + '[data-home-wf-strip]',
        optional: true,
        title: 'Workflows',
        body: '<p>Show or hide the requests waiting on you, under your numbers.</p>',
        placement: 'bottom',
      },
      {
        target: row + '[data-home-tutorial]',
        title: 'Watch it again',
        body: '<p>Press <strong>Tutorial</strong> to replay this tour anytime.</p>',
        placement: 'bottom',
        nextLabel: 'Got it',
      },
    ];
  }

  function steps() {
    if (classic()) return classicSteps();
    var verb = window.matchMedia && window.matchMedia('(hover: none)').matches ? 'Tap' : 'Click';

    return [
      {
        title: 'Welcome to your new Dashboard',
        body: '<p>Here is a quick tour. It takes about a minute.</p>',
        nextLabel: 'Start',
      },
      {
        target: '.tma-dash__cards',
        optional: true,
        title: 'Your numbers',
        body: '<p>These cards count your work for the period you pick.</p>',
        placement: 'bottom',
      },
      {
        target: '.tma-portal-home-grid > [data-tile-id]:not([data-tile-id="cipStatus"])',
        optional: true,
        title: 'Move your widgets',
        body: '<p>Press and hold a widget, then drag it anywhere. Your layout is saved.</p>',
        placement: 'right',
      },
      {
        target: MENU,
        before: panelsClosed,
        action: true,
        title: 'Your Dashboard menu',
        body: '<p>Period, Customize and Send feedback live here. <strong>' + verb + ' it.</strong></p>',
        placement: 'bottom',
      },
      {
        target: '.tma-dash-actions__period',
        before: menuOpen,
        optional: true,
        title: 'Period',
        body: '<p>Pick Today, Week, Month or Year. Your numbers follow. Try one.</p>',
        placement: 'left',
      },
      {
        target: '.tma-dash-actions [data-send-feedback]',
        before: menuOpen,
        optional: true,
        title: 'Send feedback',
        body: '<p>Something wrong, or an idea? Tell us here. The team reads every message.</p>',
        placement: 'left',
      },
      {
        target: '.tma-dash-actions [data-da-customize]',
        before: menuOpen,
        optional: true,
        action: true,
        title: 'Customize',
        body: '<p>Make the Dashboard yours. <strong>' + verb + ' Customize.</strong></p>',
        placement: 'left',
      },
      {
        target: '.tma-customize:not(.tma-dash-actions)',
        before: customizeOpen,
        optional: true,
        title: 'Make it yours',
        body: '<p>Choose your widgets, background photos, layout and sidebar.</p>' +
          '<p>Reset layout puts every widget back.</p>',
        placement: 'left',
      },
      {
        target: MENU,
        before: panelsClosed,
        title: 'Watch it again',
        body: '<p>Open this menu and choose <strong>Tutorial</strong> to replay this tour anytime.</p>',
        placement: 'bottom',
        nextLabel: 'Got it',
      },
    ];
  }

  function start() {
    if (!window.TMATour) return;
    started = true;
    window.TMATour.start(steps(), {
      locked: true,
      // A dialog the reader opened from a lit control (Send feedback) sits
      // over the tour until it is closed.
      pauseWhen: function () { return !!document.querySelector('.tma-portal-modal'); },
      onEnd: function (reason) {
        panelsClosed();
        if (reason === 'done') markSeen();
      },
    });
  }

  // First visit: wait for the Dashboard to be on screen, then begin.
  function startWhenShowing() {
    (function look() {
      if (started) return;
      if (dashboardShowing() && window.TMATour && !window.TMATour.isRunning()) { start(); return; }
      setTimeout(look, LOOK_MS);
    })();
  }

  function init() {
    fetch('/me/preferences', {
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    }).then(function (r) { return r.ok ? r.json() : null; })
      .catch(function () { return null; })
      .then(function (prefs) {
        // Unknown (signed out, offline): asked again on the next visit.
        if (prefs && prefs.dashboardTourSeen === false) startWhenShowing();
      });
  }

  if (document.readyState === 'complete') init();
  else window.addEventListener('load', init);

  window.TMADashboardTour = { start: start };
})();
