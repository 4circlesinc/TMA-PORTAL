/*
 * TMA - Dashboard application controller
 * Wires navigation, header controls, theme, search palette, and drawers.
 * Global: window.TMADashboard
 *
 * Menu order source of truth: resources/views/pages/dashboard.html
 * (served for / and all SPA routes via LegacyPageController::SPA_PAGES).
 * There is no user-reorderable menu preference, do not invent one in
 * localStorage. Shell version below forces browsers to drop stale HTML caches
 * when the approved order changes.
 */
(function () {
  'use strict';

  // The iPhone app wears its own look (dashboard-tma-overrides.css, html.tma-ios).
  // Its preload sets this before the first paint; this covers an app from before.
  if (window.TMADesktop && window.TMADesktop.isIOS) {
    document.documentElement.classList.add('tma-ios');
    // Typing in a box does not zoom the page in, as it does in an app. iOS
    // zooms on a field whose text is under 16pt unless the page's scale is
    // capped; its preload does the same from the first byte on newer builds.
    var viewport = document.querySelector('meta[name="viewport"]');
    if (viewport && !/maximum-scale/.test(viewport.content || '')) {
      viewport.content = (viewport.content || 'width=device-width, initial-scale=1') + ', maximum-scale=1';
    }
  }

  var NAV_SHELL_VERSION = '2026-09-11-bespoke-menu-wash';
  var CIP_APPLICATIONS_PATH = '/citizenship-applications';

  function cipApplicationsRest(pathname) {
    var p = String(pathname || '').replace(/\/+$/, '') || '/';
    var prefixes = [CIP_APPLICATIONS_PATH, '/user-profile/clients', '/clients'];
    for (var i = 0; i < prefixes.length; i++) {
      var pre = prefixes[i];
      if (p === pre) return '';
      if (p.indexOf(pre + '/') === 0) return p.slice(pre.length);
    }
    return null;
  }
  var SIDEBAR_BP = 1024; // sidebar becomes a drawer at/below this width
  var RIGHTBAR_BP = 1024; // rightbar becomes a drawer at/below this width (match sidebar)

  /* Official order, stable data-nav / data-expand ids. Permissions may hide
     items but must not change relative order. Enforced on every mount so a
     stale cached shell cannot keep an old arrangement on screen. */
  var APPROVED_PRIMARY_NAV = [
    'dash-dashboard',
    'dash-project-overview',
    // CIP Applications is a group (Applications, Service Providers) for
    // staff; accounts without the second row get the plain 'clients' link.
    'cip',
    'clients',
    'email',
    'so-messages',
    'so-feed',
    'calendar',
    'signatures',
    'folders',
  ];
  var APPROVED_PAGES_NAV = [
    'bespoke',
    'users',
    'reporting',
    'templates',
    'workflows',
    'call-recordings',
    'calculator',
    'feedback',
    'people',
    'account-settings',
  ];
  var APPROVED_MOBILE_PRIMARY = APPROVED_PRIMARY_NAV.reduce(function (out, id) {
    if (id === 'cip') return out; // no group on the phone menu
    out.push(id === 'folders' ? 'folders-personal' : id);
    if (id === 'clients') out.push('cip-providers');
    return out;
  }, []);
  var APPROVED_MOBILE_PAGES = [
    'bespoke',
    'users',
    'reporting',
    'templates',
    'templates-email',
    'workflows-automated',
    'workflows-updates',
    'call-recordings',
    'calculator',
    'feedback',
    'people-home',
    'account-settings',
  ];

  var store = {
    get: function (k, d) { try { var v = localStorage.getItem(k); return v === null ? d : v; } catch (e) { return d; } },
    set: function (k, v) { try { localStorage.setItem(k, v); } catch (e) {} }
  };

  // Drop any legacy keys that once tried to persist a custom menu order.
  try {
    ['tma.menuOrder', 'tma.navOrder', 'tma.sidebarOrder', 'tma.menuItems'].forEach(function (k) {
      localStorage.removeItem(k);
    });
    if (store.get('tma.navShellVersion', '') !== NAV_SHELL_VERSION) {
      store.set('tma.navShellVersion', NAV_SHELL_VERSION);
    }
  } catch (e) { /* ignore */ }

  function navKey(el) {
    if (!el || !el.getAttribute) return '';
    return el.getAttribute('data-nav') || el.getAttribute('data-expand') || '';
  }

  function takeNavBlock(map, id) {
    var el = map[id];
    if (!el) return null;
    // A row inside a group moves with its group, never on its own.
    if (el.closest && el.closest('[data-subnav]')) return null;
    var nodes = [el];
    // Expandable groups keep their subnav sibling immediately after.
    if (el.getAttribute('data-expand') && el.nextElementSibling &&
        el.nextElementSibling.getAttribute('data-subnav') === id) {
      nodes.push(el.nextElementSibling);
    }
    return nodes;
  }

  function enforceApprovedSidebarOrder(root) {
    var sections = Array.prototype.slice.call(root.querySelectorAll('.tma-dash__sidebar .tma-dash__nav-section[data-list="main"]'));
    if (sections.length < 2) return;

    var primarySection = sections[0];
    // Pages section used to be tagged by a "Pages" group label; identify it as
    // the second main-list section (or any remaining section after primary).
    var pagesSection = sections[1] || sections[0];
    for (var s = 0; s < sections.length; s++) {
      if (sections[s] !== primarySection && sections[s].querySelector('[data-nav="users"], [data-expand="workflows"]')) {
        pagesSection = sections[s];
        break;
      }
    }

    var map = {};
    root.querySelectorAll('.tma-dash__sidebar .tma-dash__nav-item[data-nav], .tma-dash__sidebar .tma-dash__nav-item[data-expand]').forEach(function (el) {
      var key = navKey(el);
      if (key) map[key] = el;
    });

    APPROVED_PRIMARY_NAV.forEach(function (id) {
      var nodes = takeNavBlock(map, id);
      if (!nodes) return;
      nodes.forEach(function (n) { primarySection.appendChild(n); });
    });

    APPROVED_PAGES_NAV.forEach(function (id) {
      var nodes = takeNavBlock(map, id);
      if (!nodes) return;
      nodes.forEach(function (n) { pagesSection.appendChild(n); });
    });
  }

  function enforceApprovedMobileOrder(root) {
    var cards = Array.prototype.slice.call(root.querySelectorAll('.tma-dash__mmenu-card'));
    if (cards.length < 2) return;

    // Favorites card (optional) then Dashboards then Pages then Account.
    var dashCard = null;
    var pagesCard = null;
    cards.forEach(function (card) {
      if (card.querySelector('[data-nav="dash-dashboard"]')) dashCard = card;
      else if (card.querySelector('[data-nav="account-settings"]') && card.querySelector('[data-nav="users"], [data-nav="templates"], [data-nav="workflows-automated"]')) pagesCard = card;
    });
    if (!pagesCard) {
      cards.forEach(function (card) {
        if (card.querySelector('[data-nav="account-settings"]') && card !== dashCard) pagesCard = card;
      });
    }
    if (!dashCard || !pagesCard) return;

    var map = {};
    root.querySelectorAll('.tma-dash__mmenu [data-mrow][data-nav]').forEach(function (el) {
      map[el.getAttribute('data-nav')] = el;
    });

    APPROVED_MOBILE_PRIMARY.forEach(function (id) {
      if (map[id]) dashCard.appendChild(map[id]);
    });
    APPROVED_MOBILE_PAGES.forEach(function (id) {
      if (map[id]) pagesCard.appendChild(map[id]);
    });
  }

  function enforceApprovedMenuOrder(root) {
    try {
      enforceApprovedSidebarOrder(root);
      enforceApprovedMobileOrder(root);
    } catch (e) { /* never block the app on menu repair */ }
  }

  var ACCENT_COLORS = {
    indigo: '#136da0', /* TMA brand blue (accent id kept as "indigo" for stored prefs) */
    yellow: '#ffcc00',
    red: '#ff4747',
    blue: '#7dbbff',
    orange: '#ffb55b',
    green: '#71dd8c',
  };

  /*
   * Dark mode is still being finished, so the portal deliberately ignores the
   * device's colour scheme: light is the default everywhere and only an
   * explicit "Dark" choice turns it on. Flip this back to true once dark mode
   * is done, and restore the "System" tile in settings.js (THEME_MODES) and
   * the boot snippets in the Blade layouts / static pages at the same time.
   */
  var FOLLOW_SYSTEM_THEME = false;

  function getThemeMode() {
    var mode = store.get('tma.themeMode', '');
    if (mode === 'light' || mode === 'dark') return mode;
    if (mode === 'system') return FOLLOW_SYSTEM_THEME ? 'system' : 'light';
    /* `tma.theme` mirrors the RESOLVED theme (applyThemeVisual writes it), so
       on a dark device it reads "dark" even though nobody ever chose dark —
       it can't be trusted to mean an explicit choice while we force light. */
    if (!FOLLOW_SYSTEM_THEME) return 'light';
    var legacy = store.get('tma.theme', '');
    if (legacy === 'dark' || legacy === 'light') return legacy;
    return 'system';
  }

  function resolveTheme(mode) {
    if (mode === 'system') {
      if (!FOLLOW_SYSTEM_THEME) return 'light';
      return window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
    }
    return mode === 'dark' ? 'dark' : 'light';
  }

  function getFontScale() {
    var scale = parseInt(store.get('tma.fontScale', '3'), 10);
    return scale >= 1 && scale <= 5 ? scale : 3;
  }

  function getAccentColor() {
    // The accent picker was removed from Theme settings, everyone gets the
    // TMA brand blue. Stored values from before the removal are ignored.
    return 'indigo';
  }

  function getSidebarStyle() {
    return store.get('tma.sidebarStyle', '') === 'standard' ? 'standard' : 'hover';
  }

  // Settings → Theme → Layout: floating panels over the backdrop (the
  // default), or the classic flat layout for anyone who prefers it.
  function getLayoutStyle() {
    return store.get('tma.layoutStyle', '') === 'classic' ? 'classic' : 'floating';
  }

  // How light the background photos look: the share of page colour over them.
  // The reader's own value, else the firm's default (Default Background
  // Photos, learnt from /me/backgrounds), else this.
  var BACKGROUND_WASH_DEFAULT = 48;
  var firmBackgroundWash = null;
  function ownBackgroundWash() {
    var n = parseInt(store.get('tma.backgroundWash', ''), 10);
    return isNaN(n) ? null : Math.max(0, Math.min(90, n));
  }
  function getBackgroundWash() {
    var own = ownBackgroundWash();
    if (own !== null) return own;
    return firmBackgroundWash !== null ? firmBackgroundWash : BACKGROUND_WASH_DEFAULT;
  }

  /*
   * A capability this account holds, from the boot list the shell serves in
   * the document (App\Support\PortalShell), so it can be asked before /me.
   *
   * No access module at all means an older shell that never gated anything;
   * carry on and let the server refuse, a portal missing a view is a worse
   * failure than a request that comes back 403.
   */
  function mayMount(capability) {
    var access = window.TMAPortalAccess;

    return !access || access.can(capability);
  }

  function mount(root) {
    if (!root) return;

    enforceApprovedMenuOrder(root);

    var sidebar = root.querySelector('.tma-dash__sidebar');
    // Programmatically focusable (but not Tab-reachable) so toggleSidebar()
    // can pin the hover-expand overlay open for click/keyboard users.
    if (sidebar && !sidebar.hasAttribute('tabindex')) sidebar.setAttribute('tabindex', '-1');
    var scrim = root.querySelector('[data-dash-scrim]');
    var breadcrumbEl = root.querySelector('[data-breadcrumb]');
    var pageTitleEl = root.querySelector('[data-page-title]');

    /*
     * The page's title, and its visibility.
     *
     * A view may hide it: the Client hub does while a record is open, because
     * its own head names the applicant and two titles stacked is the wrong
     * page. It has no way to know when the reader leaves for somewhere else,
     * so the title stayed hidden and Calendar, Email and the rest lost theirs.
     *
     * Whoever puts a new title up owns making it visible. A view that wants it
     * hidden hides it again on its own render, which runs after this.
     */
    function setPageTitle(text) {
      if (!pageTitleEl) return;
      pageTitleEl.textContent = text;
      pageTitleEl.hidden = false;
      pageTitleEl.style.removeProperty('display');
    }
    var backBtn = root.querySelector('[data-page-back]');
    var leaves = Array.prototype.slice.call(root.querySelectorAll('.tma-dash__nav-item[data-nav]:not([hidden])'));

    /* Nested views that show a back button in the page header */
    var addDataSourceNav = 'users';

    function backRouteForAddData() {
      return { navId: 'users', view: 'users', title: 'Users', crumb: 'Users' };
    }

    function siteRoot() {
      return window.__TMA_SITE_ROOT || '';
    }

    function appUrl(path) {
      var p = String(path == null ? '/' : path);
      if (!p || p === '/') return siteRoot() || '/';
      if (p.charAt(0) !== '/') p = '/' + p;
      return siteRoot() + p;
    }

    function prefixRootAnchors() {
      var root = siteRoot();
      if (!root) return;
      Array.prototype.slice.call(document.querySelectorAll('a[href^="/"]')).forEach(function (a) {
        var href = a.getAttribute('href');
        if (href && href.indexOf(root) !== 0) a.setAttribute('href', root + href);
      });
    }

    function normalizePath(path) {
      var p = String(path || '').replace(/\/index\.html$/i, '');
      var root = siteRoot();
      if (root && p.indexOf(root) === 0) p = p.slice(root.length) || '/';
      if (p.length > 1 && p.charAt(p.length - 1) === '/') p = p.slice(0, -1);
      return p || '/';
    }

    function routeFromPath(path) {
      var p = normalizePath(path);
      if (p === '/users/new') {
        return {
          navId: 'users',
          view: 'add-data',
          title: 'New entry',
          crumb: 'Users / New',
        };
      }
      if (p === '/users') {
        return {
          navId: 'users',
          view: 'users',
          title: 'Users',
          crumb: 'Users',
        };
      }
      if (p === '/bespoke-ai' || p.indexOf('/bespoke-ai/') === 0) {
        var conversationId = p.indexOf('/bespoke-ai/') === 0 ? p.slice('/bespoke-ai/'.length) : '';
        return {
          navId: 'bespoke',
          view: 'bespoke',
          title: 'Bespoke AI Assistant',
          crumb: 'Bespoke AI Assistant',
          conversationId: conversationId || null,
        };
      }
      if (p === '/reporting') {
        return {
          navId: 'reporting',
          view: 'reporting',
          title: 'Reporting',
          crumb: 'Reporting',
        };
      }
      if (p === '/overview') {
        return {
          navId: 'dash-project-overview',
          view: 'overview',
          title: 'Overview',
          crumb: 'Overview',
        };
      }
      if (p === '/account') {
        return {
          navId: 'ac-overview',
          view: 'account',
          title: 'Overview',
          crumb: 'Account / Overview',
        };
      }
      if (p === '/settings/change-email') {
        return {
          navId: 'settings',
          view: 'settings',
          title: 'Settings',
          crumb: 'Settings',
          openChangeEmail: true,
        };
      }
      if (p === '/account-settings') {
        return {
          navId: 'account-settings',
          view: 'admin',
          title: 'Settings',
          crumb: 'Settings',
        };
      }
      if (p === '/settings') {
        var settingsParams = typeof URLSearchParams !== 'undefined'
          ? new URLSearchParams(window.location.search)
          : null;
        return {
          navId: 'settings',
          view: 'settings',
          title: 'Settings',
          crumb: 'Settings',
          settingsNav: settingsParams && settingsParams.get('nav'),
          paymentAdded: settingsParams && settingsParams.get('paymentAdded') === '1',
        };
      }
      if (p === '/email') {
        return {
          navId: 'email',
          view: 'email',
          title: 'Email',
          crumb: 'Email',
        };
      }
      if (p === '/email/compose') {
        return {
          navId: 'email',
          view: 'email',
          title: 'New Email',
          crumb: 'Email',
          composePopout: true,
        };
      }
      if (p === '/email/templates') {
        return {
          navId: 'email',
          view: 'email',
          title: 'Email',
          crumb: 'Email / Templates',
          emailFolder: 'templates',
        };
      }
      if (p === '/social/messages') {
        return {
          navId: 'so-messages',
          view: 'messages',
          title: 'Messages',
          crumb: 'Messages',
        };
      }
      if (p === '/social/feed') {
        return {
          navId: 'so-feed',
          view: 'feed',
          title: 'Feed',
          crumb: 'Social / Feed',
        };
      }
      var cipRest = cipApplicationsRest(p);
      if (cipRest !== null) {
        if (cipRest === '/new') {
          return {
            navId: 'clients',
            view: 'clients',
            title: 'New application',
            crumb: 'Citizenship Applications / New',
            clientsScreen: 'add',
          };
        }
        var clientsEditMatch = cipRest.match(/^\/([^/]+)\/edit$/);
        if (clientsEditMatch && cipRest.indexOf('/applications/') !== 0 && cipRest.indexOf('/companies/') !== 0) {
          return {
            navId: 'clients',
            view: 'clients',
            title: 'Citizenship Application',
            crumb: 'Citizenship Applications',
            clientsScreen: 'edit',
            contactId: decodeURIComponent(clientsEditMatch[1]),
          };
        }
        var clientsDetailMatch = cipRest.match(/^\/([^/]+)$/);
        if (clientsDetailMatch && cipRest !== '/applications' && cipRest.indexOf('/companies') !== 0) {
          return {
            navId: 'clients',
            view: 'clients',
            title: 'Citizenship Application',
            crumb: 'Citizenship Applications',
            clientsScreen: 'detail',
            contactId: decodeURIComponent(clientsDetailMatch[1]),
          };
        }
        return {
          navId: 'clients',
          view: 'clients',
          title: 'CIP Applications',
          crumb: 'CIP Applications',
        };
      }
      if (p === '/contacts/new') {
        return {
          navId: 'clients',
          view: 'clients',
          title: 'New client',
          crumb: 'Clients / New',
          clientsScreen: 'add',
          legacyRedirect: true,
        };
      }
      var legacyClientsEditMatch = p.match(/^\/contacts\/([^/]+)\/edit$/);
      if (legacyClientsEditMatch) {
        return {
          navId: 'clients',
          view: 'clients',
          title: 'Client',
          crumb: 'CIP Applications',
          clientsScreen: 'edit',
          contactId: decodeURIComponent(legacyClientsEditMatch[1]),
          legacyRedirect: true,
        };
      }
      var legacyClientsDetailMatch = p.match(/^\/contacts\/([^/]+)$/);
      if (legacyClientsDetailMatch) {
        return {
          navId: 'clients',
          view: 'clients',
          title: 'Client',
          crumb: 'CIP Applications',
          clientsScreen: 'detail',
          contactId: decodeURIComponent(legacyClientsDetailMatch[1]),
          legacyRedirect: true,
        };
      }
      if (p === '/contacts' || p === '/user-profile/contacts') {
        return {
          navId: 'clients',
          view: 'clients',
          title: 'CIP Applications',
          crumb: 'CIP Applications',
          clientsScreen: 'list',
          legacyRedirect: true,
        };
      }
      if (p === '/calendar') {
        return {
          navId: 'calendar',
          view: 'calendar',
          title: 'Calendar',
          crumb: 'Calendar',
        };
      }
      if (p === '/pricing') {
        return {
          navId: 'pricing',
          view: 'pricing',
          title: 'Pricing',
          crumb: 'Dashboards / Pricing',
        };
      }
      if (p === '/') {
        return { navId: 'dash-dashboard', view: 'dashboard', title: 'Dashboard', crumb: 'Dashboard' };
      }
      /* Generic fallback: any sidebar leaf whose href matches the path */
      var genericLeaf = leaves.filter(function (l) {
        var href = l.getAttribute('href') || '';
        return href.charAt(0) === '/' && normalizePath(href) === p;
      })[0];
      if (genericLeaf) {
        return {
          navId: genericLeaf.getAttribute('data-nav'),
          view: genericLeaf.getAttribute('data-view') || 'dashboard',
          title: genericLeaf.getAttribute('data-title'),
          crumb: genericLeaf.getAttribute('data-crumb'),
        };
      }
      return null;
    }

    function clientsPathFor(screen, contactId) {
      if (screen === 'add') return CIP_APPLICATIONS_PATH + '/new';
      if (screen === 'edit' && contactId) {
        return CIP_APPLICATIONS_PATH + '/' + encodeURIComponent(contactId) + '/edit';
      }
      if (screen === 'detail' && contactId) {
        return CIP_APPLICATIONS_PATH + '/' + encodeURIComponent(contactId);
      }
      return CIP_APPLICATIONS_PATH;
    }

    function pathForRoute(navId, view, extra) {
      extra = extra || {};
      if (navId === 'cip-providers' && (extra.clientsScreen || 'list') === 'list') return '/service-providers';
      if (view === 'clients' || navId === 'clients') {
        return clientsPathFor(extra.clientsScreen || 'list', extra.contactId);
      }
      if (view === 'users' || navId === 'users') return '/users';
      if (view === 'bespoke' || navId === 'bespoke') {
        if (extra.conversationId) return '/bespoke-ai/' + extra.conversationId;
        return '/bespoke-ai';
      }
      if (view === 'reporting' || navId === 'reporting') return '/reporting';
      if (view === 'add-data') return '/users/new';
      if (view === 'overview' || navId === 'dash-project-overview') return '/overview';
      if (view === 'settings' || navId === 'settings' || navId === 'ac-settings') {
        return '/settings';
      }
      if (view === 'account' || navId === 'ac-overview' || navId === 'ac-security' || navId === 'ac-billing' || navId === 'ac-statements' || navId === 'ac-referrals' || navId === 'ac-api-keys' || navId === 'ac-logs') return '/account';
      if (view === 'email' || navId === 'email') {
        if (normalizePath(window.location.pathname) === '/email/compose') return '/email/compose';
        if (normalizePath(window.location.pathname) === '/email/templates') return '/email/templates';
        return '/email';
      }
      if (view === 'messages' || navId === 'so-messages') return '/social/messages';
      if (view === 'feed' || navId === 'so-feed') return '/social/feed';
      if (view === 'calendar' || navId === 'calendar') return '/calendar';
      if (view === 'pricing' || navId === 'pricing') return '/pricing';
      /* Generic fallback: use the sidebar leaf's href for this nav id */
      var leafForNav = leaves.filter(function (l) { return l.getAttribute('data-nav') === navId; })[0];
      if (leafForNav) {
        var leafHref = leafForNav.getAttribute('href');
        if (leafHref && leafHref.charAt(0) === '/') return leafHref;
      }
      return '/';
    }

    function syncUrl(opts) {
      if (opts.skipUrl) return;
      if (window.TMA_CLASSIC) return; /* classic shell lives at /classic - no URL sync */
      var next = pathForRoute(opts.navId, opts.view, opts);
      var current = normalizePath(window.location.pathname);
      if (current === next) return;
      history.pushState(
        {
          navId: opts.navId,
          view: opts.view,
          title: opts.title,
          crumb: opts.crumb,
          clientsScreen: opts.clientsScreen,
          contactId: opts.contactId,
          conversationId: opts.conversationId,
        },
        '',
        appUrl(next)
      );
      if (window.TMAPhoneScreens) window.TMAPhoneScreens.left();
    }

    /* ── helpers ───────────────────────────────── */
    function isMobileSidebar() { return window.innerWidth <= SIDEBAR_BP; }
    function isMobileRightbar() { return window.innerWidth <= RIGHTBAR_BP; }

    function closeEmailMobileNav() {
      var emailMount = root.querySelector('[data-email]');
      if (emailMount && emailMount._emailCloseMobileNav) emailMount._emailCloseMobileNav();
    }

    function closeDrawers() {
      root.classList.remove('is-nav-open', 'is-rb-open');
      resetMobileSidebarSearch();
      closeEmailMobileNav();
    }

    function resetMobileSidebarSearch() {
      if (!sidebar) return;
      if (sidebar._sidebarSearch && sidebar._sidebarSearch.isOpen()) {
        sidebar._sidebarSearch.close();
        return;
      }
      sidebar.classList.remove('tma-dash__sidebar--mobile-search');
      var panel = sidebar.querySelector('[data-sidebar-search-panel]');
      if (panel) panel.hidden = true;
    }

    function setupMobileSidebarHead() {
      if (!sidebar || sidebar.querySelector('[data-sidebar-mobile-head]')) return;

      var head = document.createElement('div');
      head.className = 'tma-dash__sidebar-mobile-head';
      head.setAttribute('data-sidebar-mobile-head', '');

      var searchTrigger = document.createElement('button');
      searchTrigger.type = 'button';
      searchTrigger.className = 'tma-dash__sidebar-mobile-search';
      searchTrigger.setAttribute('data-sidebar-mobile-search-toggle', '');
      searchTrigger.setAttribute('aria-label', 'Search');
      searchTrigger.innerHTML =
        '<img src="images/icons/tma/Search-16.svg" alt="" aria-hidden="true">' +
        '<span class="tma-dash__search-text">Search</span>';

      var logo = sidebar.querySelector('.tma-dash__sidebar-logo');
      if (logo) sidebar.insertBefore(head, logo);
      else sidebar.insertBefore(head, sidebar.firstChild);
      head.appendChild(searchTrigger);

      if (!sidebar.querySelector('[data-sidebar-search-panel]')) {
        var panel = document.createElement('div');
        panel.className = 'tma-dash__sidebar-search-panel';
        panel.setAttribute('data-sidebar-search-panel', '');
        panel.hidden = true;
        panel.innerHTML = '<div class="tma-dash__sidebar-search-mount" data-sidebar-search-mount></div>';
        var profile = sidebar.querySelector('.tma-dash__profile');
        if (profile) sidebar.insertBefore(panel, profile);
        else sidebar.appendChild(panel);
      }
    }

    function setupMobileHeaderLogo() {
      var headerLeft = root.querySelector('.tma-dash__header-left');
      if (!headerLeft) return;

      function syncHeaderLogo() {
        var existing = root.querySelector('[data-header-logo]');
        if (!isMobileSidebar()) {
          if (existing) existing.remove();
          return;
        }
        if (existing && existing.parentNode === headerLeft) return;
        if (existing) existing.remove();

        var logo = document.createElement('a');
        logo.className = 'tma-dash__header-logo';
        logo.setAttribute('data-header-logo', '');
        logo.href = appUrl(window.TMA_CLASSIC ? '/classic' : '/');
        logo.setAttribute('aria-label', 'TM ANTOINE Advisory home');
        logo.innerHTML =
          '<img class="tma-dash__logo-mark" src="images/brand/tma/tma-logo-mark.png" alt="TM ANTOINE Advisory" width="28" height="28" loading="lazy">';

        // Mark sits in the same bubble as the menu icon, to its right.
        var toggle = headerLeft.querySelector('[data-action="toggle-sidebar"]');
        if (toggle && toggle.nextSibling) headerLeft.insertBefore(logo, toggle.nextSibling);
        else headerLeft.appendChild(logo);
      }

      syncHeaderLogo();
      window.addEventListener('resize', syncHeaderLogo, { passive: true });
    }

    function syncMobileHeaderScrollNow() {
      if (!isMobileSidebar()) {
        root.classList.remove('is-header-scrolled');
        root.style.removeProperty('--header-logo-progress');
        return;
      }
      var mainEl = root.querySelector('.tma-dash__main');
      if (!mainEl) {
        root.classList.remove('is-header-scrolled');
        root.style.removeProperty('--header-logo-progress');
        return;
      }

      var scrollTop = mainEl.scrollTop;
      var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

      if (reduceMotion) {
        root.style.removeProperty('--header-logo-progress');
        root.classList.toggle('is-header-scrolled', scrollTop > 24);
        return;
      }

      var start = 6;
      var end = 92;
      var raw = Math.min(1, Math.max(0, (scrollTop - start) / (end - start)));
      var progress = raw * raw * (3 - 2 * raw);
      root.style.setProperty('--header-logo-progress', progress.toFixed(4));
      root.classList.toggle('is-header-scrolled', progress > 0.45);
    }

    var mobileHeaderScrollRaf = null;
    function syncMobileHeaderScroll() {
      if (mobileHeaderScrollRaf != null) return;
      mobileHeaderScrollRaf = requestAnimationFrame(function () {
        mobileHeaderScrollRaf = null;
        syncMobileHeaderScrollNow();
      });
    }

    function setupMobileHeaderScroll() {
      var mainEl = root.querySelector('.tma-dash__main');
      if (!mainEl || mainEl.getAttribute('data-header-scroll-wired')) return;
      mainEl.setAttribute('data-header-scroll-wired', '1');
      mainEl.addEventListener('scroll', syncMobileHeaderScroll, { passive: true });
      syncMobileHeaderScroll();
    }

    function wireMobileSidebarSearch(searchIndex, searchOpts) {
      if (!sidebar || !window.TMAGlobalSearch || !window.TMAGlobalSearch.mountSidebarSearch) return;
      var head = sidebar.querySelector('[data-sidebar-mobile-head]');
      if (!head || head.getAttribute('data-sidebar-search-wired')) return;
      head.setAttribute('data-sidebar-search-wired', '');

      var searchTrigger = head.querySelector('[data-sidebar-mobile-search-toggle]');
      var panel = sidebar.querySelector('[data-sidebar-search-panel]');
      var mount = sidebar.querySelector('[data-sidebar-search-mount]');
      if (!searchTrigger || !panel || !mount) return;
      var opts = searchOpts || {};

      var sidebarSearch = window.TMAGlobalSearch.mountSidebarSearch(mount, {
        index: searchIndex,
        fetchContacts: opts.fetchContacts,
        fetchFiles: opts.fetchFiles,
        fetchLiveResults: opts.fetchLiveResults,
        onNavigate: opts.onNavigate || function (item) {
          if (item.navId) {
            activate(item.navId, {});
          } else if (item.href && String(item.href).charAt(0) === '#') {
            activate(String(item.href).slice(1), {});
          }
        },
        onClose: function () {
          sidebar.classList.remove('tma-dash__sidebar--mobile-search');
          panel.hidden = true;
        },
      });
      sidebar._sidebarSearch = sidebarSearch;

      function openSidebarSearch() {
        sidebar.classList.add('tma-dash__sidebar--mobile-search');
        panel.hidden = false;
        if (sidebarSearch) sidebarSearch.open();
      }

      searchTrigger.addEventListener('click', function (e) {
        e.preventDefault();
        e.stopPropagation();
        if (sidebar.classList.contains('tma-dash__sidebar--mobile-search')) {
          resetMobileSidebarSearch();
          return;
        }
        openSidebarSearch();
      });
    }

    /* ── Drawer swipe (phone/tablet) ──
       A drag from the left edge opens the page's drawer (the mailbox's on
       Email, the main menu elsewhere); a drag to the left on an open drawer
       or its scrim closes it. The drawer follows the finger, and the page's
       own transition finishes the move. The edge strip is the drawer's
       alone: the mailbox's rows yield it (email.js, DRAWER_EDGE_PX). */
    function setupDrawerSwipe() {
      if (!sidebar || root._drawerSwipeWired) return;
      root._drawerSwipeWired = true;
      var EDGE = 24;   // px from the left edge that starts an open
      var SLOP = 10;   // movement before a direction is decided
      var COMMIT = 56; // px of travel that counts as meant
      var gesture = null;

      function emailDrawer() {
        return root.classList.contains('tma-dash--email')
          ? root.querySelector('.tma-dash__email-sidebar')
          : null;
      }
      function drawerEl() { return emailDrawer() || sidebar; }
      function drawerOpen() {
        var mail = emailDrawer();
        return mail
          ? mail.classList.contains('tma-dash__email-sidebar--open')
          : root.classList.contains('is-nav-open');
      }
      function openDrawer() {
        var mail = emailDrawer();
        var emailMount = root.querySelector('[data-email]');
        if (mail && emailMount && emailMount._emailToggleMobileNav) {
          if (!drawerOpen()) emailMount._emailToggleMobileNav();
          return;
        }
        if (!root.classList.contains('is-nav-open')) toggleNavDrawer();
      }
      function typingIn(el) {
        return !!(el && el.closest && el.closest('input, textarea, select, [contenteditable="true"]'));
      }
      /* In the iPhone app a drag from the left edge is back while a screen
         is open inside the page (a Settings page, an option list), and opens
         the menu on a page of its own. phone-screens.js switches the app's
         back swipe to match (setEdgeBack), so only one of them ever moves;
         both at once dragged the menu out under the swipe and left it stuck.
         An app too old to switch keeps the edge for back whenever it can go
         back (canGoBack), and ☰ opens the menu. */
      /* The left edge is back on a screen opened inside a page, and on a page
         that is itself one step into a section (phone-screens.js): a chat,
         an application, a client, an open folder. Only a section's own page
         gives the edge to the menu. */
      function edgeWantsBack() {
        var screens = window.TMAPhoneScreens;
        if (!screens) return false;
        return screens.showing() > 0 || (typeof screens.detailPage === 'function' && screens.detailPage());
      }
      function edgeIsBack() {
        var host = window.TMADesktop;
        if (host && host.isIOS) {
          if (typeof host.setEdgeBack === 'function') return edgeWantsBack();
          return host.canGoBack !== false;
        }
        return edgeWantsBack();
      }
      /* The iPhone app moves the page itself (WebKit's own back swipe); anywhere
         else the page does: Android with three-button navigation, a tablet. */
      function edgeBackIsNative() {
        var host = window.TMADesktop;
        return !!(host && host.isIOS);
      }
      function backView() {
        return root.querySelector('.tma-dash__main');
      }
      function goBack() {
        var screens = window.TMAPhoneScreens;
        if (screens && screens.back()) return;
        history.back();
      }

      function onStart(e) {
        gesture = null;
        if (!isMobileSidebar() || !e.touches || e.touches.length !== 1) return;
        var t = e.touches[0];
        var open = drawerOpen();
        var el = drawerEl();
        if (!el || typingIn(e.target)) return;
        if (open) {
          var onDrawer = el.contains(e.target);
          var onScrim = !!(e.target.closest && e.target.closest('[data-dash-scrim], [data-email-mobile-scrim]'));
          if (!onDrawer && !onScrim) return;
        } else if (t.clientX > EDGE) {
          return;
        } else if (edgeIsBack()) {
          if (edgeBackIsNative()) return;
          var view = backView();
          if (!view) return;
          gesture = { back: true, x: t.clientX, y: t.clientY, el: view, engaged: false, dead: false, dx: 0, w: 0, at: Date.now() };
          return;
        }
        gesture = { x: t.clientX, y: t.clientY, open: open, el: el, engaged: false, dead: false, dx: 0, w: 0 };
      }

      function onMove(e) {
        if (!gesture || gesture.dead || !e.touches || !e.touches.length) return;
        var t = e.touches[0];
        var dx = t.clientX - gesture.x;
        var dy = t.clientY - gesture.y;
        if (!gesture.engaged) {
          // A scroll is a scroll; only a sideways move is a drawer gesture.
          if (Math.abs(dy) > SLOP && Math.abs(dy) > Math.abs(dx)) { gesture.dead = true; return; }
          if (Math.abs(dx) <= SLOP) return;
          if (gesture.back ? dx < 0 : (gesture.open ? dx > 0 : dx < 0)) { gesture.dead = true; return; }
          gesture.engaged = true;
          gesture.w = gesture.el.getBoundingClientRect().width || 280;
          gesture.el.style.transition = 'none';
        }
        gesture.dx = dx;
        if (gesture.back) {
          // The screen goes with the finger toward the one behind it.
          gesture.el.style.transform = 'translate3d(' + Math.round(Math.max(0, dx)) + 'px,0,0)';
          return;
        }
        var offset = gesture.open ? Math.min(0, dx) : Math.min(0, dx - gesture.w);
        gesture.el.style.transform = 'translateX(' + Math.round(offset) + 'px)';
      }

      function onEnd() {
        var g = gesture;
        gesture = null;
        if (!g || !g.engaged) return;
        if (g.back) {
          var quick = g.dx > 24 && (Date.now() - g.at) < 250;
          var el2 = g.el;
          el2.style.transition = 'transform 0.22s cubic-bezier(0.22, 1, 0.36, 1)';
          if (g.dx > g.w * 0.33 || quick) {
            el2.style.transform = 'translate3d(' + g.w + 'px,0,0)';
            setTimeout(function () {
              goBack();
              el2.style.transition = 'none';
              el2.style.transform = '';
              setTimeout(function () { el2.style.transition = ''; }, 0);
            }, 200);
          } else {
            el2.style.transform = '';
            setTimeout(function () { el2.style.transition = ''; }, 240);
          }
          return;
        }
        // Back to the stylesheet's transform; with the transition restored
        // the drawer glides on from wherever the finger left it.
        g.el.style.transition = '';
        g.el.style.transform = '';
        if (g.open) {
          if (g.dx < -COMMIT) closeDrawers();
        } else if (g.dx > COMMIT) {
          openDrawer();
        }
      }

      root.addEventListener('touchstart', onStart, { passive: true });
      root.addEventListener('touchmove', onMove, { passive: true });
      root.addEventListener('touchend', onEnd, { passive: true });
      // The system took the touch (the back swipe, a call): put the drawer
      // back where it was rather than leave it half out.
      root.addEventListener('touchcancel', function () {
        var g = gesture;
        gesture = null;
        if (!g || !g.engaged) return;
        g.el.style.transition = '';
        g.el.style.transform = '';
      }, { passive: true });
      root.addEventListener('touchcancel', onEnd, { passive: true });
    }

    setupMobileSidebarHead();
    setupMobileHeaderLogo();
    setupMobileHeaderScroll();
    setupSidebarProfileActions();
    setupDrawerSwipe();

    function setupSidebarProfileActions() {
      if (!sidebar) return;
      var profile = sidebar.querySelector('.tma-dash__profile');
      if (!profile || profile.querySelector('[data-sidebar-profile-actions]')) return;

      var avatar = profile.querySelector('.tma-dash__profile-avatar');
      var meta = profile.querySelector('.tma-dash__profile-meta');
      if (!avatar || !meta) return;

      profile.classList.add('tma-dash__profile--with-actions');

      var main = document.createElement('div');
      main.className = 'tma-dash__profile-main';
      profile.insertBefore(main, avatar);
      main.appendChild(avatar);
      main.appendChild(meta);

      // One sign-out only: wrap the shell's existing [data-action="sign-out"]
      // button. A second injected button caused duplicates when expanded and
      // left the original visible (overlapping the avatar) when collapsed.
      var actions = document.createElement('div');
      actions.className = 'tma-dash__profile-actions';
      actions.setAttribute('data-sidebar-profile-actions', '');
      var existing = profile.querySelector('[data-action="sign-out"]');
      if (existing) {
        actions.appendChild(existing);
      } else {
        actions.innerHTML =
          '<button type="button" class="tma-dash__profile-action-btn" data-action="sign-out" aria-label="Sign out" title="Sign out">' +
          '<img src="images/icons/phosphor/SignOut.svg" alt="" aria-hidden="true"></button>';
      }
      profile.appendChild(actions);
    }

    var mmenu = root.querySelector('[data-mmenu]');
    function closeMobileMenu() {
      if (mmenu) mmenu.hidden = true;
      closeDrawers();
    }
    function toggleNavDrawer() {
      var open = root.classList.contains('is-nav-open');
      closeDrawers();
      if (mmenu) mmenu.hidden = true;
      if (!open) root.classList.add('is-nav-open');
    }
    function openRightbarDrawer() { closeDrawers(); root.classList.add('is-rb-open'); }

    var todayWrap = root.querySelector('[data-today-dropdown]');
    var viewToggleWrap = root.querySelector('[data-page-view-toggle]');
    var mainHead = root.querySelector('.tma-dash__main-head');
    function syncBackButton(viewName) {
      if (!backBtn) return;
      var route = viewName === 'add-data' ? backRouteForAddData() : null;
      backBtn.hidden = !route;
      backBtn._route = route;
    }

    function getViewElements() {
      var main = root.querySelector('.tma-dash__main');
      if (main) {
        return Array.prototype.slice.call(main.querySelectorAll('.tma-dash__view'));
      }
      return Array.prototype.slice.call(root.querySelectorAll('.tma-dash__view'));
    }

    function showView(name) {
      var viewEls = getViewElements();
      if (!name || !viewEls.some(function (v) { return v.getAttribute('data-view') === name; })) {
        name = 'dashboard';
      }
      if (viewEls.length) {
        viewEls.forEach(function (v) {
          if (!v.hidden && v.getAttribute('data-view') === 'add-data' && name !== 'add-data') {
            var addRoot = document.querySelector('[data-add-data-page]');
            if (addRoot && typeof addRoot._addDataStageFromForm === 'function') {
              addRoot._addDataStageFromForm();
            }
          }
        });
        viewEls.forEach(function (v) { v.hidden = v.getAttribute('data-view') !== name; });
      }
      syncBackButton(name);
      if (todayWrap) todayWrap.style.display = name === 'dashboard' ? '' : 'none';
      // Dashboard parks Today inside the hello row; put it back when leaving.
      if (name !== 'dashboard' && window.TMAPortalHome && window.TMAPortalHome.restoreTodayToShell) {
        window.TMAPortalHome.restoreTodayToShell();
        todayWrap = root.querySelector('[data-today-dropdown]');
      }
      var portalChromeless = ['calculator', 'call-recordings', 'feedback', 'client-hub', 'folders', 'workflows', 'templates', 'signatures', 'inbox', 'people', 'admin', 'dashboard', 'reporting', 'users', 'bespoke'];
      var hideMainChrome = name === 'overview' || name === 'account' || name === 'messages' || name === 'feed' || name === 'email' || name === 'calendar' || name === 'pricing' || name === 'settings' || portalChromeless.indexOf(name) !== -1;
      if (mainHead) {
        mainHead.style.display = hideMainChrome ? 'none' : '';
        // Attribute + CSS both hide it, inline display alone was getting
        // cleared on re-renders and reopening the email top gap.
        if (hideMainChrome) mainHead.setAttribute('hidden', '');
        else mainHead.removeAttribute('hidden');
      }
      if (pageTitleEl) {
        var mainHeadLeft = pageTitleEl.closest('.tma-dash__main-head-left');
        if (mainHeadLeft) mainHeadLeft.style.display = hideMainChrome ? 'none' : '';
      }
      root.classList.toggle('tma-dash--settings', name === 'settings');
      root.classList.toggle('tma-dash--email', name === 'email');
      var composePopout = name === 'email'
        && normalizePath(window.location.pathname) === '/email/compose';
      root.classList.toggle('tma-dash--compose-popout', composePopout);
      document.documentElement.classList.toggle('tma-dash--compose-popout', composePopout);
      root.classList.toggle('tma-dash--messages', name === 'messages');
      root.classList.toggle('tma-dash--bespoke', name === 'bespoke');
      root.classList.toggle('tma-dash--feed', name === 'feed');
      root.classList.toggle('tma-dash--calendar', name === 'calendar');
      if (name === 'calendar' && window.TMACalendar && typeof window.TMACalendar.activate === 'function') {
        window.TMACalendar.activate();
      }
      root.classList.toggle('tma-dash--clients', name === 'clients');
      /* Always clear signature-wizard scroll lock when leaving that flow.
         A stuck tma-dash--signatures-wizard class kills content scrolling. */
      if (name !== 'signatures') {
        if (window.TMAPortalSignatures && window.TMAPortalSignatures.closeWizardChrome) {
          window.TMAPortalSignatures.closeWizardChrome();
        } else if (window.TMAPortalSignatures && window.TMAPortalSignatures.clearLock) {
          window.TMAPortalSignatures.clearLock();
        } else {
          root.classList.remove('tma-dash--signatures-wizard');
          document.documentElement.classList.remove('tma-dash--signatures-wizard');
          document.documentElement.style.overflow = '';
          document.body.style.overflow = '';
        }
      }
      if (name !== 'clients') {
        root.classList.remove(
          'tma-dash--clients-detail',
          'tma-dash--clients-mobile',
          'tma-dash--clients-table'
        );
        var clientsDetailHead = root.querySelector('[data-clients-detail-head]');
        if (clientsDetailHead) {
          clientsDetailHead.hidden = true;
          clientsDetailHead.innerHTML = '';
        }
        var clientsHeadLeft = root.querySelector('.tma-dash__main-head-left');
        if (clientsHeadLeft) clientsHeadLeft.classList.remove('tma-dash__main-head-left--clients-detail');
        var clientsPageTitle = root.querySelector('[data-page-title]');
        if (clientsPageTitle) {
          clientsPageTitle.hidden = false;
          clientsPageTitle.style.removeProperty('display');
        }
      }
      if (name !== 'calendar') {
        root.classList.remove('tma-dash--calendar-panel-open');
      }
      if (name !== 'email') {
        root.classList.remove(
          'tma-dash--email-mobile',
          'tma-dash--email-mobile-reading',
          'tma-dash--email-profile-sidebar-open'
        );
        var emailMenuBtn = root.querySelector('[data-email-mobile-menu]');
        if (emailMenuBtn) emailMenuBtn.hidden = true;
        // Clear inline padding locks from lockEmailShellSpacing so other
        // pages get their normal main gutters back. removeProperty is required
        //, paddingTop='' does not clear setProperty(..., 'important').
        var mainEl = root.querySelector('.tma-dash__main');
        if (mainEl) {
          mainEl.style.removeProperty('padding-top');
          mainEl.style.removeProperty('padding-left');
          mainEl.style.removeProperty('padding-right');
        }
        if (mainHead) {
          // lockEmailShellSpacing used to leave visibility / position / flex
          // behind; those kept the CIP identity row invisible after Email.
          [
            'display', 'margin', 'margin-bottom', 'height', 'max-height', 'min-height',
            'padding', 'overflow', 'flex', 'position', 'visibility', 'width',
            'pointer-events',
          ].forEach(function (prop) {
            mainHead.style.removeProperty(prop);
          });
          // Re-apply chromeless hide. Clearing the email lock above would
          // otherwise leave only [hidden], and .tma-dash__main-head{display:flex}
          // beats the UA [hidden] rule. Today then reappears above the
          // Dashboard hello row and stacks with Edit Dashboard.
          if (hideMainChrome) {
            mainHead.style.display = 'none';
            mainHead.setAttribute('hidden', '');
          } else {
            mainHead.removeAttribute('hidden');
            mainHead.hidden = false;
          }
        }
      }
      if (name !== 'messages') {
        root.classList.remove('tma-dash--messages-mobile', 'tma-dash--messages-mobile-reading');
        if (window.TMAMessages && window.TMAMessages.clearMobileHeader) {
          window.TMAMessages.clearMobileHeader();
        }
      }
      if (name !== 'email' && window.TMAEmail && window.TMAEmail.restoreHeaderSearch) {
        window.TMAEmail.restoreHeaderSearch(root);
      }
      syncSidebarToggleIcon();
      var activeViewEl = viewEls.filter(function (v) { return v.getAttribute('data-view') === name; })[0];
      var isTableView = !!(activeViewEl && activeViewEl.hasAttribute('data-table-view'));
      if (viewToggleWrap) {
        viewToggleWrap.hidden = !isTableView;
        if (isTableView && window.TMATableViewToggle) {
          window.TMATableViewToggle.activate(name);
        }
      }
      var clientsPageActions = root.querySelector('[data-clients-page-actions]');
      if (clientsPageActions && name !== 'clients') {
        clientsPageActions.hidden = true;
        clientsPageActions.innerHTML = '';
      }
      var clientsHeadTabs = root.querySelector('[data-page-head-tabs]');
      if (clientsHeadTabs && name !== 'clients') {
        clientsHeadTabs.hidden = true;
        clientsHeadTabs.innerHTML = '';
      }
      if (name === 'users' && window.TMAUsers && window.TMAUsers.setActiveContext) {
        window.TMAUsers.setActiveContext('page');
      }
    }

    var currentCrumbPath = '';

    function buildCrumbRoutes() {
      var routes = {};
      leaves.forEach(function (leaf) {
        var crumb = leaf.getAttribute('data-crumb');
        if (!crumb) return;
        routes[crumb] = {
          navId: leaf.getAttribute('data-nav'),
          view: leaf.getAttribute('data-view') || null,
          title: leaf.getAttribute('data-title'),
          crumb: crumb,
        };
      });
      routes['Users / New'] = {
        navId: 'users',
        view: 'add-data',
        title: 'New entry',
        crumb: 'Users / New',
      };
      return routes;
    }

    var crumbRoutes = buildCrumbRoutes();

    var crumbSectionDefaults = {
      'Dashboards': { navId: 'dash-dashboard', title: 'Dashboard', crumb: 'Dashboard' },
      'User Profile': { navId: 'up-overview', title: 'Overview', crumb: 'User Profile / Overview' },
      'Account': { navId: 'ac-overview', title: 'Overview', crumb: 'Account / Overview' },
      'Settings': { navId: 'settings', view: 'settings', title: 'Settings', crumb: 'Settings' },
      'Social': { navId: 'so-feed', title: 'Feed', crumb: 'Social / Feed' },
      'Messages': { navId: 'so-messages', view: 'messages', title: 'Messages', crumb: 'Messages' },
    };

    function resolveCrumbTarget(path) {
      if (crumbRoutes[path]) return crumbRoutes[path];
      if (crumbSectionDefaults[path]) return crumbSectionDefaults[path];
      var prefix = path + ' /';
      var candidates = Object.keys(crumbRoutes).filter(function (key) {
        return key.indexOf(prefix) === 0;
      });
      if (!candidates.length) return null;
      candidates.sort(function (a, b) {
        return a.length - b.length || a.localeCompare(b);
      });
      return crumbRoutes[candidates[0]];
    }

    function renderBreadcrumb(crumb) {
      if (!breadcrumbEl) return;
      currentCrumbPath = String(crumb || '');
      var parts = currentCrumbPath.split(' / ').filter(Boolean);
      var html = '';
      parts.forEach(function (part, i) {
        if (i === parts.length - 1) {
          html += '<span class="tma-dash__crumb--current" title="' + escape(part) + '">' + escape(part) + '</span>';
        } else {
          html += '<a class="tma-dash__crumb" href="#" data-crumb-index="' + i + '" title="' + escape(part) + '">' + escape(part) + '</a>';
          html += '<span class="tma-dash__crumb-sep">/</span>';
        }
      });
      breadcrumbEl.innerHTML = html;
    }

    if (breadcrumbEl) {
      breadcrumbEl.addEventListener('click', function (e) {
        var link = e.target.closest('[data-crumb-index]');
        if (!link) return;
        e.preventDefault();
        var idx = parseInt(link.getAttribute('data-crumb-index'), 10);
        var parts = currentCrumbPath.split(' / ').filter(Boolean);
        if (isNaN(idx) || idx < 0 || idx >= parts.length - 1) return;
        var targetPath = parts.slice(0, idx + 1).join(' / ');
        var target = resolveCrumbTarget(targetPath);
        if (!target) return;
        var opts = {
          keepDrawer: true,
          title: target.title,
          crumb: target.crumb || targetPath,
        };
        if (target.view) opts.view = target.view;
        activate(target.navId, opts);
      });
    }

    if (backBtn) {
      backBtn.addEventListener('click', function (e) {
        e.preventDefault();
        var route = backBtn._route;
        if (!route) return;
        activate(route.navId, {
          view: route.view,
          title: route.title,
          crumb: route.crumb,
          keepDrawer: true,
        });
      });
    }

    function escape(s) {
      return String(s).replace(/[&<>"]/g, function (c) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c];
      });
    }

    function expandGroupFor(leaf) {
      var sub = leaf.closest('.tma-dash__subnav');
      if (!sub) return;
      var key = sub.getAttribute('data-subnav');
      var btn = root.querySelector('[data-expand="' + key + '"]');
      if (btn && btn.getAttribute('aria-expanded') !== 'true') setExpanded(btn, true);
    }

    /*
     * ── refreshing the page you are already on ──────────────────────
     *
     * Two callers: re-selecting the nav item you are already on, and the
     * pull-to-refresh gesture. Both mean "fetch this again", and both go
     * through here so every entry point behaves the same way.
     *
     * Most views reload themselves simply by being re-mounted, activate()
     * calls the module's mount, and the module fetches from there. The
     * exceptions are the singletons below, which mount once and are then kept
     * current by TMALive: re-mounting those re-renders the same cached rows.
     * They refetch through TMALive instead, which patches the result in via
     * TMAMorph and so keeps scroll position, selection and open menus.
     */
    var LIVE_BACKED_VIEWS = {
      folders: 1,
      clients: 1,
      users: 1,
      people: 1,
      calendar: 1,
      signatures: 1,
    };

    var currentNavId = null;
    var currentViewName = null;
    var currentRouteOpts = null;

    /* Reload the data behind a view that is already on screen and staying
       there, no re-mount, no navigation. */
    function refreshViewData(view) {
      var jobs = [];
      if (LIVE_BACKED_VIEWS[view] && window.TMALive && window.TMALive.refreshAll) {
        jobs.push(window.TMALive.refreshAll());
      }
      /* Modules whose mount is only a re-render once the page has been built,
         so a re-mount would show exactly what is already on screen. */
      if (view === 'overview' && window.TMAOverview && window.TMAOverview.refresh) {
        jobs.push(window.TMAOverview.refresh());
      }
      if (view === 'feed' && window.TMAFeed && window.TMAFeed.refresh) {
        jobs.push(window.TMAFeed.refresh());
      }
      return Promise.all(jobs);
    }

    /* Re-run the current route from the top: the module re-mounts and fetches
       again. The URL is left alone, this is the page it already describes. */
    function reactivateCurrentRoute() {
      if (!currentNavId) return null;
      var opts = {};
      Object.keys(currentRouteOpts || {}).forEach(function (k) {
        opts[k] = currentRouteOpts[k];
      });
      // One-shot instructions that opened something on arrival. Replaying them
      // would reopen a dialog the reader has since closed.
      delete opts.openChangeEmail;
      delete opts.paymentAdded;
      opts.skipUrl = true;
      opts.keepDrawer = true;
      opts.keepMenu = true;
      opts.skipRefresh = true;
      opts.refresh = true;
      return activate(currentNavId, opts);
    }

    function refreshCurrentView() {
      var view = currentViewName || 'dashboard';
      if (LIVE_BACKED_VIEWS[view] || view === 'overview' || view === 'feed') {
        return refreshViewData(view);
      }
      // The mailbox owns a heavier refresh than a re-mount: it syncs with the
      // provider first, and it keeps the open message open.
      if (view === 'email' && window.TMAEmail && window.TMAEmail.refresh) {
        return Promise.resolve(window.TMAEmail.refresh());
      }
      return Promise.resolve(reactivateCurrentRoute());
    }

    function activate(navId, opts) {
      opts = opts || {};
      /* Selecting the page you are already on is a refresh, not a no-op. The
         re-mount below covers most views; refreshViewData at the end covers
         the ones a re-mount would not reload. */
      var repeatSelection = !opts.skipRefresh && currentNavId === navId;
      // Navigating away is a completed interaction, release any focus-pin
      // that's keeping the hover-expand overlay open (only touches it when
      // focus is actually inside the sidebar, so this is a no-op otherwise).
      closeSidebarHoverPin();
      var leaf = leaves.filter(function (l) { return l.getAttribute('data-nav') === navId; })[0];
      var navEl = leaf || root.querySelector('.tma-dash__nav-item[data-nav="' + navId + '"]');
      leaves.forEach(function (l) { l.classList.remove('tma-dash__nav-item--active'); l.removeAttribute('aria-current'); });
      if (leaf) {
        leaf.classList.add('tma-dash__nav-item--active');
        leaf.setAttribute('aria-current', 'page');
        // Whichever way the page was reached (click, load, back), its group stays open.
        expandGroupFor(leaf);
      }
      var title = opts.title || (navEl && navEl.getAttribute('data-title'));
      var crumb = opts.crumb != null ? opts.crumb : (navEl && navEl.getAttribute('data-crumb'));
      if (title) setPageTitle(title);
      if (crumb != null) renderBreadcrumb(crumb);
      var viewName = opts.view || (navEl && navEl.getAttribute('data-view')) || 'dashboard';
      if (viewName === 'add-data') {
        addDataSourceNav = 'users';
        root._addDataSourceNav = addDataSourceNav;
      }
      showView(viewName);
      // After showView so Email can read tma-dash--email for its mailbox title.
      syncDocumentTitleBadge();
      if (window.TMAPortalViews && window.TMAPortalViews.has(viewName)) {
        window.TMAPortalViews.activate(viewName, root, {
          navId: navId,
          adminPage: opts.adminPage,
          folderId: opts.folderId,
          // A notification names the record it is about, not just the page:
          // the file to open, the comment thread inside it, the signature
          // request to sign.
          fileId: opts.fileId || null,
          filePanel: opts.filePanel || null,
          fileThread: opts.fileThread || null,
          signatureId: opts.signatureId || null,
          /* A module may hold data back inside a revalidation window, right
             for idle navigation, wrong for somebody who has just asked for
             this page again. */
          refresh: repeatSelection || !!opts.refresh,
          conversationId: opts.conversationId || null,
        });
      }
      if (viewName === 'email' && window.TMAEmail && mayMount('mail.use')) {
        var emailMount = root.querySelector('[data-email]');
        if (emailMount) {
          var emailPath = normalizePath(window.location.pathname);
          var emailFolder = opts.emailFolder
            || (emailPath === '/email/templates' ? 'templates' : 'inbox');
          window.TMAEmail.mount(emailMount, {
            folder: emailFolder,
            messageId: opts.emailMessageId || null,
            composePopout: !!opts.composePopout || emailPath === '/email/compose',
          });
        }
      }
      if (viewName === 'messages' && window.TMAMessages) {
        var messagesMount = root.querySelector('[data-messages]');
        if (messagesMount) {
          window.TMAMessages.mount(messagesMount, {
            openDirectUserId: opts.openDirectUserId || null,
            openConversationId: opts.openConversationId || null,
            // "Call this colleague" from outside Messages, the caller knows a
            // person, not a conversation, so Messages resolves the thread and
            // then rings. See startConversationWith.
            startCall: opts.startCall || null,
          });
        }
      }
      if (viewName === 'feed' && window.TMAFeed && mayMount('feed.view')) {
        var feedMount = root.querySelector('[data-feed]');
        if (feedMount) window.TMAFeed.mount(feedMount);
      }
      if (viewName === 'account' && window.TMAAccount) {
        var accountMount = root.querySelector('[data-account]');
        if (accountMount) {
          window.TMAAccount.setActiveTab(accountMount, window.TMAAccount.tabForNav(navId));
        }
      }
      if (viewName === 'settings' && window.TMASettings) {
        var settingsMount = root.querySelector('[data-settings]');
        if (settingsMount) {
          window.TMASettings.mount(settingsMount, {
            openChangeEmail: !!opts.openChangeEmail,
            activeNav: opts.settingsNav || null,
            paymentAdded: !!opts.paymentAdded,
          });
        }
      }
      if (viewName === 'clients' && window.TMAClients) {
        var clientsScreen = opts.clientsScreen;
        var contactId = opts.contactId;
        var clientsRoute = null;
        if (!clientsScreen) {
          if (opts.skipUrl) {
            clientsRoute = window.TMAClients.routeFromPath(normalizePath(window.location.pathname));
            if (clientsRoute) {
              clientsScreen = clientsRoute.screen;
              contactId = clientsRoute.contactId;
            } else {
              clientsScreen = 'list';
              contactId = null;
            }
          } else {
            clientsScreen = 'list';
            contactId = null;
          }
        }
        /*
         * The whole parsed route, not only screen and contact. An edit is
         * addressed by the application and a company page by the company;
         * handing over two fields of the route opened a reload of
         * /applications/{id}/edit as a brand-new blank form that said Save.
         */
        window.TMAClients.syncRoute(clientsRoute || {
          screen: clientsScreen || 'list',
          contactId: contactId || null,
          companyId: opts.companyId || null,
          applicationId: opts.applicationId || null,
          applicationPhase: opts.applicationPhase || null,
          providersPage: navId === 'cip-providers',
        });
      }
      syncUrl({
        navId: navId,
        view: opts.view || (navEl && navEl.getAttribute('data-view')) || 'dashboard',
        title: title,
        crumb: crumb,
        skipUrl: opts.skipUrl,
        clientsScreen: opts.clientsScreen,
        contactId: opts.contactId,
      });
      store.set('tma.activeNav', navId);
      if (!opts.keepDrawer && isMobileSidebar()) closeDrawers();
      if (!opts.keepMenu) closeMobileMenu();
      syncTabFromView(viewName);
      currentNavId = navId;
      currentViewName = viewName;
      currentRouteOpts = opts;
      if (repeatSelection) refreshViewData(viewName);
    }

    /*
     * Open a portal path in-place (no full reload), the destination a
     * notification, activity, or client item points at (section 15, section 25). Resolves the
     * path to an SPA view when this shell contains it, opening a specific record
     * where the module supports it (a client detail, the Overview activity tab).
     * Only genuinely cross-shell targets fall back to a real navigation.
     * Returns true once handled.
     *
     * `opts.inPlaceOnly`: never reload. A link inside an email is followed
     * here only when this shell can draw it; anything else (a download, the
     * sign-in page) gets false back and opens the way the link would have.
     */
    function portalNavigate(path, opts) {
      opts = opts || {};
      if (!path) return false;
      var base = String(path);
      var q = '';
      var qi = base.indexOf('?');
      if (qi !== -1) { q = base.slice(qi + 1); base = base.slice(0, qi); }
      base = normalizePath(base);
      var params = {};
      q.split('&').forEach(function (kv) {
        if (!kv) return;
        var p = kv.split('=');
        params[decodeURIComponent(p[0])] = decodeURIComponent((p[1] || '').replace(/\+/g, ' '));
      });

      if (cipApplicationsRest(base) !== null) {
        var contactId = params.client || null;
        if (!contactId) {
          var rest = cipApplicationsRest(base);
          var mm = rest && rest.match(/^\/([^/]+)/);
          if (mm && mm[1] !== 'applications' && mm[1] !== 'companies' && mm[1] !== 'new') {
            contactId = decodeURIComponent(mm[1]);
          }
        }
        if (root.querySelector('.tma-dash__view[data-view="clients"]')) {
          /*
           * The place on the file the link names — a person's tab, one
           * checklist line, the Confirm submission dialog — handed over
           * before the file opens. A fresh load reads these off the
           * address; an in-place open has no load to read them at.
           */
          if (contactId && window.TMAClients && window.TMAClients.position) {
            window.TMAClients.position({
              contactId: contactId,
              tab: params.tab || null,
              doc: params.doc || null,
              confirm: params.confirm === '1',
            });
          }
          activate('clients', {
            view: 'clients', title: 'CIP Applications', crumb: 'CIP Applications',
            clientsScreen: contactId ? 'detail' : 'list', contactId: contactId,
          });
          return true;
        }
      }

      if (base === '/overview') {
        if (root.querySelector('.tma-dash__view[data-view="overview"]')) {
          activate('dash-project-overview', { view: 'overview', title: 'Overview', crumb: 'Overview' });
          if (params.tab) {
            if (window.TMAOverview && window.TMAOverview.selectTab) window.TMAOverview.selectTab(params.tab);
            else root._pendingOverviewTab = params.tab;
          }
          return true;
        }
      }

      if (base === '/email' || base.indexOf('/email/') === 0) {
        if (root.querySelector('.tma-dash__view[data-view="email"]')) {
          activate('email', {
            view: 'email',
            title: base === '/email/compose' ? 'New Email' : 'Email',
            crumb: 'Email',
            emailFolder: base === '/email/templates' ? 'templates' : 'inbox',
            emailMessageId: params.message || null,
            composePopout: base === '/email/compose',
          });
          return true;
        }
      }

      // A message or missed-call notification points at the conversation it
      // came from, not just the page.
      if (base === '/social/messages') {
        if (root.querySelector('.tma-dash__view[data-view="messages"]')) {
          activate('so-messages', {
            view: 'messages',
            title: 'Messages',
            crumb: 'Messages',
            openConversationId: params.conversation || null,
            // "Call back" on a missed-call notification rings once the thread
            // is open; anything else is just the conversation.
            startCall: (params.call === 'audio' || params.call === 'video') ? params.call : null,
          });
          return true;
        }
      }

      /*
       * A notification names a record, not just a page. Without these two
       * branches the generic leaf match below took over and dropped the
       * query, so "Sign document" opened the signature list and "View
       * comment" opened the File Library with the panel shut.
       */
      if (base === '/signatures') {
        if (root.querySelector('.tma-dash__view[data-view="signatures"]')) {
          activate('signatures', {
            view: 'signatures',
            title: 'Signature Requests',
            crumb: 'Signatures',
            signatureId: params.request || null,
          });
          return true;
        }
      }

      if (base.indexOf('/folders/') === 0) {
        var foldersLeaf = leaves.filter(function (l) {
          return normalizePath(l.getAttribute('href') || '') === base;
        })[0];
        if (foldersLeaf && root.querySelector('.tma-dash__view[data-view="folders"]')) {
          activate(foldersLeaf.getAttribute('data-nav'), {
            view: 'folders',
            title: foldersLeaf.getAttribute('data-title') || 'Files',
            crumb: foldersLeaf.getAttribute('data-crumb') || undefined,
            folderId: params.folder || null,
            fileId: params.file || null,
            filePanel: params.panel || null,
            fileThread: params.thread || null,
          });
          return true;
        }
      }

      if (base === '/reporting' || (base === '/account-settings' && params['settings-page'] === 'reporting')) {
        if (root.querySelector('.tma-dash__view[data-view="reporting"]')) {
          activate('reporting', { view: 'reporting', title: 'Reporting', crumb: 'Reporting' });
          return true;
        }
      }

      if (base === '/bespoke-ai' || base.indexOf('/bespoke-ai/') === 0) {
        if (root.querySelector('.tma-dash__view[data-view="bespoke"]')) {
          var bespokeId = base.indexOf('/bespoke-ai/') === 0 ? base.slice('/bespoke-ai/'.length) : '';
          activate('bespoke', {
            view: 'bespoke',
            title: 'Bespoke AI Assistant',
            crumb: 'Bespoke AI Assistant',
            conversationId: bespokeId || null,
          });
          return true;
        }
      }

      if (base === '/settings' || base === '/account-settings') {
        if (root.querySelector('.tma-dash__view[data-view="settings"]')) {
          activate('settings', { view: 'settings', title: 'Settings', crumb: 'Settings', settingsNav: params['settings-page'] || null });
          return true;
        }
      }

      var leaf = leaves.filter(function (l) { return normalizePath(l.getAttribute('href') || '') === base; })[0];
      if (leaf && root.querySelector('.tma-dash__view[data-view="' + (leaf.getAttribute('data-view') || '') + '"]')) {
        activate(leaf.getAttribute('data-nav'), {
          view: leaf.getAttribute('data-view') || undefined,
          title: leaf.getAttribute('data-title') || undefined,
          crumb: leaf.getAttribute('data-crumb') || undefined,
        });
        return true;
      }

      var route = routeFromPath(base);
      if (route && root.querySelector('.tma-dash__view[data-view="' + route.view + '"]')) {
        activate(route.navId, { view: route.view, title: route.title, crumb: route.crumb });
        return true;
      }

      if (opts.inPlaceOnly) return false;

      // Cross-shell target this page can't render in place: real navigation.
      window.location.assign(appUrl(base + (q ? '?' + q : '')));
      return true;
    }
    root._portalNavigate = portalNavigate;

    /* ── expandable nav groups ─────────────────── */
    function setExpanded(btn, open) {
      btn.setAttribute('aria-expanded', String(open));
      var key = btn.getAttribute('data-expand');
      var sub = root.querySelector('[data-subnav="' + key + '"]');
      if (sub) sub.hidden = !open;
      // Workflows moves its count between the parent and the children as it
      // opens and closes; every path that opens a group comes through here.
      if (key === 'workflows' && root._syncWorkflowBadges) root._syncWorkflowBadges();
    }

    /* The rail is showing icons only, no labels, and CSS hides every submenu
       with them. Toggling a list nobody can see is a dead click. */
    function railIsIconOnly() {
      if (!sidebar || isMobileSidebar()) return false;
      return root.classList.contains('is-sidebar-collapsed') && !isHoverRailOpen();
    }

    function firstLeafOf(btn) {
      var sub = root.querySelector('[data-subnav="' + btn.getAttribute('data-expand') + '"]');
      if (!sub) return null;
      // Role pruning hides rows rather than reordering them, so the first one
      // still standing is this section's landing page for this reader.
      return sub.querySelector('.tma-dash__nav-item[data-nav]:not([hidden])');
    }

    root.querySelectorAll('.tma-dash__nav-item--expand').forEach(function (btn) {
      btn.addEventListener('click', function () {
        /* Collapsed rail: a group icon behaves as a link to the section's
           first page (File Library → All Files), so the reader never has to
           expand the sidebar just to get somewhere. */
        if (railIsIconOnly()) {
          var first = firstLeafOf(btn);
          if (first) {
            activate(first.getAttribute('data-nav'), {
              view: first.getAttribute('data-view') || undefined,
              title: first.getAttribute('data-title') || undefined,
              crumb: first.getAttribute('data-crumb') || undefined,
            });
            return;
          }
        }
        setExpanded(btn, btn.getAttribute('aria-expanded') !== 'true');
      });
    });

    /* ── nav leaf navigation ───────────────────── */
    leaves.forEach(function (leaf) {
      leaf.addEventListener('click', function (e) {
        var href = leaf.getAttribute('href');
        if (href && href.charAt(0) === '/' && href !== window.location.pathname) {
          e.preventDefault();
          activate(leaf.getAttribute('data-nav'), {
            view: leaf.getAttribute('data-view') || undefined,
            title: leaf.getAttribute('data-title') || undefined,
            crumb: leaf.getAttribute('data-crumb') || undefined,
          });
          return;
        }
        e.preventDefault();
        activate(leaf.getAttribute('data-nav'));
      });
    });

    window.addEventListener('popstate', function (e) {
      // A screen within the section (a Settings page, an option list) going
      // back or forward: phone-screens.js handles it and the page stays.
      if (window.TMAPhoneScreens && window.TMAPhoneScreens.handlePop(e)) return;
      var state = e.state || routeFromPath(window.location.pathname);
      if (!state) return;
      activate(state.navId, {
        view: state.view,
        title: state.title,
        crumb: state.crumb,
        clientsScreen: state.clientsScreen,
        contactId: state.contactId,
        conversationId: state.conversationId,
        keepDrawer: true,
        skipUrl: true,
        // Back/forward is not a refresh request, the reader asked for a
        // different screen, not for this one again.
        skipRefresh: true,
      });
    });

    /* ── sidebar tabs: Main Menu / Folder Shortcuts ── */
    var listTabs = Array.prototype.slice.call(root.querySelectorAll('[data-list-tab]'));
    function showList(name) {
      listTabs.forEach(function (t) {
        var on = t.getAttribute('data-list-tab') === name;
        t.classList.toggle('tma-dash__tab--active', on);
        t.setAttribute('aria-selected', String(on));
      });
      root.querySelectorAll('[data-list]').forEach(function (l) {
        l.hidden = l.getAttribute('data-list') !== name;
      });
      // Shortcuts are fetched lazily, the first time the tab is opened.
      if (name === 'shortcuts' && window.TMASidebarShortcuts) window.TMASidebarShortcuts.load();
    }
    listTabs.forEach(function (t) {
      t.addEventListener('click', function () {
        var name = t.getAttribute('data-list-tab');
        showList(name);
        store.set('tma.sidebarList', name);
      });
    });

    /* ── chart tabs ────────────────────────────── */
    var chartTabs = root.querySelector('[data-chart-tabs]');
    if (chartTabs) {
      chartTabs.querySelectorAll('.tma-dash__chart-tab').forEach(function (tab) {
        tab.addEventListener('click', function () {
          chartTabs.querySelectorAll('.tma-dash__chart-tab').forEach(function (t) {
            t.classList.remove('tma-dash__chart-tab--active');
            t.classList.add('tma-dash__chart-tab--muted');
            t.setAttribute('aria-selected', 'false');
          });
          tab.classList.add('tma-dash__chart-tab--active');
          tab.classList.remove('tma-dash__chart-tab--muted');
          tab.setAttribute('aria-selected', 'true');
        });
      });
    }

    /* ── theme / appearance prefs ──────────────── */
    var themeBtn = root.querySelector('[data-action="toggle-theme"]');
    var systemThemeMq = window.matchMedia('(prefers-color-scheme: dark)');

    function applyThemeVisual(resolved) {
      /* Stamp the document root as well: header popups, context menus and
         other overlays mount on <body>, outside .tma-dash, and only see
         tokens scoped to :root[data-theme]. */
      if (resolved === 'dark') {
        root.setAttribute('data-theme', 'dark');
        document.documentElement.setAttribute('data-theme', 'dark');
      } else {
        root.removeAttribute('data-theme');
        document.documentElement.removeAttribute('data-theme');
      }
      if (themeBtn) {
        var img = themeBtn.querySelector('img');
        if (img) img.src = resolved === 'dark' ? 'images/icons/phosphor/MoonStars.svg' : 'images/icons/phosphor/Sun.svg';
      }
      store.set('tma.theme', resolved);
      /* The branded header colour is painted inline and only belongs on the
         light chrome; re-running branding drops or restores it per theme. */
      try {
        if (window.TMABranding && window.TMABranding.get()) window.TMABranding.apply(window.TMABranding.get());
      } catch (e) { /* branding is decoration */ }
    }

    function applyFontScale(scale) {
      var level = Math.max(1, Math.min(5, parseInt(String(scale), 10) || 3));
      root.setAttribute('data-font-scale', String(level));
      store.set('tma.fontScale', String(level));
    }

    function applyAccentColor(colorId) {
      var id = ACCENT_COLORS[colorId] ? colorId : 'indigo';
      root.setAttribute('data-accent', id);
      store.set('tma.accentColor', id);
    }

    function applyUserPreferences() {
      applyThemeVisual(resolveTheme(getThemeMode()));
      applyFontScale(getFontScale());
      applyAccentColor(getAccentColor());
      applySidebarStyle(getSidebarStyle());
      applyLayoutStyle(getLayoutStyle());
      applyBackgroundWash(getBackgroundWash());
    }

    function applyBackgroundWash(value) {
      root.style.setProperty('--hero-wash-user', value + '%');
    }

    // `save` false while the slider is still moving: shown, not yet sent.
    // null forgets the reader's own value, back to the firm's default.
    function setBackgroundWash(value, save) {
      if (value === null || value === undefined || value === '' || isNaN(parseInt(value, 10))) {
        // Sent before the local write: the sync compares against what is stored.
        if (save !== false) saveLookPref('tma.backgroundWash', '');
        store.set('tma.backgroundWash', '');
        applyBackgroundWash(getBackgroundWash());
        return;
      }
      var next = Math.max(0, Math.min(90, parseInt(value, 10) || 0));
      applyBackgroundWash(next);
      if (save === false) return;
      saveLookPref('tma.backgroundWash', next);
      store.set('tma.backgroundWash', String(next));
    }

    // The firm's default, which shows for anyone without their own value.
    function setFirmBackgroundWash(value) {
      var n = parseInt(value, 10);
      firmBackgroundWash = isNaN(n) ? null : Math.max(0, Math.min(90, n));
      if (ownBackgroundWash() === null) applyBackgroundWash(getBackgroundWash());
    }

    root._setBackgroundWash = setBackgroundWash;
    root._setFirmBackgroundWash = setFirmBackgroundWash;

    function applyLayoutStyle(style) {
      root.classList.toggle('tma-dash--floating', style !== 'classic');
    }

    function setLayoutStyle(style) {
      var next = style === 'classic' ? 'classic' : 'floating';
      saveLookPref('tma.layoutStyle', next);
      store.set('tma.layoutStyle', next);
      applyLayoutStyle(next);
    }

    root._setLayoutStyle = setLayoutStyle;

    /* Save a look preference to the account as well as this browser.
       Deliberately only called from the set* entry points below, the ones a
       click reaches. applyUserPreferences() re-applies the same values on
       every mount, and routing those through here would push a fresh
       browser's defaults over the account's real settings before
       settings.js has hydrated them back. Called before the local write so
       the write-through can still see the previous value. */
    function saveLookPref(key, value) {
      if (!window.TMAPrefs || !window.TMAPrefs.push) return;
      try { window.TMAPrefs.push(key, String(value), localStorage.getItem(key)); } catch (e) {}
    }

    function setThemeMode(mode) {
      if (mode !== 'system' && mode !== 'light' && mode !== 'dark') return;
      saveLookPref('tma.themeMode', mode);
      store.set('tma.themeMode', mode);
      applyThemeVisual(resolveTheme(mode));
    }

    function setFontScalePref(scale) {
      var level = Math.max(1, Math.min(5, parseInt(String(scale), 10) || 3));
      saveLookPref('tma.fontScale', level);
      applyFontScale(level);
    }

    function setAccentColorPref(colorId) {
      saveLookPref('tma.accentColor', ACCENT_COLORS[colorId] ? colorId : 'indigo');
      applyAccentColor(colorId);
    }

    function getUserPreferences() {
      return {
        themeMode: getThemeMode(),
        fontScale: getFontScale(),
        accentColor: getAccentColor(),
        sidebarStyle: getSidebarStyle(),
        layoutStyle: getLayoutStyle(),
        backgroundWash: getBackgroundWash(),
        backgroundWashOwn: ownBackgroundWash() !== null,
        backgroundWashDefault: firmBackgroundWash !== null ? firmBackgroundWash : BACKGROUND_WASH_DEFAULT,
      };
    }

    if (!root.dataset.themeListenerBound) {
      root.dataset.themeListenerBound = '1';
      systemThemeMq.addEventListener('change', function () {
        if (!FOLLOW_SYSTEM_THEME) return;
        if (getThemeMode() === 'system') applyThemeVisual(resolveTheme('system'));
      });
    }

    root._setThemeMode = setThemeMode;
    root._setFontScale = setFontScalePref;
    root._setAccentColor = setAccentColorPref;
    root._getUserPreferences = getUserPreferences;

    /* ── sidebar / rightbar toggles ────────────── */
    /* Icon-only rail: native title tooltips use the visible nav label
       ("Signatures"), never data-title ("Signature Requests"), that longer
       string is the page heading and looked like a stuck gray chip over the
       Folders submenu when the rail hover-expanded. Titles are cleared as
       soon as labels are visible (hover / focus / standard expand). */
    function applyRailTitles(on) {
      root.querySelectorAll('.tma-dash__sidebar .tma-dash__nav-item').forEach(function (item) {
        if (on) {
          // Nested submenu rows are hidden in the collapsed rail, skip them.
          if (item.classList.contains('tma-dash__nav-item--nested')) {
            item.removeAttribute('title');
            return;
          }
          var label = item.querySelector(':scope > span:not(.tma-dash__nav-caret):not(.tma-dash__nav-count):not(.tma-dash__nav-icon):not(.tma-dash__nav-icon-wrap)');
          var title = label ? label.textContent.trim() : '';
          if (!title && item.classList.contains('tma-dash__nav-item--expand')) {
            title = (item.textContent || '').trim();
          }
          var badge = item.querySelector('.tma-dash__nav-count');
          if (badge && !badge.hidden && badge.textContent) {
            title = title ? title + ' (' + badge.textContent + ')' : badge.textContent;
          }
          if (title) item.setAttribute('title', title);
          else item.removeAttribute('title');
        } else {
          item.removeAttribute('title');
        }
      });
    }

    function isHoverRailOpen() {
      if (!sidebar || isMobileSidebar()) return false;
      if (!root.classList.contains('is-sidebar-collapsed')) return true;
      if (root.classList.contains('tma-dash--sidebar-standard')) return false;
      return sidebar.matches(':hover') || sidebar.contains(document.activeElement);
    }

    function collapseAllSubnavs() {
      root.querySelectorAll('.tma-dash__nav-item--expand[aria-expanded="true"]').forEach(function (btn) {
        setExpanded(btn, false);
      });
    }

    function expandActiveSubnav() {
      var active = root.querySelector('.tma-dash__sidebar .tma-dash__nav-item--active');
      if (active) expandGroupFor(active);
    }

    function syncRailTitlesForSidebarState() {
      if (isMobileSidebar() || !sidebar) {
        applyRailTitles(false);
        return;
      }
      var collapsed = root.classList.contains('is-sidebar-collapsed');
      var railOpen = isHoverRailOpen();
      applyRailTitles(collapsed && !railOpen);
      queueNavFit();
    }

    /* ── sidebar rhythm: spread the menu to the window's height ──
       The menu is a fixed set of rows, so on a tall window it ended well above
       the profile block with a large dead gap under the last item. Measure
       what's actually left under the last section and hand it back to the row
       gaps: the rail breathes on a big monitor and tightens back to its
       resting rhythm on a short one (or in the desktop app, whose title bar
       eats height) rather than scrolling. Measured, not a vh formula, so role
       pruning, an expanded submenu and the shortcuts tab all re-fit. */
    var navEl = root.querySelector('.tma-dash__sidebar-nav');
    var navFitQueued = false;

    /* The measuring and the arithmetic live in portal-access.js, which runs
       undeferred in <head> and fits the rail once more the moment the sidebar
       has parsed, before the first paint. This is the same function on the
       same element, so the fit it settles on here is the one already on
       screen: the menu used to tighten from its resting rhythm by 2px a row
       when the bundle finally ran. Constants and the breakpoint are there. */
    function fitNavSpacing() {
      if (!navEl || !window.TMAPortalAccess || !window.TMAPortalAccess.fitNavSpacing) return;
      window.TMAPortalAccess.fitNavSpacing(navEl);
    }

    function queueNavFit() {
      if (navFitQueued) return;
      navFitQueued = true;
      requestAnimationFrame(function () {
        navFitQueued = false;
        fitNavSpacing();
      });
    }

    if (navEl) {
      // The nav box tracks the window's height, so one observer covers both a
      // browser resize and the desktop app's window being dragged taller.
      if (window.ResizeObserver) new ResizeObserver(queueNavFit).observe(navEl);
      // Rows come and go after paint: /me prunes them by role, submenus open,
      // the shortcuts tab renders. Never watch `style` here, that is what
      // fitNavSpacing writes, and it would observe its own output.
      if (window.MutationObserver) {
        new MutationObserver(queueNavFit).observe(navEl, {
          childList: true,
          subtree: true,
          attributes: true,
          attributeFilter: ['hidden', 'aria-expanded', 'class'],
        });
      }
      queueNavFit();
      // Inter landing changes every row's height.
      if (document.fonts && document.fonts.ready) document.fonts.ready.then(queueNavFit);
    }

    /* Hover rail: when the overlay closes, collapse Folders/People
       so an open submenu can't reappear as a floating white panel the next
       time the rail animates open (or peek out of the 72px icon column). */
    function onHoverRailClosed() {
      /*
       * The hover rail is a desktop idea, below SIDEBAR_BP the sidebar is a
       * full-width drawer with no rail to collapse into.
       *
       * This guard is what makes submenus tappable. isHoverRailOpen() reports
       * false on a mobile sidebar (there is no rail, so it cannot be open),
       * which read here as "the rail just closed" and collapsed every group.
       * Tapping a second group then moved focus off the first group's button,
       * firing focusout on the sidebar and running this, so the group the tap
       * had just opened was closed again a tick later. The first tap of a
       * session worked (nothing inside held focus yet), every one after it
       * looked completely dead.
       */
      if (isMobileSidebar()) return;
      if (root.classList.contains('tma-dash--sidebar-standard')) return;
      if (isHoverRailOpen()) return;
      collapseAllSubnavs();
      syncRailTitlesForSidebarState();
    }

    function onHoverRailOpened() {
      syncRailTitlesForSidebarState();
      if (!root.classList.contains('tma-dash--sidebar-standard') && isHoverRailOpen()) {
        expandActiveSubnav();
      }
    }

    if (sidebar && !sidebar._railTitleBound) {
      sidebar._railTitleBound = true;
      sidebar.addEventListener('mouseenter', onHoverRailOpened);
      sidebar.addEventListener('mouseleave', onHoverRailClosed);
      sidebar.addEventListener('focusin', onHoverRailOpened);
      sidebar.addEventListener('focusout', function () {
        setTimeout(onHoverRailClosed, 0);
      });
    }
    function closeSidebarHoverPin() {
      if (sidebar && sidebar.contains(document.activeElement) && document.activeElement.blur) {
        document.activeElement.blur();
      }
    }

    function toggleSidebar() {
      if (isMobileSidebar()) {
        if (root.classList.contains('tma-dash--email')) {
          var emailMount = root.querySelector('[data-email]');
          if (emailMount && emailMount._emailToggleMobileNav) {
            root.classList.remove('is-nav-open', 'is-rb-open');
            resetMobileSidebarSearch();
            emailMount._emailToggleMobileNav();
            return;
          }
        }
        toggleNavDrawer();
      } else if (sidebar && getSidebarStyle() === 'standard') {
        // Standard style: a plain click-to-collapse rail, content shifts
        // beside it, no hover/focus overlay involved.
        var collapsed = root.classList.toggle('is-sidebar-collapsed');
        store.set('tma.sidebarCollapsed', collapsed ? '1' : '0');
        // The icon-only rail has no room for the tabs, so it always shows the
        // main menu, leaving the shortcuts tab active would empty the rail.
        if (collapsed) {
          showList('main');
          collapseAllSubnavs();
        } else {
          expandActiveSubnav();
        }
        syncRailTitlesForSidebarState();
        syncSidebarToggleIcon();
      } else if (sidebar) {
        // Desktop hover style: the rail is always collapsed at rest and
        // expands as a hover overlay (see CSS). This button pins that same
        // expanded state open via focus, for mouse-click and keyboard users
        // who aren't hovering it, it never leaves the sidebar permanently
        // expanded, it just closes again on the next click, on blur, or on
        // Escape.
        if (sidebar.contains(document.activeElement)) {
          closeSidebarHoverPin();
        } else {
          sidebar.focus({ preventScroll: true });
        }
      }
    }

    var SIDEBAR_TOGGLE_ICON = 'images/icons/phosphor/Sidebar.svg';
    var MOBILE_MENU_ICON = 'images/icons/phosphor/List.svg';

    function syncSidebarToggleIcon() {
      var btn = root.querySelector('[data-action="toggle-sidebar"]');
      if (!btn) return;
      var img = btn.querySelector('img');
      if (!img) return;
      if (isMobileSidebar()) {
        img.src = MOBILE_MENU_ICON;
        btn.setAttribute(
          'aria-label',
          root.classList.contains('tma-dash--email') ? 'Open mail menu' : 'Open menu'
        );
        btn.hidden = root.classList.contains('tma-dash--email-mobile-reading');
      } else {
        img.src = SIDEBAR_TOGGLE_ICON;
        btn.setAttribute('aria-label', 'Toggle sidebar');
        // Hover sidebar style has no click toggle, only standard mode does.
        btn.hidden = !root.classList.contains('tma-dash--sidebar-standard');
      }
    }

    root._syncSidebarToggleIcon = syncSidebarToggleIcon;

    // Per-user sidebar style (Settings → Appearance → Sidebar Style):
    // "standard" is a click-to-collapse rail that shifts the page content;
    // "hover" (default, matches the pre-existing behaviour) rests collapsed
    // and expands as a hover/focus overlay that never shifts content. Mobile
    // ignores this entirely and always uses the drawer.
    function applySidebarStyle(style) {
      root.classList.toggle('tma-dash--sidebar-standard', style === 'standard');
      if (isMobileSidebar()) return;
      if (style === 'standard') {
        var collapsed = store.get('tma.sidebarCollapsed', '0') === '1';
        root.classList.toggle('is-sidebar-collapsed', collapsed);
        if (collapsed) showList('main');
      } else {
        root.classList.add('is-sidebar-collapsed');
      }
      syncRailTitlesForSidebarState();
      syncSidebarToggleIcon();
    }

    function setSidebarStyle(style) {
      var next = style === 'standard' ? 'standard' : 'hover';
      saveLookPref('tma.sidebarStyle', next);
      store.set('tma.sidebarStyle', next);
      applySidebarStyle(next);
    }

    root._setSidebarStyle = setSidebarStyle;

    /* ── mobile menu rows + bottom tab bar ─────── */
    function upgradeTabButtons() {
      var hrefs = {
        dashboard: '/',
        home: '/',
        messages: '/social/messages',
        alerts: '#notifications',
        email: '/email',
        profile: '/account',
      };
      Array.prototype.slice.call(root.querySelectorAll('.tma-dash__tab-btn')).forEach(function (btn) {
        var tab = btn.getAttribute('data-tab');
        if (tab === 'home') {
          tab = 'dashboard';
          btn.setAttribute('data-tab', 'dashboard');
        }
        if (tab === 'dashboard') {
          btn.setAttribute('aria-label', 'Dashboard');
          var icon = btn.querySelector('img');
          if (icon) {
            icon.src = 'images/icons/phosphor/House.svg';
            icon.alt = '';
          }
        }
        if (btn.tagName === 'A') {
          if (tab && hrefs[tab]) btn.setAttribute('href', hrefs[tab]);
          return;
        }
        var link = document.createElement('a');
        link.className = btn.className;
        link.setAttribute('data-tab', tab);
        link.setAttribute('aria-label', btn.getAttribute('aria-label') || '');
        link.href = (tab && hrefs[tab]) || '#';
        link.innerHTML = btn.innerHTML;
        btn.replaceWith(link);
      });
    }

    upgradeTabButtons();
    syncSidebarToggleIcon();
    var tabBtns = Array.prototype.slice.call(root.querySelectorAll('.tma-dash__tab-btn'));

    function formatTabBadgeCount(count) {
      if (!count || count <= 0) return '';
      // Sidebar / tab-bar badges stay compact, full totals belong on the
      // dashboard Email shortcut tile, not here.
      if (count > 99) return '99+';
      return String(count);
    }

    var cachedEmailUnread = null;
    var cachedMailboxEmail = null;
    var cachedCipUnread = 0;
    var cipUnreadAt = 0;
    var cipUnreadGen = 0;

    function getEmailBadgeCount() {
      if (cachedEmailUnread !== null) return cachedEmailUnread;
      if (!window.TMAEmail || !window.TMAEmail.getInboxUnreadCount) return 0;
      var emailMount = root.querySelector('[data-email]');
      var emailState = emailMount && emailMount._emailState;
      return window.TMAEmail.getInboxUnreadCount(emailState);
    }

    function getMailboxEmail() {
      if (cachedMailboxEmail) return cachedMailboxEmail;
      var emailMount = root.querySelector('[data-email]');
      var emailState = emailMount && emailMount._emailState;
      return (emailState && emailState.account && emailState.account.email) || '';
    }

    document.addEventListener('tma-email-count', function (e) {
      if (!e || !e.detail || e.detail.count == null) return;
      cachedEmailUnread = Math.max(0, parseInt(e.detail.count, 10) || 0);
      if (e.detail.email) cachedMailboxEmail = String(e.detail.email);
      if (typeof syncNavBadges === 'function') syncNavBadges();
      syncDocumentTitleBadge();
    });

    function getMessagesBadgeCount() {
      if (!window.TMAMessages || !window.TMAMessages.getInboxUnreadCount) return 0;
      var messagesMount = root.querySelector('[data-messages]');
      var messagesState = messagesMount && messagesMount._messagesState;
      // Unread messages *and* missed calls. The two are separate counts inside
      // Messages. Chats and Calls each carry their own badge, but the nav
      // item is one door onto both, so its number is the sum. A call nobody
      // answered is waiting for you as much as an unread message is.
      var count = window.TMAMessages.getInboxUnreadCount(messagesState);
      if (window.TMAMessages.getMissedCallCount) {
        count += window.TMAMessages.getMissedCallCount();
      }
      return count;
    }

    function getCalendarBadgeCount() {
      if (!window.TMACalendar || !window.TMACalendar.getTodayEventCount) return 0;
      return window.TMACalendar.getTodayEventCount();
    }

    function getSocialBadgeCount() {
      if (!window.TMAFeed || !window.TMAFeed.getUnreadCount) return 0;
      return window.TMAFeed.getUnreadCount();
    }

    function ensureNavCount(el) {
      var badge = el.querySelector('.tma-dash__nav-count');
      if (badge) return badge;
      badge = document.createElement('span');
      badge.className = 'tma-dash__nav-count';
      badge.setAttribute('aria-hidden', 'true');
      // The badge always sits on the icon's corner. It can't be a child of
      // the icon itself, the icon is a masked span, and a mask clips its
      // whole subtree, badge included, so give the icon an unmasked
      // wrapper the first time this item gets a count.
      var icon = el.querySelector('.tma-dash__nav-icon');
      var host = el;
      if (icon) {
        var wrap = icon.parentElement;
        if (!wrap || !wrap.classList.contains('tma-dash__nav-icon-wrap')) {
          wrap = document.createElement('span');
          wrap.className = 'tma-dash__nav-icon-wrap';
          icon.parentNode.insertBefore(wrap, icon);
          wrap.appendChild(icon);
        }
        host = wrap;
      }
      host.appendChild(badge);
      return badge;
    }

    function setNavCount(el, count) {
      if (!el) return;
      var badge = ensureNavCount(el);
      var text = formatTabBadgeCount(count);
      if (!text) {
        badge.hidden = true;
        badge.textContent = '';
        setLabelTitle(el, false);
        return;
      }
      badge.hidden = false;
      badge.textContent = text;
      setLabelTitle(el, true);
    }

    /*
     * A submenu label gives way to its count.
     *
     * The badge is what the row is for once there is one, so the label takes
     * the ellipsis — "Feedback and Com… 21" rather than a number cut in half by
     * the sidebar's edge. Its own text becomes a tooltip so nothing is lost.
     * Set on the span, not the row: applyRailTitles owns the row's title and
     * clears it whenever labels are visible.
     */
    function setLabelTitle(el, on) {
      if (!el.classList.contains('tma-dash__nav-item--nested')) return;
      var label = el.querySelector(':scope > span:not(.tma-dash__nav-count)');
      if (!label) return;
      if (on) label.setAttribute('title', (label.textContent || '').trim());
      else label.removeAttribute('title');
    }

    /*
     * Workflows: one number when the group is shut, each screen's own when it
     * is open.
     *
     * Requests waiting on you and comment threads with something in them you
     * have not read are both work addressed to this reader; a request they
     * sent is not, so it is not counted. The comment half is unread rather
     * than unresolved, so reading it clears it — see Files\CommentReads. Collapsed, the parent carries the sum, because that is the only
     * row on screen and a group that hides a number is a group nobody opens.
     * Expanded, the children say which screen the work is on and the parent
     * drops its badge rather than repeating a total the reader can now see
     * broken down.
     *
     * Deliberately only this group. File Library and People count nothing, so
     * giving their toggles the same treatment would be inventing numbers.
     */
    var workflowCounts = { waiting: 0, unread: 0, updates: 0 };

    function workflowsExpanded() {
      var toggle = root.querySelector('.tma-dash__nav-item[data-expand="workflows"]');
      return !!toggle && toggle.getAttribute('aria-expanded') === 'true';
    }

    function syncWorkflowBadges() {
      var open = workflowsExpanded();
      var total = workflowCounts.waiting + workflowCounts.unread + workflowCounts.updates;

      setNavCount(root.querySelector('.tma-dash__nav-item[data-expand="workflows"]'), open ? 0 : total);
      setNavCount(root.querySelector('.tma-dash__nav-item[data-nav="workflows-automated"]'), open ? workflowCounts.waiting : 0);
      setNavCount(root.querySelector('.tma-dash__nav-item[data-nav="workflows-feedback"]'), open ? workflowCounts.unread : 0);
      setNavCount(root.querySelector('.tma-dash__nav-item[data-nav="workflows-updates"]'), open ? workflowCounts.updates : 0);

      // The mobile menu has no submenu, so each door carries its own figure.
      setNavCount(root.querySelector('.tma-dash__mrow[data-nav="workflows-automated"]'), workflowCounts.waiting + workflowCounts.unread);
      setNavCount(root.querySelector('.tma-dash__mrow[data-nav="workflows-updates"]'), workflowCounts.updates);
    }

    function syncWorkflowCounts() {
      // Only for accounts that have the section at all — portal-access.js
      // removes it otherwise, and asking would be a guaranteed 403 an hour.
      if (!root.querySelector('.tma-dash__nav-item[data-expand="workflows"], .tma-dash__mrow[data-nav="workflows-automated"]')) {
        return;
      }

      fetch('/portal/files/workflows/counts', {
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (j) {
          var c = (j && j.counts) || {};
          workflowCounts = {
            waiting: c.waiting || 0,
            unread: c.unread || 0,
            updates: c.updates || 0,
          };
          syncWorkflowBadges();
        })
        .catch(function () {});
    }

    root._syncWorkflowCounts = syncWorkflowCounts;
    root._syncWorkflowBadges = syncWorkflowBadges;

    // Reading a file's comments marks them read on the server, so the badge
    // has to be re-asked rather than left claiming what was just read.
    document.addEventListener('tma-comments-read', function () {
      syncWorkflowCounts();
      syncCipUnread(true);
    });

    /*
     * CIP Applications: how many filings still have something unread.
     *
     * The same mark as the dot on an applicant's face. Asked when the shell
     * opens, when this tab reads a comment or a file message, and when
     * another tab is told the caseload moved.
     */
    function syncCipUnread(force) {
      if (!root.querySelector('.tma-dash__nav-item[data-nav="clients"], .tma-dash__mrow[data-nav="clients"]')) {
        return;
      }

      var now = Date.now();
      if (!force && now - cipUnreadAt < 20000) return;
      cipUnreadAt = now;
      var gen = ++cipUnreadGen;

      fetch('/portal/cip/applications/unread', {
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (j) {
          if (gen !== cipUnreadGen) return;
          if (!j || j.count == null) return;
          cachedCipUnread = Math.max(0, parseInt(j.count, 10) || 0);
          syncTabBarBadges();
        })
        .catch(function () {});
    }

    document.addEventListener('tma-cip-unread', function () { syncCipUnread(true); });

    if (window.TMALive) {
      window.TMALive.register(window.TMALive.RESOURCES.CIP, function () {
        syncCipUnread(true);
      });
    }

    // The Workflows page re-reads these on every load and after every answer,
    // so its figures are fresher than the one taken at boot.
    document.addEventListener('tma-workflow-counts', function (e) {
      var c = (e && e.detail) || {};
      workflowCounts = {
        waiting: c.waiting || 0,
        unread: c.unread || 0,
        updates: c.updates || 0,
      };
      syncWorkflowBadges();
    });

    function syncNavBadges() {
      syncWorkflowBadges();
      setNavCount(root.querySelector('.tma-dash__nav-item[data-nav="email"]'), getEmailBadgeCount());
      setNavCount(root.querySelector('.tma-dash__nav-item[data-nav="so-messages"]'), getMessagesBadgeCount());
      setNavCount(root.querySelector('.tma-dash__nav-item[data-nav="calendar"]'), getCalendarBadgeCount());
      setNavCount(root.querySelector('.tma-dash__nav-item[data-expand="social"]'), getSocialBadgeCount());
      setNavCount(root.querySelector('.tma-dash__mrow[data-nav="email"]'), getEmailBadgeCount());
      setNavCount(root.querySelector('.tma-dash__mrow[data-nav="so-messages"]'), getMessagesBadgeCount());
      setNavCount(root.querySelector('.tma-dash__mrow[data-nav="calendar"]'), getCalendarBadgeCount());
      setNavCount(root.querySelector('.tma-dash__mrow[data-nav="so-feed"]'), getSocialBadgeCount());
      // The group's icon and the Applications row both carry the count; CSS
      // shows the icon's only while the rows are out of sight (group closed,
      // or the rail down to icons), so hovering the rail needs no repaint.
      setNavCount(root.querySelector('.tma-dash__nav-item[data-expand="cip"]'), cachedCipUnread);
      setNavCount(root.querySelector('.tma-dash__nav-item[data-nav="clients"]'), cachedCipUnread);
      setNavCount(root.querySelector('.tma-dash__mrow[data-nav="clients"]'), cachedCipUnread);
      syncRailTitlesForSidebarState();
    }

    root._syncNavBadges = syncNavBadges;

    function syncPendingUsersBadge() {
      fetch('/admin/users/pending-count', {
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
      })
        .then(function (r) { return r.ok ? r.json() : { count: 0 }; })
        .then(function (j) {
          var n = (j && j.count) || 0;
          setNavCount(root.querySelector('.tma-dash__nav-item[data-nav="users"]'), n);
          setNavCount(root.querySelector('.tma-dash__mrow[data-nav="users"]'), n);
        })
        .catch(function () {});
    }
    root._syncPendingUsersBadge = syncPendingUsersBadge;
    syncPendingUsersBadge();
    syncWorkflowCounts();
    syncCipUnread(true);

    // Exact inbox unread for the Email nav badge, same source as home shortcuts.
    // Without this the badge stays at 0 until the mailbox view opens. Skipped
    // for an account without a mailbox: portal-access.js has already removed
    // the row this counts for, and /portal/mail answers 403.
    if (mayMount('mail.use')) fetch('/portal/mail', {
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (j) {
        var n = (j && j.connected && j.folders && j.folders.inbox)
          ? (j.folders.inbox.unread || 0)
          : 0;
        cachedEmailUnread = n;
        if (j && j.account && j.account.email) {
          cachedMailboxEmail = String(j.account.email);
        }
        syncNavBadges();
        try {
          document.dispatchEvent(new CustomEvent('tma-email-count', {
            detail: { count: n, email: cachedMailboxEmail || '' },
          }));
        } catch (e) { /* ignore */ }
        syncDocumentTitleBadge();
      })
      .catch(function () {});

    function ensureTabBadge(btn, kind) {
      var host = btn.querySelector('.tma-dash__tab-btn-icon') || btn;
      var badge = host.querySelector('.tma-dash__tab-badge');
      if (!badge) {
        badge = document.createElement('span');
        badge.className = 'tma-dash__tab-badge tma-dash__tab-badge--' + kind;
        badge.setAttribute('aria-hidden', 'true');
        badge.hidden = true;
        host.appendChild(badge);
      }
      return badge;
    }

    function setTabBadge(btn, count, kind, labelBase) {
      if (!btn) return;
      var badge = ensureTabBadge(btn, kind);
      var text = formatTabBadgeCount(count);
      if (!text) {
        badge.hidden = true;
        badge.textContent = '';
        btn.setAttribute('aria-label', labelBase);
        return;
      }
      badge.hidden = false;
      badge.textContent = text;
      btn.setAttribute('aria-label', labelBase + ' (' + text + ')');
    }

    function ensureIconBtnBadge(btn, kind) {
      var badge = btn.querySelector('.tma-dash__icon-btn-badge');
      if (!badge) {
        badge = document.createElement('span');
        badge.className = 'tma-dash__icon-btn-badge tma-dash__icon-btn-badge--' + kind;
        badge.setAttribute('aria-hidden', 'true');
        badge.hidden = true;
        btn.appendChild(badge);
      }
      return badge;
    }

    function setIconBtnBadge(btn, count, kind, labelBase) {
      if (!btn) return;
      var badge = ensureIconBtnBadge(btn, kind);
      var text = formatTabBadgeCount(count);
      if (!text) {
        badge.hidden = true;
        badge.textContent = '';
        btn.setAttribute('aria-label', labelBase);
        return;
      }
      badge.hidden = false;
      badge.textContent = text;
      btn.setAttribute('aria-label', labelBase + ' (' + text + ')');
    }

    function getNotificationBadgeCount() {
      if (root._activityPopups && root._activityPopups.getNotificationCount) {
        return root._activityPopups.getNotificationCount();
      }
      if (window.TMAActivityPopups && window.TMAActivityPopups.getNotificationCount) {
        return window.TMAActivityPopups.getNotificationCount();
      }
      return 0;
    }

    function getActivityBadgeCount() {
      if (root._activityPopups && root._activityPopups.getActivityCount) {
        return root._activityPopups.getActivityCount();
      }
      if (window.TMAActivityPopups && window.TMAActivityPopups.getActivityCount) {
        return window.TMAActivityPopups.getActivityCount();
      }
      return 0;
    }

    function syncDocumentTitleBadge() {
      // Email uses a mailbox-specific title: "Inbox 12 - you@firm.com".
      // Elsewhere keep the exact notification count prefix (never "99+").
      if (root.classList.contains('tma-dash--email')) {
        var emailMount = root.querySelector('[data-email]');
        var emailState = emailMount && emailMount._emailState;
        var emailTitle = (window.TMAEmail && typeof window.TMAEmail.getPageTitle === 'function')
          ? window.TMAEmail.getPageTitle(emailState)
          : null;
        if (!emailTitle) {
          var unread = getEmailBadgeCount();
          var addr = getMailboxEmail();
          emailTitle = 'Inbox ' + String(unread || 0);
          if (addr) emailTitle += ' - ' + addr;
        }
        root._titleBase = emailTitle;
        document.title = emailTitle;
        if (pageTitleEl) pageTitleEl.textContent = emailTitle;
        return;
      }

      // The firm's own page title (Settings → Edit Company Branding) is the
      // name of the portal, so it stands in wherever the shell has no view
      // heading of its own, a named view still wins, which is the point of
      // having one.
      var siteName = (window.TMABranding && window.TMABranding.get()
        && window.TMABranding.get().pageTitle) || 'TMA Portal';

      var pageName = (pageTitleEl && pageTitleEl.textContent.trim())
        || document.title.replace(/^\(\d+\)\s+/, '').trim()
        || siteName;
      // Don't let a previous Email title leak onto other pages.
      if (/^Inbox\s+\d+/.test(pageName)) pageName = siteName;
      root._titleBase = pageName;
      var count = getNotificationBadgeCount();
      document.title = count > 0 ? '(' + String(count) + ') ' + pageName : pageName;
    }

    function syncHeaderIconBadges() {
      setIconBtnBadge(
        root.querySelector('[data-action="toggle-notifications-popup"]'),
        getNotificationBadgeCount(),
        'alerts',
        'Notifications'
      );
      setIconBtnBadge(
        root.querySelector('[data-action="toggle-activities-popup"]'),
        getActivityBadgeCount(),
        'activities',
        'Activities'
      );
      syncDocumentTitleBadge();
    }

    function syncTabBarBadges() {
      syncNavBadges();
      syncHeaderIconBadges();
      if (!isMobileSidebar()) return;
      var emailBtn = root.querySelector('.tma-dash__tab-btn[data-tab="email"]');
      var messagesBtn = root.querySelector('.tma-dash__tab-btn[data-tab="messages"]');
      setTabBadge(emailBtn, getEmailBadgeCount(), 'email', 'Email');
      setTabBadge(messagesBtn, getMessagesBadgeCount(), 'messages', 'Messages');
      // The CIP tab only exists for accounts whose sidebar kept the CIP
      // entry — portal-access.js prunes [data-nav="clients"] for the rest.
      var cipTab = root.querySelector('.tma-dash__tab-btn[data-tab="cip"]');
      if (cipTab) {
        var showCip = !!root.querySelector('.tma-dash__nav-item[data-nav="clients"]');
        cipTab.hidden = !showCip;
        setTabBadge(cipTab, showCip ? cachedCipUnread : 0, 'cip', 'CIP Applications');
      }
      if (tabIndicator) {
        if (!isMobileSidebar()) {
          tabIndicator.hide();
        } else if (!tabIndicator.isAnimating()) {
          var activeBtn = tabBtns.filter(function (b) {
            return b.classList.contains('tma-dash__tab-btn--active');
          })[0];
          if (activeBtn) {
            tabIndicator.moveTo(activeBtn.getAttribute('data-tab') || '', true);
          }
        }
      }
    }

    root._syncTabBarBadges = syncTabBarBadges;

    var tabbarRow = root.querySelector('.tma-dash__tabbar-row');
    var tabIndicator =
      window.TMATabbarIndicator && tabbarRow
        ? window.TMATabbarIndicator.create(tabbarRow, tabBtns)
        : null;
    var tabIndicatorPrimed = false;

    if (tabIndicator && isMobileSidebar()) {
      var bootActive = tabBtns.filter(function (b) {
        return b.classList.contains('tma-dash__tab-btn--active');
      })[0];
      if (bootActive) {
        tabIndicator.moveTo(bootActive.getAttribute('data-tab') || '', true);
        tabIndicatorPrimed = true;
      }
    }

    function getActiveTabName() {
      var active = tabBtns.filter(function (b) {
        return b.classList.contains('tma-dash__tab-btn--active');
      })[0];
      return active ? active.getAttribute('data-tab') : '';
    }

    function setTab(name) {
      tabBtns.forEach(function (b) {
        b.classList.toggle('tma-dash__tab-btn--active', !!name && b.getAttribute('data-tab') === name);
      });
      if (!tabIndicator) return;
      if (!isMobileSidebar()) {
        tabIndicator.hide();
        return;
      }
      if (!name) {
        tabIndicator.moveTo('', true);
        return;
      }
      if (!tabIndicatorPrimed && window.TMATabbarIndicator) {
        var handoff = window.TMATabbarIndicator.consumeHandoff(name);
        if (handoff) {
          tabIndicator.moveFromTo(handoff.from, name, false);
          tabIndicatorPrimed = true;
          return;
        }
      }
      tabIndicator.moveTo(name, !tabIndicatorPrimed);
      tabIndicatorPrimed = true;
    }

    function getActiveViewName() {
      var active = getViewElements().filter(function (v) { return !v.hidden; })[0];
      return active ? active.getAttribute('data-view') : 'dashboard';
    }

    function syncTabFromView(viewName) {
      if (!isMobileSidebar()) return;
      if (root._activityPopups && root._activityPopups.isOpen && root._activityPopups.isOpen()) return;
      if (viewName === 'email') setTab('email');
      else if (viewName === 'messages') setTab('messages');
      else if (viewName === 'clients') setTab('cip');
      else if (viewName === 'account' || viewName === 'admin' || viewName === 'settings') setTab('profile');
      else if (viewName === 'dashboard') setTab('dashboard');
      else setTab('');
    }

    function handleTabAction(tab, btn, e) {
      if (e) e.preventDefault();
      if (tab === 'home') tab = 'dashboard';

      var fromTab = getActiveTabName();
      if (
        fromTab &&
        fromTab !== tab &&
        window.TMATabbarIndicator &&
        isMobileSidebar()
      ) {
        window.TMATabbarIndicator.storeHandoff(fromTab, tab);
      }

      if (tab === 'dashboard') {
        if (root._activityPopups && root._activityPopups.isOpen && root._activityPopups.isOpen()) {
          root._activityPopups.close();
        }
        closeMobileMenu();
        setTab('dashboard');
        activate('dash-dashboard', {
          view: 'dashboard',
          title: 'Dashboard',
          crumb: 'Dashboard',
          keepDrawer: true,
        });
        return;
      }

      closeMobileMenu();

      if (tab === 'messages') {
        setTab('messages');
        if (root._activityPopups && root._activityPopups.isOpen && root._activityPopups.isOpen()) {
          root._activityPopups.close();
        }
        activate('so-messages', {
          view: 'messages',
          title: 'Messages',
          crumb: 'Messages',
          keepDrawer: true,
        });
        return;
      }

      if (tab === 'cip') {
        setTab('cip');
        activate('clients', {
          view: 'clients',
          title: 'CIP Applications',
          crumb: 'CIP Applications',
          keepDrawer: true,
        });
        return;
      }

      if (tab === 'email') {
        setTab('email');
        activate('email', { view: 'email', title: 'Email', crumb: 'Email', keepDrawer: true });
        return;
      }

      if (tab === 'profile') {
        // The avatar tab is the door to the user's own profile in Settings.
        setTab('profile');
        activate('account-settings', {
          view: 'admin',
          title: 'Settings',
          crumb: 'Settings',
          adminPage: 'profile',
          keepDrawer: true,
        });
      }
    }

    if (tabbarRow) {
      tabbarRow.addEventListener(
        'click',
        function (e) {
          var btn = e.target.closest('.tma-dash__tab-btn');
          if (!btn || !tabbarRow.contains(btn)) return;
          e.preventDefault();
          handleTabAction(btn.getAttribute('data-tab'), btn, e);
        },
        true
      );
    }
    function toggleRightbar() {
      if (isMobileRightbar()) {
        var open = root.classList.contains('is-rb-open');
        closeDrawers();
        if (!open) root.classList.add('is-rb-open');
      } else {
        var collapsed = root.classList.toggle('is-rightbar-collapsed');
        store.set('tma.rightbarCollapsed', collapsed ? '1' : '0');
      }
    }

    function bindSidebarResize() {
      if (!sidebar || !root.querySelector('.tma-dash__rightbar')) return;

      var rightbar = root.querySelector('.tma-dash__rightbar');
      var SIDEBAR_DEFAULT = 225;
      var SIDEBAR_MIN = 225;
      var SIDEBAR_MAX = 420;
      var RIGHTBAR_DEFAULT = 280;
      var RIGHTBAR_MIN = 220;
      var RIGHTBAR_MAX = 480;

      function parseWidth(value, fallback) {
        var n = parseInt(String(value || '').trim(), 10);
        return isNaN(n) ? fallback : n;
      }

      function currentSidebarWidth() {
        return parseWidth(getComputedStyle(root).getPropertyValue('--dash-sidebar-w'), SIDEBAR_DEFAULT);
      }

      function currentRightbarWidth() {
        return parseWidth(getComputedStyle(root).getPropertyValue('--dash-rightbar-w'), RIGHTBAR_DEFAULT);
      }

      function setSidebarWidth(px) {
        var width = Math.max(SIDEBAR_MIN, Math.min(SIDEBAR_MAX, Math.round(px)));
        root.style.setProperty('--dash-sidebar-w', width + 'px');
        store.set('tma.sidebarWidth', String(width));
      }

      function setRightbarWidth(px) {
        var width = Math.max(RIGHTBAR_MIN, Math.min(RIGHTBAR_MAX, Math.round(px)));
        root.style.setProperty('--dash-rightbar-w', width + 'px');
        store.set('tma.rightbarWidth', String(width));
      }

      function createHandle(side) {
        var handle = document.createElement('div');
        handle.className = 'tma-dash__resize-handle tma-dash__resize-handle--' + side;
        handle.setAttribute('data-resize-handle', side);
        handle.setAttribute('role', 'separator');
        handle.setAttribute('aria-orientation', 'vertical');
        handle.setAttribute('aria-label', side === 'sidebar' ? 'Resize sidebar' : 'Resize right panel');
        handle.setAttribute('tabindex', '0');
        return handle;
      }

      if (!sidebar.querySelector('[data-resize-handle="sidebar"]')) {
        sidebar.appendChild(createHandle('sidebar'));
      }
      if (!rightbar.querySelector('[data-resize-handle="rightbar"]')) {
        rightbar.insertBefore(createHandle('rightbar'), rightbar.firstChild);
      }

      var savedSidebar = store.get('tma.sidebarWidth', '');
      var savedRightbar = store.get('tma.rightbarWidth', '');
      if (savedSidebar) setSidebarWidth(parseWidth(savedSidebar, SIDEBAR_DEFAULT));
      if (savedRightbar) setRightbarWidth(parseWidth(savedRightbar, RIGHTBAR_DEFAULT));

      var drag = null;

      function canResize() {
        return window.innerWidth > SIDEBAR_BP;
      }

      function startDrag(e, side) {
        if (!canResize()) return;
        if (side === 'sidebar' && root.classList.contains('is-sidebar-collapsed')) return;
        if (side === 'rightbar' && root.classList.contains('is-rightbar-collapsed')) return;
        if (typeof e.button === 'number' && e.button !== 0) return;

        drag = {
          side: side,
          startX: e.clientX,
          startWidth: side === 'sidebar' ? currentSidebarWidth() : currentRightbarWidth(),
          handle: e.currentTarget,
        };
        drag.handle.classList.add('is-dragging');
        if (drag.handle.setPointerCapture) drag.handle.setPointerCapture(e.pointerId);
        root.classList.add('is-resizing');
        e.preventDefault();
      }

      function moveDrag(e) {
        if (!drag) return;
        var delta = e.clientX - drag.startX;
        if (drag.side === 'sidebar') setSidebarWidth(drag.startWidth + delta);
        else setRightbarWidth(drag.startWidth - delta);
      }

      function endDrag(e) {
        if (!drag) return;
        drag.handle.classList.remove('is-dragging');
        if (drag.handle.releasePointerCapture) {
          try { drag.handle.releasePointerCapture(e.pointerId); } catch (err) {}
        }
        drag = null;
        root.classList.remove('is-resizing');
      }

      root.querySelectorAll('[data-resize-handle]').forEach(function (handle) {
        if (handle.dataset.resizeBound) return;
        handle.dataset.resizeBound = '1';
        var side = handle.getAttribute('data-resize-handle');
        handle.addEventListener('pointerdown', function (e) { startDrag(e, side); });
        handle.addEventListener('keydown', function (e) {
          if (!canResize()) return;
          if (side === 'sidebar' && root.classList.contains('is-sidebar-collapsed')) return;
          if (side === 'rightbar' && root.classList.contains('is-rightbar-collapsed')) return;
          var step = e.shiftKey ? 20 : 8;
          if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') {
            e.preventDefault();
            var mult = side === 'sidebar'
              ? (e.key === 'ArrowRight' ? 1 : -1)
              : (e.key === 'ArrowLeft' ? 1 : -1);
            if (side === 'sidebar') setSidebarWidth(currentSidebarWidth() + mult * step);
            else setRightbarWidth(currentRightbarWidth() + mult * step);
          }
        });
      });

      if (!root.dataset.resizeBound) {
        root.dataset.resizeBound = '1';
        window.addEventListener('pointermove', moveDrag);
        window.addEventListener('pointerup', endDrag);
        window.addEventListener('pointercancel', endDrag);
      }
    }

    bindSidebarResize();

    if (window.TMAHeadDropdown) window.TMAHeadDropdown.mount();

    /* ── Today dropdown (shared head-dropdown pattern) ── */
    var todayMenu = root.querySelector('[data-today-menu]');
    var todayLabel = root.querySelector('[data-today-label]');
    function closeToday() {
      if (window.TMAHeadDropdown) window.TMAHeadDropdown.closeAll();
      else if (todayMenu) todayMenu.hidden = true;
    }
    if (todayWrap && todayMenu) {
      todayWrap.addEventListener('head-dropdown:select', function (event) {
        var item = event.detail && event.detail.item;
        if (!item) return;
        var val = item.getAttribute('data-today') || item.textContent.trim();
        if (todayLabel) todayLabel.textContent = val;
        todayMenu.querySelectorAll('[data-today]').forEach(function (m) {
          m.classList.remove('tma-dash__menu-item--active');
        });
        item.classList.add('tma-dash__menu-item--active');
        store.set('tma.today', val);
        // The KPI row measures whatever this says; portal-home reads the
        // stored label, so the store must be written before it is told.
        if (window.TMAPortalHome && window.TMAPortalHome.setMetricsPeriod) {
          window.TMAPortalHome.setMetricsPeriod();
        }
        if (window.TMAOverview && window.TMAOverview.reloadMetrics) {
          window.TMAOverview.reloadMetrics();
        }
      });
    }

    /* ── search / command palette (Figma SearchPopup 33257:43316) ── */
    var searchIndexBuilder = window.TMAPortalSearchIndex;
    var searchIndex = searchIndexBuilder && typeof searchIndexBuilder.buildStaticIndex === 'function'
      ? searchIndexBuilder.buildStaticIndex(root)
      : leaves.map(function (l) {
          var title = l.getAttribute('data-title') || '';
          var crumb = l.getAttribute('data-crumb') || '';
          var navId = l.getAttribute('data-nav') || '';
          return {
            type: 'page',
            label: title,
            title: title,
            navId: navId,
            href: '#' + navId,
            keywords: [title, crumb, navId].filter(Boolean),
          };
        });

    function fetchSearchLatestClients() {
      if (searchIndexBuilder && typeof searchIndexBuilder.fetchLatestClients === 'function') {
        return searchIndexBuilder.fetchLatestClients(5);
      }
      return Promise.resolve([]);
    }

    function fetchSearchLatestFiles() {
      if (searchIndexBuilder && typeof searchIndexBuilder.fetchLatestFiles === 'function') {
        return searchIndexBuilder.fetchLatestFiles(5);
      }
      return Promise.resolve([]);
    }

    function fetchSearchLiveResults(query) {
      if (searchIndexBuilder && typeof searchIndexBuilder.fetchLiveResults === 'function') {
        return searchIndexBuilder.fetchLiveResults(query);
      }
      return Promise.resolve([]);
    }

    function navigateSearchResult(item, navOpts) {
      navOpts = navOpts || {};
      if (item.clientId || (item.href && (String(item.href).indexOf('/clients') === 0
        || String(item.href).indexOf(CIP_APPLICATIONS_PATH) === 0))) {
        var clientUrl = item.href || (CIP_APPLICATIONS_PATH + '/' + encodeURIComponent(item.clientId));
        if (root._portalNavigate) root._portalNavigate(clientUrl);
        else window.location.assign((window.__TMA_SITE_ROOT || '') + clientUrl);
        return;
      }
      if (item.settingsNav) {
        activate('settings', {
          view: 'settings',
          title: item.label || item.title || 'Settings',
          crumb: 'Settings / ' + (item.label || item.title || 'Settings'),
          settingsNav: item.settingsNav,
          keepDrawer: navOpts.keepDrawer,
        });
        return;
      }
      if (item.adminPage === 'reporting' || item.navId === 'reporting') {
        activate('reporting', {
          view: 'reporting',
          title: 'Reporting',
          crumb: 'Reporting',
          keepDrawer: navOpts.keepDrawer,
        });
        return;
      }
      if (item.adminPage) {
        activate('account-settings', {
          view: 'admin',
          title: item.label || item.title || 'Settings',
          crumb: item.subtitle || ('Settings / ' + (item.label || item.title || 'Settings')),
          adminPage: item.adminPage,
          keepDrawer: navOpts.keepDrawer,
        });
        return;
      }
      if (item.folderId || item.fileId) {
        activate(item.navId || 'folders-all', {
          view: 'folders',
          title: item.label || item.title || 'Files',
          crumb: item.subtitle ? ('File Library / ' + item.subtitle) : 'File Library / All Files',
          folderId: item.folderId || null,
          fileId: item.fileId || null,
          keepDrawer: navOpts.keepDrawer,
        });
        return;
      }
      if (item.signatureId) {
        activate('signatures', {
          view: 'signatures',
          title: 'Signature Requests',
          crumb: 'Signatures',
          signatureId: item.signatureId,
          keepDrawer: navOpts.keepDrawer,
        });
        return;
      }
      if (item.emailMessageId) {
        activate('email', {
          view: 'email',
          title: 'Email',
          crumb: 'Email',
          emailMessageId: item.emailMessageId,
          keepDrawer: navOpts.keepDrawer,
        });
        return;
      }
      if (item.conversationId) {
        activate('so-messages', {
          view: 'messages',
          title: 'Messages',
          crumb: 'Messages',
          conversationId: item.conversationId,
          keepDrawer: navOpts.keepDrawer,
        });
        return;
      }
      if (item.userId) {
        activate(item.navId || 'users', {
          view: item.view || 'users',
          title: item.label || item.title || 'Users',
          crumb: item.subtitle || 'Users',
          userId: item.userId,
          keepDrawer: navOpts.keepDrawer,
        });
        return;
      }
      if (item.navId) {
        activate(item.navId, Object.assign({
          view: item.view || undefined,
          title: item.label || item.title || undefined,
          crumb: item.subtitle || undefined,
        }, navOpts));
      } else if (item.href && String(item.href).charAt(0) === '#') {
        activate(String(item.href).slice(1), navOpts);
      } else if (item.href && String(item.href).charAt(0) === '/') {
        if (root._portalNavigate) root._portalNavigate(item.href);
        else window.location.assign((window.__TMA_SITE_ROOT || '') + item.href);
      }
    }

    var searchPalette = window.TMAGlobalSearch && window.TMAGlobalSearch.mountDashboardSearch
      ? window.TMAGlobalSearch.mountDashboardSearch(root, {
          index: searchIndex,
          fetchContacts: fetchSearchLatestClients,
          fetchFiles: fetchSearchLatestFiles,
          fetchLiveResults: fetchSearchLiveResults,
          onNavigate: function (item) {
            navigateSearchResult(item, { keepDrawer: true });
          },
          onClose: function () {
            if (sidebar && sidebar.classList.contains('tma-dash__sidebar--mobile-search')) {
              resetMobileSidebarSearch();
            }
          },
        })
      : null;

    wireMobileSidebarSearch(searchIndex, {
      fetchContacts: fetchSearchLatestClients,
      fetchFiles: fetchSearchLatestFiles,
      fetchLiveResults: fetchSearchLiveResults,
      onNavigate: function (item) {
        navigateSearchResult(item, {});
      },
    });

    function openSearch() {
      if (root.classList.contains('tma-dash--email')) {
        var emailView = root.querySelector('.tma-dash__view[data-view="email"]');
        var emailInput = emailView && !emailView.hidden ? root.querySelector('[data-email-search]') : null;
        if (emailInput) {
          emailInput.focus();
          emailInput.select();
          return;
        }
      }
      if (window.TMAUsers && window.TMAUsers.focusSearch(root)) return;
      if (searchPalette) searchPalette.open();
    }
    function closeSearch() {
      if (searchPalette) searchPalette.close();
    }
    root.addEventListener('click', function (e) {
      var btn = e.target.closest('[data-action]');
      if (!btn || !root.contains(btn)) return;
      var action = btn.getAttribute('data-action');
      if (action === 'toggle-theme') return;
      if (action === 'toggle-sidebar') {
        e.preventDefault();
        toggleSidebar();
      } else if (action === 'toggle-rightbar') {
        e.preventDefault();
        toggleRightbar();
      } else if (action === 'open-search') {
        e.preventDefault();
        openSearch();
      } else if (action === 'show-recently') {
        e.preventDefault();
        showList('recently');
        if (isMobileSidebar()) { closeDrawers(); root.classList.add('is-nav-open'); }
      }
    });
    root.addEventListener('click', function (e) {
      var mrow = e.target.closest('[data-mrow]');
      if (!mrow || !root.contains(mrow)) return;
      e.preventDefault();
      activate(mrow.getAttribute('data-nav'), {
        view: mrow.getAttribute('data-view') || undefined,
        title: mrow.getAttribute('data-title') || undefined,
        crumb: mrow.getAttribute('data-crumb') || undefined,
      });
    });
    root.addEventListener('click', function (e) {
      var profileBtn = e.target.closest('[data-sidebar-profile-action]');
      if (!profileBtn || !sidebar || !sidebar.contains(profileBtn)) return;
      e.preventDefault();
      var profileAction = profileBtn.getAttribute('data-sidebar-profile-action');
      if (profileAction === 'settings') {
        closeMobileMenu();
        activate('settings', { view: 'settings', title: 'Settings', crumb: 'Settings' });
      } else if (profileAction === 'logout') {
        // Hand off to the shell's shared sign-out, which POSTs to Fortify with
        // the CSRF token. Navigating to a URL left the session signed in.
        var out = document.querySelector('[data-action="sign-out"]');
        if (out) out.click();
        else window.location.href = '/auth/login';
      }
    });
    if (themeBtn) themeBtn.addEventListener('click', function () {
      setThemeMode(root.getAttribute('data-theme') === 'dark' ? 'light' : 'dark');
    });

    /* ── scrim + global keys ───────────────────── */
    if (scrim) scrim.addEventListener('click', closeDrawers);
    document.addEventListener('keydown', function (e) {
      if (e.key === '/' && (!searchPalette || !searchPalette.isOpen())) {
        var active = document.activeElement;
        var tag = (active && active.tagName) || '';
        // contenteditable counts as typing too: the Messages composer is one,
        // and without this a "/" in a URL opened search instead of being typed.
        var editing = /input|textarea|select/i.test(tag) || !!(active && active.isContentEditable);
        if (!editing) {
          e.preventDefault();
          openSearch();
        }
      } else if (e.key === 'Escape') {
        closeSearch(); closeToday(); closeDrawers(); closeMobileMenu(); closeSidebarHoverPin();
      }
    });
    window.addEventListener('resize', function () {
      if (window.innerWidth > RIGHTBAR_BP) closeDrawers();
      if (window.innerWidth > SIDEBAR_BP) closeMobileMenu();
      // Mobile uses the drawer instead of the rail; keep the rail's class in
      // sync (per the user's sidebar style) as the viewport crosses the
      // breakpoint.
      if (isMobileSidebar()) {
        root.classList.remove('is-sidebar-collapsed');
      } else {
        applySidebarStyle(getSidebarStyle());
      }
      syncSidebarToggleIcon();
      syncMobileHeaderScroll();
      syncTabBarBadges();
    });

    /* Task avatars: only show profile tooltips for real names (data-user-name
       or a meaningful alt). Never invent names from stock avatar filenames. */
    function wireTaskAvatarTooltips() {
      var avatars = Array.prototype.slice.call(root.querySelectorAll('.tma-dash__tasks .tma-dash__avatar'));
      var tipIndex = 0;
      avatars.forEach(function (avatar) {
        if (avatar.classList.contains('tma-dash__avatar--more') || avatar.tagName !== 'IMG') return;

        var name = avatar.getAttribute('data-user-name')
          || avatar.getAttribute('data-name')
          || '';
        var alt = avatar.getAttribute('alt') || '';
        if (!name && alt && !/^avatar/i.test(alt) && alt !== '') name = alt;
        if (!name) return;

        var src = avatar.getAttribute('src');
        var tipId = 'task-avatar-tip-' + tipIndex++;
        avatar.setAttribute('alt', name);

        var trigger = document.createElement('span');
        trigger.className = 'tma-tooltip-trigger tma-dash__avatar-trigger';
        trigger.setAttribute('data-tooltip-trigger', '');
        trigger.setAttribute('data-tooltip-type', 'avatar');
        trigger.setAttribute('data-tooltip-position', 'top');
        trigger.setAttribute('data-tooltip-initial-delay', '1500');
        trigger.setAttribute('data-tooltip-rehover-delay', '500');
        trigger.setAttribute('data-tooltip-rehover-window', '30000');
        trigger.setAttribute('aria-describedby', tipId);

        avatar.parentNode.replaceChild(trigger, avatar);
        trigger.appendChild(avatar);

        var tip = document.createElement('div');
        tip.id = tipId;
        tip.className = 'tma-tooltip tma-tooltip--profile tma-tooltip--top tma-tooltip-trigger__tip';
        tip.setAttribute('role', 'tooltip');
        tip.setAttribute('aria-hidden', 'true');
        tip.style.cssText = '--tooltip-font-size:12px;--tooltip-line-height:16px;--tooltip-padding-x:8px;--tooltip-padding-y:4px;--tooltip-radius:12px;';
        tip.innerHTML = '<div class="tma-tooltip__surface"><div class="tma-tooltip__content tma-tooltip__content--profile">' +
          '<img class="tma-tooltip__profile-avatar" src="' + src + '" alt="" width="24" height="24">' +
          '<span class="tma-tooltip__profile-name">' + name + '</span></div></div>' +
          '<span class="tma-tooltip__arrow" aria-hidden="true"></span>';
        trigger.appendChild(tip);
      });
    }

    /* ── card metric tooltips (TMA tooltip component) ── */
    function wireCardMetricTooltips() {
      var deltas = Array.prototype.slice.call(root.querySelectorAll('.tma-dash__card-delta'));
      deltas.forEach(function (delta, i) {
        var text = delta.textContent.replace(/\s+/g, ' ').trim();
        var match = text.match(/([+-]?\d+(?:\.\d+)?%)/);
        var pct = match ? match[1] : text;
        var isDown = pct.charAt(0) === '-';
        var absPct = pct.replace(/^\+|-/, '');
        var lines = isDown
          ? ['Compared with yesterday,', 'it is down ' + absPct]
          : ['Compared with yesterday,', 'it is up ' + absPct];

        var tipId = 'card-metric-tip-' + i;
        var trigger = document.createElement('span');
        trigger.className = 'tma-tooltip-trigger';
        trigger.setAttribute('data-tooltip-trigger', '');
        trigger.setAttribute('data-tooltip-type', 'metric');
        trigger.setAttribute('data-tooltip-position', 'top');
        trigger.setAttribute('data-tooltip-initial-delay', '1500');
        trigger.setAttribute('data-tooltip-rehover-delay', '500');
        trigger.setAttribute('data-tooltip-rehover-window', '30000');
        trigger.setAttribute('aria-describedby', tipId);

        delta.parentNode.replaceChild(trigger, delta);
        trigger.appendChild(delta);

        var tip = document.createElement('div');
        tip.id = tipId;
        tip.className = 'tma-tooltip tma-tooltip--multiline tma-tooltip--top tma-tooltip-trigger__tip';
        tip.setAttribute('role', 'tooltip');
        tip.setAttribute('aria-hidden', 'true');
        tip.style.cssText = '--tooltip-font-size:12px;--tooltip-line-height:16px;--tooltip-padding-x:8px;--tooltip-padding-y:4px;--tooltip-radius:12px;--tooltip-max-width:240px;';
        tip.innerHTML = '<div class="tma-tooltip__surface"><div class="tma-tooltip__content tma-tooltip__content--multiline">' +
          lines.map(function (line) { return '<p class="tma-tooltip__line">' + line + '</p>'; }).join('') +
          '</div></div><span class="tma-tooltip__arrow" aria-hidden="true"></span>';
        trigger.appendChild(tip);
      });
    }

    /* ── chart hover tooltips (TMA tooltip component) ── */
    function wireBarTooltips(selector, values) {
      var bars = Array.prototype.slice.call(root.querySelectorAll(selector));
      bars.forEach(function (bar, i) {
        var value = values[i % values.length];
        bar.setAttribute('data-tooltip-trigger', '');
        bar.setAttribute('data-tooltip-type', 'chart');
        bar.setAttribute('data-tooltip-position', 'top');
        bar.setAttribute('data-tooltip-initial-delay', '0');
        bar.setAttribute('data-tooltip-rehover-delay', '0');
        var tip = document.createElement('div');
        tip.className = 'tma-tooltip tma-tooltip--compact tma-tooltip--top';
        tip.setAttribute('role', 'tooltip');
        tip.setAttribute('aria-hidden', 'true');
        tip.innerHTML = '<div class="tma-tooltip__surface"><div class="tma-tooltip__content tma-tooltip__content--inline">' +
          '<span class="tma-tooltip__text">' + value + '</span></div></div>' +
          '<span class="tma-tooltip__arrow" aria-hidden="true"></span>';
        bar.appendChild(tip);
      });
    }
    var OVERVIEW_VALUES = ['18,200', '24,100', '15,400', '27,300', '9,800', '21,600', '18,200', '26,598', '15,400', '27,300', '9,800', '21,600'];
    wireCardMetricTooltips();
    wireTaskAvatarTooltips();
    wireBarTooltips('.tma-dash__panel--overview .tma-dash__vbar', OVERVIEW_VALUES);
    if (window.PortalTooltip) window.PortalTooltip.init();

    if (window.TMAActivityPopups) {
      window.TMAActivityPopups.mount(root);
      if (root._activityPopups) {
        root._activityPopups.onClose = function () { syncTabFromView(getActiveViewName()); };
      }
      syncTabBarBadges();
    }

    // Fill the right sidebar's three sections with live data (section 1, section 5).
    if (window.TMARightSidebar) window.TMARightSidebar.mount(root);

    /*
     * The feature views boot with the shell, not when they are opened: the
     * mailbox, Messages and the Feed are each expected to carry a badge and to
     * be ready the moment somebody clicks them, which means asking the server
     * before anyone has asked for the view.
     *
     * So each one has to be gated. The view markup is static HTML shared by
     * every account, and an account without the capability used to boot a
     * mailbox it may not read: /portal/mail answers 403 "You do not have
     * access to this.", and email.js reports a failed bootstrap as a toast.
     * That is how a service-provider contact got a permission error on the
     * Dashboard, on every refresh, for a page they never opened. Their nav
     * rows are gone too (portal-access.js), so there is nothing to be ready
     * for either. Messages carries no capability: it is how clients talk to
     * the firm.
     */
    var usersRoot = root.querySelector('[data-users]');
    if (usersRoot && window.TMAUsers && mayMount('users.view')) {
      window.TMAUsers.mount(usersRoot);
    }

    var emailRoot = root.querySelector('[data-email]');
    if (emailRoot && window.TMAEmail && mayMount('mail.use')) {
      window.TMAEmail.mount(emailRoot);
      syncTabBarBadges();
    }

    var messagesRoot = root.querySelector('[data-messages]');
    if (messagesRoot && window.TMAMessages) {
      window.TMAMessages.mount(messagesRoot);
      syncTabBarBadges();
    }

    var feedRoot = root.querySelector('[data-feed]');
    if (feedRoot && window.TMAFeed && mayMount('feed.view')) {
      window.TMAFeed.mount(feedRoot);
      syncTabBarBadges();
    }

    // can() answers this one for CIP reach too, so a service-provider contact
    // keeps the Applications table without holding staff's clients.view.
    var clientsRoot = root.querySelector('[data-clients]');
    if (clientsRoot && window.TMAClients && mayMount('clients.view')) {
      window.TMAClients.mount(clientsRoot);
    }

    var calendarRoot = root.querySelector('[data-calendar]');
    if (calendarRoot && window.TMACalendar) {
      window.TMACalendar.mount(calendarRoot);
      syncTabBarBadges();
    }

    var pricingRoot = root.querySelector('[data-pricing]');
    if (pricingRoot && window.TMAPricing) {
      window.TMAPricing.mount(pricingRoot);
    }

    if (viewToggleWrap && window.TMATableViewToggle) {
      window.TMATableViewToggle.init(viewToggleWrap);
    }

    /* ── Add Data view ─────────────────────────── */
    var addDataRoot = root.querySelector('[data-dashboard-add-data]');
    if (addDataRoot && window.TMADashboardAddData) {
      window.TMADashboardAddData.mount(addDataRoot);
    }

    /* ── Dashboard metrics + project overview ──── */
    var metricsRoot = root.querySelector('[data-dashboard-metrics]');
    if (metricsRoot && window.TMADashboardMetrics) {
      window.TMADashboardMetrics.mount(metricsRoot);
    }
    var overviewRoot = root.querySelector('[data-overview]');
    if (overviewRoot && window.TMAOverview) {
      window.TMAOverview.mount(overviewRoot);
    }

    var accountRoot = root.querySelector('[data-account]');
    if (accountRoot && window.TMAAccount) {
      window.TMAAccount.mount(accountRoot);
    }

    var settingsRoot = root.querySelector('[data-settings]');
    if (settingsRoot && window.TMASettings) {
      window.TMASettings.mount(settingsRoot);
    }

    /* ── restore persisted state ───────────────── */
    applyUserPreferences();
    // applyUserPreferences() → applySidebarStyle() already set the collapsed
    // rail correctly for the user's chosen desktop sidebar style. The HTML
    // ships with the collapsed class already on <div class="tma-dash"> to
    // avoid a flash of the expanded layout before this runs; this is just a
    // safety net for mobile, which never uses the collapsed-rail concept.
    if (isMobileSidebar()) {
      root.classList.remove('is-sidebar-collapsed');
    }
    if (window.innerWidth > RIGHTBAR_BP && store.get('tma.rightbarCollapsed', '0') === '1') root.classList.add('is-rightbar-collapsed');
    if (store.get('tma.sidebarList', 'main') === 'shortcuts') {
      showList('shortcuts');
    }
    /* The picker's resting state. Nothing stored means the default the shell
       ships in its own markup — kept in step with portal-home's
       METRICS_DEFAULT, or the head would name one window while the cards
       counted another. Marking the row active matters either way: without it
       the open menu showed no tick at all until the reader picked something. */
    var savedToday = store.get('tma.today', '') || (todayLabel && todayLabel.textContent.trim()) || 'This month';
    if (todayLabel) {
      todayLabel.textContent = savedToday;
      var match = todayMenu && todayMenu.querySelector('[data-today="' + savedToday + '"]');
      if (match) match.classList.add('tma-dash__menu-item--active');
    }
    var savedNav = store.get('tma.activeNav', 'dash-dashboard');
    if (savedNav === 'dash-default' || savedNav === 'fav-default' || savedNav === 'dash-overview' || savedNav === 'fav-overview') savedNav = 'dash-dashboard';
    if (savedNav === 'contacts') savedNav = 'clients';
    if (savedNav === 'dash-clients') savedNav = 'clients';
    if (savedNav === 'dash-users') savedNav = 'users';
    var hiddenAccountNav = { 'ac-billing': 1, 'ac-statements': 1, 'ac-referrals': 1, 'ac-api-keys': 1 };
    if (hiddenAccountNav[savedNav]) savedNav = 'ac-overview';
    if (!leaves.some(function (l) { return l.getAttribute('data-nav') === savedNav; })) savedNav = 'dash-dashboard';
    var bootRoute = routeFromPath(window.location.pathname);
    var bootSettingsPage = null;
    try { bootSettingsPage = new URLSearchParams(window.location.search).get('settings-page'); } catch (e) {}
    if (window.TMAPortalSignatures && window.TMAPortalSignatures.clearLock) {
      window.TMAPortalSignatures.clearLock();
    } else {
      root.classList.remove('tma-dash--signatures-wizard');
      document.documentElement.classList.remove('tma-dash--signatures-wizard');
    }
    if (bootSettingsPage === 'reporting') {
      activate('reporting', {
        view: 'reporting',
        title: 'Reporting',
        crumb: 'Reporting',
        keepDrawer: true,
      });
    } else if (bootSettingsPage) {
      activate('account-settings', {
        view: 'admin',
        adminPage: bootSettingsPage,
        title: 'Account settings',
        crumb: 'Account settings',
        keepDrawer: true,
        skipUrl: true,
      });
    } else if (bootRoute) {
      activate(bootRoute.navId, {
        view: bootRoute.view,
        title: bootRoute.title,
        crumb: bootRoute.crumb,
        emailFolder: bootRoute.emailFolder,
        composePopout: bootRoute.composePopout,
        openChangeEmail: bootRoute.openChangeEmail,
        settingsNav: bootRoute.settingsNav,
        paymentAdded: bootRoute.paymentAdded,
        clientsScreen: bootRoute.clientsScreen,
        contactId: bootRoute.contactId,
        keepDrawer: true,
        skipUrl: true,
      });
      history.replaceState(
        {
          navId: bootRoute.navId,
          view: bootRoute.view,
          title: bootRoute.title,
          crumb: bootRoute.crumb,
          clientsScreen: bootRoute.clientsScreen,
          contactId: bootRoute.contactId,
        },
        '',
        /*
         * Keep the query string. This normalises the *path* on arrival, and
         * dropping everything after the `?` while doing so threw away the
         * deep link the reader had just followed, the File Library's open
         * folder and file, and anything else that records where it is in the
         * URL. Page-to-page navigation still drops it, which is right: leaving
         * the library should not carry `folder=` to the next screen.
         */
        (function () {
          var bootPath = pathForRoute(bootRoute.navId, bootRoute.view, bootRoute);
          var bootSearch = window.location.search || '';
          if (bootRoute.view === 'clients') {
            /*
             * A CIP address this shell does not model but the hub does: an
             * application edit, a company page, a new filing in a lane.
             * pathForRoute knows only list, detail, edit and add, so it
             * collapsed /applications/{id}/edit to the list path, and the
             * hub's own re-sync after the directory loaded then read the
             * list back off the address. Keep the path the reader opened.
             */
            try {
              var currentPath = normalizePath(window.location.pathname);
              var hubRoute = window.TMAClients && window.TMAClients.routeFromPath
                ? window.TMAClients.routeFromPath(currentPath)
                : null;
              if (hubRoute && !hubRoute.legacyRedirect) bootPath = currentPath;
            } catch (e) { /* fall back to the normalised path */ }
            try {
              var sp = new URLSearchParams(bootSearch);
              // Client info is the old hub contact. An application URL should
              // name the application, not that tab.
              if (sp.get('tab') === 'info') {
                sp.delete('tab');
                bootSearch = sp.toString() ? '?' + sp.toString() : '';
              }
            } catch (e) { /* keep the query as typed */ }
          }
          return bootPath + bootSearch;
        })()
      );
    } else {
      activate(savedNav, { keepDrawer: true, skipUrl: true });
    }
    prefixRootAnchors();
    root._activate = activate;
    root._refreshCurrentView = refreshCurrentView;
    root._updatePageMeta = function (meta) {
      meta = meta || {};
      if (meta.title) setPageTitle(meta.title);
      if (meta.crumb != null) renderBreadcrumb(meta.crumb);
    };
  }

  window.TMADashboard = {
    mount: mount,
    navigate: function (opts) {
      var dash = document.querySelector('.tma-dash');
      if (dash && dash._activate) dash._activate(opts.navId || 'dash-dashboard', opts);
    },
    /* Reload whatever is on screen. Resolves when the data is back, so a
       caller can hold a spinner up for exactly as long as it takes. */
    refresh: function () {
      var dash = document.querySelector('.tma-dash');
      if (dash && dash._refreshCurrentView) return Promise.resolve(dash._refreshCurrentView());
      return Promise.resolve();
    },
    updatePageMeta: function (meta) {
      var dash = document.querySelector('.tma-dash');
      if (dash && dash._updatePageMeta) dash._updatePageMeta(meta);
    },
    getPrefs: function () {
      var dash = document.querySelector('.tma-dash');
      if (dash && dash._getUserPreferences) return dash._getUserPreferences();
      return { themeMode: getThemeMode(), fontScale: getFontScale(), accentColor: getAccentColor(), sidebarStyle: getSidebarStyle(), layoutStyle: getLayoutStyle(), backgroundWash: getBackgroundWash() };
    },
    setBackgroundWash: function (value, save) {
      var dash = document.querySelector('.tma-dash');
      if (dash && dash._setBackgroundWash) dash._setBackgroundWash(value, save);
    },
    setFirmBackgroundWash: function (value) {
      var dash = document.querySelector('.tma-dash');
      if (dash && dash._setFirmBackgroundWash) dash._setFirmBackgroundWash(value);
    },
    setLayoutStyle: function (style) {
      var dash = document.querySelector('.tma-dash');
      if (dash && dash._setLayoutStyle) dash._setLayoutStyle(style);
    },
    setThemeMode: function (mode) {
      var dash = document.querySelector('.tma-dash');
      if (dash && dash._setThemeMode) dash._setThemeMode(mode);
    },
    setFontScale: function (scale) {
      var dash = document.querySelector('.tma-dash');
      if (dash && dash._setFontScale) dash._setFontScale(scale);
    },
    setSidebarStyle: function (style) {
      var dash = document.querySelector('.tma-dash');
      if (dash && dash._setSidebarStyle) dash._setSidebarStyle(style);
    },
    setAccentColor: function (colorId) {
      var dash = document.querySelector('.tma-dash');
      if (dash && dash._setAccentColor) dash._setAccentColor(colorId);
    },
  };

  document.addEventListener('DOMContentLoaded', function () {
    var go = function () { mount(document.querySelector('.tma-dash')); };
    /*
     * The apps open whole, the way they were left: the first screen is drawn
     * once what it kept is up from the disk (TMAStore.ready), so it paints
     * its data in its first frame instead of a skeleton that its data then
     * replaces. Never held for long: a slow disk gets the old behaviour.
     */
    var store = window.TMAStore;
    if (!store || !store.persistent || typeof store.ready !== 'function') {
      go();
      return;
    }
    var done = false;
    var once = function () {
      if (done) return;
      done = true;
      go();
    };
    store.ready().then(once, once);
    setTimeout(once, 300);
  });
})();
