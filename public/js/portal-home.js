/*
 * TMA - Portal Dashboard (home) view
 * Greeting, KPI cards (reuses tma-dash__card recipe), Recent Files,
 * and Shortcuts.
 * Registers view: 'dashboard' in TMAPortalViews.
 */
(function () {
  'use strict';

  var UI = null;
  var D = null;

  function ui() { return UI || (UI = window.TMAPortalUI); }
  function data() { return D || (D = window.TMAPortalData); }

  function fileIconSrc(f) {
    if (window.TMAFileIcons) {
      return window.TMAFileIcons.fileIconFromFilename(f.name) ||
        window.TMAFileIcons.fileIconFromFilename('x.' + (f.type || '')) ||
        window.TMAFileIcons.fileIconSrc('DefaultIcon');
    }
    return 'images/icons/phosphor/File.svg';
  }

  /*
   * The Shortcuts board: what each tile is called, what it opens, and who is
   * offered it.
   *
   * What is deliberately *not* here is the glyph and the colour. Each tile
   * draws its icon as a masked span so it can be tinted — a phosphor <img> is
   * fill="currentColor" art, which through an <img> resolves to flat black and
   * cannot be recoloured — and the mask has to be named in a stylesheet rather
   * than inline, because that is the only form scripts/inline_icon_masks.py
   * can reach. Twelve inline masks would be twelve requests the dashboard has
   * to wait on; inlined, they cost none.
   *
   * So each tile's art and ink live together in one block per `id` in
   * portal.css (.tma-portal-shortcut--<id>). A shortcut added here without one
   * there still works and still opens: it falls back to a plain document
   * glyph in the default ink, which is visibly wrong rather than invisible.
   */
  var SHORTCUTS = [
    { id: 'email', label: 'Email', count: 'email', cap: 'mail.use', nav: { navId: 'email', view: 'email', title: 'Email', crumb: 'Email' } },
    { id: 'messages', label: 'Messages', count: 'messages', nav: { navId: 'so-messages', view: 'messages', title: 'Messages', crumb: 'Messages' } },
    { id: 'feed', label: 'Feed', count: 'feed', cap: 'feed.view', nav: { navId: 'so-feed', view: 'feed', title: 'Feed', crumb: 'Social / Feed' } },
    { id: 'calendar', label: 'Calendar', count: 'calendar', nav: { navId: 'calendar', view: 'calendar', title: 'Calendar', crumb: 'Calendar' } },
    { id: 'users', label: 'Users', count: 'users', cap: 'users.view', nav: { navId: 'users', view: 'users', title: 'Users', crumb: 'Users' } },
    { id: 'share-files', label: 'Share Files', cap: 'files.viewOrg' },
    { id: 'request-files', label: 'Request Files', cap: 'files.viewOrg' },
    { id: 'new-user-folders', label: 'Create New User', cap: 'users.manage' },
    { id: 'shared-folders', label: 'Shared Folders', cap: 'files.viewOrg', nav: { navId: 'folders-shared', view: 'folders', title: 'Shared Folders', crumb: 'File Library / Shared Folders' } },
    { id: 'favorites', label: 'Favorites', nav: { navId: 'folders-favorites', view: 'folders', title: 'Favorites', crumb: 'File Library / Favorites' } },
    { id: 'feedback-approval', label: 'Feedback And Comments', cap: 'workflows.view', nav: { navId: 'workflows-feedback', view: 'workflows', title: 'Feedback And Comments', crumb: 'Workflows / Feedback And Comments' } },
    { id: 'send-signature', label: 'Send for Signature', cap: 'signatures.create', nav: { navId: 'signatures', view: 'signatures', title: 'Signature Requests', crumb: 'Signatures' } },
  ];

  /*
   * A capability this account holds, decided from the boot list the shell
   * serves in the document rather than from /me, so a panel the server would
   * refuse is never painted and then emptied.
   */
  function canReach(capability) {
    var access = window.TMAPortalAccess;
    return !capability || (!!access && access.can(capability));
  }

  function visibleShortcuts() {
    return SHORTCUTS.filter(function (sc) { return canReach(sc.cap); });
  }

  function navigate(nav) {
    if (window.TMADashboard && window.TMADashboard.navigate) {
      window.TMADashboard.navigate(nav);
    }
  }

  /* Where each KPI card leads: the page whose numbers it summarises. The
     hover arrow promises a destination, so every key here must name one. */
  var KPI_CIP_NAV = { navId: 'clients', view: 'clients', title: 'CIP Applications', crumb: 'CIP Applications' };
  var KPI_MESSAGES_NAV = { navId: 'so-messages', view: 'messages', title: 'Messages', crumb: 'Messages' };
  var KPI_NAVS = {
    clientResponse: KPI_MESSAGES_NAV,
    cipNew: KPI_CIP_NAV,
    cipUpdatesRequired: KPI_CIP_NAV,
    awaitingSignature: { navId: 'signatures', view: 'signatures', title: 'Signature Requests', crumb: 'Signatures' },
    cipActive: KPI_CIP_NAV,
    unreadMessages: KPI_MESSAGES_NAV,
    openComments: KPI_CIP_NAV,
  };

  function kpiCard(tone, label, iconName, card, key) {
    var deltaUp = !!card.deltaUp;
    var nav = key && KPI_NAVS[key];
    return '<article class="tma-dash__card tma-dash__card--' + tone + (nav ? ' tma-dash__card--link' : '') + '"' +
      (nav ? ' data-kpi-nav="' + key + '" role="link" tabindex="0"' : '') +
      (card.hint ? ' title="' + ui().esc(card.hint) + '"' : '') + '>' +
      '<div class="tma-dash__card-head"><span class="tma-dash__card-label">' + ui().esc(label) + '</span>' +
      '<img class="tma-dash__card-ico tma-dash__card-ico--metric" src="images/icons/phosphor/' + iconName + '.svg" alt="">' +
      (nav ? '<img class="tma-dash__card-ico tma-dash__card-ico--goto" src="images/icons/phosphor/ArrowUpRight.svg" alt="">' : '') +
      '</div>' +
      '<div class="tma-dash__card-row"><div class="tma-dash__card-value">' + ui().esc(card.value) + '</div>' +
      '<div class="tma-dash__card-delta"><span class="tma-dash__card-delta-text">' + ui().esc(card.delta) + '</span>' +
      '<img src="images/icons/tma/' + (deltaUp ? 'ArrowRise' : 'ArrowFall') + '.svg" alt="' + (deltaUp ? 'up' : 'down') + '"></div></div></article>';
  }

  function kpiSkeletonCard(tone) {
    return '<article class="tma-dash__card tma-dash__card--' + tone + '" aria-hidden="true">' +
      '<div class="tma-dash__card-head"><span class="tma-skeleton tma-skeleton--text" style="width:55%"></span></div>' +
      '<div class="tma-dash__card-row"><span class="tma-skeleton tma-dash__card-value--skeleton"></span>' +
      '<span class="tma-skeleton tma-dash__card-delta--skeleton"></span></div></article>';
  }

  // Cards the server couldn't measure. Shown when the metrics request fails —
  // an em-dash is honest about the gap; a number would not be.
  var KPI_UNAVAILABLE = { value: '-', delta: 'Unavailable', deltaUp: false, hint: 'Could not load this metric.' };

  /*
   * Whether this reader gets a KPI row at all, decided from the boot flags
   * the shell serves rather than waited for: staff (the same capability the
   * shell's own placeholder row is gated on) and service-provider contacts.
   * A row of four shimmering cards that then vanishes is a layout shift
   * with nothing behind it.
   */
  function kpiRowExpected() {
    return canReach('overview.view') || window.TMABootProviderContact === true;
  }

  /*
   * The banner at the top of the Dashboard: up to four photographs an
   * administrator chose in Settings → Dashboard Banner, fading one into the
   * next, with the greeting on it. Decorative, so hidden from screen readers.
   * Kept warm like the other home data, so a return visit paints it at once.
   */
  var heroImages = null;
  var heroInflight = null;

  function loadHeroImages(el) {
    if (heroInflight) return;
    var before = JSON.stringify(heroImages);
    // The reader's own background photos, or the firm's when they have none.
    heroInflight = fetch('/me/backgrounds', {
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (j) {
        if (j && j.wash != null && window.TMADashboard && window.TMADashboard.setFirmBackgroundWash) {
          window.TMADashboard.setFirmBackgroundWash(j.wash);
        }
        if (j && Array.isArray(j.active)) {
          heroImages = j.active.map(function (image) { return image.url; });
          keepWarm('hero', heroImages);
        } else if (heroImages === null) {
          heroImages = [];
        }
      })
      .catch(function () { if (heroImages === null) heroImages = []; })
      .then(function () {
        heroInflight = null;
        // The backdrop sits behind every page in the floating layout, so it is
        // painted whether or not the Dashboard is the page on screen.
        paintBackdrop();
        if (JSON.stringify(heroImages) !== before && el && el.isConnected) scheduleRender(el);
      });
  }

  /*
   * The photos themselves live outside this view: one layer in the app grid
   * behind the header and the page (see .tma-dash-backdrop). Rewritten only
   * when the list changes, so the fade is not restarted by every render.
   */
  function paintBackdrop() {
    var dash = document.querySelector('.tma-dash');
    if (!dash) return;
    var images = heroImages || [];
    var layer = dash.querySelector(':scope > .tma-dash-backdrop');
    if (!layer) {
      layer = document.createElement('div');
      layer.className = 'tma-dash-backdrop';
      layer.setAttribute('aria-hidden', 'true');
      dash.appendChild(layer);
    }
    var key = images.join('|');
    if (layer._key === key) return;
    layer._key = key;
    layer.setAttribute('data-hero-count', String(images.length));
    layer.innerHTML = images.map(function (src, i) {
      return '<img class="tma-portal-hero__slide' + (i === 0 ? ' is-active' : '') + '" src="' + ui().esc(src) + '" alt=""' +
        (i === 0 ? ' fetchpriority="high"' : ' loading="lazy"') + '>';
    }).join('');
    cycleBackdrop(layer);
  }

  /*
   * One photo at a time, each for BACKDROP_HOLD_MS, cross-fading to the next
   * (the fade itself is CSS). Any number of photos, up to the ten allowed.
   * Paused while the tab is hidden, and still for anyone who asks the system
   * for less motion.
   */
  var BACKDROP_HOLD_MS = 7000;

  function cycleBackdrop(layer) {
    if (layer._cycle) clearInterval(layer._cycle);
    layer._cycle = null;
    var slides = layer.querySelectorAll('.tma-portal-hero__slide');
    if (slides.length < 2) return;
    if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    var at = 0;
    layer._cycle = setInterval(function () {
      if (document.hidden) return;
      slides[at].classList.remove('is-active');
      at = (at + 1) % slides.length;
      slides[at].classList.add('is-active');
    }, BACKDROP_HOLD_MS);
  }

  // The greeting sits on the banner, over a white fade that keeps it legible.
  function renderHeroBanner(helloHtml) {
    var images = heroImages || [];
    if (!images.length) return helloHtml;
    // Marks the page as having a backdrop; the photos are painted by paintBackdrop.
    return '<div class="tma-portal-hero" data-key="home-hero">' + helloHtml + '</div>';
  }

  function renderKpis() {
    if (!homeMetricsLoaded) {
      if (!kpiRowExpected()) return '';
      return '<div class="tma-dash__cards" aria-busy="true">' +
        kpiSkeletonCard('blue') + kpiSkeletonCard('purple') + kpiSkeletonCard('blue') + kpiSkeletonCard('purple') +
        '</div>';
    }
    // The KPI row is staff for the firm, or a CIP-and-inbox row for a
    // service-provider contact. Other client accounts get no row rather
    // than four meaningless cards.
    if (homeMetrics && homeMetrics.staff === false && !homeMetrics.provider) return '';

    var c = (homeMetrics && homeMetrics.cards) || {};
    function card(key) { return c[key] || KPI_UNAVAILABLE; }

    if (homeMetrics && homeMetrics.provider) {
      return '<div class="tma-dash__cards">' +
        kpiCard('blue', 'Active CIP Applications', 'FilePlus', card('cipActive'), 'cipActive') +
        kpiCard('purple', 'CIP Updates Required', 'WarningCircle', card('cipUpdatesRequired'), 'cipUpdatesRequired') +
        kpiCard('blue', 'Unread Messages', 'ChatsCircle', card('unreadMessages'), 'unreadMessages') +
        kpiCard('purple', 'Open Comments', 'ChatText', card('openComments'), 'openComments') +
        '</div>';
    }

    return '<div class="tma-dash__cards">' +
      kpiCard('blue', 'Avg. Response to Clients', 'ClockCountdown', card('clientResponse'), 'clientResponse') +
      kpiCard('purple', 'New CIP Applications', 'FilePlus', card('cipNew'), 'cipNew') +
      kpiCard('blue', 'CIP Updates Required', 'WarningCircle', card('cipUpdatesRequired'), 'cipUpdatesRequired') +
      kpiCard('purple', 'Awaiting Signature', 'Signature', card('awaitingSignature'), 'awaitingSignature') +
      '</div>';
  }

  /*
   * Recent Files, Favorites and the KPI row are server-owned and cached here for
   * the life of the page, not re-fetched per mount.
   *
   * These flags are deliberately module-level rather than per-mount. Returning
   * to the Dashboard re-runs mount(), and if "have we loaded?" lived on the
   * element, every visit would start from nothing: skeletons, a fetch, then a
   * rebuild. Kept here, a revisit paints the data it already has and revalidates
   * quietly behind it.
   *
   * The *Inflight promises collapse overlapping refreshes into one request.
   */
  var homeFilesLoaded = false;
  var homeFilesInflight = null;
  var homeFilesAt = 0;

  /*
   * Whether each tile's state came from the SERVER, as opposed to a failed
   * fetch marking the tile "loaded" with nothing so the skeleton comes down.
   * Hydration keys on this, never on the loaded flags: a dead network races
   * the store read and loses the board otherwise, the loader fails fast,
   * stamps loaded-empty, and a guard on "loaded" then throws the snapshot
   * away in favour of an empty tile.
   */
  var homeReal = { files: false, metrics: false, staff: false, email: false, chats: false, cip: false, work: false };

  /*
   * ── One request, one render, one pack ─────────────────────────────
   *
   * The board is answered by /portal/dashboard/home. HOME_PARTS is what a
   * boot asks for; `files` (Recent Files and Favorites) travels as a request
   * of its own because on a real library it costs as much as the other
   * seven tiles together, and the tile that paints the page's largest text
   * should not queue behind them. PortalShell starts both from <head>, with
   * the URL beside each, and loadHomeBoard takes the promise when the URL
   * is the one it would have built. The strings must match byte for byte,
   * see HomeBoard::bootUrl.
   *
   * Every arrival used to render and re-pack the board on its own, three
   * times in two hundred milliseconds, with the road tile hopping between
   * columns each time. Renders now queue into one animation frame, and
   * inside the boot window the board keeps the geometry it was first packed
   * with until the board has landed (or the window closes), whichever
   * comes first.
   */
  var HOME_PARTS = ['metrics', 'staff', 'work', 'cip', 'mail', 'chats', 'pending'];
  var FILES_PARTS = ['files'];
  var BOOT_WINDOW_MS = 1500;
  /* The strip under the grid sits a viewport and a half down the page. It
     loads when the reader gets near it, or this long after the first mount,
     rather than racing the tiles above it for the same PHP workers. */
  var LIBRARY_DEFER_MS = 3000;

  /*
   * Skeleton heights. The packed card is measured (see measureTile): a list
   * ends on a whole row, and a card that is not a list is as tall as what it
   * draws. These numbers are only the box the skeleton holds while the rows
   * are not there yet to measure. They used to be the packed height too, and
   * a slot a few pixels short of a row made round() drop that whole row and
   * leave it as a blank band under the ones still showing.
   *
   * In pixels, at the width these were tuned for: a ~70px frame plus the
   * rows. Recent Files is six file rows, Favorites four, People six, Email
   * and the two work lists four, Messages five, the road five items.
   */
  var TILE_SLOT = {
    recentFiles: 478,
    favorites: 338,
    email: 348,
    messages: 360,
    requests: 337,
    comments: 337,
    employees: 392,
    cipStatus: 300,
    road: 337,
  };

  /* How many rows a list shows before it scrolls, and where those rows live.
     The cap is the window; fewer rows than that and the card shrinks to the
     rows it has, so a short list does not sit in a tall empty card. */
  var LIST_FIT = {
    recentFiles: { cap: 6, row: '.tma-portal-file-row:not(.tma-portal-file-row--skeleton)', list: '.tma-portal-panel__body' },
    favorites: { cap: 4, row: '.tma-portal-file-row:not(.tma-portal-file-row--skeleton)', list: '.tma-portal-panel__body' },
    email: { cap: 4, row: '.tma-portal-email-row', list: '.tma-portal-email-list' },
    messages: { cap: 5, row: '.tma-portal-chat-row', list: '.tma-portal-chat-list' },
    requests: { cap: 4, row: '.tma-portal-request-row', list: '.tma-portal-work-list' },
    comments: { cap: 4, row: '.tma-portal-comment-row', list: '.tma-portal-work-list' },
    employees: { cap: 6, row: '.tma-portal-employee:not(.tma-portal-employee--skeleton)', list: '.tma-portal-employees--scroll' },
    road: { cap: 5, row: '.tma-dash__overview-road-item', list: '.tma-dash__overview-road-list' },
  };

  var renderQueued = null;

  /* Draw the board once for everything that has landed by the next frame. */
  function scheduleRender(el) {
    el = el || dashPortalMount();
    if (!el || renderQueued) return;
    renderQueued = requestAnimationFrame(function () {
      renderQueued = null;
      if (el.isConnected) mount(el, { fromLoad: true });
    });
  }

  /*
   * The boot window: from the first mount that asked for the board until it
   * has landed, or BOOT_WINDOW_MS, whichever is first. Inside it nothing
   * re-packs, nothing fetches a single tile on its own, and the tiles keep
   * the visibility they were first drawn with.
   */
  var bootAt = 0;
  var bootDone = false;

  function bootOpen() {
    return bootAt > 0 && !bootDone && (Date.now() - bootAt) < BOOT_WINDOW_MS;
  }

  function settleBoot() {
    if (bootDone) return;
    bootDone = true;
    // A tile switched on while the board was in the air, or a layout that
    // hydrated to a different set of work lists: ask once more, now.
    if (homeWorkRetry) {
      homeWorkRetry = false;
      refreshWorkForTiles();
    }
    scheduleRender();
  }

  /*
   * ── Warm boot ─────────────────────────────────────────────────────
   *
   * Every tile below keeps its last answer in the store and starts from it.
   * That is the whole difference between "an app opening" and "a page
   * loading": the board paints exactly what it showed when the app was quit,
   * and the fetches, which every loader already runs as a quiet,
   * diff-before-repaint revalidation, correct it behind the paint. No
   * skeleton, no tiles filling in one by one; the data simply updates, the
   * way a chat app's list does.
   *
   * On the desktop the snapshots survive a restart (IndexedDB); in a browser
   * the store is memory, so this warms in-session navigation and leaves
   * nothing on the disk, the firm's standing decision.
   *
   * Hydration runs at script load, not at mount: the store's memory tier
   * answers in a microtask and the disk tier in a few milliseconds, both
   * long before the dashboard view first mounts, so the first render already
   * has the data and the skeleton branch is never taken.
   */
  function keepWarm(key, value) {
    if (window.TMAStore) window.TMAStore.put('home:' + key, value);
  }

  function hydrateHomeState() {
    if (!window.TMAStore) return;

    var remount = function () {
      var el = document.querySelector('[data-view="dashboard"] [data-portal-mount]');
      if (el && el.isConnected && el.childElementCount) scheduleRender(el);
    };

    window.TMAStore.get('home:files').then(function (snap) {
      if (!snap || homeReal.files) return;
      var s = data().state();
      s.recentFiles = snap.recentFiles || [];
      s.folders = s.folders || {};
      s.folders.favorites = snap.favorites || [];
      homeFilesLoaded = true;
      remount();
    });

    window.TMAStore.get('home:hero').then(function (snap) {
      if (!Array.isArray(snap) || heroImages !== null) return;
      heroImages = snap;
      remount();
    });
    window.TMAStore.get('home:metrics').then(function (snap) {
      if (!snap || homeReal.metrics) return;
      // A snapshot measured for another selection would put last week's
      // numbers under this week's label; the fetch already on its way answers.
      if (snap.period !== metricsPeriod()) return;
      homeMetrics = snap;
      homeMetricsLoaded = true;
      remount();
    });

    window.TMAStore.get('home:staff').then(function (snap) {
      if (!snap || homeReal.staff) return;
      // Presence dots a restart old are presence dots, not the truth, the
      // refresh already on its way corrects them, the same as a chat app
      // showing last-known "online" for the first breath after launch.
      homeStaff = snap;
      homeStaffLoaded = true;
      remount();
    });

    window.TMAStore.get('home:email').then(function (snap) {
      if (!snap || homeReal.email) return;
      homeEmail = snap;
      homeEmailLoaded = true;
      remount();
    });

    window.TMAStore.get('home:chats').then(function (snap) {
      if (!snap || homeReal.chats) return;
      homeChats = snap;
      homeChatsLoaded = true;
      remount();
    });

    window.TMAStore.get('home:work').then(function (snap) {
      if (!snap || homeReal.work) return;
      // An administrator's tile now lists every thread. A snapshot taken
      // under the old "involving you" filter would hide comments that are
      // already in the library, so throw it away and wait for the refetch.
      var me = window.TMACurrentUser && window.TMACurrentUser.get && window.TMACurrentUser.get();
      if (me && me.isAdmin && snap.commentScope !== 'all') return;
      homeWork = snap;
      // Which lists the kept answer holds, or the tiles it does hold would
      // paint a skeleton over rows that are perfectly good until the
      // revalidation lands.
      homeWorkWant = Array.isArray(snap.want) ? snap.want.slice() : [];
      homeWorkLoaded = true;
      remount();
    });

    window.TMAStore.get('home:cip').then(function (snap) {
      if (!snap || homeReal.cip) return;
      // Counts a restart old, corrected by the refetch already on its way —
      // the same bargain the presence dots above make. This is not the cache
      // Buckets forbids: that one is a server holding an answer back for five
      // minutes, this is a first paint that the very next request overwrites.
      homeCip = snap;
      homeCipLoaded = true;
      remount();
    });
  }

  var homeMetricsLoaded = false;
  var homeMetrics = null;
  var homeMetricsInflight = null;
  var homeMetricsInflightPeriod = '';
  var homeMetricsAt = 0;

  /*
   * The head's Today / This week / This month / This year picker. dashboard.js
   * owns the control and stores the label it shows; the server wants the key.
   * The label is the default the shell ships with, so "nothing stored" is the
   * same month the markup names. Both must agree, or the head says one window
   * and the cards count another.
   *
   * The default is a month rather than a day because a day is usually empty
   * and an empty day is indistinguishable from a broken card. Work filed
   * yesterday evening is yesterday's — a file created at 23:04 in a UTC-4
   * timezone is on the previous date — so a reader opening the portal in the
   * morning met a row of zeros and a "-100.0%" under it, and read the board
   * as broken rather than as quiet. Today is still one click away.
   */
  var METRICS_PERIODS = { 'Today': 'today', 'This week': 'week', 'This month': 'month', 'This year': 'year' };

  var METRICS_DEFAULT = 'month';

  function metricsPeriod() {
    var label = '';
    try { label = localStorage.getItem('tma.today') || ''; } catch (e) {}
    return METRICS_PERIODS[label] || METRICS_DEFAULT;
  }

  /*
   * Revalidation windows.
   *
   * Coming back to the Dashboard used to refetch six endpoints unconditionally,
   * and each answer triggered another full render. Nothing on this board
   * changes in the seconds it takes to look at Email and come back, so a
   * revisit inside the window paints what it already has and asks the server
   * nothing. Anything that genuinely changes arrives through TMALive (a file
   * added, a folder renamed) rather than by polling harder.
   */
  var FRESH_MS = 60000;         // Recent Files, Favorites, Default Folders
  var METRICS_FRESH_MS = 300000; // the KPI row is a rolling measurement
  var PRESENCE_FRESH_MS = 60000; // presence also arrives over the staff socket
  /* A bucket only moves when an application does, and every CIP write raises
     the live signal this card listens to, so the window is a backstop for the
     changes whose signal we never saw (another firm's officer, a queued job),
     not the way the counts normally arrive. */
  var CIP_FRESH_MS = 60000;

  function stale(at, within) { return (Date.now() - at) > (within || FRESH_MS); }

  // Pending-approvals count, fetched once and reused. It was previously
  // requested on every mount, including the two re-renders each load triggers.
  var pendingUsersCount = null;

  // Inbox unread, same pattern as users. Never invent a number: hide the
  // badge until the first real count arrives (from /portal/mail or the email
  // module), then keep painting from cache so remounts do not flash.
  var inboxUnreadCount = null;
  var inboxUnreadInflight = null;
  var shortcutCountListenersBound = false;

  // `path` from the API is the full ancestor chain ([{id,name}, ...], root
  // first) rather than just the immediate parent's name, join it into one
  // breadcrumb string. A file directly in the File Box (no folder) has an
  // empty path; a top-level folder does too, but only files get the label.
  function pathLabel(kind, crumbs) {
    var display = (window.TMALibraryFolders && window.TMALibraryFolders.displayName)
      || function (n) { return n; };
    var names = (crumbs || []).map(function (c) { return display(c.name); });
    return names.length ? names.join(' / ') : (kind === 'file' ? 'File Box' : '');
  }

  function shownPath(path) {
    return (window.TMALibraryFolders && window.TMALibraryFolders.displayPath)
      ? window.TMALibraryFolders.displayPath(path)
      : path;
  }

  // Folder icon for folders; the real server thumbnail for images (falling back
  // to the file-type icon if it can't be produced); the type icon otherwise.
  function rowIconHtml(f) {
    if (f.kind === 'folder') {
      var base = ((f.fileCount || 0) + (f.folderCount || 0)) === 0 ? 'FolderEmpty' : 'FolderFilled';
      if (window.TMAFolderIcons) return window.TMAFolderIcons.html(base, f.colour, f.iconName, 24);
      var src = window.TMAFolderColours ? window.TMAFolderColours.iconSrc(base, f.colour) : 'images/icons/phosphor/' + base + '.svg';
      return '<img src="' + ui().esc(src) + '" alt="">';
    }
    if (window.TMAFileThumbs) {
      return window.TMAFileThumbs.imgHtml(f, {
        size: 24,
        cls: 'tma-portal-file-row__thumb',
        iconCls: '',
        icon: fileIconSrc(f),
      });
    }
    if (f.thumbUrl) {
      return '<img class="tma-portal-file-row__thumb" src="' + ui().esc(f.thumbUrl) + '" alt="" loading="lazy"' +
        ' onerror="this.onerror=null;this.classList.remove(\'tma-portal-file-row__thumb\');this.src=\'' + ui().esc(fileIconSrc(f)) + '\'">';
    }
    return '<img src="' + ui().esc(fileIconSrc(f)) + '" alt="">';
  }

  function skeletonFileRows(n) {
    var row = '<div class="tma-portal-file-row tma-portal-file-row--skeleton" aria-hidden="true">' +
      '<span class="tma-skeleton tma-skeleton--icon"></span>' +
      '<span class="tma-portal-file-row__meta" style="flex:1">' +
      '<span class="tma-skeleton tma-skeleton--text" style="width:58%"></span>' +
      '<span class="tma-skeleton tma-skeleton--text" style="width:34%;margin-top:6px"></span>' +
      '</span></div>';
    return new Array(n).fill(row).join('');
  }

  /*
   * Skeleton rows inside the list the real rows will sit in, so the two are
   * the same height: those lists have no gap between rows where the panel
   * body has 12px, and the email and work lists are capped by the stylesheet.
   */
  function skeletonList(cls, n) {
    return '<div class="' + cls + '">' + skeletonFileRows(n) + '</div>';
  }

  function renderRecentFiles(s) {
    // data-key ties this panel to *itself* across renders. Panels are siblings
    // in one grid and can be shown or hidden individually, so without a key a
    // hidden neighbour would shift the others along and this panel's contents —
    // thumbnails included, would be rewritten onto a different node.
    if (!homeFilesLoaded) {
      return tileShell('recentFiles', 'panel-recent', 'Recent files', panelHead('Recent Files'), skeletonFileRows(6), '', true);
    }
    var rows = s.recentFiles.map(function (f) {
      // Keyed by kind+id: a folder and a file can share a numeric id, and
      // matching the wrong one would swap a row's icon and name.
      return '<button type="button" class="tma-portal-file-row"' +
        ' data-key="recent-' + ui().esc(f.kind) + '-' + ui().esc(f.id) + '"' +
        ' data-home-file="' + ui().esc(f.id) + '"' +
        ' data-home-file-kind="' + ui().esc(f.kind) + '"' +
        (f.folderId ? ' data-home-file-folder="' + ui().esc(f.folderId) + '"' : '') + '>' +
        rowIconHtml(f) +
        '<span class="tma-portal-file-row__meta">' +
        '<span class="tma-portal-file-row__name">' + ui().esc(f.name) + '</span>' +
        (f.path ? '<span class="tma-portal-file-row__path">' + ui().esc(shownPath(f.path)) + '</span>' : '') +
        '</span></button>';
    }).join('');
    return tileShell(
      'recentFiles', 'panel-recent', 'Recent files', panelHead('Recent Files'),
      rows || '<p class="tma-portal-panel__note">No recent files yet.</p>'
    );
  }

  function renderShortcuts() {
    var shown = visibleShortcuts();
    if (!shown.length) return '';

    /*
     * The loading tile is the real tile with the glass taken out: the same
     * 44px box at the same radius, above the same label line, so the grid does
     * not resettle when the counts land. The board's *shape* is already known
     * here — visibleShortcuts() is answered from the boot capability list, not
     * from a request — so the placeholder is the right length as well.
     *
     * The measurements are the stylesheet's, not inline. An inline width
     * outranks anything a selector can say, and the loading tile and the real
     * one have to agree about a number that is written down once.
     */
    if (!homeFilesLoaded) {
      // The label is printed, not shimmered: it is known here, and a label
      // that wraps to two lines is what decides the tile's height.
      return tileShell(
        'shortcuts', 'panel-shortcuts', 'Shortcuts', panelHead('Shortcuts'),
        '<div class="tma-portal-shortcuts">' +
        shown.map(function (sc) {
          return '<div class="tma-portal-shortcut tma-portal-shortcut--skeleton" aria-hidden="true">' +
            '<span class="tma-portal-shortcut__icon tma-skeleton"></span>' +
            '<span class="tma-portal-shortcut__label">' + ui().esc(sc.label) + '</span></div>';
        }).join('') +
        '</div>',
        '', true
      );
    }

    return tileShell(
      'shortcuts', 'panel-shortcuts', 'Shortcuts', panelHead('Shortcuts'),
      '<div class="tma-portal-shortcuts">' +
      shown.map(function (sc) {
        /*
         * The id is a class as well as a hook. It is what portal.css hangs
         * this tile's glyph and ink on — see the note on SHORTCUTS above for
         * why the art cannot be named here — and the ids are a fixed
         * vocabulary in that array, so nothing arbitrary reaches the markup.
         */
        return '<button type="button" class="tma-portal-shortcut tma-portal-shortcut--' + ui().esc(sc.id) +
          '" data-home-shortcut="' + ui().esc(sc.id) + '">' +
          '<span class="tma-portal-shortcut__icon">' +
          '<span class="tma-portal-shortcut__art" aria-hidden="true"></span>' +
          (sc.count ? '<span class="tma-portal-shortcut__count" data-home-shortcut-count="' + sc.count + '" hidden></span>' : '') +
          '</span>' +
          '<span class="tma-portal-shortcut__label">' + ui().esc(sc.label) + '</span></button>';
      }).join('') +
      '</div>'
    );
  }

  /* Firm presence board: everyone with a login, online / offline. */
  var homeStaffLoaded = false;
  var homeStaff = null;
  var homeStaffInflight = null;
  var homeStaffTimer = null;
  var homeStaffAt = 0;
  var homeStaffUserBound = false;

  function avatarSrcFor(person) {
    if (window.TMACurrentUser && window.TMACurrentUser.avatarSrc) {
      return window.TMACurrentUser.avatarSrc(person.avatar, person.name);
    }
    return person.avatar || 'images/avatars/Avatar3d01.png';
  }

  /* Presence chips are Online / Offline only, the work plan (in office,
     remote, leave) lives on the row subtitle, not on the badge. */
  function presenceBadge(p) {
    if (p.statusLabel) {
      var tone = p.status === 'offline' ? 'offline' : 'online';
      if (p.status === 'on_call' || p.status === 'do_not_disturb') tone = 'busy';
      return { tone: tone, label: p.statusLabel };
    }
    if (!p.online) return { tone: 'offline', label: 'Offline' };
    return { tone: 'online', label: 'Online' };
  }

  /* "Last seen 5 minutes ago", re-derived from the instant so it stays true
     between the 30-second polls. Falls back to the server's sentence for
     anyone who hides their last-seen (they send no timestamp). */
  function lastSeenLabel(p) {
    if (window.TMAPresence && (p.statusLabel || p.status)) {
      return window.TMAPresence.labelFor(p);
    }
    if (window.TMALastSeen) return window.TMALastSeen.forPresence(p);
    return p.online ? 'Online' : (p.lastSeen || 'Last seen recently');
  }

  /*
   * Message / voice / video, on hover.
   *
   * The board answers "who is around?" and the obvious next thing to do about
   * an answer is reach them, which previously meant leaving the Dashboard,
   * opening Messages and searching for the person by name.
   *
   * Rendered for every row rather than only the hovered one, and hidden in CSS:
   * building them on mouseenter would mean a DOM write per pointer move, and
   * the row would have no keyboard path to them at all. They are real buttons,
   * so Tab reaches them and :focus-within reveals them.
   *
   * Not on your own row, there is nobody to call.
   */
  var EMPLOYEE_ACTIONS = [
    { key: 'message', icon: 'ChatCircle', label: 'Message' },
    { key: 'audio', icon: 'Phone', label: 'Voice call' },
    { key: 'video', icon: 'VideoCamera', label: 'Video call' },
  ];

  function employeeActionsHtml(p) {
    if (p.self) return '';

    return '<span class="tma-portal-employee__actions">' +
      EMPLOYEE_ACTIONS.map(function (a) {
        var title = a.label + ' ' + (p.firstName || p.name || '');
        return '<button type="button" class="tma-portal-employee__action"' +
          ' data-home-employee-action="' + a.key + '"' +
          ' data-home-employee="' + ui().esc(p.id) + '"' +
          ' title="' + ui().esc(title.trim()) + '"' +
          ' aria-label="' + ui().esc(title.trim()) + '">' +
          '<img src="images/icons/phosphor/' + a.icon + '.svg" alt="" width="16" height="16">' +
          '</button>';
      }).join('') +
      '</span>';
  }

  /**
   * Reach a colleague from the board.
   *
   * All three go through Messages: a call needs a *conversation*, and this
   * board knows a person. Messages resolves the direct thread and then rings —
   * see startConversationWith in messages.js.
   */
  function openEmployeeAction(userId, action) {
    navigate({
      navId: 'so-messages',
      view: 'messages',
      title: 'Messages',
      crumb: 'Messages',
      openDirectUserId: userId,
      startCall: action === 'audio' || action === 'video' ? action : null,
    });
  }

  function employeesSkeleton() {
    return tileShell(
      'employees', 'panel-employees', 'People', panelHead('People'),
      '<div class="tma-portal-employees" aria-hidden="true">' +
      new Array(6).fill(
        '<div class="tma-portal-employee tma-portal-employee--skeleton">' +
        '<span class="tma-skeleton tma-skeleton--avatar" style="width:36px;height:36px;border-radius:50%"></span>' +
        '<span class="tma-portal-employee__meta" style="flex:1">' +
        '<span class="tma-skeleton tma-skeleton--text" style="width:48%"></span>' +
        '<span class="tma-skeleton tma-skeleton--text" style="width:32%;margin-top:6px"></span>' +
        '</span></div>'
      ).join('') +
      '</div>',
      'tma-portal-panel--employees',
      true
    );
  }

  function renderEmployees() {
    // The server is the source of truth for staff vs client (`staff: false`),
    // and it decides on the same capability the shell already handed over,
    // so a reader it will refuse is not shown a board that then vanishes.
    if (!homeStaffLoaded) return canReach('presence.view') ? employeesSkeleton() : '';

    if (!homeStaff || homeStaff.staff === false) return '';

    /*
     * Sorted here, not just trusted from the server. The payload arrives in
     * this order, but presence then moves under a list that is already on
     * screen: somebody coming online has to rise to the top on the event, not
     * on the next poll. A copy, so the kept snapshot is left as the server
     * sent it.
     */
    var people = (homeStaff.employees || []).slice();
    if (window.TMAPresence && window.TMAPresence.compare) people.sort(window.TMAPresence.compare);

    var onlineCount = people.filter(function (p) { return p.online; }).length;
    var rows = people.map(function (p) {
      var badge = presenceBadge(p);
      var sub = lastSeenLabel(p);

      return '<div class="tma-portal-employee" data-key="employee-' + ui().esc(p.id) + '">' +
        '<span class="tma-portal-employee__avatar is-presence" style="--presence-dot:' +
        (window.TMAPresence && window.TMAPresence.dotColor ? window.TMAPresence.dotColor(p) : (p.online ? '#22c55e' : '#98a2b3')) +
        '">' +
        '<img src="' + ui().esc(avatarSrcFor(p)) + '" alt="" width="36" height="36" loading="lazy">' +
        '</span>' +
        '<span class="tma-portal-employee__meta">' +
        '<span class="tma-portal-employee__name">' + ui().esc(p.name) + (p.self ? ' (you)' : '') + '</span>' +
        '<span class="tma-portal-employee__sub">' + ui().esc(sub) + '</span>' +
        '</span>' +
        employeeActionsHtml(p) +
        '<span class="tma-portal-employee__badge tma-portal-employee__badge--' + badge.tone + '">' +
        ui().esc(badge.label) +
        '</span></div>';
    }).join('');

    return tileShell(
      'employees', 'panel-employees', 'People',
      panelHead('People', onlineCount + ' of ' + people.length + ' online'),
      // A fixed-height list that scrolls, rather than a card that grows with
      // the firm: the board stays the same size at 4 people and at 40.
      '<div class="tma-portal-employees tma-portal-employees--scroll">' +
      (rows || '<p class="tma-portal-panel__note">No people to show.</p>') +
      '</div>',
      'tma-portal-panel--employees'
    );
  }

  /* Recent inbox messages for the home dashboard. */
  var homeEmailLoaded = false;
  var homeEmail = null;
  var homeEmailInflight = null;
  var homeEmailTimer = null;
  var homeEmailAt = 0;

  function emailAvatarSrc(msg) {
    if (msg.avatarUrl) return msg.avatarUrl;
    if (window.TMACurrentUser && window.TMACurrentUser.initialsFor) {
      return window.TMACurrentUser.initialsFor(msg.sender || msg.email || '?', msg.email || msg.sender || '?');
    }
    return 'images/avatars/Avatar3d01.png';
  }

  /* When a message arrived, on the reader's own clock: the time today, the
   * day this year, otherwise the date. Same rule as the mailbox
   * (email.js emailTimeLabel). The API's `time` string is formatted from a
   * UTC Carbon, so printing it here showed 04:09 for a 12:09 AM message. */
  function emailTime(msg) {
    var iso = msg && msg.sentAt;
    var fallback = (msg && msg.time) || '';
    if (window.TMAEmail && typeof window.TMAEmail.timeLabel === 'function') {
      return window.TMAEmail.timeLabel(iso, fallback);
    }
    if (!iso) return fallback;
    var d = new Date(iso);
    if (isNaN(d.getTime())) return fallback;
    var now = new Date();
    if (d.toDateString() === now.toDateString()) {
      return d.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' });
    }
    if (d.getFullYear() === now.getFullYear()) {
      return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric' });
    }
    return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
  }

  function renderEmail() {
    if (!homeEmailLoaded) {
      return tileShell(
        'email', 'panel-email', 'Recent email', panelHead('Recent Email'),
        skeletonList('tma-portal-email-list', 5), 'tma-portal-panel--email', true
      );
    }

    if (homeEmail && homeEmail.connected === false) {
      return tileShell(
        'email', 'panel-email', 'Recent email', panelHead('Recent Email'),
        '<p class="tma-portal-panel__note">Connect a mailbox to see recent email here.</p>' +
        '<button type="button" class="tma-portal-link" data-home-email-open>Open Email</button>',
        'tma-portal-panel--email'
      );
    }

    var messages = (homeEmail && homeEmail.messages) || [];
    var rows = messages.map(function (m) {
      return '<button type="button" class="tma-portal-email-row' + (m.unread ? ' is-unread' : '') + '"' +
        ' data-key="email-' + ui().esc(m.id) + '"' +
        ' data-home-email="' + ui().esc(m.id) + '">' +
        '<img class="tma-portal-email-row__avatar" src="' + ui().esc(emailAvatarSrc(m)) + '" alt="" width="32" height="32" loading="lazy">' +
        '<span class="tma-portal-email-row__meta">' +
        '<span class="tma-portal-email-row__top">' +
        '<span class="tma-portal-email-row__sender">' + ui().esc(m.sender || m.email || 'Unknown') + '</span>' +
        '<span class="tma-portal-email-row__aside">' +
        (m.pinned
          ? '<span class="tma-portal-email-row__pin" role="img" aria-label="Pinned" title="Pinned"></span>'
          : '') +
        '<span class="tma-portal-email-row__time">' + ui().esc(emailTime(m)) + '</span>' +
        '</span></span>' +
        '<span class="tma-portal-email-row__subject">' + ui().esc(m.subject || '(no subject)') + '</span>' +
        (m.body ? '<span class="tma-portal-email-row__snippet">' + ui().esc(m.body) + '</span>' : '') +
        '</span></button>';
    }).join('');

    return tileShell(
      'email', 'panel-email', 'Recent email', panelHead('Recent Email'),
      rows
        ? '<div class="tma-portal-email-list">' + rows + '</div>'
        : '<p class="tma-portal-panel__note">No recent messages.</p>',
      'tma-portal-panel--email'
    );
  }

  function emailPayloadSignature(payload) {
    if (!payload) return '';
    if (payload.connected === false) return 'disconnected';
    var msgs = payload.messages || [];
    return msgs.map(function (m) {
      return [m.id, m.unread ? 1 : 0, m.pinned ? 1 : 0, m.sentAt || m.time || '', m.subject || ''].join(':');
    }).join('|');
  }

  function loadHomeEmail(el, opts) {
    opts = opts || {};
    if (homeEmailInflight) return;

    function finish(payload) {
      homeEmailInflight = null;
      var changed = !homeEmailLoaded ||
        emailPayloadSignature(payload) !== emailPayloadSignature(homeEmail);
      homeEmailLoaded = true;
      homeEmailAt = Date.now();
      homeEmail = payload;
      if (payload && payload.real) { homeReal.email = true; keepWarm('email', payload); }
      if (changed && el && el.isConnected) mount(el, { fromLoad: true });
    }

    homeEmailInflight = fetch('/portal/mail', {
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    }).then(function (r) { return r.ok ? r.json() : null; })
      .catch(function () { return null; })
      .then(function (index) {
        if (!index) {
          // The network failed, this is the skeleton coming down, not an
          // answer, so it is neither kept nor allowed to outrank the kept.
          finish({ connected: true, messages: (homeEmail && homeEmail.messages) || [] });
          return null;
        }
        if (index.connected === false) {
          finish({ connected: false, messages: [], real: true });
          return null;
        }
        return fetch('/portal/mail/messages?folder=inbox&perPage=25&page=1', {
          credentials: 'same-origin',
          headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        }).then(function (r) { return r.ok ? r.json() : null; })
          .catch(function () { return null; })
          .then(function (json) {
            finish({
              connected: true,
              real: !!json,
              messages: json && Array.isArray(json.messages) ? json.messages.slice(0, 8) : [],
            });
          });
      })
      .catch(function () {
        homeEmailInflight = null;
        if (!homeEmailLoaded) {
          homeEmailLoaded = true;
          homeEmail = { connected: true, messages: [] };
          if (el && el.isConnected) mount(el, { fromLoad: true });
        }
      });

    if (!window.__tmaHomeEmailLiveBound) {
      window.__tmaHomeEmailLiveBound = true;
      document.addEventListener('tma-email-count', function () {
        var mountEl = document.querySelector('[data-view="dashboard"] [data-portal-mount]');
        if (!mountEl || !mountEl.isConnected) return;
        loadHomeBoard(mountEl, { parts: ['mail'], skipTimer: true });
      });
    }
  }

  /* Recent chats for the home dashboard, the top of the Messages list. */
  var HOME_CHAT_LIMIT = 5;
  var homeChatsLoaded = false;
  var homeChats = null;
  var homeChatsInflight = null;
  var homeChatsTimer = null;
  var homeChatsAt = 0;

  // Real photos only; where a conversation has none the initials tile stands
  // in, exactly as the Messages list does.
  function chatAvatarSrc(c) {
    if (c.photo) return c.photo;
    if (window.TMACurrentUser && window.TMACurrentUser.initialsFor) {
      return window.TMACurrentUser.initialsFor(c.name || '?');
    }
    return '';
  }

  function chatMemberSrc(member) {
    if (member && member.photo) return member.photo;
    var name = (member && member.name) || '?';
    if (window.TMACurrentUser && window.TMACurrentUser.initialsFor) {
      return window.TMACurrentUser.initialsFor(name, name);
    }
    return '';
  }

  function chatAvatarHtml(c) {
    var dot = window.TMAPresence && window.TMAPresence.dotSlug
      ? window.TMAPresence.dotSlug(c.presence)
      : ((c.presence && c.presence.online) ? 'online' : 'offline');
    var dotColor = window.TMAPresence && window.TMAPresence.dotColor
      ? window.TMAPresence.dotColor(c.presence)
      : '#22c55e';
    // A group with a picture of its own is that picture, as in Messages.
    if (c.type === 'group' && !c.photo) {
      var members = (c.members || []).slice();
      var me = window.TMACurrentUser && window.TMACurrentUser.get && window.TMACurrentUser.get();
      if (members.length < 2 && me && (me.name || me.avatar)) {
        members = members.concat([{ name: me.name, photo: me.photo || me.avatar }]);
      }
      members.sort(function (a, b) {
        return (a.photo ? 0 : 1) - (b.photo ? 0 : 1);
      });
      members = members.slice(0, 2);
      if (members.length) {
        return '<span class="tma-portal-chat-row__avatar tma-portal-chat-row__avatar--group">' +
          members.map(function (member, i) {
            return '<img class="tma-portal-chat-row__avatar-part tma-portal-chat-row__avatar-part--' +
              (i + 1) + '" src="' + ui().esc(chatMemberSrc(member)) + '" alt="" width="24" height="24" loading="lazy">';
          }).join('') +
          '</span>';
      }
    }
    var presenceClass = dot === 'offline' ? '' : ' is-presence" style="--presence-dot:' + dotColor;
    return '<span class="tma-portal-chat-row__avatar' + presenceClass + '">' +
      '<img src="' + ui().esc(chatAvatarSrc(c)) + '" alt="" width="32" height="32" loading="lazy">' +
      '</span>';
  }

  function chatName(c) {
    if (c.name && c.name !== 'Group') return c.name;
    var names = (c.members || []).map(function (m) { return m.name; }).filter(Boolean);
    if (names.length) return names.join(', ');
    return c.name || 'Chat';
  }

  function chatCountLabel(c) {
    var label = c.presence && c.presence.label;
    if (label && !/^group chat$/i.test(String(label).trim())) return label;
    var n = parseInt(c.memberCount, 10) || 0;
    if (!n) return '';
    return n === 1 ? '1 member' : n + ' members';
  }

  // What the row says under the name, in the order the Messages list uses:
  // an unsent draft, then a reaction, then the last message itself.
  function chatPreview(c) {
    if (c.draft) return 'Draft: ' + c.draft;
    if (c.reactionNote) return c.reactionNote;
    return c.preview || '';
  }

  function renderChats() {
    if (!homeChatsLoaded) {
      return tileShell(
        'messages', 'panel-messages', 'Messages', panelHead('Messages'),
        skeletonList('tma-portal-chat-list', HOME_CHAT_LIMIT), 'tma-portal-panel--messages', true
      );
    }

    var chats = (homeChats && homeChats.chats) || [];
    var unreadTotal = chats.reduce(function (n, c) {
      return n + Math.max(0, parseInt(c.unread, 10) || 0);
    }, 0);

    var rows = chats.map(function (c) {
      var unread = Math.max(0, parseInt(c.unread, 10) || 0);
      var preview = chatPreview(c) || (c.type === 'group' ? chatCountLabel(c) : '');
      return '<button type="button" class="tma-portal-chat-row' +
        (unread || c.markedUnread ? ' is-unread' : '') + '"' +
        ' data-key="chat-' + ui().esc(c.id) + '"' +
        ' data-home-chat="' + ui().esc(c.id) + '">' +
        chatAvatarHtml(c) +
        '<span class="tma-portal-chat-row__meta">' +
        '<span class="tma-portal-chat-row__top">' +
        '<span class="tma-portal-chat-row__name">' + ui().esc(chatName(c)) + '</span>' +
        (unread || c.markedUnread
          ? '<span class="tma-portal-chat-row__dot">Unread</span>'
          : '') +
        '<span class="tma-portal-chat-row__time">' + ui().esc(c.time || '') + '</span>' +
        '</span>' +
        '<span class="tma-portal-chat-row__preview">' + ui().esc(preview) + '</span>' +
        '</span>' +
        (unread
          ? '<span class="tma-portal-chat-row__unread">' + (unread > 99 ? '99+' : unread) + '</span>'
          : '') +
        '</button>';
    }).join('');

    return tileShell(
      'messages', 'panel-messages', 'Messages',
      panelHead('Messages', unreadTotal ? unreadTotal + ' unread' : ''),
      rows
        ? '<div class="tma-portal-chat-list">' + rows + '</div>'
        : '<p class="tma-portal-panel__note">No conversations yet.</p>' +
          '<button type="button" class="tma-portal-link" data-home-chat-open>Open Messages</button>',
      'tma-portal-panel--messages'
    );
  }

  function chatsPayloadSignature(payload) {
    if (!payload) return '';
    return (payload.chats || []).map(function (c) {
      return [
        c.id, c.unread || 0, c.markedUnread ? 1 : 0, c.time || '',
        chatPreview(c), (c.presence && c.presence.online) ? 1 : 0,
      ].join(':');
    }).join('|');
  }

  function loadHomeChats(el, opts) {
    opts = opts || {};
    if (homeChatsInflight) return;

    function finish(payload) {
      homeChatsInflight = null;
      var changed = !homeChatsLoaded ||
        chatsPayloadSignature(payload) !== chatsPayloadSignature(homeChats);
      homeChatsLoaded = true;
      homeChatsAt = Date.now();
      homeChats = payload;
      if (payload && payload.real) { homeReal.chats = true; keepWarm('chats', payload); }
      if (changed && el && el.isConnected) mount(el, { fromLoad: true });
    }

    homeChatsInflight = fetch('/portal/messaging/conversations', {
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    }).then(function (r) { return r.ok ? r.json() : null; })
      .catch(function () { return null; })
      .then(function (json) {
        if (!json || !Array.isArray(json.conversations)) {
          // A failed refresh keeps the rows already on screen rather than
          // blanking the tile.
          finish({ chats: (homeChats && homeChats.chats) || [] });
          return;
        }
        // Archived chats are off the Messages list, so they are off this tile
        // too. The server already sorts pinned first, then by recency.
        finish({
          real: true,
          chats: json.conversations.filter(function (c) { return !c.archived; })
            .slice(0, HOME_CHAT_LIMIT),
        });
      })
      .catch(function () {
        homeChatsInflight = null;
        if (!homeChatsLoaded) {
          homeChatsLoaded = true;
          homeChats = { chats: [] };
          if (el && el.isConnected) mount(el, { fromLoad: true });
        }
      });

  }

  /*
   * ── CIP Applications ──────────────────────────────────────────────
   *
   * Section 9's buckets, counted, as one list. The applications table filters by
   * exactly these keys through exactly this endpoint, so a row here and the
   * list it opens cannot end up disagreeing about what "Pending Review" means:
   * the count and the filter are one definition read twice, in
   * App\Support\Cip\Buckets.
   *
   * Which set arrives is the server's decision and this card does not second
     * guess it: an administrator gets the pre-approval report the firm opens
     * on, a Reviewing Officer and a Compliance Officer get their four work
     * queues, and a Service Provider contact gets the applicant-facing set.
     * Both lanes arrive together; arrows on the heading switch between
     * Pre-Approval Applications and Post-Approval Applications. The card
     * renders whatever came back, in the order it came back in.
   *
   * A private client never sees this card. They share the service-provider set
   * with the contact, so the dashboard name cannot decide it, the server
   * answers with `card`.
   */
  var homeCipLoaded = false;
  var homeCip = null;
  var homeCipInflight = null;
  var homeCipAt = 0;
  var homeCipPhase = 'pre_approval';

  /*
   * The five-tone status vocabulary (App\Support\Cip\Status), whitelisted here
   * because the tone is interpolated into a class name and an unrecognised
   * value must fall back rather than travel into the markup.
   *
   * A bucket with nothing in it is neutral whatever tone the server gave it.
   * The colour is the only part of a row that claims the reader has something
   * to do about it, and "Updates Required 0" has nothing behind it, the row
   * stays, because zero is a true answer worth reading, but it stops shouting.
   *
   * The greyed dot is the whole of what a zero earns. The row used to carry a
   * `--empty` class as well, which no stylesheet defined and nothing read; the
   * only thing such a hook could ever do is dim or flag a row for being empty,
   * and an empty queue is the answer an administrator opened the card hoping
   * for, not a fault to draw the eye to. It is not emitted any more.
   */
  var CIP_TONES = [
    'success', 'danger', 'pending', 'action', 'neutral',
    'sky', 'indigo', 'violet', 'amber', 'teal', 'orange', 'rose', 'cyan', 'copper',
    'emerald', 'slate', 'lime', 'navy', 'gold', 'plum', 'mint', 'stone',
    'clay', 'sand', 'moss', 'laurel', 'garnet', 'berry',
  ];

  /*
   * Whether a card is coming, from the boot flags rather than /me: the
   * module has to be reachable, and the reader has to be one of the two
   * kinds it draws a summary for (staff, or a service-provider contact).
   * A private client reaches the module through their own application and
   * gets no card, so their skeleton would only ever vanish.
   */
  function cipCardExpected() {
    if (window.TMABootCipReach !== true) return false;
    return canReach('overview.view') || window.TMABootProviderContact === true;
  }

  function cipCardVisible(payload) {
    if (!payload || payload.cip === false) return false;
    if (payload.card === true) return true;
    if (payload.card === false) return false;
    // Warm snapshot from before `card` existed: staff was the gate.
    return payload.staff === true;
  }

  /*
   * Which lane the card is showing.
   *
   * The payload carries both (phases.pre_approval / phases.post_approval) so
   * switching the heading does not wait on another request. A warm snapshot
   * written before that existed has no phases and is drawn as the mixed
   * list it always was, without arrows, so an old cache cannot invent a
   * post-approval view it never counted.
   */
  function cipPhaseView(payload, phase) {
    var phases = payload && payload.phases;
    var key = 'pre_approval';
    if (phase === 'post_approval' || phase === 'add_on') key = phase;
    var lane = phases && phases[key];
    var order = cipPhaseOrder(payload);

    if (lane && Array.isArray(lane.buckets)) {
      return {
        key: key,
        title: lane.label || cipPhaseTitle(key),
        buckets: lane.buckets,
        total: lane.total,
        switchable: order.length > 1,
        order: order,
      };
    }

    return {
      key: 'pre_approval',
      title: 'CIP Applications',
      buckets: (payload && payload.buckets) || [],
      total: payload && payload.total,
      switchable: false,
      order: ['pre_approval'],
    };
  }

  function cipPhaseOrder(payload) {
    var phases = payload && payload.phases;
    return ['pre_approval', 'post_approval', 'add_on'].filter(function (k) {
      return phases && phases[k] && Array.isArray(phases[k].buckets);
    });
  }

  function cipPhaseTitle(key) {
    if (key === 'post_approval') return 'Post-Approval Applications';
    if (key === 'add_on') return 'Add-On Applications';
    return 'Pre-Approval Applications';
  }

  function cipActiveView(payload) {
    var want = homeCipPhase;
    if (want !== 'post_approval' && want !== 'add_on') want = 'pre_approval';
    var view = cipPhaseView(payload, want);
    var order = view.order || [];
    if (order.indexOf(want) === -1) {
      return cipPhaseView(payload, order[0] || 'pre_approval');
    }

    return view;
  }

  function cipPhaseSwitch(view) {
    if (!view.switchable) return '';

    var order = view.order || ['pre_approval', 'post_approval'];
    var idx = order.indexOf(view.key);
    if (idx < 0) idx = 0;
    var prev = order[(idx - 1 + order.length) % order.length];
    var next = order[(idx + 1) % order.length];

    return '<div class="tma-portal-cip__switch" role="group" aria-label="Application lane">' +
      '<button type="button" class="tma-portal-cip__switch-btn" data-home-cip-phase="' + ui().esc(prev) + '"' +
      ' aria-label="' + ui().esc(cipPhaseTitle(prev)) + '">' +
      '<img src="images/icons/phosphor/CaretLeft.svg" alt="" width="16" height="16">' +
      '</button>' +
      '<button type="button" class="tma-portal-cip__switch-btn" data-home-cip-phase="' + ui().esc(next) + '"' +
      ' aria-label="' + ui().esc(cipPhaseTitle(next)) + '">' +
      '<img src="images/icons/phosphor/CaretRight.svg" alt="" width="16" height="16">' +
      '</button>' +
      '</div>';
  }

  function cipTone(bucket) {
    if (!bucket.count) return 'neutral';
    return CIP_TONES.indexOf(bucket.tone) === -1 ? 'neutral' : bucket.tone;
  }

  /* Thousands separated, and zeros written out. formatShortcutCount hides a
     zero because an empty badge is the honest shortcut; here the zero IS the
     answer somebody came to the card for. */
  function cipCount(n) {
    n = Math.max(0, parseInt(n, 10) || 0);
    try { return n.toLocaleString('en-US'); } catch (e) { return String(n); }
  }

  function cipSkeleton() {
    /*
     * A bar and four legend rows, and no placeholder for the total: it lives
     * in the heading now, which the loading card simply leaves without one
     * rather than shimmering a number-shaped blank beside a real title.
     *
     * The bar is one grey block rather than segments, and the reason is the same one the rows have always had: a
     * shape that could be read as an answer must not stand in for one that has
     * not arrived. Ten grey slivers are what a *finished* card with nothing in
     * it would look like.
     *
     * Four legend rows because the sets are four, eight and twelve long and how
     * many of them hold work is exactly what is unknown; four is roughly a
     * working day and being wrong costs a re-pack of the board. Warm boot
     * means a returning reader paints their real set and never sees this.
     *
     * The placeholders sit straight in the row: there is nothing to press yet,
     * so there is no button. That matters beyond tidiness — a
     * .tma-portal-cip__link wrapper would hand the loading rows the link's
     * pointer cursor, so rows nobody can click would invite the click.
     * dashboard.css gives the row itself the padding and gap the link would
     * have supplied (.tma-portal-cip__row:has(> .tma-skeleton)).
     *
     * No inline sizes. The stylesheet owns every measurement here, an inline
     * width outranks it, and the two were quietly disagreeing about how wide a
     * placeholder label is. --avatar is what keeps the dot round: .tma-skeleton
     * loads after dashboard.css and would otherwise square it off with its own
     * 6px radius.
     */
    var row = '<li class="tma-portal-cip__row" aria-hidden="true">' +
      '<i class="tma-portal-cip__dot tma-skeleton tma-skeleton--avatar"></i>' +
      '<span class="tma-skeleton tma-skeleton--text"></span>' +
      '</li>';

    return tileShell(
      'cipStatus', 'panel-cip', 'Pre-Approval Applications',
      panelHead('Pre-Approval Applications', '', cipPhaseSwitch({ key: 'pre_approval', switchable: true })),
      '<div class="tma-portal-cip-card" aria-hidden="true">' +
      '<p class="tma-portal-cip__stack-skeleton tma-skeleton"></p>' +
      '<ul class="tma-portal-cip">' + new Array(4).fill(row).join('') + '</ul>' +
      '</div>',
      'tma-portal-panel--cip',
      true
    );
  }

  /*
   * The buckets that are parts of the whole.
   *
   * A stacked bar can only be drawn from buckets that do not contain each
   * other, and one of section 9's does: the Reviewing Officer's Assigned Reviews is
   * deliberately the sum of the three queues under it. Given a share of the
   * bar alongside its own children it would draw every file on that officer's
   * desk twice and the segments would add up to 200%.
   *
   * The server answers which one that is (App\Support\Cip\Buckets::rollsUp),
   * because it is a fact about the shape of the set rather than something to
   * infer from the counts: on a quiet day the roll-up and one of its children
   * hold the same number, and a browser guessing from that would drop a
   * different bucket each morning. A payload that has not been asked the
   * question — a warm snapshot written by an older release — has no flag and
   * every bucket is treated as a part, which is right for two of the three
   * sets and settles for the third the moment the fetch behind it lands.
   */
  function cipParts(buckets) {
    return buckets.filter(function (b) { return b.aggregate !== true; });
  }

  /*
   * What the bar is a hundred per cent of.
   *
   * The server's total when it sent one, and it and the parts agree by
   * construction — the total is counted over the same statuses the parts
   * divide between them. Falling back to adding the parts up is safe for the
   * same reason, and is not the trap the old code had: it is the *whole*
   * bucket list that cannot be summed, because of the roll-up now filtered out
   * above.
   */
  function cipTotal(payload, parts) {
    var total = payload.total;

    if (typeof total === 'number' && isFinite(total) && total >= 0) return total;

    return parts.reduce(function (sum, b) { return sum + (parseInt(b.count, 10) || 0); }, 0);
  }

  /* One decimal, so ten shares of an awkward total do not drift far enough
     from 100 to leave a gap at the end of the bar. */
  function cipShare(count, total) {
    if (!total) return 0;
    return Math.round((count / total) * 1000) / 10;
  }

  /*
   * The same share, written out for the legend: whole per cent, and never a
   * rounded-down zero.
   *
   * "0%" beside a stage that is in the legend at all would be a plain
   * contradiction — only stages holding work get a row — so a share too small
   * to round up says "<1%" instead. It happens at one application in more than
   * two hundred, which a firm's whole book reaches.
   *
   * Whole numbers cost the column its last decimal and the ten of them can
   * therefore come to 99 or 101. That is the ordinary arithmetic of a
   * percentage legend and is preferable to "9.4%" ten times over; the exact
   * figures are the total above and the counts on each row's title.
   */
  function cipPercent(count, total) {
    var share = cipShare(count, total);

    if (count > 0 && share < 0.5) return '<1%';

    return Math.round(share) + '%';
  }

  /*
   * The bar: every stage holding work, as its share of the total, in the order
   * Section 9 names them.
   *
   * Widths are shares and the numbers inside are counts, which is the division
   * of labour the whole layout rests on — the bar answers "how is the work
   * split" at a glance and the legend under it answers "how much" exactly.
   * A number is only printed where its segment is wide enough to hold it;
   * below that the segment is a plain block and its count is in the legend,
   * because a digit clipped in half reads as a fault rather than as a small
   * number. Every segment carries its name and count either way, for the
   * pointer and for a screen reader.
   *
   * Each is a button, like the rows: a share is only useful if the reader can
   * open what it is a share of.
   */
  /* Chart or list, from Edit Dashboard. The chart unless they chose the list. */
  function cipViewMode() {
    return data().state().dashboardCipView === 'list' ? 'list' : 'chart';
  }

  /*
   * The stages as a donut: one slice per stage holding work, in the order
   * work moves through them, starting at twelve o'clock. Slices are drawn on
   * a 100-unit circle (pathLength) so a share is its own dash length; a small
   * gap separates neighbours. Each slice opens its queue, like the bar did.
   * With nothing waiting the ring is drawn empty around a zero.
   */
  function cipDonut(busy, total, phase) {
    var R = 42;
    var GAP = busy.length > 1 ? 0.8 : 0;
    var offset = 0;
    var slices = busy.map(function (b) {
      var share = total ? (b.count / total) * 100 : 0;
      var length = Math.max(share - GAP, 0.6);
      var name = b.label + ': ' + cipCount(b.count) + ' (' + cipPercent(b.count, total) + ')';
      var slice = '<circle class="tma-portal-cip__slice tma-portal-cip__tone--' + cipTone(b) + '"' +
        ' cx="60" cy="60" r="' + R + '" pathLength="100"' +
        ' stroke-dasharray="' + length.toFixed(2) + ' ' + (100 - length).toFixed(2) + '"' +
        ' stroke-dashoffset="' + (-offset).toFixed(2) + '"' +
        ' data-home-cip-bucket="' + ui().esc(b.key) + '"' +
        (phase ? ' data-home-cip-lane="' + ui().esc(phase) + '"' : '') +
        '><title>' + ui().esc(name) + '</title></circle>';
      offset += share;
      return slice;
    }).join('');

    return '<div class="tma-portal-cip-donut" role="img" aria-label="' +
      ui().esc(cipCount(total) + ' applications by stage') + '">' +
      '<svg viewBox="0 0 120 120" aria-hidden="true" focusable="false">' +
      '<circle class="tma-portal-cip__track" cx="60" cy="60" r="' + R + '"></circle>' +
      '<g transform="rotate(-90 60 60)">' + slices + '</g>' +
      '</svg>' +
      '<span class="tma-portal-cip-donut__center">' +
      '<span class="tma-portal-cip-donut__total">' + ui().esc(cipCount(total)) + '</span>' +
      '<span class="tma-portal-cip-donut__label">' + (total === 1 ? 'application' : 'applications') + '</span>' +
      '</span></div>';
  }

  function cipStack(busy, total, phase) {
    return '<div class="tma-portal-cip__stack" role="group" aria-label="Applications by stage">' +
      busy.map(function (b) {
        var share = cipShare(b.count, total);
        var name = b.label + ': ' + cipCount(b.count);

        return '<button type="button" class="tma-portal-cip__seg tma-portal-cip__tone--' + cipTone(b) + '"' +
          ' style="--tma-cip-share:' + share + '%"' +
          ' data-home-cip-bucket="' + ui().esc(b.key) + '"' +
          (phase ? ' data-home-cip-lane="' + ui().esc(phase) + '"' : '') +
          ' title="' + ui().esc(name) + '" aria-label="' + ui().esc(name) + '">' +
          (share >= 12 ? '<span aria-hidden="true">' + ui().esc(cipCount(b.count)) + '</span>' : '') +
          '</button>';
      }).join('') +
      '</div>';
  }

  /*
   * The legend: the short name and the share, two to a line.
   *
   * A share rather than a count, because the count is the one thing the row is
   * sitting next to a picture of. The bar says which stage is biggest; what it
   * cannot say is *how much* biggest, and "19%" against "3%" answers that in a
   * way two blocks of colour cannot. The exact numbers are not lost — the
   * total is stated above, the wider blocks carry theirs, and every row's
   * title and label say it in full.
   *
   * The short name is the server's (App\Support\Cip\Buckets) rather than
   * something cut down here — "Additional Information Requests" has to fit
   * half a third-width card, and a browser shortening it by rule would be
   * guessing where a name can be cut. `label` is the fallback for a snapshot
   * taken before the field existed; it wraps rather than lying.
   *
   * The accessible name carries the visible per cent as well as the count, so
   * a screen reader is told what the sighted reader is looking at rather than
   * a different fact about the same row.
   *
   * The tone is set on the row and the dot inherits it, because the block
   * above reads the same variable: a colour named twice is a colour that can
   * end up disagreeing with itself, and here the two are how a reader knows
   * which block of the bar is which.
   */
  function cipLegendRow(bucket, total, phase) {
    var percent = cipPercent(bucket.count, total);
    var name = bucket.label + ': ' + cipCount(bucket.count) + ' (' + percent + ')';

    return '<li class="tma-portal-cip__row tma-portal-cip__tone--' + cipTone(bucket) +
      '" data-key="cip-' + ui().esc(bucket.key) + '">' +
      '<button type="button" class="tma-portal-cip__link" data-home-cip-bucket="' + ui().esc(bucket.key) + '"' +
      (phase ? ' data-home-cip-lane="' + ui().esc(phase) + '"' : '') +
      ' title="' + ui().esc(name) + '" aria-label="' + ui().esc(name) + '">' +
      '<i class="tma-portal-cip__dot" aria-hidden="true"></i>' +
      '<span class="tma-portal-cip__label">' + ui().esc(bucket.short || bucket.label) + '</span>' +
      '<span class="tma-portal-cip__share">' + ui().esc(percent) + '</span>' +
      '</button></li>';
  }

  /*
   * The stages holding nothing, as chips.
   *
   * They keep their name and their press and lose everything else, which is
   * the whole of what a zero earns: an empty queue is a true answer and a
   * reasonable thing to open, and a reader who cannot open it has to go and
   * confirm the zero some other way. Dropping them instead would leave a card
   * that cannot say whether a stage is empty or missing.
   */
  /* The donut's key: every stage, in order; the busy ones in colour with their share. */
  function cipKey(parts, total, phase) {
    return '<div class="tma-portal-cip__chips tma-portal-cip__chips--key">' +
      parts.map(function (b) {
        var on = b.count > 0;
        var name = b.label + ': ' + cipCount(b.count) + (on ? ' (' + cipPercent(b.count, total) + ')' : '');
        return '<button type="button" class="tma-portal-cip__chip' +
          (on ? ' tma-portal-cip__chip--on tma-portal-cip__tone--' + cipTone(b) : '') + '"' +
          ' data-home-cip-bucket="' + ui().esc(b.key) + '"' +
          (phase ? ' data-home-cip-lane="' + ui().esc(phase) + '"' : '') +
          ' title="' + ui().esc(name) + '" aria-label="' + ui().esc(name) + '">' +
          ui().esc(b.short || b.label) +
          (on ? '<span class="tma-portal-cip__chip-share">' + ui().esc(cipPercent(b.count, total)) + '</span>' : '') +
          '</button>';
      }).join('') +
      '</div>';
  }

  function cipChips(clear, phase) {
    if (!clear.length) return '';

    return '<div class="tma-portal-cip__chips">' +
      clear.map(function (b) {
        return '<button type="button" class="tma-portal-cip__chip"' +
          ' data-home-cip-bucket="' + ui().esc(b.key) + '"' +
          (phase ? ' data-home-cip-lane="' + ui().esc(phase) + '"' : '') +
          ' title="' + ui().esc(b.label + ': ' + cipCount(b.count)) + '"' +
          ' aria-label="' + ui().esc(b.label + ': ' + cipCount(b.count)) + '">' +
          ui().esc(b.short || b.label) +
          '</button>';
      }).join('') +
      '</div>';
  }

  function renderCipStatus() {
    /*
     * The skeleton is withheld from a reader we already know will not be given
     * a card. /me settles well before this payload does, and six shimmering
     * rows that resolve into nothing would have announced a module to somebody
     * who does not have one, the exact thing the silences below are careful
     * not to do. The KPI row and People both shimmer first and vanish
     * second, which is right for them: those two are *staff* only, and the
     * board they sit on is the staff board, so the flash is rare. This card is
     * staff only AND CIP only, and its readers are the smaller set.
     *
     * One-sided on purpose. Only a positive "this is a client" suppresses it;
     * an unloaded /me (null) still shimmers, so identity arriving late costs a
     * staff reader nothing. And this can only ever withhold a placeholder —
     * the card itself is the server's decision, taken below on data that has
     * landed, so a wrong guess here cannot hide anybody's queues.
     */
    if (!homeCipLoaded) return cipCardExpected() ? cipSkeleton() : '';

    /*
     * Three different silences, and all of them are the right answer.
     *
     * `cip: false` is the server saying the module is not this reader's, the
     * same answer /portal/dashboard/metrics gives a client account asking for
     * staff KPIs, and it is honoured the same way: no card, no explanation,
     * nothing to dismiss.
     *
     * `card: false` is that courtesy asked a second question. The module IS
     * for the external side: a provider contact and a private client both
     * reach it through their own applications, and only the contact is offered
     * this summary. They share a dashboard name, so the server answers with
     * `card` rather than leaving the browser to infer it from `dashboard`.
     *
     * Drawn only on a positive answer, where the KPI row tests for the
     * negative. The difference is the warm store: a payload carrying no
     * `card` key at all is a snapshot written by a release that had not been
     * asked the question, and treating silence as consent would paint the card
     * for exactly the reader it was taken away from. `cipCardVisible` falls
     * back to `staff` for that snapshot.
     *
     * A failed request lands here too, holding nothing, and it has to be
     * silent for a reason the KPI row does not have. The KPI row knows its
     * four labels and can show em-dashes under them; here the labels, the
     * counts AND whether this reader has CIP at all were all in the answer
     * that never came. An error note would announce a module to people who do
     * not have one, which is a worse lie than saying nothing. The loader
     * leaves homeCipAt at zero, so the next mount, live signal or pull-to-
     * refresh asks again and the card appears the moment there is something
     * true to put in it.
     */
    if (!cipCardVisible(homeCip)) return '';

    var view = cipActiveView(homeCip);
    var buckets = view.buckets || [];
    if (!buckets.length) return '';

    /*
     * The order is the server's, top to bottom, and nothing here re-sorts it.
     *
     * Section 9 lists the buckets in the order an application travels through them,
     * and that order is the brief's rather than a renderer's choice. It is
     * also what makes the bar readable: the blocks run in the order work moves
     * through them, so a pipeline weighted toward the end looks different from
     * one weighted toward the start. Sorting the biggest share to the front
     * would throw that away and leave a chart that says only "some are bigger
     * than others", which the numbers already said.
     *
     * Rows are keyed by bucket so morph leaves an unchanged one alone: the
     * counts are re-read on every CIP signal and most will not have moved.
     */
    var parts = cipParts(buckets);
    var total = cipTotal({ total: view.total }, parts);
    var busy = parts.filter(function (b) { return b.count > 0; });
    var clear = parts.filter(function (b) { return !b.count; });
    var phase = view.switchable ? view.key : '';

    /*
     * The total sits in the heading, beside the card's name.
     *
     * It used to be a figure of its own under a line saying what the counts
     * were measured over ("All applications", "Assigned to you", "Your firm").
     * One line now carries both jobs: the name says what this is and the
     * number says how much of it there is, which is what a reader glancing at
     * the board wants in the fewest words.
     *
     * The bar underneath still needs a stated total — it is what the blocks
     * are a hundred per cent of — and this is it; there is no second copy
     * lower down printing the same number twice.
     */
    return tileShell(
      'cipStatus', 'panel-cip', view.title,
      panelHead(view.title, cipCount(total), cipPhaseSwitch(view)),
      '<div class="tma-portal-cip-card">' +
      (cipViewMode() === 'chart'
        // The donut on top, then ONE key under it: every stage in workflow
        // order, coloured with its share where it holds work, grey where not.
        ? '<div class="tma-portal-cip-donut-wrap">' + cipDonut(busy, total, phase) + '</div>' +
          (busy.length ? '' : '<p class="tma-portal-cip__none tma-portal-cip__none--center">Nothing waiting right now</p>') +
          cipKey(parts, total, phase)
        : (busy.length
          ? cipStack(busy, total, phase) +
            '<ul class="tma-portal-cip">' +
            busy.map(function (b) { return cipLegendRow(b, total, phase); }).join('') +
            '</ul>'
          // Every stage clear, which is a finished day rather than an empty
          // card — so it says so, instead of leaving a bar with nothing in it.
          : '<p class="tma-portal-cip__none">Nothing waiting right now</p>') +
          cipChips(clear, phase)) +
      '</div>',
      'tma-portal-panel--cip'
    );
  }

  /*
   * The counts, re-read rather than adjusted by hand.
   *
   * Buckets are uncached server-side on purpose, an officer who clears a file
   * and watches the number sit still concludes the portal is broken, so the
   * only thing between a status change and this card is the window below, and
   * the `cip` live signal that every CIP write already raises cuts through it.
   *
   * A failed refresh keeps the counts already on screen, exactly like the KPI
   * row: the previous answer was true a minute ago, and a card that empties
   * itself because one request timed out is worse than one that is a minute
   * behind. Only the very first attempt has nothing to fall back on.
   */
  function loadHomeCip(el) {
    if (homeCipInflight) return;

    var before = JSON.stringify(homeCip || null);

    homeCipInflight = fetch('/portal/cip/dashboard', {
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (j) {
        if (!j) return;
        homeCip = j;
        homeCipAt = Date.now();
        homeReal.cip = true;
        keepWarm('cip', j);
      })
      .catch(function () {})
      .then(function () {
        homeCipInflight = null;
        var wasLoaded = homeCipLoaded;
        homeCipLoaded = true;
        // Same counts, same rows, leave the card alone. Every loader on this
        // board answers on every visit, and each answer used to repaint it.
        if ((!wasLoaded || JSON.stringify(homeCip || null) !== before) && el.isConnected) {
          scheduleRender(el);
        }
      });
  }

  /**
   * Open the CIP applications table, filtered to one bucket.
   *
   * The view first, the filter second, and that order is what makes it safe
   * both ways round. navigate() activates the clients view and settles its URL
   * synchronously, so by the time openBucket runs there is a table to narrow;
   * and when there isn't one, the view has never been mounted in this session
   *, openBucket parks the key for the mount to pick up, the way the tab and
   * folder position is parked. The other order is the one that breaks:
   * navigate's own URL sync would land last and drop the ?bucket= the filter
   * had just written, so a reload would come back unfiltered.
   *
   * Guarded on openBucket because clients.js is a separate bundle: without it
   * the row still opens the unfiltered table, which is the smaller failure.
   */
  function openCipBucket(key, phase) {
    navigate({
      navId: 'clients',
      view: 'clients',
      title: 'CIP Applications',
      crumb: 'CIP Applications',
      clientsScreen: 'list',
    });
    if (window.TMAClients && window.TMAClients.openBucket) {
      window.TMAClients.openBucket(key, phase);
    }
  }

  /* ── Requests & Comments ───────────────────────────────────────────
   *
   * The Workflows section's two default tabs, on the board: what is waiting on
   * you, and the latest discussion that concerns you.
   *
   * Both tiles are drawn from one request. They are gated by the same
   * capability, refresh on the same signal, and the server builds them from
   * the same reads the Workflows page uses, so a row here and the page it
   * opens onto can never disagree about what is yours. A tile the reader
   * turned off is left out of the `want` list and costs nothing.
   */
  var homeWorkLoaded = false;
  var homeWork = null;
  var homeWorkInflight = null;
  var homeWorkTimer = null;
  var homeWorkAt = 0;
  /* Which lists the answer we are holding was actually built from. A tile
     switched on after the last request went out has an empty list for a
     reason that is nothing to do with the reader, and must not say so. */
  var homeWorkWant = [];
  var homeWorkRetry = false;
  var homeWfExpanded = {};

  /* Comments and requests ride TMALive (`workflows`). The 60-second timer
     is the backstop for a portal that cannot reach Reverb. */
  var WORK_FRESH_MS = 60000;

  /* Short enough to sit at the end of a row: "just now", "12 min ago",
     "3h ago", "5d ago". Same shape the File Library's sync line uses. */
  function workAgo(iso) {
    if (!iso) return '';
    var secs = (Date.now() - new Date(iso).getTime()) / 1000;
    if (!isFinite(secs)) return '';
    if (secs < 60) return 'just now';
    if (secs < 3600) return Math.round(secs / 60) + ' min ago';
    if (secs < 86400) return Math.round(secs / 3600) + 'h ago';
    return Math.round(secs / 86400) + 'd ago';
  }

  /* The file a row is about, and the way back to it. Both halves are needed:
     the File Library loads a folder, then looks for the file inside it. */
  function workFileAttrs(file) {
    if (!file || !file.id) return '';
    return ' data-home-work-file="' + ui().esc(file.id) + '"' +
      (file.folderId ? ' data-home-work-folder="' + ui().esc(file.folderId) + '"' : '');
  }

  function workAvatarHtml(person, cls) {
    var src = avatarSrcFor(person || {});
    return '<img class="' + cls + '" src="' + ui().esc(src) + '" alt="" width="32" height="32" loading="lazy">';
  }

  function commentRow(c) {
    var file = c.file || {};
    var body = c.deleted ? 'This comment was deleted.' : (c.body || '');

    /*
     * Read state comes from the server per row, and the listing asking for it
     * does not spend it — see Hub::comments. A resolved thread is settled
     * rather than new, so it reads as read whatever the marker says.
     */
    var unread = c.unread !== false && !c.resolved;

    return '<button type="button" class="tma-portal-comment-row' +
      (unread ? ' is-unread' : '') + '"' +
      ' data-key="work-comment-' + ui().esc(c.id) + '"' +
      ' data-home-work-comment="' + ui().esc(c.id) + '"' +
      workFileAttrs(file) + '>' +
      workAvatarHtml(c.author, 'tma-portal-comment-row__avatar') +
      '<span class="tma-portal-comment-row__meta">' +
      '<span class="tma-portal-comment-row__top">' +
      '<span class="tma-portal-comment-row__author">' +
      ui().esc((c.author && c.author.name) || 'Someone') + '</span>' +
      // The dot is decoration; the word is what a screen reader gets, and it
      // comes first so the row announces its state before its contents.
      (unread ? '<span class="tma-portal-comment-row__unread">Unread</span>' : '') +
      '<span class="tma-portal-comment-row__time">' + ui().esc(workAgo(c.createdAt)) + '</span>' +
      '</span>' +
      '<span class="tma-portal-comment-row__body">' + ui().esc(body) + '</span>' +
      (file.name ? '<span class="tma-portal-comment-row__file">' + ui().esc(file.name) + '</span>' : '') +
      '</span></button>';
  }

  /*
   * The reader opened this thread, so it is read.
   *
   * The listing deliberately marks nothing (see Hub::comments), which is what
   * lets a row arrive unread. This is the other half, and it is the same
   * endpoint the Workflows page posts to rather than a second definition of
   * what reading means.
   *
   * `keepalive` because the click that gets here also opens the file, which
   * navigates away in the same tick: an ordinary fetch would be cancelled on
   * the way out and the row would still be unread on the way back.
   */
  function findWorkComment(commentId) {
    if (!commentId || !homeWork) return null;
    var row = (homeWork.comments || []).filter(function (c) { return c.id === commentId; })[0];
    if (row) return row;
    var feed = homeWork.feed || [];
    for (var i = 0; i < feed.length; i++) {
      if (feed[i].kind === 'comment' && feed[i].item && feed[i].item.id === commentId) {
        return feed[i].item;
      }
    }
    return null;
  }

  function markWorkCommentRead(commentId) {
    if (!commentId) return;

    var row = findWorkComment(commentId);
    if (!row || row.unread === false) return;   // already read; nothing to spend
    row.unread = false;

    var root = window.__TMA_SITE_ROOT || '';

    fetch(root + '/portal/files/workflows/comments/' + encodeURIComponent(commentId) + '/read', {
      method: 'POST',
      credentials: 'same-origin',
      keepalive: true,
      headers: {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'X-XSRF-TOKEN': prefXsrf(),
        // This write signals the reader's own other tabs; the header is what
        // lets toOthers() skip this one, which has already drawn the change.
        'X-Socket-ID': (window.TMAMessagingRealtime && window.TMAMessagingRealtime.socketId) || '',
      },
    })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (j) {
        if (!j || !j.counts) return;
        homeWork.counts = j.counts;
        keepWarm('work', homeWork);
        publishWorkCounts(j.counts);
        scheduleRender();
      })
      .catch(function () { /* the badge settles on the next poll */ });
  }

  /* Is this tile's list part of the answer we are holding? */
  function workListReady(id) {
    return homeWorkLoaded && homeWorkWant.indexOf(id) !== -1;
  }

  function renderComments() {
    if (!workListReady('comments')) {
      return tileShell(
        'comments', 'panel-comments', 'Comments', panelHead('Comments'),
        skeletonList('tma-portal-work-list', 5), 'tma-portal-panel--work', true
      );
    }

    var items = (homeWork && homeWork.comments) || [];
    var unread = homeWork && homeWork.counts ? (homeWork.counts.unread || 0) : 0;
    var rows = items.map(commentRow).join('');
    var seeAll = '<button type="button" class="tma-portal-link" data-home-comments-all>See all</button>';

    return tileShell(
      'comments', 'panel-comments', 'Comments',
      panelHead('Comments', unread ? unread + ' unread' : '', seeAll),
      rows
        ? '<div class="tma-portal-work-list">' + rows + '</div>'
        : '<p class="tma-portal-panel__note">' +
          (isAdminUser() ? 'No comments yet.' : 'No comments involving you yet.') +
          '</p>',
      'tma-portal-panel--work'
    );
  }

  function requestRow(r) {
    var file = r.file || {};
    var headline = r.headline || {};
    var tone = headline.tone === 'action' || headline.tone === 'danger' ? headline.tone : '';

    return '<button type="button" class="tma-portal-request-row"' +
      ' data-key="work-request-' + ui().esc(r.id) + '"' +
      workFileAttrs(file) + '>' +
      workAvatarHtml(r.sender, 'tma-portal-request-row__avatar') +
      '<span class="tma-portal-request-row__meta">' +
      '<span class="tma-portal-request-row__top">' +
      '<span class="tma-portal-request-row__type">' + ui().esc(r.typeLabel || 'Request') + '</span>' +
      '<span class="tma-portal-request-row__time">' + ui().esc(workAgo(r.sentAt)) + '</span>' +
      '</span>' +
      (file.name ? '<span class="tma-portal-request-row__file">' + ui().esc(file.name) + '</span>' : '') +
      '<span class="tma-portal-request-row__headline' +
      (tone ? ' tma-portal-request-row__headline--' + tone : '') + '">' +
      ui().esc(headline.text || r.statusLabel || '') + '</span>' +
      '</span></button>';
  }

  function renderRequests() {
    if (!workListReady('requests')) {
      return tileShell(
        'requests', 'panel-requests', 'Requests', panelHead('Requests'),
        skeletonList('tma-portal-work-list', 5), 'tma-portal-panel--work', true
      );
    }

    var items = (homeWork && homeWork.requests) || [];
    var waiting = homeWork && homeWork.counts ? (homeWork.counts.waiting || 0) : 0;
    var rows = items.map(requestRow).join('');

    return tileShell(
      'requests', 'panel-requests', 'Requests',
      panelHead('Requests', waiting ? waiting + ' waiting' : ''),
      rows
        ? '<div class="tma-portal-work-list">' + rows + '</div>'
        : '<p class="tma-portal-panel__note">Nothing is waiting on you.</p>',
      'tma-portal-panel--work'
    );
  }

  function workflowStripVisible() {
    if (!canReach('workflows.view')) return false;
    var s = data().state();
    return s.dashboardWorkflowStrip !== false;
  }

  function wfStripItems() {
    return ((homeWork && homeWork.feed) || []).filter(feedItemStillNew);
  }

  function feedItemStillNew(entry) {
    var kind = entry && entry.kind;
    var item = (entry && entry.item) || {};
    if (kind === 'comment') {
      return item.unread !== false && !item.resolved;
    }
    if (kind === 'request') {
      return !!item.onMe && item.isOpen !== false;
    }
    if (kind === 'update') {
      return true;
    }
    return false;
  }

  /*
   * No loading state for the strip. Whether it is on the page at all is a
   * fact about the data (nothing new, no strip), so four shimmering cards
   * could only ever be replaced or removed, and removing 256px from above
   * the grid was the single largest shift on the board. It appears once,
   * when the board lands with something to show.
   */
  function renderWfStrip() {
    if (!canReach('workflows.view') || !workflowStripVisible()) return '';

    if (!workListReady('feed')) return '';
    var items = wfStripItems();
    var work = window.TMAPortalWork;
    if (!items.length || !work || !work.homeCard) return '';
    var cards = items.map(function (entry) {
      var item = entry.item || {};
      var key = (entry.kind || 'request') + '-' + (item.id || '');
      return '<div class="tma-portal-wf-strip__slide" data-key="wf-strip-' + ui().esc(key) + '">' +
        work.homeCard(entry, { preview: true, expanded: homeWfExpanded }) +
        '</div>';
    }).join('');

    var arrows = '<div class="tma-portal-wf-strip__nav">' +
        '<button type="button" class="tma-portal-wf-strip__arrow" data-home-wf-prev aria-label="Previous requests">' +
        '<img src="images/icons/phosphor/CaretLeft.svg" alt="" width="16" height="16">' +
        '</button>' +
        '<button type="button" class="tma-portal-wf-strip__arrow" data-home-wf-next aria-label="Next requests">' +
        '<img src="images/icons/phosphor/CaretRight.svg" alt="" width="16" height="16">' +
        '</button>' +
        '</div>';

    return '<section class="tma-portal-wf-strip" data-key="wf-strip" data-home-wf-strip-root' +
      ' aria-label="Requests">' +
      '<div class="tma-portal-wf-strip__head">' +
      '<div class="tma-portal-wf-strip__tools">' +
      '<button type="button" class="tma-portal-link" data-home-wf-all>See all</button>' +
      arrows +
      '</div></div>' +
      '<div class="tma-portal-wf-strip__track" data-home-wf-track>' + cards + '</div>' +
      '</section>';
  }

  function wireWfStrip(el, bind) {
    var root = el.querySelector('[data-home-wf-strip-root]');
    if (!root) return;

    bind(root.querySelector('[data-home-wf-all]'), 'click', function () {
      navigate({
        navId: 'workflows-automated',
        view: 'workflows',
        title: 'Requests',
        crumb: 'Workflows / Requests',
      });
    });

    bind(root, 'click', function (e) {
      var t = e.target;
      var hit = t.closest && t.closest('[data-wfh-expand]');
      if (hit) {
        e.preventDefault();
        e.stopPropagation();
        var expandId = hit.getAttribute('data-wfh-expand');
        homeWfExpanded[expandId] = !homeWfExpanded[expandId];
        scheduleRender(el);
        return;
      }

      hit = t.closest && t.closest('[data-wfh-open-app]');
      if (hit) {
        e.preventDefault();
        e.stopPropagation();
        var uid = hit.getAttribute('data-wfh-open-app');
        if (uid && window.TMADashboard && window.TMADashboard.navigate) {
          window.TMADashboard.navigate({
            navId: 'clients',
            view: 'clients',
            title: 'Application',
            crumb: 'Citizenship Applications',
            contactId: uid,
            clientsScreen: 'detail',
          });
        }
        return;
      }

      hit = t.closest && t.closest('[data-wfh-open]');
      if (hit) {
        var card = hit.closest('[data-wfh-card]');
        markWorkCommentRead(card ? card.getAttribute('data-wfh-card') : null);
        openWorkFile(hit.getAttribute('data-wfh-open'), hit.getAttribute('data-wfh-folder'));
      }
    });

    var track = root.querySelector('[data-home-wf-track]');
    var prev = root.querySelector('[data-home-wf-prev]');
    var next = root.querySelector('[data-home-wf-next]');
    if (!track || !prev || !next) return;

    function stepSize() {
      var slide = track.querySelector('.tma-portal-wf-strip__slide');
      if (!slide) return Math.max(240, track.clientWidth * 0.8);
      var gap = parseFloat(getComputedStyle(track).gap) || 12;
      return slide.getBoundingClientRect().width + gap;
    }

    function syncArrows() {
      var max = Math.max(0, track.scrollWidth - track.clientWidth);
      var overflow = max > 4;
      prev.hidden = !overflow;
      next.hidden = !overflow;
      prev.disabled = track.scrollLeft <= 2;
      next.disabled = track.scrollLeft >= max - 2;
    }

    bind(prev, 'click', function () {
      track.scrollBy({ left: -stepSize(), behavior: 'smooth' });
    });
    bind(next, 'click', function () {
      track.scrollBy({ left: stepSize(), behavior: 'smooth' });
    });
    bind(track, 'scroll', syncArrows);

    if (!track._wfStripRo && typeof ResizeObserver !== 'undefined') {
      track._wfStripRo = new ResizeObserver(syncArrows);
      track._wfStripRo.observe(track);
    }
    syncArrows();
  }

  /* Same rows, same numbers, leave both tiles alone — every loader on this
     board answers on every visit, and each answer would otherwise repaint. */
  function workSignature(payload) {
    if (!payload) return '';
    if (payload.enabled === false) return 'disabled';
    var counts = payload.counts || {};

    return [
      counts.waiting || 0, counts.unread || 0, counts.updates || 0,
      (payload.requests || []).map(function (r) {
        return [r.id, r.status || '', r.answered, ((r.headline || {}).text || '')].join(':');
      }).join('|'),
      (payload.comments || []).map(function (c) {
        return [
          c.id, c.unread === false ? 0 : 1, c.resolved ? 1 : 0,
          c.editedAt || '', c.deleted ? 1 : 0,
        ].join(':');
      }).join('|'),
      (payload.feed || []).map(function (e) {
        var item = e.item || {};
        return [e.kind || '', item.id || '', e.at || '', item.unread === false ? 0 : 1].join(':');
      }).join('|'),
    ].join('~');
  }

  /* Which tiles are on screen. Asking for a tile the reader turned off is a
     page of rows and a per-file access walk nobody will ever see. */
  function wantedWorkTiles() {
    var show = tiles();
    var want = [];
    if (workflowStripVisible()) want.push('feed');
    if (show.requests !== false) want.push('requests');
    if (show.comments !== false) want.push('comments');
    return want;
  }

  function loadHomeWork(el, opts) {
    opts = opts || {};
    // Returned rather than dropped: TMALive uses the promise to suppress
    // overlapping runs, and a burst of comments is one signal per write.
    if (homeWorkInflight) return homeWorkInflight;

    var want = wantedWorkTiles();
    if (!want.length) return null;

    var before = workSignature(homeWork);

    homeWorkInflight = fetch('/portal/dashboard/work?want=' + want.join(','), {
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    })
      .then(function (r) { return r.ok ? r.json() : null; })
      .catch(function () { return null; })
      .then(function (json) {
        homeWorkInflight = null;
        var wasLoaded = homeWorkLoaded;
        homeWorkLoaded = true;

        if (json) {
          homeWork = json;
          homeWorkWant = Array.isArray(json.want) ? json.want.slice() : want.slice();
          homeWorkAt = Date.now();
          homeReal.work = true;
          keepWarm('work', json);
          publishWorkCounts(json.counts);
        } else if (!homeWork) {
          // A failed request is the skeleton coming down, not an answer: it is
          // neither kept warm nor allowed to outrank what the store held. The
          // tiles settle into their empty state rather than spinning, the same
          // bargain every other tile on this board makes, and the poll behind
          // them corrects it as soon as the network is back.
          homeWork = { enabled: true, want: want.slice(), requests: [], comments: [], feed: [], counts: null };
          homeWorkWant = want.slice();
        }

        if ((!wasLoaded || workSignature(homeWork) !== before) && el && el.isConnected) {
          scheduleRender(el);
        }

        // A tile was switched on while this request was in the air, so what
        // just landed is already the wrong shape. Ask once more, for the board
        // as it is now.
        if (homeWorkRetry) {
          homeWorkRetry = false;
          if (el && el.isConnected) loadHomeWork(el, { skipTimer: true });
        }
      });

    var settled = homeWorkInflight;

    if (!window.__tmaHomeWorkLiveBound) {
      window.__tmaHomeWorkLiveBound = true;

      // The Workflows page republishes these after every answer given there,
      // and answering something is exactly when this board is stale. Our own
      // publish is skipped, or every load would schedule the next one.
      document.addEventListener('tma-workflow-counts', function (e) {
        if (publishingWorkCounts) return;
        var mountEl = document.querySelector('[data-view="dashboard"] [data-portal-mount]');
        if (!mountEl || !mountEl.isConnected) return;
        // The shell publishes its own figure at boot, while the board that
        // carries the same counts is already on its way; and a figure equal
        // to the one on the tiles is not news.
        if (boardInflight() || bootOpen()) return;
        if (homeWork && homeWork.counts && sameWorkCounts(homeWork.counts, e && e.detail)) return;
        homeWorkAt = 0;
        loadHomeWork(mountEl, { skipTimer: true });
      });
    }

    return settled;
  }

  function sameWorkCounts(a, b) {
    if (!a || !b) return false;
    return (a.waiting || 0) === (b.waiting || 0) &&
      (a.unread || 0) === (b.unread || 0) &&
      (a.updates || 0) === (b.updates || 0);
  }

  /*
   * A work tile the reader has just switched on.
   *
   * Its list was left out of the last request's `want`, so it is empty because
   * nobody asked for it. Left alone the tile would sit on "Nothing is waiting
   * on you" until the poll came round, which is a wrong answer, not a stale one.
   */
  function refreshWorkForTiles() {
    // Switching one OFF needs nothing: the tile leaves the board and the list
    // we are holding is still correct for the ones that stayed.
    var missing = wantedWorkTiles().some(function (id) {
      return homeWorkWant.indexOf(id) === -1;
    });
    if (!missing) return;

    var el = document.querySelector('[data-view="dashboard"] [data-portal-mount]');
    if (!el || !el.isConnected) return;

    homeWorkAt = 0;
    // The board on its way carries a work list; asking beside it would be a
    // second copy of the same answer. settleBoot() asks again on landing.
    if (homeWorkInflight || boardInflight() || bootOpen()) { homeWorkRetry = true; return; }
    loadHomeWork(el, { skipTimer: true });
  }

  /* Hand the counts to the shell so the Workflows badge agrees with the tiles
     it sits beside — the same event the Workflows page raises.
     Dispatch is synchronous, so the flag is set for exactly the listeners this
     call runs, which is what keeps the listener above off its own tail. */
  var publishingWorkCounts = false;

  function publishWorkCounts(counts) {
    if (!counts) return;
    publishingWorkCounts = true;
    try {
      document.dispatchEvent(new CustomEvent('tma-workflow-counts', { detail: counts }));
    } catch (e) { /* an old engine simply keeps the figure taken at boot */ } finally {
      publishingWorkCounts = false;
    }
  }

  /*
   * Back to the file, with its viewer open.
   *
   * In place, through the shell's router, which hands the File Library both
   * the folder and the file (its /folders/ branch), the way the Workflows
   * page does. The full navigation that used to do this reloaded the whole
   * portal; it is kept only for a shell that cannot draw the library here.
   */
  function openWorkFile(fileId, folderId) {
    if (!fileId) return;
    var root = window.__TMA_SITE_ROOT || '';
    var params = new URLSearchParams();
    if (folderId) params.set('folder', folderId);
    params.set('file', fileId);
    var path = '/folders/all?' + params.toString();
    var dash = document.querySelector('.tma-dash');
    if (dash && typeof dash._portalNavigate === 'function'
        && dash._portalNavigate(path, { inPlaceOnly: true }) === true) {
      return;
    }
    window.location.assign(root + path);
  }

  /* Upcoming Events, drawn by overview.js from the calendar. The tile is a
     fixed slot: the list inside already holds five rows and scrolls past
     them, so the calendar landing cannot move anything on the board. */
  function renderRoadPanel() {
    if (!window.TMAOverview || !window.TMAOverview.renderRoad) return '';
    return '<div class="tma-portal-panel tma-portal-tile tma-portal-tile--road tma-portal-tile--third"' +
      ' data-tile-id="road" data-tile-span="third" data-key="panel-road" aria-label="Upcoming Events"' +
      ' style="min-height:' + TILE_SLOT.road + 'px">' +
      window.TMAOverview.renderRoad() +
      '</div>';
  }

  /* The calendar behind the road tile is read once per visit and once a
     minute, not once per render: every arrival used to re-ask it. */
  var roadAt = 0;

  function refreshRoad(el) {
    if (!window.TMAOverview || typeof window.TMAOverview.refreshRoad !== 'function') return;
    if (!stale(roadAt)) return;
    roadAt = Date.now();
    window.TMAOverview.refreshRoad(el);
  }

  function renderHomeGrid(s, show) {
    var renderers = {
      // A client account has no mailbox: /portal/mail answers 403, so the
      // panel would sit on "No recent messages" for ever. Not drawn at all.
      email: function () {
        return show.email !== false && canReach('mail.use') ? renderEmail() : '';
      },
      messages: function () { return show.messages !== false ? renderChats() : ''; },
      recentFiles: function () { return show.recentFiles ? renderRecentFiles(s) : ''; },
      shortcuts: function () { return show.shortcuts ? renderShortcuts() : ''; },
      employees: function () { return show.employees !== false ? renderEmployees() : ''; },
      favorites: function () { return show.favorites ? renderFavorites(s) : ''; },
      road: function () { return show.road !== false ? renderRoadPanel() : ''; },
      // On unless the reader turned it off, like every tile that shipped after
      // the original board. Whether there is anything to draw is a separate
      // question, and the server answers that one, see renderCipStatus.
      cipStatus: function () { return show.cipStatus !== false ? renderCipStatus() : ''; },
      // Both work tiles live behind the Workflows section's own capability:
      // every row they draw opens onto a page a client account cannot reach.
      requests: function () {
        return show.requests !== false && canReach('workflows.view') ? renderRequests() : '';
      },
      comments: function () {
        return show.comments !== false && canReach('workflows.view') ? renderComments() : '';
      },
    };
    var drawn = tileOrder().map(function (id) {
      return { id: id, html: renderers[id] ? renderers[id]() : '' };
    }).filter(function (t) { return t.html; });
    return pinCipSecond(drawn).map(function (t) { return t.html; }).join('');
  }

  // The Pre-Approval Applications card is always the second tile shown,
  // whatever order the board was saved in.
  function pinCipSecond(drawn) {
    var cip = drawn.filter(function (t) { return t.id === 'cipStatus'; })[0];
    if (!cip) return drawn;
    var rest = drawn.filter(function (t) { return t !== cip; });
    return rest.slice(0, 1).concat([cip], rest.slice(1));
  }

  /*
   * The staff answer this listener has already acted on.
   *
   * TMACurrentUser fans out to its listeners from paint(), and paint() runs on
   * every `tma:view-rendered`, so this fired on *every* navigation back to the
   * Dashboard, not only when identity arrived. Each firing force-refreshed the
   * Default Folders strip, which is what emptied every card on the way in. What
   * the listener is actually for is the one-time race where /me answers after
   * the first mount, so it now compares answers and does nothing when the
   * answer has not moved.
   */
  var staffAnswerActedOn = null;

  function bindStaffUserListener() {
    if (homeStaffUserBound) return;
    if (!window.TMACurrentUser || !window.TMACurrentUser.onChange) return;
    homeStaffUserBound = true;
    window.TMACurrentUser.onChange(function () {
      var mountEl = document.querySelector('[data-view="dashboard"] [data-portal-mount]');
      if (!mountEl || !mountEl.isConnected) return;

      var answer = isStaffUser();
      var settled = answer === staffAnswerActedOn;
      staffAnswerActedOn = answer;

      // /me often arrives after the first dashboard mount. If we previously
      // concluded "not staff" before identity was known, retry.
      if (homeStaff && homeStaff.staff === false && answer) {
        homeStaffLoaded = false;
        homeStaff = null;
      }
      // Re-fetch default folders once identity is *newly* known, the first
      // load may have raced ahead of /me and skipped staff-only chrome. A /me
      // that says the same thing as last time changes nothing on this board,
      // and a strip that has not loaded yet reads the identity when it does.
      var lib = window.TMAPortalHomeLibrary;
      if (!settled && answer && lib && lib.refresh && lib.state && lib.state.loaded) {
        lib.refresh();
      }
      // The board in flight is the staff request; a second one beside it
      // would answer the same question twice.
      if ((!homeStaffLoaded || (answer && (!homeStaff || !homeStaff.staff))) && !boardInflight() && !bootOpen()) {
        loadHomeStaff(mountEl);
      } else if (!settled) {
        scheduleRender(mountEl);
      }
    });
  }

  /* Everything the board draws for one person. A poll that returns the same
     presence and the same work plan must not redraw thirty avatars. */
  function staffSignature(payload) {
    if (!payload) return '';
    if (payload.staff === false) return 'client';
    return (payload.employees || []).map(function (p) {
      var work = p.workStatus || {};
      return [
        p.id, p.online ? 1 : 0, p.lastSeen || '', p.lastSeenAt || '',
        p.status || '', p.statusLabel || '', p.statusSource || '',
        p.name || '', p.avatar || '', work.status || '', work.label || '',
      ].join(':');
    }).join('|');
  }

  if (!window._tmaHomePresenceBound) {
    window._tmaHomePresenceBound = true;
    document.addEventListener('tma:presence-status', function (ev) {
      var p = ev.detail;
      if (!p || !homeStaff || !homeStaff.employees) return;
      var before = staffSignature(homeStaff);
      homeStaff.employees = homeStaff.employees.map(function (person) {
        if (person.id !== p.userId) return person;
        if (window.TMAPresence && window.TMAPresence.applyRemoteToPerson) {
          return window.TMAPresence.applyRemoteToPerson(person, p);
        }
        person.online = typeof p.online === 'boolean' ? p.online : p.status !== 'offline';
        person.statusLabel = p.label;
        return person;
      });
      if (staffSignature(homeStaff) !== before) scheduleRender();
    });
  }

  function loadHomeStaff(el, opts) {
    opts = opts || {};
    bindStaffUserListener();

    // Only skip the network call when we already know this account is a client.
    // If /me has not loaded yet, still ask the server, the session knows.
    if (isStaffUser() === false) {
      homeStaffLoaded = true;
      homeStaff = { staff: false, employees: [] };
      return;
    }
    if (homeStaffInflight) return;

    var before = staffSignature(homeStaff);

    homeStaffInflight = fetch('/portal/dashboard/staff', {
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    }).then(function (r) { return r.ok ? r.json() : null; })
      .catch(function () { return null; })
      .then(function (json) {
        homeStaffInflight = null;
        var wasLoaded = homeStaffLoaded;
        homeStaffLoaded = true;
        // A failed request must not permanently hide the widget for staff.
        if (json) {
          homeStaff = json;
          homeStaffAt = Date.now();
          homeReal.staff = true;
          keepWarm('staff', json);
        } else if (!homeStaff) {
          homeStaff = { staff: true, employees: [], error: true };
        }
        if ((!wasLoaded || staffSignature(homeStaff) !== before) && el && el.isConnected) {
          scheduleRender(el);
        }
      });

  }

  /*
   * Request Files, from the Dashboard shortcut.
   *
   * Hands straight over to the shared dialog (portal-file-requests.js) rather
   * than keeping the Dashboard's own version. That version asked for an email
   * address, wrote a line to the local activity log, said "File request sent"
   * and sent nothing, there was no request, no link and no destination behind
   * it. One implementation now serves all three entry points.
   */
  function requestFiles() {
    if (!window.TMAFileRequests) {
      ui().toastError('Request Files isn’t available right now.');
      return;
    }
    window.TMAFileRequests.open({
      onCreated: function () {
        // A request is not a file, so nothing on the board changes yet, but
        // the folder it points at is worth revalidating next time round.
        homeFilesAt = 0;
      },
    });
  }

  /* Share Files only. Request Files went to the real implementation above,
     which left this branch dead. */
  function shareFilesModal() {
    var s = data().state();
    ui().openModal({
      title: 'Share Files',
      body:
        ui().field('To (email address)', ui().input({ type: 'email', placeholder: 'client@example.com', attrs: 'data-home-share-to' })) +
        ui().field('Subject', ui().input({ placeholder: 'Files shared with you', attrs: 'data-home-share-subject' })) +
        '<div class="tma-portal-field"><span class="tma-portal-field__label">Message</span>' +
        '<textarea class="tma-portal-textarea" data-home-share-msg placeholder="Add a note (optional)"></textarea></div>' +
        '<div class="tma-portal-field"><span class="tma-portal-field__label">Files</span>' +
        s.recentFiles.map(function (f) {
          return '<label class="tma-portal-checkbox"><input type="checkbox" data-home-share-file value="' + ui().esc(f.id) + '"><span>' + ui().esc(f.name) + '</span></label>';
        }).join('') + '</div>' +
        '<div class="tma-portal-form-actions">' +
        ui().btn({ label: 'Share', attrs: 'data-home-share-send' }) +
        '</div>',
      onMount: function (host) {
        host.querySelector('[data-home-share-send]').addEventListener('click', function () {
          var to = host.querySelector('[data-home-share-to]').value.trim();
          if (!to) { host.querySelector('[data-home-share-to]').focus(); return; }
          data().logNotification('Files shared with ' + to, to);
          data().logBackgroundOp('Share files (' + to + ')');
          ui().closeModal();
          ui().toast('Files shared');
        });
      },
    });
  }

  function newUserFoldersModal(rerender) {
    ui().openModal({
      title: 'Create New User Personal Folders',
      body:
        '<p>Creates an employee account with its own personal folders.</p>' +
        ui().field('First name', ui().input({ attrs: 'data-home-nu-first' })) +
        ui().field('Last name', ui().input({ attrs: 'data-home-nu-last' })) +
        ui().field('Email address', ui().input({ type: 'email', attrs: 'data-home-nu-email' })) +
        '<div class="tma-portal-form-actions">' + ui().btn({ label: 'Create', attrs: 'data-home-nu-create' }) + '</div>',
      onMount: function (host) {
        host.querySelector('[data-home-nu-create]').addEventListener('click', function () {
          var s = data().state();
          var first = host.querySelector('[data-home-nu-first]').value.trim();
          var last = host.querySelector('[data-home-nu-last]').value.trim();
          var email = host.querySelector('[data-home-nu-email]').value.trim();
          if (!first || !email) { host.querySelector(first ? '[data-home-nu-email]' : '[data-home-nu-first]').focus(); return; }
          if (s.employees.length >= s.trial.employeeLimit) {
            ui().closeModal();
            ui().toast('Employee limit reached - upgrade to add more users');
            return;
          }
          s.employees.push({
            id: data().uid('emp'), firstName: first, lastName: last, email: email,
            company: s.branding.accountName, lastLogin: '-', admin: false,
          });
          s.folders.personal.push({ id: data().uid('folder'), name: first + ' ' + last, kind: 'folder', items: 0, created: data().shortDate() });
          data().save();
          data().logNotification('Welcome email sent to ' + email, email);
          ui().closeModal();
          ui().toast('User personal folders created');
          rerender();
        });
      },
    });
  }

  var DASH_TILES = [
    { id: 'recentFiles', label: 'Recent Files', desc: 'Files you last accessed across all of your devices.', preview: 'files' },
    { id: 'email', label: 'Recent Email', desc: 'Your latest inbox messages, ready to open.', preview: 'email', cap: 'mail.use' },
    { id: 'messages', label: 'Messages', desc: 'Your five most recent chats, with unread counts.', preview: 'messages' },
    { id: 'shortcuts', label: 'Shortcuts', desc: 'Frequently used actions, as well as quick access to certain folders.', preview: 'shortcuts' },
    { id: 'employees', label: 'People', desc: 'Who is online across the portal - staff and clients.', preview: 'employees', staffOnly: true },
    { id: 'favorites', label: 'Favorites', desc: 'Files and folders you marked as favorite.', preview: 'favorites' },
    { id: 'road', label: 'Upcoming Events', desc: 'Upcoming events for the selected day.', preview: 'road' },
    /*
     * staffOnly keeps People out of the Edit Dashboard list for a client
     * account. CIP is a different question: a Service Provider contact is a
     * client account and still gets this card, so the editor asks `card`
     * rather than staffhood. Without the flag, every client would be offered a
     * tile that would never appear; without the server's answer, a staff
     * member without CIP gets an empty panel.
     */
    { id: 'cipStatus', label: 'CIP Applications', desc: 'Pre-approval and post-approval counts by stage, switched from the card.', preview: 'cip', cipCard: true },
    { id: 'requests', label: 'Requests', desc: 'Reviews, approvals and signatures waiting on you.', preview: 'requests', cap: 'workflows.view' },
    { id: 'comments', label: 'Comments', desc: 'Recent discussion on files. Administrators see every thread; everyone else sees what involves them.', preview: 'comments', cap: 'workflows.view' },
  ];

  // Shipped default board (3 equal columns, masonry):
  //   Recent Files → Favorites
  //   Recent Email → What's on the road?
  //   CIP Applications → Shortcuts → People
  // Messages, Requests and Comments then land in whichever column is shortest,
  // in that order — they are listed last so adding them left the three columns
  // above exactly where the board already had them.
  var DEFAULT_TILE_ORDER = [
    'recentFiles', 'email', 'cipStatus', 'favorites', 'road',
    'shortcuts', 'employees', 'messages', 'requests', 'comments',
  ];

  // Every tile is one column of the 3-up board, nothing spans full width.
  var TILE_SPAN = {
    recentFiles: 'third',
    favorites: 'third',
    employees: 'third',
    email: 'third',
    messages: 'third',
    shortcuts: 'third',
    road: 'third',
    cipStatus: 'third',
    requests: 'third',
    comments: 'third',
  };

  var TILE_GAP = 20;

  function homeGridCols(width) {
    if (width < 700) return 1;
    if (width < 1100) return 2;
    return 3;
  }

  function tileWidthFrac(span, cols) {
    if (span === 'full' || cols <= 1) return 1;
    return 1 / cols;
  }

  /*
   * Kept fractional on purpose. Rounding each column up made the columns no
   * longer fit the container they were derived from, at 1152px wide, three
   * 370.67px columns became 371px each and the last one no longer passed the
   * `x + w <= containerWidth` test in packHomeTiles. The tile fell back to an
   * earlier column and the board rendered a whole empty column on the right,
   * at every container width that doesn't divide evenly.
   */
  function fractionToPx(frac, containerWidth, gap, cols) {
    if (frac >= 0.999) return containerWidth;
    var colW = (containerWidth - gap * (cols - 1)) / cols;
    var spanCols = Math.max(1, Math.round(frac * cols));
    return spanCols * colW + (spanCols - 1) * gap;
  }

  function rectsOverlap(a, b, gap) {
    return !(
      a.x + a.w + gap <= b.x ||
      b.x + b.w + gap <= a.x ||
      a.y + a.h + gap <= b.y ||
      b.y + b.h + gap <= a.y
    );
  }

  /* Skyline masonry: place each tile at the highest (lowest y) leftmost slot.
   * Column stacks for the default board:
   *   favorites → recentFiles, road → email,
   *   shortcuts → cipStatus, employees → shortcuts. */
  var TILE_STACK_UNDER = {
    favorites: 'recentFiles',
    road: 'email',
    shortcuts: 'cipStatus',
    employees: 'shortcuts',
  };

  function packHomeTiles(items, containerWidth, gap) {
    var placed = [];
    items.forEach(function (item) {
      var w = item.wPx;
      var h = item.h;
      var candidates = [0];
      placed.forEach(function (p) {
        candidates.push(p.x + p.w + gap);
      });
      candidates = candidates.filter(function (x, i, arr) {
        return arr.indexOf(x) === i && x >= 0 && x + w <= containerWidth + 0.5;
      }).sort(function (a, b) { return a - b; });
      if (!candidates.length) {
        w = Math.min(w, containerWidth);
        candidates = [0];
      }

      var preferX = null;
      // A column the reader dragged this widget into wins over the defaults.
      if (item.prefX != null && item.prefX + w <= containerWidth + 0.5) {
        preferX = item.prefX;
        if (candidates.indexOf(preferX) === -1) candidates.unshift(preferX);
      }
      var stackUnder = preferX == null && TILE_STACK_UNDER[item.id];
      if (stackUnder) {
        for (var r = 0; r < placed.length; r++) {
          if (placed[r].id === stackUnder) {
            preferX = placed[r].x;
            if (candidates.indexOf(preferX) === -1) candidates.unshift(preferX);
            break;
          }
        }
      }

      var best = null;
      candidates.forEach(function (x) {
        var y = 0;
        var guard = 0;
        while (guard++ < 200) {
          var hit = null;
          for (var i = 0; i < placed.length; i++) {
            var p = placed[i];
            if (rectsOverlap({ x: x, y: y, w: w, h: h }, p, gap)) {
              hit = p;
              break;
            }
          }
          if (!hit) break;
          y = hit.y + hit.h + gap;
        }
        var prefer = preferX != null && Math.abs(x - preferX) < 1;
        if (
          !best ||
          (prefer && !(preferX != null && Math.abs(best.x - preferX) < 1)) ||
          (prefer === (preferX != null && Math.abs(best.x - preferX) < 1) &&
            (y < best.y || (y === best.y && x < best.x)))
        ) {
          best = { id: item.id, x: x, y: y, w: w, h: h, listSpace: item.listSpace || 0 };
        }
      });
      placed.push(best);
    });
    return placed;
  }

  function px(value) {
    var n = parseFloat(value);
    return isFinite(n) ? n : 0;
  }

  /* Padding, headings and gaps around `target`, not including target itself.
     A stretched ancestor is not added: only the pieces that stay when the
     card hugs its content. */
  function chromeOutside(root, target) {
    if (!root || root === target) return 0;
    var cs = getComputedStyle(root);
    var total = px(cs.paddingTop) + px(cs.paddingBottom);
    var gap = px(cs.rowGap);
    var kids = [];
    Array.prototype.forEach.call(root.children, function (child) {
      var ccs = getComputedStyle(child);
      if (ccs.display === 'none' || ccs.position === 'absolute' || ccs.position === 'fixed') return;
      kids.push(child);
    });
    kids.forEach(function (child) {
      var ccs = getComputedStyle(child);
      var margin = px(ccs.marginTop) + px(ccs.marginBottom);
      if (child === target) {
        total += margin;
        return;
      }
      if (target && child.contains(target)) {
        total += chromeOutside(child, target) + margin;
        return;
      }
      total += child.getBoundingClientRect().height + margin;
    });
    if (kids.length > 1) total += gap * (kids.length - 1);
    return total;
  }

  /* The height of an element's children, ignoring a flex parent that has
     been stretched taller than those children. */
  function stackedHeight(el) {
    var cs = getComputedStyle(el);
    var h = px(cs.paddingTop) + px(cs.paddingBottom);
    var gap = px(cs.rowGap);
    var n = 0;
    Array.prototype.forEach.call(el.children, function (child) {
      var ccs = getComputedStyle(child);
      if (ccs.display === 'none' || ccs.position === 'absolute' || ccs.position === 'fixed') return;
      h += child.getBoundingClientRect().height + px(ccs.marginTop) + px(ccs.marginBottom);
      n += 1;
    });
    if (n > 1) h += gap * (n - 1);
    return h;
  }

  /* A list tile: the card is the frame plus a whole number of rows, capped
     at the window that list is meant to show. Returns null when there is
     nothing to measure yet (a skeleton, or a row that has not been laid out). */
  function fitListTile(node) {
    var spec = LIST_FIT[node.getAttribute('data-tile-id')];
    if (!spec) return null;
    var list = node.querySelector(spec.list);
    if (!list) return null;
    var rows = list.querySelectorAll(spec.row);
    if (!rows.length) return null;
    var count = Math.min(spec.cap, rows.length);
    var gap = px(getComputedStyle(list).rowGap);
    var stack = 0;
    for (var i = 0; i < count; i++) {
      var rowH = rows[i].getBoundingClientRect().height;
      if (rowH < 8) return null;
      stack += rowH;
      if (i) stack += gap;
    }
    var listSpace = Math.ceil(stack + px(getComputedStyle(list).paddingTop) + px(getComputedStyle(list).paddingBottom));
    return {
      height: Math.ceil(chromeOutside(node, list) + listSpace),
      listSpace: listSpace,
    };
  }

  /* Shortcuts, the CIP card, and a list that has a note instead of rows.
     The card ends where the content ends. */
  function hugTile(node) {
    var card = node.querySelector('.tma-portal-cip-card, .tma-portal-shortcuts');
    if (card) {
      var cardH = card.getBoundingClientRect().height;
      if (cardH < 8) return null;
      return { height: Math.ceil(chromeOutside(node, card) + cardH), listSpace: 0 };
    }
    var listSpec = LIST_FIT[node.getAttribute('data-tile-id')];
    var list = listSpec && node.querySelector(listSpec.list);
    if (list) {
      var inner = stackedHeight(list);
      if (inner < 8) return null;
      var listSpace = Math.ceil(inner);
      return {
        height: Math.ceil(chromeOutside(node, list) + listSpace),
        listSpace: listSpace,
      };
    }
    var body = node.querySelector('.tma-portal-panel__body');
    if (!body) return null;
    var stacked = stackedHeight(body);
    if (stacked < 8) return null;
    return { height: Math.ceil(chromeOutside(node, body) + stacked), listSpace: 0 };
  }

  /*
   * A tile's height for the pack, and the list height that goes with it.
   *
   * Measured from the rows on screen, so a fluid title line or a wider
   * viewport cannot leave the card a few pixels short of a row — which is
   * a whole row cut off and a blank band under the rest, because the lists
   * round down. A card that is not a list (Shortcuts, CIP) is as tall as
   * its content. The slot is only the skeleton, before there are rows.
   */
  function measureTile(grid, node, packed) {
    var id = node.getAttribute('data-tile-id');
    var busy = node.getAttribute('aria-busy') === 'true';
    if (busy && TILE_SLOT[id] && id !== 'cipStatus') {
      return { height: TILE_SLOT[id], listSpace: 0 };
    }

    var fit = fitListTile(node);
    if (fit) return fit;

    var hugged = hugTile(node);
    if (hugged && (id === 'cipStatus' || id === 'shortcuts' || !TILE_SLOT[id])) return hugged;
    if (hugged && TILE_SLOT[id] && !(LIST_FIT[id] && node.querySelector(LIST_FIT[id].row))) return hugged;

    if (TILE_SLOT[id]) return { height: TILE_SLOT[id], listSpace: 0 };

    var known = grid._slots && grid._slots[id];
    if (known) return { height: known, listSpace: 0 };

    var h;
    if (!packed) {
      h = node.getBoundingClientRect().height;
    } else {
      var body = node.querySelector('.tma-portal-panel__body');
      h = body
        ? body.scrollHeight + (node.getBoundingClientRect().height - body.getBoundingClientRect().height)
        : node.scrollHeight;
    }
    h = Math.max(120, Math.ceil(h));
    grid._slots = grid._slots || {};
    grid._slots[id] = h;
    return { height: h, listSpace: 0 };
  }

  /*
   * Tell each tile, in pixels, how much room its body actually has.
   *
   * The lists round their height down to whole rows so the tile never cuts
   * one in half, and rounding needs a length to round. A percentage cannot
   * be that length: `round(down, 100%, row)` on the body resolves its 100%
   * against the tile's padding box — the whole card, head and padding
   * included — so it rounds a number larger than the body will ever get and
   * comes out a no-op; on an inner list the 100% is the body's height
   * *before* max-height applies, which is circular, and CSS drops it the
   * same way. Subtracting a written-down chrome instead is what this used to
   * do, and it double-counted: `100% - 58.2px` took the head off a figure
   * the padding was never in, and Recent Files lost exactly one 70px row
   * while 70px of card sat blank under it.
   *
   * So the one place that knows the tile's height measures the chrome around
   * the body and publishes the remainder. Everything is read before anything
   * is written, in one pass each, so this adds no layout thrash to the pack.
   */
  function publishBodySpace(nodes, byId) {
    var reads = nodes.map(function (node) {
      var p = byId[node.getAttribute('data-tile-id')];
      if (!p) return null;
      // The panel body on every tile but the road one, which stacks its own
      // block in the same place; both are the flex child that gets the rest.
      var body = node.querySelector('.tma-portal-panel__body')
        || node.querySelector('.tma-dash__overview-block--road');
      if (!body || body.parentElement !== node) return null;
      var cs = getComputedStyle(node);
      // Everything the tile spends before the body: its own padding, each
      // sibling the body sits under, and the flex gap between them all.
      var chrome = (parseFloat(cs.paddingTop) || 0) + (parseFloat(cs.paddingBottom) || 0);
      var gap = parseFloat(cs.rowGap) || 0;
      var siblings = 0;
      Array.prototype.forEach.call(node.children, function (child) {
        if (child === body) return;
        if (getComputedStyle(child).display === 'none') return;
        chrome += child.getBoundingClientRect().height;
        siblings += 1;
      });
      chrome += gap * siblings;

      /*
       * Rounded up to the pixel, and this is the whole of why it is not a
       * raw measurement. The chrome is measured at subpixel precision — a
       * head whose line box is 18.203125px — so the space came out 407.797
       * where six 58px rows and their five 12px gaps need 408. Two tenths
       * of a pixel short, and round(down, …) does not lose two tenths: it
       * drops to the multiple below and loses the entire sixth row, which
       * is the 70px of blank card this whole thing was reported for.
       *
       * Ceil rather than a fudge factor: the fractional pixel is an artifact
       * of measuring, the row stack underneath is whole pixels, and a box
       * one pixel taller than its rows cannot cut one.
       */
      return { node: node, space: Math.max(0, Math.ceil(p.h - chrome)) };
    });

    reads.forEach(function (r) {
      if (!r) return;
      r.node.style.setProperty('--tma-tile-body-space', r.space + 'px');
    });
  }

  /*
   * Masonry, with a level foot. Tiles keep their own heights, so the board
   * staggers instead of reading as a grid; then every tile with nothing under
   * it stretches to the board's bottom edge, so the last card in each column
   * ends on the same line. A tile with a card under it only closes any hole
   * between them. A list that grew drops its content-sized cap so the body
   * fills the card.
   */
  function alignHomeTileBottoms(placed, gap) {
    if (!placed.length) return;

    var maxBottom = 0;
    placed.forEach(function (p) {
      if (p.y + p.h > maxBottom) maxBottom = p.y + p.h;
    });

    placed.forEach(function (p) {
      var below = null;
      placed.forEach(function (q) {
        if (q === p || q.y <= p.y + 0.5) return;
        var overlaps = q.x < p.x + p.w - 0.5 && q.x + q.w > p.x + 0.5;
        if (overlaps && (!below || q.y < below.y)) below = q;
      });
      var target = below ? below.y - gap - p.y : maxBottom - p.y;
      if (target - p.h > 1) {
        p.h = target;
        p.listSpace = 0;
      }
    });
  }

  function layoutHomeMasonry(grid, pass) {
    if (!grid) return;
    var width = grid.clientWidth || grid.offsetWidth;
    if (width < 40) return;

    var nodes = Array.prototype.slice.call(grid.querySelectorAll('[data-tile-id]'));
    if (!nodes.length) {
      grid.style.height = '0px';
      grid.classList.remove('is-packed');
      return;
    }

    var cols = homeGridCols(width);
    var gap = TILE_GAP;
    var packed = grid.classList.contains('is-packed');

    // Read every card before writing any of them. Dropping is-packed to
    // measure would paint a frame of the CSS grid and shift the board.
    var chosenCols = data().state().dashboardTileColumns || {};
    var items = nodes.map(function (node) {
      var id = node.getAttribute('data-tile-id');
      var span = node.getAttribute('data-tile-span') || 'third';
      var frac = tileWidthFrac(span, cols);
      var wPx = fractionToPx(frac, width, gap, cols);
      var measured = measureTile(grid, node, packed);
      var col = chosenCols[id];
      var prefX = cols > 1 && span !== 'full' && typeof col === 'number' && col < cols
        ? col * ((width - gap * (cols - 1)) / cols + gap) : null;
      return { id: id, wPx: wPx, h: measured.height, listSpace: measured.listSpace, node: node, prefX: prefX };
    });

    var placed = packHomeTiles(items, width, gap);
    alignHomeTileBottoms(placed, gap);

    var maxBottom = 0;
    placed.forEach(function (p) {
      if (p.y + p.h > maxBottom) maxBottom = p.y + p.h;
    });

    var byId = {};
    placed.forEach(function (p) { byId[p.id] = p; });

    nodes.forEach(function (node) {
      var id = node.getAttribute('data-tile-id');
      var p = byId[id];
      if (!p) return;
      node.style.left = p.x + 'px';
      node.style.top = p.y + 'px';
      node.style.width = p.w + 'px';
      node.style.height = p.h + 'px';
      // The skeleton's min-height would otherwise hold a short card open.
      node.style.minHeight = p.h + 'px';
      if (p.listSpace) node.style.setProperty('--tma-tile-list-space', p.listSpace + 'px');
      else node.style.removeProperty('--tma-tile-list-space');
    });

    publishBodySpace(nodes, byId);

    grid.style.height = maxBottom + 'px';
    grid.classList.add('is-packed');
    // Width is applied above. The road card's padding and title are container
    // queries, so they are only the size we measured once that width is on
    // the card. One more pass, and then it matches.
    if ((pass || 0) < 1 && tileMetricsDrifted(grid)) {
      layoutHomeMasonry(grid, 1);
      return;
    }
    grid._masonryWidth = width;
    grid._masonrySig = masonrySignature(grid);
  }

  /* What the pack depends on: which tiles, in what order, at what width.
     A content change that does not move those still repacks, through
     tileMetricsDrifted, because the card is now as tall as its rows. */
  function masonrySignature(grid) {
    var ids = Array.prototype.map.call(
      grid.querySelectorAll('[data-tile-id]'),
      function (n) { return n.getAttribute('data-tile-id'); }
    ).join('|');
    return ids + '@' + Math.round(grid.clientWidth || 0);
  }

  /*
   * Pack the board, now, if anything the pack depends on has changed.
   *
   * Synchronous on purpose: it runs right after the morph, inside the same
   * task, so the CSS-grid fallback is never painted; a frame of it was a
   * shift of its own. Inside the boot window the first pack is the only
   * one, whatever arrives, the geometry is the same by construction, and
   * the board is left alone until settleBoot() renders once more. A hidden
   * view measures 0px wide and is skipped; the return to it packs.
   */
  /* True when a card's content no longer fits the height it was packed at.
     Row counts and the CIP card change without the tile set or the width
     changing, and those are what the signature is. */
  function tileMetricsDrifted(grid) {
    var nodes = grid.querySelectorAll('[data-tile-id]');
    var packed = grid.classList.contains('is-packed');
    for (var i = 0; i < nodes.length; i++) {
      var want = measureTile(grid, nodes[i], packed).height;
      var have = parseFloat(nodes[i].style.height) || 0;
      if (Math.abs(want - have) > 1) return true;
    }
    return false;
  }

  /*
   * Press and hold a widget (TILE_HOLD_MS) to drag it, across columns too.
   * Dropped on a widget it goes above or below it, by which half it is over;
   * dropped in empty space it goes last in that column. The board repacks as
   * it moves, still masonry with level feet, and the order and columns are
   * saved like the editor's. A quick press, a press on a link or button, or
   * moving before the hold (a scroll) does nothing. The CIP widget stays
   * pinned second, so it does not lift.
   */
  var TILE_HOLD_MS = 250;
  var TILE_HOLD_SLOP = 6;

  function wireTileDrag(grid) {
    if (!grid || grid._tileDragWired) return;
    grid._tileDragWired = true;
    var hold = null;
    var drag = null;
    var frame = 0;

    var cancelHold = function () {
      if (hold) clearTimeout(hold.timer);
      hold = null;
      grid.classList.remove('is-holding');
    };

    var columnsOf = function () {
      var width = grid.clientWidth || grid.offsetWidth;
      var cols = homeGridCols(width);
      return { cols: cols, colW: (width - TILE_GAP * (cols - 1)) / cols };
    };

    var colAt = function (x, c) {
      return Math.max(0, Math.min(c.cols - 1, Math.floor(x / (c.colW + TILE_GAP))));
    };

    var follow = function () {
      var g = grid.getBoundingClientRect();
      var left = drag.x - drag.gx - g.left;
      var top = drag.y - drag.gy - g.top;
      drag.tile.style.transform = 'translate3d(' + (left - parseFloat(drag.tile.style.left || 0)) + 'px,' +
        (top - parseFloat(drag.tile.style.top || 0)) + 'px,0) scale(1.02)';
    };

    var target = function () {
      var g = grid.getBoundingClientRect();
      var px = drag.x - g.left;
      var py = drag.y - g.top;
      var c = columnsOf();
      var tiles = Array.prototype.slice.call(grid.querySelectorAll(':scope > [data-tile-id]'));
      var over = null;
      tiles.forEach(function (t) {
        if (t === drag.tile) return;
        var l = parseFloat(t.style.left), tp = parseFloat(t.style.top);
        if (px >= l && px <= l + t.offsetWidth && py >= tp && py <= tp + t.offsetHeight) over = t;
      });
      if (over) {
        return { col: colAt(parseFloat(over.style.left) + 4, c), ref: over, before: py < parseFloat(over.style.top) + over.offsetHeight / 2 };
      }
      var col = colAt(px, c);
      var inCol = tiles.filter(function (t) { return t !== drag.tile && colAt(parseFloat(t.style.left) + 4, c) === col; });
      return { col: col, ref: inCol[inCol.length - 1] || null, before: false };
    };

    var step = function () {
      frame = 0;
      if (!drag) return;
      var t = target();
      var key = t.col + ':' + (t.ref ? t.ref.getAttribute('data-tile-id') : '-') + ':' + t.before;
      if (key !== drag.key) {
        drag.key = key;
        var s = data().state();
        var span = drag.tile.getAttribute('data-tile-span') || 'third';
        if (span !== 'full' && columnsOf().cols > 1) {
          s.dashboardTileColumns = Object.assign({}, s.dashboardTileColumns || {});
          s.dashboardTileColumns[drag.tile.getAttribute('data-tile-id')] = t.col;
        }
        if (t.ref) grid.insertBefore(drag.tile, t.before ? t.ref : t.ref.nextSibling);
        // The CIP widget holds second place, as pinCipSecond draws it.
        var cip = grid.querySelector(':scope > [data-tile-id="cipStatus"]');
        var rest = grid.querySelectorAll(':scope > [data-tile-id]:not([data-tile-id="cipStatus"])');
        if (cip && rest.length) grid.insertBefore(cip, rest[1] || null);
        layoutHomeMasonry(grid);
      }
      follow();
    };

    var lift = function () {
      var tile = hold.tile;
      var r = tile.getBoundingClientRect();
      drag = { tile: tile, gx: hold.x - r.left, gy: hold.y - r.top, pointerId: hold.pointerId, x: hold.x, y: hold.y, key: '' };
      hold = null;
      if (window.getSelection) window.getSelection().removeAllRanges();
      tile.classList.add('is-lifted');
      grid.classList.add('is-dragging');
      try { tile.setPointerCapture(drag.pointerId); } catch (e) { /* not capturable */ }
      follow();
    };

    grid.addEventListener('pointerdown', function (e) {
      if (e.button !== 0 || drag) return;
      var tile = e.target.closest('[data-tile-id]');
      if (!tile || !grid.classList.contains('is-packed') || tile.getAttribute('data-tile-id') === 'cipStatus') return;
      if (e.target.closest('a, button, input, select, textarea, [role="button"], [contenteditable]')) return;
      cancelHold();
      // No text gets selected while the press might become a drag.
      grid.classList.add('is-holding');
      hold = { tile: tile, x: e.clientX, y: e.clientY, pointerId: e.pointerId };
      hold.timer = setTimeout(lift, TILE_HOLD_MS);
    });

    grid.addEventListener('pointermove', function (e) {
      if (hold) {
        if (Math.abs(e.clientX - hold.x) > TILE_HOLD_SLOP || Math.abs(e.clientY - hold.y) > TILE_HOLD_SLOP) cancelHold();
        return;
      }
      if (!drag) return;
      e.preventDefault();
      drag.x = e.clientX;
      drag.y = e.clientY;
      // Once a frame, however fast the pointer reports.
      if (!frame) frame = requestAnimationFrame(step);
    });

    var drop = function () {
      cancelHold();
      if (!drag) return;
      if (frame) { cancelAnimationFrame(frame); frame = 0; }
      var tile = drag.tile;
      drag = null;
      // Glides into its place rather than snapping there.
      tile.classList.add('is-settling');
      tile.classList.remove('is-lifted');
      tile.style.transform = '';
      setTimeout(function () { tile.classList.remove('is-settling'); grid.classList.remove('is-dragging'); }, 320);
      var s = data().state();
      var shown = Array.prototype.map.call(grid.querySelectorAll(':scope > [data-tile-id]'), function (n) {
        return n.getAttribute('data-tile-id');
      });
      // The hidden tiles keep their places after the ones on the board.
      s.dashboardTileOrder = shown.concat(tileOrder().filter(function (id) { return shown.indexOf(id) === -1; }));
      data().save();
      queueLayoutServerSave();
    };
    grid.addEventListener('pointerup', drop);
    grid.addEventListener('pointercancel', drop);
    grid.addEventListener('contextmenu', function (e) { if (drag || hold) e.preventDefault(); });
    grid.addEventListener('selectstart', function (e) { if (drag || hold) e.preventDefault(); });
  }

  function packHome(root) {
    var grid = root.querySelector('.tma-portal-home-grid');
    if (!grid) return;
    wireTileDrag(grid);
    var width = grid.clientWidth || 0;
    if (width < 40) return;
    var packed = grid.classList.contains('is-packed');
    if (packed && bootOpen()) return;
    if (packed && grid._masonrySig === masonrySignature(grid) && !tileMetricsDrifted(grid)) return;
    layoutHomeMasonry(grid);
    watchHomeWidth(grid);
  }

  /* A resize is the one thing that changes the pack without a render, and
     it is coalesced to one pack per frame. */
  function watchHomeWidth(grid) {
    if (grid._masonryRo || typeof ResizeObserver === 'undefined') return;
    var timer = null;
    grid._masonryRo = new ResizeObserver(function () {
      if (timer) return;
      timer = requestAnimationFrame(function () {
        timer = null;
        var w = grid.clientWidth || 0;
        if (w < 40 || Math.abs((grid._masonryWidth || 0) - w) < 1) return;
        layoutHomeMasonry(grid);
      });
    });
    grid._masonryRo.observe(grid);
  }

  /* true = staff, false = client, null = /me not loaded yet.

     The answer is the server's: /me already reports isStaff from
     App\Support\Access\Role, which knows about the officer account types and
     their legacy spellings. Reading accountType against a hand-written pair of
     type names, as this did, filed every CRO / Reviewing officer under
     "client" and hid the staff half of the home. */
  function isStaffUser() {
    var me = window.TMACurrentUser && window.TMACurrentUser.get();
    if (!me) return null;
    return !!(me.isAdmin || me.isStaff);
  }

  function isAdminUser() {
    var me = window.TMACurrentUser && window.TMACurrentUser.get();
    return !!(me && me.isAdmin);
  }

  var layoutHydrated = false;
  var layoutSaveTimer = null;

  function panelHead(title, meta, extra) {
    return '<div class="tma-portal-panel__head">' +
      '<h2 class="tma-portal-panel__title">' + ui().esc(title) + '</h2>' +
      (meta ? '<span class="tma-portal-panel__meta">' + ui().esc(meta) + '</span>' : '') +
      (extra || '') +
      '</div>';
  }

  function tileAttrs(id) {
    var span = TILE_SPAN[id] || 'third';
    return ' data-tile-id="' + id + '" data-tile-span="' + span + '"';
  }

  function tileShell(id, key, aria, headHtml, bodyHtml, extraClass, busy) {
    var span = TILE_SPAN[id] || 'third';
    var spanClass = span === 'full' ? ' tma-portal-tile--full' : ' tma-portal-tile--third';
    // The slot, so the tile is that tall before the pack as well as after
    // it, and a loading tile and the tile it becomes are the same box.
    var slot = TILE_SLOT[id];
    return '<section class="tma-portal-panel tma-portal-tile' + spanClass + (extraClass ? ' ' + extraClass : '') + '"' +
      tileAttrs(id) +
      ' data-key="' + key + '"' +
      ' aria-label="' + ui().esc(aria) + '"' +
      (slot ? ' style="min-height:' + slot + 'px"' : '') +
      (busy ? ' aria-busy="true"' : '') + '>' +
      headHtml +
      '<div class="tma-portal-panel__body">' + bodyHtml + '</div>' +
      '</section>';
  }

  function prefXsrf() {
    var m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : '';
  }

  function layoutPayload() {
    return {
      dashboardTiles: tilesVisibilityPayload(),
      dashboardLayout: {
        order: tileOrder(),
        columns: data().state().dashboardTileColumns || {},
      },
      dashboardWorkflowStrip: data().state().dashboardWorkflowStrip !== false,
      dashboardCipView: cipViewMode(),
    };
  }

  function tilesVisibilityPayload() {
    var show = tiles();
    var out = {};
    DEFAULT_TILE_ORDER.forEach(function (id) {
      if (show[id] == null) out[id] = true;
      else out[id] = !!show[id];
    });
    return out;
  }

  function queueLayoutServerSave() {
    if (layoutSaveTimer) clearTimeout(layoutSaveTimer);
    layoutSaveTimer = setTimeout(flushLayoutServerSave, 350);
  }

  function flushLayoutServerSave() {
    layoutSaveTimer = null;
    fetch('/me/preferences', {
      method: 'PUT',
      credentials: 'same-origin',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-XSRF-TOKEN': prefXsrf(),
        'X-Requested-With': 'XMLHttpRequest',
      },
      body: JSON.stringify(layoutPayload()),
    }).catch(function () {});
  }

  function layoutSnapshot(s) {
    return JSON.stringify({
      tiles: s.dashboardTiles || {},
      order: s.dashboardTileOrder || [],
      columns: s.dashboardTileColumns || {},
      workflowStrip: s.dashboardWorkflowStrip !== false,
      cipView: s.dashboardCipView === 'list' ? 'list' : 'chart',
    });
  }

  // Bump when the shipped default board changes. Applies once per browser, then
  // the account save keeps every other browser in sync.
  // 16 re-applies CIP → Shortcuts after the server whitelist started accepting
  // cipStatus/messages (older saves had stripped them and put CIP at the end).
  // 17 adds the Requests and Comments tiles to boards saved before they existed.
  var DASHBOARD_LAYOUT_GEN = 17;

  function ensureLocalDefaultLayout() {
    var s = data().state();
    if (s.dashboardLayoutGen === DASHBOARD_LAYOUT_GEN) return false;

    s.dashboardTileSizes = {};
    s.dashboardTileOrder = DEFAULT_TILE_ORDER.slice();
    s.dashboardTiles = Object.assign({}, s.dashboardTiles || {}, {
      recentFiles: true, email: true, shortcuts: true, employees: true,
      favorites: true, road: true, messages: true, cipStatus: true,
      requests: true, comments: true,
    });
    delete s.dashboardTiles.tutorials;
    s.dashboardLayoutGen = DASHBOARD_LAYOUT_GEN;
    data().save();
    return true;
  }

  function hydrateLayoutFromServer(done) {
    if (layoutHydrated) {
      if (done) done(false);
      return;
    }
    var forcedDefault = ensureLocalDefaultLayout();
    fetch('/me/preferences', {
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    }).then(function (r) { return r.ok ? r.json() : null; })
      .catch(function () { return null; })
      .then(function (prefs) {
        layoutHydrated = true;
        if (!prefs) {
          if (forcedDefault) queueLayoutServerSave();
          if (done) done(forcedDefault);
          return;
        }
        var s = data().state();
        var before = layoutSnapshot(s);
        var serverOrder = prefs.dashboardLayout &&
          Array.isArray(prefs.dashboardLayout.order) &&
          prefs.dashboardLayout.order.length
          ? prefs.dashboardLayout.order
          : null;

        if (prefs.dashboardTiles && typeof prefs.dashboardTiles === 'object') {
          s.dashboardTiles = Object.assign({}, s.dashboardTiles || {}, prefs.dashboardTiles);
        }
        if (typeof prefs.dashboardWorkflowStrip === 'boolean') {
          s.dashboardWorkflowStrip = prefs.dashboardWorkflowStrip;
        }
        if (prefs.dashboardCipView === 'chart' || prefs.dashboardCipView === 'list') {
          s.dashboardCipView = prefs.dashboardCipView;
        }

        // After a layout-gen bump, keep the new defaults and push them to the account.
        // Otherwise the server order is the cross-browser source of truth.
        if (forcedDefault) {
          queueLayoutServerSave();
        } else if (serverOrder) {
          s.dashboardTileOrder = serverOrder.slice();
          var cols = prefs.dashboardLayout.columns;
          s.dashboardTileColumns = cols && typeof cols === 'object' && !Array.isArray(cols) ? Object.assign({}, cols) : {};
        }

        // Sizes are no longer used (fixed 2-column grid).
        s.dashboardTileSizes = {};

        var changed = forcedDefault || layoutSnapshot(s) !== before;
        if (changed) data().save();
        if (done) done(changed);
      });
  }

  // Persist layout immediately when leaving the page / tab so another browser
  // never races an in-flight debounced save.
  if (!window.__tmaHomeLayoutFlushBound) {
    window.__tmaHomeLayoutFlushBound = true;
    window.addEventListener('pagehide', function () {
      if (layoutSaveTimer) flushLayoutServerSave();
    });
    document.addEventListener('visibilitychange', function () {
      if (document.visibilityState === 'hidden' && layoutSaveTimer) flushLayoutServerSave();
    });
  }

  function tiles() {
    var s = data().state();
    if (!s.dashboardTiles) {
      s.dashboardTiles = {
        recentFiles: true, email: true, shortcuts: true, employees: true,
        favorites: true, road: true,
      };
      data().save();
    }
    if (s.dashboardTiles.employees == null) s.dashboardTiles.employees = true;
    if (s.dashboardTiles.email == null) s.dashboardTiles.email = true;
    if (s.dashboardTiles.messages == null) s.dashboardTiles.messages = true;
    if (s.dashboardTiles.road == null) s.dashboardTiles.road = true;
    if (s.dashboardTiles.cipStatus == null) s.dashboardTiles.cipStatus = true;
    if (s.dashboardTiles.requests == null) s.dashboardTiles.requests = true;
    if (s.dashboardTiles.comments == null) s.dashboardTiles.comments = true;
    return s.dashboardTiles;
  }

  function tileOrder() {
    var s = data().state();
    var order = Array.isArray(s.dashboardTileOrder) ? s.dashboardTileOrder.slice() : [];
    DEFAULT_TILE_ORDER.forEach(function (id) {
      if (order.indexOf(id) === -1) order.push(id);
    });
    return order.filter(function (id) {
      return DEFAULT_TILE_ORDER.indexOf(id) !== -1;
    });
  }

  function availableTiles() {
    // While /me is loading, keep staff-only tiles visible in the editor so an
    // admin does not see them disappear and reappear.
    var staff = isStaffUser();
    return DASH_TILES.filter(function (t) {
      if (t.cap && !canReach(t.cap)) return false;
      if (t.cipCard) return staff !== false || cipCardVisible(homeCip);
      return !t.staffOnly || staff !== false;
    });
  }

  function tilePreview(kind) {
    var inner = '';
    if (kind === 'files' || kind === 'favorites') {
      inner = '<span class="tma-portal-tilerow__preview-bar tma-portal-tilerow__preview-bar--title"></span>';
      for (var i = 0; i < 4; i++) {
        inner += '<span class="tma-portal-tilerow__preview-line">' +
          '<span class="tma-portal-tilerow__preview-dot' + (kind === 'favorites' ? ' tma-portal-tilerow__preview-dot--star' : '') + '"></span>' +
          '<span class="tma-portal-tilerow__preview-bar"></span></span>';
      }
    } else if (kind === 'shortcuts') {
      inner = '<span class="tma-portal-tilerow__preview-bar tma-portal-tilerow__preview-bar--title"></span>' +
        '<span class="tma-portal-tilerow__preview-grid">' +
        new Array(8 + 1).join('<span class="tma-portal-tilerow__preview-circle"></span>') +
        '</span>';
    } else if (kind === 'cip') {
      // A labelled count per line: dot, a full-width bar for the bucket name,
      // and a short stub on the right for the number. The stub reuses the
      // --title modifier because that is the one that means "fixed width and a
      // shade stronger"; only its width is overridden, so no new preview class
      // has to exist for a thumbnail 96px wide.
      inner = '<span class="tma-portal-tilerow__preview-bar tma-portal-tilerow__preview-bar--title"></span>';
      for (var c = 0; c < 4; c++) {
        inner += '<span class="tma-portal-tilerow__preview-line">' +
          '<span class="tma-portal-tilerow__preview-dot"></span>' +
          '<span class="tma-portal-tilerow__preview-bar"></span>' +
          '<span class="tma-portal-tilerow__preview-bar tma-portal-tilerow__preview-bar--title" style="width:12px"></span>' +
          '</span>';
      }
    } else if (kind === 'employees' || kind === 'email' || kind === 'messages' || kind === 'comments') {
      inner = '<span class="tma-portal-tilerow__preview-bar tma-portal-tilerow__preview-bar--title"></span>';
      for (var e = 0; e < 3; e++) {
        inner += '<span class="tma-portal-tilerow__preview-line">' +
          '<span class="tma-portal-tilerow__preview-dot"></span>' +
          '<span class="tma-portal-tilerow__preview-bar"></span></span>';
      }
    } else if (kind === 'requests') {
      // The comments thumbnail with a stub on the right for the status line,
      // which is the one thing that tells the two tiles apart at 96px wide.
      // Same borrowed --title modifier the CIP thumbnail uses for its numbers.
      inner = '<span class="tma-portal-tilerow__preview-bar tma-portal-tilerow__preview-bar--title"></span>';
      for (var q = 0; q < 3; q++) {
        inner += '<span class="tma-portal-tilerow__preview-line">' +
          '<span class="tma-portal-tilerow__preview-dot"></span>' +
          '<span class="tma-portal-tilerow__preview-bar"></span>' +
          '<span class="tma-portal-tilerow__preview-bar tma-portal-tilerow__preview-bar--title" style="width:18px"></span>' +
          '</span>';
      }
    } else {
      inner = '<span class="tma-portal-tilerow__preview-bar tma-portal-tilerow__preview-bar--title"></span>' +
        '<span class="tma-portal-tilerow__preview-grid tma-portal-tilerow__preview-grid--wide">' +
        new Array(3 + 1).join('<span class="tma-portal-tilerow__preview-box"></span>') +
        '</span>';
    }
    return '<span class="tma-portal-tilerow__preview" aria-hidden="true">' + inner + '</span>';
  }

  /*
   * A Service Provider admin whose firm has no logo yet is asked for one,
   * once a week at most, until it is there. The portal can also find it on
   * the firm's website from the dialog this opens.
   */
  var LOGO_PROMPT_KEY = 'tma.logoPromptSnoozed.';
  var LOGO_PROMPT_SNOOZE_MS = 7 * 24 * 60 * 60 * 1000;

  function providerFirm() {
    var firm = window.TMABootProviderCompany;
    return window.TMABootServiceProviderAdmin === true && firm && firm.id ? firm : null;
  }

  function renderLogoPrompt() {
    var firm = providerFirm();
    if (!firm || firm.logo) return '';
    try {
      var snoozed = parseInt(localStorage.getItem(LOGO_PROMPT_KEY + firm.id) || '0', 10);
      if (snoozed && Date.now() - snoozed < LOGO_PROMPT_SNOOZE_MS) return '';
    } catch (e) { /* no storage: ask anyway */ }

    return '<div class="tma-portal-logo-prompt" data-key="logo-prompt" role="region" aria-label="Add your company logo">' +
      '<span class="tma-portal-logo-prompt__icon" aria-hidden="true"><img src="images/icons/phosphor/Buildings.svg" alt="" width="22" height="22"></span>' +
      '<span class="tma-portal-logo-prompt__copy">' +
      '<span class="tma-portal-logo-prompt__title">Add ' + ui().esc(firm.name) + '’s logo</span>' +
      '<span class="tma-portal-logo-prompt__text">It shows beside your firm in menus, tables and your company profile. Upload one, or let the portal find it on your website.</span>' +
      '</span>' +
      '<span class="tma-portal-logo-prompt__actions">' +
      ui().btn({ label: 'Not now', variant: 'ghost', small: true, attrs: 'data-home-logo-later' }) +
      ui().btn({ label: 'Add logo', small: true, attrs: 'data-home-logo-add' }) +
      '</span></div>';
  }

  /*
   * Customize: everything about how the portal looks, in one place. The
   * dashboard's widgets, the background photos and how light they sit, the
   * floating or classic layout, and the sidebar style. Each choice is the same
   * account preference Settings → Theme saves, applied as it is made.
   */
  var customizePanel = null;
  // The order and columns from before Reset layout, while Undo is offered.
  var customizeUndo = null;

  function closeCustomize() {
    if (!customizePanel) return;
    customizeUndo = null;
    var trigger = customizePanel._trigger;
    customizePanel.remove();
    customizePanel = null;
    if (trigger) trigger.setAttribute('aria-expanded', 'false');
    document.removeEventListener('mousedown', onCustomizeOutside, true);
    document.removeEventListener('keydown', onCustomizeKey, true);
  }

  function onCustomizeOutside(e) {
    if (e.target.closest('.tma-tour')) return;
    if (customizePanel && !customizePanel.contains(e.target) && !customizePanel._trigger.contains(e.target)) closeCustomize();
  }

  function onCustomizeKey(e) {
    if (e.key !== 'Escape' || !customizePanel) return;
    var trigger = customizePanel._trigger;
    closeCustomize();
    if (trigger) trigger.focus();
  }

  function customizeSegment(name, value, options) {
    return '<div class="tma-customize__segment" role="radiogroup" aria-label="' + ui().esc(name) + '">' +
      options.map(function (o) {
        var on = o.value === value;
        return '<button type="button" role="radio" aria-checked="' + on + '" class="tma-customize__segment-btn' + (on ? ' is-active' : '') + '"' +
          ' data-cz-' + o.kind + '="' + o.value + '">' + ui().esc(o.label) + '</button>';
      }).join('') + '</div>';
  }

  function paintCustomize() {
    var api = window.TMADashboard;
    var prefs = (api && api.getPrefs && api.getPrefs()) || {};
    var floating = prefs.layoutStyle !== 'classic';
    var wash = prefs.backgroundWash != null ? prefs.backgroundWash : 48;
    var icon = function (name) {
      return '<img src="images/icons/phosphor/' + name + '.svg" alt="" width="18" height="18" aria-hidden="true">';
    };
    customizePanel.innerHTML =
      '<p class="tma-customize__title">Customize</p>' +
      '<button type="button" class="tma-customize__row" data-cz-edit>' + icon('SquaresFour') +
      '<span><strong>Dashboard widgets</strong><span>Choose and arrange the cards</span></span></button>' +
      '<button type="button" class="tma-customize__row" data-cz-photos>' + icon('Image') +
      '<span><strong>Background photos</strong><span>Pick the photos behind your pages</span></span></button>' +
      (customizeUndo
        ? '<div class="tma-customize__row tma-customize__row--static">' + icon('ArrowCounterClockwise') +
          '<span><strong>Layout reset</strong><span>Widgets are back in their default places</span></span>' +
          '<button type="button" class="tma-portal-link tma-customize__reset" data-cz-undo>Undo</button></div>'
        : '<button type="button" class="tma-customize__row" data-cz-reset-layout>' + icon('ArrowCounterClockwise') +
          '<span><strong>Reset layout</strong><span>Put the widgets back in their default order</span></span></button>') +
      (canReach('workflows.view') && ui().toggle
        ? '<div class="tma-customize__group tma-customize__switch-row"><span><strong>Requests</strong></span>' +
          ui().toggle(workflowStripVisible(), 'data-cz-requests', 'Show requests on the Dashboard') + '</div>'
        : '') +
      '<div class="tma-customize__group"><span class="tma-customize__label-row"><span class="tma-customize__label">Background</span>' +
      (prefs.backgroundWashOwn && floating
        ? '<button type="button" class="tma-portal-link tma-customize__reset" data-cz-wash-reset>Reset to default</button>'
        : '') +
      '</span>' +
      '<label class="tma-customize__slider' + (floating ? '' : ' is-off') + '">' +
      '<span>Photo</span>' +
      '<input type="range" min="0" max="90" step="1" value="' + wash + '" data-cz-wash aria-label="How light the background is"' + (floating ? '' : ' disabled') + '>' +
      '<span>Light</span></label></div>' +
      '<div class="tma-customize__group"><span class="tma-customize__label">Layout</span>' +
      customizeSegment('Layout', floating ? 'floating' : 'classic', [
        { kind: 'layout', value: 'floating', label: 'Floating' },
        { kind: 'layout', value: 'classic', label: 'Classic' },
      ]) + '</div>' +
      '<div class="tma-customize__group"><span class="tma-customize__label">Sidebar</span>' +
      customizeSegment('Sidebar', prefs.sidebarStyle === 'standard' ? 'standard' : 'hover', [
        { kind: 'sidebar', value: 'standard', label: 'Standard' },
        { kind: 'sidebar', value: 'hover', label: 'Hover' },
      ]) + '</div>';
  }

  function placeCustomize() {
    var r = customizePanel._trigger.getBoundingClientRect();
    var width = customizePanel.offsetWidth;
    customizePanel.style.top = (r.bottom + 8) + 'px';
    customizePanel.style.left = Math.max(8, Math.min(r.right - width, window.innerWidth - width - 8)) + 'px';
  }

  function toggleCustomize(trigger, rerender) {
    if (customizePanel) { closeCustomize(); return; }
    var api = window.TMADashboard;
    customizePanel = document.createElement('div');
    customizePanel.className = 'tma-portal-context-menu tma-customize';
    customizePanel.setAttribute('role', 'dialog');
    customizePanel.setAttribute('aria-label', 'Customize');
    customizePanel._trigger = trigger;
    document.body.appendChild(customizePanel);
    trigger.setAttribute('aria-expanded', 'true');
    paintCustomize();
    placeCustomize();

    customizePanel.addEventListener('click', function (e) {
      if (e.target.closest('[data-cz-edit]')) {
        closeCustomize();
        editDashboardModal(rerender);
        return;
      }
      if (e.target.closest('[data-cz-photos]')) {
        closeCustomize();
        openBackgroundPicker();
        return;
      }
      if (e.target.closest('[data-cz-reset-layout]')) {
        var st = data().state();
        customizeUndo = { order: tileOrder(), columns: Object.assign({}, st.dashboardTileColumns || {}) };
        st.dashboardTileOrder = DEFAULT_TILE_ORDER.slice();
        st.dashboardTileColumns = {};
        data().save();
        queueLayoutServerSave();
        rerender();
        paintCustomize();
        return;
      }
      if (e.target.closest('[data-cz-undo]') && customizeUndo) {
        var su = data().state();
        su.dashboardTileOrder = customizeUndo.order;
        su.dashboardTileColumns = customizeUndo.columns;
        customizeUndo = null;
        data().save();
        queueLayoutServerSave();
        rerender();
        paintCustomize();
        return;
      }
      if (e.target.closest('[data-cz-wash-reset]') && api && api.setBackgroundWash) {
        // Back to the firm's default, which then follows any change to it.
        api.setBackgroundWash(null, true);
        paintCustomize();
        var slider = customizePanel.querySelector('[data-cz-wash]');
        if (slider) slider.focus();
        return;
      }
      var layout = e.target.closest('[data-cz-layout]');
      if (layout && api && api.setLayoutStyle) {
        api.setLayoutStyle(layout.getAttribute('data-cz-layout'));
        paintCustomize();
        // Classic and floating draw the greeting row differently.
        rerender();
        return;
      }
      var sidebar = e.target.closest('[data-cz-sidebar]');
      if (sidebar && api && api.setSidebarStyle) {
        api.setSidebarStyle(sidebar.getAttribute('data-cz-sidebar'));
        paintCustomize();
      }
    });
    // Live while dragging, saved once it is let go.
    customizePanel.addEventListener('input', function (e) {
      if (e.target.matches('[data-cz-wash]') && api && api.setBackgroundWash) api.setBackgroundWash(e.target.value, false);
    });
    customizePanel.addEventListener('change', function (e) {
      if (e.target.matches('[data-cz-requests]')) {
        var st = data().state();
        st.dashboardWorkflowStrip = e.target.checked;
        data().save();
        queueLayoutServerSave();
        refreshWorkForTiles();
        rerender();
        return;
      }
      if (!e.target.matches('[data-cz-wash]') || !api || !api.setBackgroundWash) return;
      api.setBackgroundWash(e.target.value, true);
      // Shows or hides "Reset to default" for the new value.
      paintCustomize();
      var slider = customizePanel.querySelector('[data-cz-wash]');
      if (slider) slider.focus();
    });
    document.addEventListener('mousedown', onCustomizeOutside, true);
    document.addEventListener('keydown', onCustomizeKey, true);
    var first = customizePanel.querySelector('button');
    if (first) first.focus();
  }

  /*
   * Background photos: the firm's photos (administrators upload them in
   * Settings → Branding) as tiles to tick. Each tick saves at once and the
   * backdrop follows; nothing ticked means all of them, so the last one stays.
   */
  function saveBackgroundPick(ids) {
    var m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return fetch('/me/backgrounds', {
      method: 'PUT',
      credentials: 'same-origin',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-XSRF-TOKEN': m ? decodeURIComponent(m[1]) : '',
        'X-Requested-With': 'XMLHttpRequest',
      },
      body: JSON.stringify({ ids: ids }),
    }).then(function (r) { return r.ok ? r.json() : null; });
  }

  function openBackgroundPicker() {
    if (!ui().openModal) return;
    var host = ui().openModal({ title: 'Background photos', cls: 'tma-background-picker', body: ui().loading ? ui().loading() : '' });
    var body = host.querySelector('.tma-portal-modal__body');
    var data = null;

    var paint = function () {
      var firm = data.firm || [];
      if (!firm.length) {
        body.innerHTML = '<p class="tma-portal-note">No photos yet.</p>';
        return;
      }
      var picked = data.chosen && data.chosen.length ? data.chosen : firm.map(function (p) { return p.id; });
      body.innerHTML = '<div class="tma-background-picker__grid">' + firm.map(function (photo, i) {
        var on = picked.indexOf(photo.id) !== -1;
        return '<button type="button" class="tma-background-picker__tile' + (on ? ' is-on' : '') + '" role="checkbox" aria-checked="' + on + '"' +
          ' aria-label="Photo ' + (i + 1) + '" data-bg-pick="' + ui().esc(photo.id) + '">' +
          '<img src="' + ui().esc(photo.url) + '" alt="" loading="lazy">' +
          '<span class="tma-background-picker__check" aria-hidden="true"></span></button>';
      }).join('') + '</div>';
    };

    body.addEventListener('click', function (e) {
      var tile = e.target.closest('[data-bg-pick]');
      if (!tile || !data) return;
      var firm = data.firm.map(function (p) { return p.id; });
      var picked = data.chosen && data.chosen.length ? data.chosen.slice() : firm.slice();
      var id = tile.getAttribute('data-bg-pick');
      var at = picked.indexOf(id);
      if (at === -1) picked.push(id);
      else if (picked.length > 1) picked.splice(at, 1);
      else return;
      // Every photo ticked is the same as no pick: store it that way, so new
      // photos an administrator adds later show up too.
      var ids = picked.length === firm.length ? [] : picked;
      data.chosen = ids;
      paint();
      saveBackgroundPick(ids).then(function (j) {
        if (!j) { ui().toastError && ui().toastError('Could not save your background photos'); return; }
        data = j;
        document.dispatchEvent(new CustomEvent('tma:backgrounds-changed'));
      });
    });

    fetch('/me/backgrounds', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (j) {
        if (!j) { body.innerHTML = '<p class="tma-portal-note">Could not load the photos.</p>'; return; }
        data = j;
        paint();
      });
  }

  /*
   * The header's Dashboard button: one icon that opens the period, Customize
   * and Send feedback in a panel over everything, popping up from the icon.
   */
  var homeRerender = function () {};
  var dashActions = null;
  var DASH_PERIODS = ['Today', 'This week', 'This month', 'This year'];

  function closeDashActions(refocus) {
    if (!dashActions) return;
    var panel = dashActions;
    dashActions = null;
    var trigger = panel._trigger;
    trigger.setAttribute('aria-expanded', 'false');
    panel.classList.remove('is-open');
    setTimeout(function () { panel.remove(); }, 180);
    document.removeEventListener('mousedown', onDashActionsOutside, true);
    document.removeEventListener('keydown', onDashActionsKey, true);
    if (refocus) trigger.focus();
  }

  function onDashActionsOutside(e) {
    if (e.target.closest('.tma-tour')) return; // the Dashboard tour's card points at this panel
    if (dashActions && !dashActions.contains(e.target) && !dashActions._trigger.contains(e.target)) closeDashActions(false);
  }

  function onDashActionsKey(e) {
    if (e.key === 'Escape' && dashActions) { e.stopPropagation(); closeDashActions(true); }
  }

  function currentPeriod() {
    var label = document.querySelector('[data-today-label]');
    return (label && label.textContent.trim()) || 'This month';
  }

  // Chosen the way the old dropdown chose: its own select event, so the
  // label, the stored choice and the KPI numbers all follow.
  function choosePeriod(value) {
    var wrap = document.querySelector('[data-today-dropdown]');
    var item = wrap && wrap.querySelector('[data-today="' + value + '"]');
    if (!item) return;
    wrap.dispatchEvent(new CustomEvent('head-dropdown:select', { bubbles: true, detail: { item: item, wrap: wrap, action: value } }));
  }

  function openDashActions(trigger) {
    if (dashActions) { closeDashActions(false); return; }
    var period = currentPeriod();
    var icon = function (name) { return '<img src="images/icons/phosphor/' + name + '.svg" alt="" width="18" height="18" aria-hidden="true">'; };
    var panel = document.createElement('div');
    panel.className = 'tma-portal-context-menu tma-customize tma-dash-actions';
    panel.setAttribute('role', 'dialog');
    panel.setAttribute('aria-label', 'Dashboard');
    panel._trigger = trigger;
    panel.innerHTML =
      '<p class="tma-customize__title">Dashboard</p>' +
      '<div class="tma-customize__group tma-dash-actions__period"><span class="tma-customize__label">Period</span>' +
      '<div class="tma-customize__segment" role="radiogroup" aria-label="Period">' +
      DASH_PERIODS.map(function (p) {
        var on = p === period;
        return '<button type="button" role="radio" aria-checked="' + on + '" class="tma-customize__segment-btn' + (on ? ' is-active' : '') + '" data-da-period="' + p + '">' +
          ui().esc(p === 'Today' ? 'Today' : p.charAt(5).toUpperCase() + p.slice(6)) + '</button>';
      }).join('') + '</div></div>' +
      '<button type="button" class="tma-customize__row" data-da-customize>' + icon('SlidersHorizontal') +
      '<span><strong>Customize</strong><span>Widgets, background, layout and sidebar</span></span></button>' +
      '<button type="button" class="tma-customize__row" data-send-feedback>' + icon('Megaphone') +
      '<span><strong>Send feedback</strong><span>Tell us what to fix or add</span></span></button>' +
      '<button type="button" class="tma-customize__row" data-da-tutorial>' + icon('PlayCircle') +
      '<span><strong>Tutorial</strong><span>Watch the Dashboard tour again</span></span></button>';
    document.body.appendChild(panel);
    var r = trigger.getBoundingClientRect();
    panel.style.top = (r.bottom + 8) + 'px';
    panel.style.left = Math.max(8, Math.min(r.right - panel.offsetWidth, window.innerWidth - panel.offsetWidth - 8)) + 'px';
    panel.style.transformOrigin = (r.right - parseFloat(panel.style.left) - r.width / 2) + 'px -8px';
    dashActions = panel;
    trigger.setAttribute('aria-expanded', 'true');
    requestAnimationFrame(function () { panel.classList.add('is-open'); });

    panel.addEventListener('click', function (e) {
      var p = e.target.closest('[data-da-period]');
      if (p) {
        choosePeriod(p.getAttribute('data-da-period'));
        panel.querySelectorAll('[data-da-period]').forEach(function (b) {
          var on = b === p;
          b.classList.toggle('is-active', on);
          b.setAttribute('aria-checked', String(on));
        });
        return;
      }
      if (e.target.closest('[data-da-customize]')) {
        closeDashActions(false);
        toggleCustomize(trigger, homeRerender);
        return;
      }
      // dashboard-tour.js runs the tour; this panel steps aside for it.
      if (e.target.closest('[data-da-tutorial]')) {
        closeDashActions(false);
        if (window.TMADashboardTour) window.TMADashboardTour.start();
        return;
      }
      // Send feedback opens its own dialog (feedback.js); this panel steps aside.
      if (e.target.closest('[data-send-feedback]')) closeDashActions(false);
    });
    document.addEventListener('mousedown', onDashActionsOutside, true);
    document.addEventListener('keydown', onDashActionsKey, true);
    var first = panel.querySelector('.is-active') || panel.querySelector('button');
    if (first) first.focus();
  }

  document.addEventListener('click', function (e) {
    var trigger = e.target.closest('[data-action="dash-actions"]');
    if (!trigger) return;
    e.preventDefault();
    if (customizePanel) closeCustomize();
    openDashActions(trigger);
  });

  /*
   * On a wide screen the Dashboard's greeting sits in the header, where the
   * sidebar button and the page name are on other pages (CSS swaps them). It
   * uses the hello classes, so current-user.js keeps the face and name fresh.
   * With the standard sidebar the face turns into the sidebar button on hover
   * and toggles it; otherwise it changes the profile picture.
   */
  function paintHeaderHello(src, me) {
    var left = document.querySelector('.tma-dash__header-left');
    if (!left) return;
    var host = left.querySelector('[data-header-hello]');
    if (!host) {
      host = document.createElement('div');
      host.className = 'tma-dash__header-hello';
      host.setAttribute('data-header-hello', '');
      host.innerHTML =
        '<button type="button" class="tma-dash__header-hello-face" data-header-hello-face>' +
        '<img class="tma-portal-hello__avatar" alt="" width="40" height="40">' +
        '<span class="tma-dash__header-hello-sidebar" aria-hidden="true">' +
        '<img src="images/icons/phosphor/Sidebar.svg" alt="" width="22" height="22"></span></button>' +
        '<span class="tma-portal-hello__title tma-dash__header-hello-title"></span>';
      left.appendChild(host);
      host.querySelector('[data-header-hello-face]').addEventListener('click', function () {
        var dash = document.querySelector('.tma-dash');
        if (dash && dash.classList.contains('tma-dash--sidebar-standard')) {
          var toggle = document.querySelector('.tma-dash__header-left [data-action="toggle-sidebar"]');
          if (toggle) toggle.click();
        } else if (window.TMACurrentUser && window.TMACurrentUser.openAvatarPicker) {
          window.TMACurrentUser.openAvatarPicker();
        }
      });
    }
    var face = host.querySelector('[data-header-hello-face]');
    var standard = !!document.querySelector('.tma-dash.tma-dash--sidebar-standard');
    face.setAttribute('aria-label', standard ? 'Toggle sidebar' : 'Change profile picture');
    var img = host.querySelector('img.tma-portal-hello__avatar');
    if (src && img.getAttribute('src') !== src) img.setAttribute('src', src);
    var title = host.querySelector('.tma-dash__header-hello-title');
    var text = me ? 'Hello ' + me.firstName : '';
    if (title.textContent !== text) title.textContent = text;
  }

  function editDashboardModal(rerender) {
    var current = tiles();
    var available = availableTiles();
    var draft = {};
    available.forEach(function (t) { draft[t.id] = !!current[t.id]; });
    var currentCipView = cipViewMode();
    var draftCipView = currentCipView;
    var offersCip = available.some(function (t) { return t.id === 'cipStatus'; });

    ui().openModal({
      title: 'Edit Dashboard',
      body:
        '<p>Choose which tiles to show on your dashboard.</p>' +
        '<div class="tma-portal-tilerows">' +
        available.map(function (t) {
          return '<div class="tma-portal-tilerow">' +
            tilePreview(t.preview) +
            '<div class="tma-portal-tilerow__meta">' +
            '<span class="tma-portal-tilerow__label">' + ui().esc(t.label) + '</span>' +
            '<span class="tma-portal-tilerow__desc">' + ui().esc(t.desc) + '</span>' +
            '</div>' +
            ui().toggle(!!draft[t.id], 'data-home-tile="' + t.id + '"', 'Show ' + t.label) +
            '</div>';
        }).join('') +
        '</div>' +
        (offersCip
          ? '<div class="tma-portal-cipview" role="radiogroup" aria-label="CIP applications card">' +
            '<span class="tma-portal-cipview__label">Show CIP applications as</span>' +
            '<div class="tma-portal-cipview__options">' +
            [['chart', 'Pie chart', 'ChartPieSlice'], ['list', 'Bar and list', 'ListBullets']].map(function (o) {
              return '<button type="button" role="radio" class="tma-portal-cipview__option' +
                (draftCipView === o[0] ? ' is-active' : '') + '" aria-checked="' + (draftCipView === o[0]) + '"' +
                ' data-home-cipview="' + o[0] + '">' +
                '<img src="images/icons/phosphor/' + o[2] + '.svg" alt="" width="16" height="16">' + o[1] + '</button>';
            }).join('') +
            '</div></div>'
          : '') +
        '<div class="tma-portal-form-actions tma-portal-form-actions--start">' +
        ui().btn({ label: 'Save', attrs: ' data-home-tiles-save', disabled: true }) +
        ui().btn({ label: 'Cancel', variant: 'ghost', attrs: ' data-portal-modal-close' }) +
        '</div>',
      onMount: function (host) {
        var saveBtn = host.querySelector('[data-home-tiles-save]');

        function dirty() {
          return draftCipView !== currentCipView
            || available.some(function (t) { return !!draft[t.id] !== !!current[t.id]; });
        }

        host.querySelectorAll('[data-home-cipview]').forEach(function (opt) {
          opt.addEventListener('click', function () {
            draftCipView = opt.getAttribute('data-home-cipview');
            host.querySelectorAll('[data-home-cipview]').forEach(function (o) {
              var on = o === opt;
              o.classList.toggle('is-active', on);
              o.setAttribute('aria-checked', String(on));
            });
            saveBtn.disabled = !dirty();
          });
        });

        host.querySelectorAll('[data-home-tile]').forEach(function (input) {
          input.addEventListener('change', function () {
            draft[input.getAttribute('data-home-tile')] = input.checked;
            saveBtn.disabled = !dirty();
          });
        });

        saveBtn.addEventListener('click', function () {
          var s = data().state();
          s.dashboardTiles = Object.assign({}, s.dashboardTiles || {}, draft);
          s.dashboardCipView = draftCipView;
          data().save();
          queueLayoutServerSave();
          refreshWorkForTiles();
          ui().closeModal();
          ui().toast('Dashboard updated');
          rerender();
        });
      },
    });
  }

  function renderFavorites(s) {
    if (!homeFilesLoaded) {
      return tileShell(
        'favorites', 'panel-favorites', 'Favorites', panelHead('Favorites'),
        skeletonFileRows(4),
        '', true
      );
    }
    var favs = (s.folders && s.folders.favorites) || [];
    var rows = favs.map(function (f) {
      return '<button type="button" class="tma-portal-file-row"' +
        ' data-key="fav-' + ui().esc(f.kind) + '-' + ui().esc(f.id) + '"' +
        ' data-home-favorite="' + ui().esc(f.id) + '"' +
        ' data-home-favorite-kind="' + ui().esc(f.kind) + '"' +
        (f.folderId ? ' data-home-favorite-folder="' + ui().esc(f.folderId) + '"' : '') + '>' +
        rowIconHtml(f) +
        '<span class="tma-portal-file-row__meta">' +
        '<span class="tma-portal-file-row__name">' + ui().esc(f.name) + '</span>' +
        (f.path ? '<span class="tma-portal-file-row__path">' + ui().esc(shownPath(f.path)) + '</span>' : '') +
        '</span></button>';
    }).join('');
    return tileShell(
      'favorites', 'panel-favorites', 'Favorites', panelHead('Favorites'),
      rows || '<p class="tma-portal-panel__note">No favorites yet.</p>'
    );
  }

  /* Real data for the Recent Files + Favorites widgets, from the File Library
   * browse API (the same endpoints the file manager uses). Falls back quietly
   * to whatever is in state if the request fails. */
  /* What Recent Files / Favorites currently *say*. Two payloads with the same
     signature paint the same rows, so there is nothing to re-render. */
  function fileListSignature(list) {
    return (list || []).map(function (f) {
      return [f.kind, f.id, f.name, f.path || '', f.thumbUrl || '', f.fileCount == null ? '' : f.fileCount].join(':');
    }).join('|');
  }

  /*
   * The listing rows, exactly as the server sent them, kept beside the state
   * rather than in it.
   *
   * The File Library's viewer expects to be handed the payload it hands
   * itself; these two panels keep a reduced shape of their own (`kind`,
   * `path`, `sortAt`) that it would not understand. Parking the full rows in
   * `data().state()` would have worked and would also have written every one
   * of them into localStorage on the next save() — a stale copy of the
   * library, persisted, which is the one thing this feature must never grow.
   */
  var homeFilePayloads = {};

  function rememberFilePayload(f) {
    if (!f || !f.id) return;
    // Bounded: a long session rotating through hundreds of files must not turn
    // this into a leak. Everything on screen is re-registered on every load.
    if (Object.keys(homeFilePayloads).length > 200) homeFilePayloads = {};
    homeFilePayloads[f.id] = f;
  }

  function applyRecentFromLibrary() {
    var lib = window.TMAPortalHomeLibrary && window.TMAPortalHomeLibrary.state;
    if (!lib || !lib.recent) return;
    // Before the strip has rows of its own (its full load, or the eight the
    // board seeded it with) its empty list is nothing to derive from, and
    // deriving from it emptied a tile the board had just filled.
    if (!lib.loaded && !lib.seeded) return;
    var s = data().state();
    var recentFolders = (lib.recent.folders || []).map(function (f) {
      return {
        kind: 'folder', id: f.id, name: f.name, fileCount: f.fileCount, colour: f.colour,
        path: pathLabel('folder', f.path), sortAt: f.modifiedAt,
      };
    });
    var recentFiles = (lib.recent.files || []).map(function (f) {
      rememberFilePayload(f);
      return {
        kind: 'file', id: f.id, name: f.name, type: f.extension || '', icon: f.icon, thumbUrl: f.thumbUrl,
        category: f.category, mime: f.mime, previewUrl: f.previewUrl, permissions: f.permissions,
        size: f.size,
        folderId: f.folder && f.folder.id, path: pathLabel('file', f.path), sortAt: f.updatedAt,
      };
    });
    s.recentFiles = recentFolders.concat(recentFiles)
      .sort(function (a, b) { return new Date(b.sortAt || 0) - new Date(a.sortAt || 0); })
      .slice(0, 6);
  }

  /*
   * Recent Files and Favorites, refetched on their own.
   *
   * The board's `files` part, asked for by itself: the live `files` signal
   * and the viewer's after-action callbacks want these two tiles and nothing
   * else. At boot the same part arrives on the request the shell started.
   */
  function loadHomeFiles(el) {
    return loadHomeBoard(el, { parts: FILES_PARTS, skipTimer: true });
  }

  /*
   * The eight recent rows, folders and files merged by recency exactly as
   * the strip's forty-row table does it, kept beside the state and cut to
   * the tile's six.
   */
  function applyHomeFiles(files) {
    var s = data().state();
    var recent = (files && files.recent) || {};
    var favs = (files && files.favorites) || {};

    var recentFolders = (recent.folders || []).map(function (f) {
      return {
        kind: 'folder', id: f.id, name: f.name, fileCount: f.fileCount, colour: f.colour,
        path: pathLabel('folder', f.path), sortAt: f.modifiedAt,
      };
    });
    var recentFiles = (recent.files || []).map(function (f) {
      rememberFilePayload(f);
      return {
        kind: 'file', id: f.id, name: f.name, type: f.extension || '', icon: f.icon, thumbUrl: f.thumbUrl,
        category: f.category, mime: f.mime, previewUrl: f.previewUrl, permissions: f.permissions,
        size: f.size,
        folderId: f.folder && f.folder.id, path: pathLabel('file', f.path), sortAt: f.updatedAt,
      };
    });
    s.recentFiles = recentFolders.concat(recentFiles)
      .sort(function (a, b) { return new Date(b.sortAt || 0) - new Date(a.sortAt || 0); })
      .slice(0, 6);

    var favFolders = (favs.folders || []).map(function (f) {
      return { kind: 'folder', id: f.id, name: f.name, fileCount: f.fileCount, colour: f.colour, path: pathLabel('folder', f.path) };
    });
    var favFiles = (favs.files || []).map(function (f) {
      rememberFilePayload(f);
      return {
        kind: 'file', id: f.id, name: f.name, type: f.extension || '', icon: f.icon, thumbUrl: f.thumbUrl,
        category: f.category, mime: f.mime, previewUrl: f.previewUrl, permissions: f.permissions,
        size: f.size,
        folderId: f.folder && f.folder.id, path: pathLabel('file', f.path),
      };
    });
    s.folders = s.folders || {};
    s.folders.favorites = favFolders.concat(favFiles);

    // The strip's Recent Files tab starts from the same eight rows, so a
    // reader who scrolls down before its own load has something true to
    // read rather than a skeleton.
    var lib = window.TMAPortalHomeLibrary;
    if (lib && typeof lib.seed === 'function') lib.seed(recent);
  }

  /* The KPI row, measured server-side from real activity: response times come
   * from portal messages and connected mailboxes, shares from the file
   * library, signatures from the request log. A failure leaves the row in
   * place with em-dashes rather than showing a stale or invented number. */
  function loadHomeMetrics(el) {
    var period = metricsPeriod();
    if (homeMetricsInflight && homeMetricsInflightPeriod === period) return;
    homeMetricsInflightPeriod = period;

    var before = JSON.stringify(homeMetrics || null);

    homeMetricsInflight = fetch('/portal/dashboard/metrics?period=' + encodeURIComponent(period), {
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    })
      .then(function (r) { return r.ok ? r.json() : null; })
      // A failed refresh keeps the numbers already on the cards; only the very
      // first attempt has nothing to fall back to.
      .then(function (j) {
        // The picker moved on while this was in flight; the newer request
        // answers, and these numbers belong to a selection nobody is looking at.
        if (homeMetricsInflightPeriod !== period) return;
        if (j) { homeMetrics = j; homeMetricsAt = Date.now(); homeReal.metrics = true; keepWarm('metrics', j); }
      })
      .catch(function () {})
      .then(function () {
        if (homeMetricsInflightPeriod !== period) return;
        homeMetricsInflight = null;
        var wasLoaded = homeMetricsLoaded;
        homeMetricsLoaded = true;
        // Same numbers, same cards, leave the row alone.
        if ((!wasLoaded || JSON.stringify(homeMetrics || null) !== before) && el.isConnected) {
          scheduleRender(el);
        }
      });
  }

  /*
   * Every home widget except files, in one request.
   *
   * The tiles used to poll themselves (mail and CIP every 30s, presence every
   * 20s, work and chats every 60s). Twenty open dashboards turned that into
   * a few requests a second against php-fpm. Live changes still arrive
   * through TMALive / tma-email-count; this is the backstop while the board
   * is visible.
   */
  var HOME_BOARD_MS = 60000;
  var homeBoardInflight = {};
  var homeBoardTimer = null;

  function applyHomeBoard(json) {
    if (!json) return false;
    var changed = false;

    if (json.metrics) {
      var metricsBefore = JSON.stringify(homeMetrics || null);
      homeMetrics = json.metrics;
      homeMetricsAt = Date.now();
      homeMetricsLoaded = true;
      homeReal.metrics = true;
      keepWarm('metrics', json.metrics);
      if (JSON.stringify(homeMetrics) !== metricsBefore) changed = true;
    }

    if (json.staff) {
      var staffBefore = staffSignature(homeStaff);
      homeStaff = json.staff;
      homeStaffAt = Date.now();
      homeStaffLoaded = true;
      homeReal.staff = true;
      keepWarm('staff', json.staff);
      if (staffSignature(homeStaff) !== staffBefore) changed = true;
    }

    if (json.work) {
      var workBefore = workSignature(homeWork);
      homeWork = json.work;
      homeWorkWant = Array.isArray(json.work.want) ? json.work.want.slice() : homeWorkWant;
      homeWorkAt = Date.now();
      homeWorkLoaded = true;
      homeReal.work = true;
      keepWarm('work', json.work);
      if (workSignature(homeWork) !== workBefore) changed = true;
      publishWorkCounts(json.work.counts);
    }

    if (json.cip) {
      var cipBefore = JSON.stringify(homeCip || null);
      homeCip = json.cip;
      homeCipAt = Date.now();
      homeCipLoaded = true;
      homeReal.cip = true;
      keepWarm('cip', json.cip);
      if (JSON.stringify(homeCip || null) !== cipBefore) changed = true;
    }

    if (json.mail) {
      var mailPayload = {
        connected: json.mail.connected !== false,
        messages: Array.isArray(json.mail.messages) ? json.mail.messages : [],
        real: true,
      };
      if (emailPayloadSignature(mailPayload) !== emailPayloadSignature(homeEmail)) changed = true;
      homeEmail = mailPayload;
      homeEmailLoaded = true;
      homeEmailAt = Date.now();
      homeReal.email = true;
      keepWarm('email', mailPayload);
      if (typeof json.mail.inboxUnread === 'number') {
        inboxUnreadCount = Math.max(0, json.mail.inboxUnread);
      }
    }

    if (json.chats) {
      var chatsPayload = { real: true, chats: json.chats.chats || json.chats || [] };
      if (!Array.isArray(chatsPayload.chats)) chatsPayload.chats = [];
      if (chatsPayloadSignature(chatsPayload) !== chatsPayloadSignature(homeChats)) changed = true;
      homeChats = chatsPayload;
      homeChatsLoaded = true;
      homeChatsAt = Date.now();
      homeReal.chats = true;
      keepWarm('chats', chatsPayload);
    }

    if (typeof json.pendingUsers === 'number') {
      pendingUsersCount = json.pendingUsers;
    }

    if (json.files) {
      var s = data().state();
      var recentBefore = fileListSignature(s.recentFiles);
      var favsBefore = fileListSignature(s.folders && s.folders.favorites);
      var wasLoaded = homeFilesLoaded;
      applyHomeFiles(json.files);
      homeFilesLoaded = true;
      homeFilesAt = Date.now();
      homeReal.files = true;
      keepWarm('files', {
        recentFiles: s.recentFiles || [],
        favorites: (s.folders && s.folders.favorites) || [],
      });
      if (!wasLoaded ||
        fileListSignature(s.recentFiles) !== recentBefore ||
        fileListSignature(s.folders && s.folders.favorites) !== favsBefore) {
        changed = true;
      }
    }

    return changed;
  }

  /*
   * The request the board makes for a set of parts, byte for byte what the
   * shell writes into the document for the same reader (HomeBoard::bootUrl):
   * the period, the work lists, then the parts, all as plain lists.
   */
  function boardUrl(parts) {
    var url = '/portal/dashboard/home?';
    if (parts !== FILES_PARTS) {
      var want = wantedWorkTiles();
      url += 'period=' + metricsPeriod();
      if (want.length) url += '&want=' + want.join(',');
      url += '&';
    }
    return url + 'parts=' + parts.join(',');
  }

  /*
   * The promise the shell started for this URL, if it started one and it is
   * this URL, taken once. A different URL (a period picked in another
   * session, a layout that hydrated to other tiles) is left where it is:
   * the answer would be for a board nobody is looking at.
   */
  function takeHeadStart(url) {
    var pairs = [['TMABootHome', 'TMABootHomeUrl'], ['TMABootHomeFiles', 'TMABootHomeFilesUrl']];
    for (var i = 0; i < pairs.length; i++) {
      var promise = window[pairs[i][0]];
      if (promise && typeof promise.then === 'function' && window[pairs[i][1]] === url) {
        window[pairs[i][0]] = null;
        return promise;
      }
    }
    return null;
  }

  function boardInflight() {
    for (var url in homeBoardInflight) {
      if (Object.prototype.hasOwnProperty.call(homeBoardInflight, url)) return true;
    }
    return false;
  }

  function loadHomeBoard(el, opts) {
    opts = opts || {};
    var parts = opts.parts && opts.parts.length ? opts.parts : HOME_PARTS;
    var url = boardUrl(parts);
    // One flight per URL: the board and the files part travel side by side,
    // and a second ask for either joins the one in the air.
    if (homeBoardInflight[url]) return homeBoardInflight[url];

    var boot = parts === HOME_PARTS && !homeMetricsLoaded && !homeStaffLoaded;
    if (boot && !bootAt) bootAt = Date.now();

    var request = takeHeadStart(url) || fetch(url, {
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    });

    homeBoardInflight[url] = request
      .then(function (r) { return r.ok ? r.json() : null; })
      .catch(function () { return null; })
      .then(function (json) {
        delete homeBoardInflight[url];
        var changed = applyHomeBoard(json);
        if (json && parts !== FILES_PARTS) {
          if (!homeMetricsLoaded) homeMetricsLoaded = true;
          if (!homeStaffLoaded) homeStaffLoaded = true;
          if (!homeEmailLoaded) homeEmailLoaded = true;
          if (!homeChatsLoaded) homeChatsLoaded = true;
          if (!homeCipLoaded) homeCipLoaded = true;
          if (!homeWorkLoaded) homeWorkLoaded = true;
        }
        if (!json && parts === FILES_PARTS && !homeFilesLoaded) {
          // Nothing to draw and nothing coming: the tiles settle into their
          // empty state rather than shimmer until the next signal.
          homeFilesLoaded = true;
          changed = true;
        }
        if (parts !== FILES_PARTS) settleBoot();
        if ((changed || opts.force) && el && el.isConnected) {
          scheduleRender(el);
        } else if (json && el && el.isConnected && el.childElementCount === 0) {
          scheduleRender(el);
        }
      });

    if (!homeBoardTimer && !opts.skipTimer) {
      homeBoardTimer = setInterval(function () {
        var mountEl = document.querySelector('[data-view="dashboard"] [data-portal-mount]');
        if (!mountEl || !mountEl.isConnected) return;
        if (document.visibilityState === 'hidden') return;
        if (boardInflight()) return;
        loadHomeBoard(mountEl, { skipTimer: true });
      }, HOME_BOARD_MS);
    }

    if (!window.__tmaHomeBoardLiveBound) {
      window.__tmaHomeBoardLiveBound = true;
      document.addEventListener('visibilitychange', function () {
        if (document.visibilityState !== 'visible') return;
        var mountEl = document.querySelector('[data-view="dashboard"] [data-portal-mount]');
        if (!mountEl || !mountEl.isConnected) return;
        loadHomeBoard(mountEl, { skipTimer: true });
      });
    }

    // The window closes on its own if the board is slow, so the board is
    // packed with whatever has landed rather than held for a straggler.
    if (boot && !bootDone) setTimeout(settleBoot, BOOT_WINDOW_MS);

    return homeBoardInflight[url];
  }

  /*
   * The picker changed. A different period is a different set of numbers, so
   * the cards go back to skeletons rather than showing last month's figures
   * under this week's label while the new ones load.
   */
  function setMetricsPeriod() {
    // Someone with no KPI row has nothing to re-measure.
    if (homeMetrics && homeMetrics.staff === false && !homeMetrics.provider) return;
    var el = document.querySelector('[data-view="dashboard"] [data-portal-mount]');
    if (!el) return;
    homeMetrics = null;
    homeMetricsLoaded = false;
    homeMetricsAt = 0;
    homeReal.metrics = false;
    if (el.isConnected && el.childElementCount) scheduleRender(el);
    loadHomeBoard(el, { parts: ['metrics'], skipTimer: true });
  }

  // Shortcut badges: Email = exact inbox unread, Calendar = today's events,
  // Users = pending approvals. Never a placeholder number, and never "99+".
  function formatShortcutCount(n) {
    n = Math.max(0, parseInt(n, 10) || 0);
    if (n <= 0) return '';
    try { return n.toLocaleString('en-US'); } catch (e) { return String(n); }
  }

  function fillShortcutCounts(el) {
    function setCount(kind, n) {
      var text = formatShortcutCount(n);
      el.querySelectorAll('[data-home-shortcut-count="' + kind + '"]').forEach(function (b) {
        if (text) { b.textContent = text; b.hidden = false; }
        else { b.hidden = true; b.textContent = ''; }
      });
    }

    function applyEmail(n) {
      inboxUnreadCount = Math.max(0, parseInt(n, 10) || 0);
      setCount('email', inboxUnreadCount);
    }

    // Prefer the live mailbox state when the email view has already bootstrapped.
    var emailMount = document.querySelector('[data-email]');
    var emailState = emailMount && emailMount._emailState;
    if (emailState && window.TMAEmail && window.TMAEmail.getInboxUnreadCount) {
      applyEmail(window.TMAEmail.getInboxUnreadCount(emailState));
    } else if (inboxUnreadCount !== null) {
      setCount('email', inboxUnreadCount);
    }

    var cal = (window.TMACalendar && window.TMACalendar.getTodayEventCount) ? window.TMACalendar.getTodayEventCount() : 0;
    // Real count now. It answers 0 until the first fetch lands, which hides
    // the badge rather than showing an invented number; the calendar module
    // fires tma-calendar-count when the true value arrives.
    setCount('calendar', cal);

    if (window.TMAMessages && window.TMAMessages.getInboxUnreadCount) {
      var messagesMount = document.querySelector('[data-messages]');
      var messagesState = messagesMount && messagesMount._messagesState;
      setCount('messages', window.TMAMessages.getInboxUnreadCount(messagesState));
    }

    if (window.TMAFeed && window.TMAFeed.getUnreadCount) {
      setCount('feed', window.TMAFeed.getUnreadCount());
    }

    // Painted from cache when known, so the badge does not blink back to zero
    // and re-populate on every render. The board carries the count, so it is
    // asked for on its own only when no board is bringing it, which is the
    // failed-request case.
    if (pendingUsersCount !== null) { setCount('users', pendingUsersCount); }
    else if (canReach('users.view') && !boardInflight() && !bootOpen()) {
      fetch('/admin/users/pending-count', { credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
        .then(function (r) { return r.ok ? r.json() : { count: 0 }; })
        .then(function (j) {
          pendingUsersCount = (j && j.count) || 0;
          setCount('users', pendingUsersCount);
        })
        .catch(function () {});
    }

    if (!shortcutCountListenersBound) {
      shortcutCountListenersBound = true;
      document.addEventListener('tma-email-count', function (e) {
        var n = e && e.detail && e.detail.count;
        if (n == null) return;
        inboxUnreadCount = Math.max(0, parseInt(n, 10) || 0);
        var text = formatShortcutCount(inboxUnreadCount);
        document.querySelectorAll('[data-home-shortcut-count="email"]').forEach(function (b) {
          if (text) { b.textContent = text; b.hidden = false; }
          else { b.hidden = true; b.textContent = ''; }
        });
      });
      document.addEventListener('tma-calendar-count', function (e) {
        var n = e && e.detail && e.detail.count;
        if (n == null) return;
        var text = formatShortcutCount(n);
        document.querySelectorAll('[data-home-shortcut-count="calendar"]').forEach(function (b) {
          if (text) { b.textContent = text; b.hidden = false; }
          else { b.hidden = true; b.textContent = ''; }
        });
      });
    }
  }

  /*
   * The shell's Today control lives in .tma-dash__main-head, which Dashboard
   * hides. Park it beside Edit Dashboard so the greeting stays one row.
   *
   * Morph of the hello actions only knows about Edit Dashboard, so Today must
   * be moved back to the shell before any patch, or the reconciler deletes it.
   */
  /*
   * Classic is the Dashboard as it was before the floating layout: the
   * greeting row carries the period, Edit Dashboard, Send feedback and the
   * workflows switch. The floating layout keeps them behind the header's
   * Dashboard button (openDashActions).
   */
  function layoutIsClassic() {
    var dash = document.querySelector('.tma-dash');
    return !!dash && !dash.classList.contains('tma-dash--floating');
  }

  function wfStripToggleVisible() {
    if (!canReach('workflows.view')) return false;
    if (!workflowStripVisible()) return true;
    if (!workListReady('feed')) return true;
    return wfStripItems().length > 0;
  }

  function renderClassicHelloActions() {
    return '<div class="tma-portal-hello__actions">' +
      ui().btn({ label: 'Edit Dashboard', icon: 'SquaresFour', variant: 'ghost', small: true, attrs: 'data-home-edit' }) +
      ui().btn({ label: 'Send feedback', icon: 'Megaphone', variant: 'ghost', small: true, attrs: 'data-send-feedback' }) +
      (wfStripToggleVisible()
        ? ui().btn({
            label: workflowStripVisible() ? 'Hide workflows' : 'Show workflows',
            icon: workflowStripVisible() ? 'EyeSlash' : 'Eye',
            variant: 'ghost',
            small: true,
            attrs: 'data-home-wf-strip',
          })
        : '') +
      ui().btn({ label: 'Tutorial', icon: 'PlayCircle', variant: 'ghost', small: true, attrs: 'data-home-tutorial' }) +
      '</div>';
  }

  // The shell's main head is hidden on the Dashboard, so in classic the period
  // sits in the greeting's actions, one row with the buttons.
  function parkTodayInHello(el) {
    var actions = el && el.querySelector('.tma-portal-hello__actions');
    var today = document.querySelector('.tma-dash [data-today-dropdown]');
    if (!actions || !today) return;
    if (today.parentElement !== actions) {
      actions.insertBefore(today, actions.firstChild);
    }
    today.style.display = '';
    today.hidden = false;
    today.removeAttribute('hidden');
  }

  function restoreTodayToShell() {
    var today = document.querySelector('[data-today-dropdown]');
    var slot = document.querySelector('.tma-dash__main-head-right');
    if (!today || !slot || today.parentElement === slot) return;
    slot.insertBefore(today, slot.firstChild);
  }

  function mount(el, opts) {
    if (!el) return;
    opts = opts || {};
    if (el._homeMounting) {
      el._homeMountQueued = true;
      return;
    }
    el._homeMounting = true;
    try {
    /*
     * The Recent Files tile derives from the library strip's data, and the
     * strip's load() skips its callback whenever it is fresh or unchanged —
     * both of which left the tile painting an empty list it could have
     * filled from state one call away. Derive on every paint instead; the
     * map is a few dozen rows and the render-diff below already swallows
     * no-op repaints.
     */
    if (window.TMAPortalHomeLibrary) applyRecentFromLibrary();
    if (!opts.fromLoad) loadHeroImages(el);
    paintBackdrop();
    var s = data().state();
    var show = tiles();
    // Local re-render only. Toggling a tile is a change to *this* view, not a
    // reason to re-request Recent Files, Favorites and the KPI row from the
    // server.
    function rerender() { mount(el, { fromLoad: true }); }

    /*
     * The greeting is rendered with the real name and avatar whenever
     * TMACurrentUser already has them.
     *
     * It used to always emit a blank skeleton avatar and then assign the true
     * src further down. Under a reconciling render that reads as: reset the
     * image to a 1x1 placeholder, then set it back, a visible flash of every
     * profile picture on every render, and a fresh network request each time.
     */
    var me = window.TMACurrentUser ? window.TMACurrentUser.get() : null;
    var heroSrc = me ? window.TMACurrentUser.avatarSrc(me.avatar, me.name) : null;

    var picLinkLabel = me && me.hasAvatar ? 'Change profile picture' : 'Add profile picture';

    /* The face is the picture control too, not only the link beside it: the
       phone layout drops the link's words for room, and current-user.js
       delegates [data-home-add-picture] clicks to the picker, so stamping
       the avatar keeps the photo changeable where the words are gone. */
    var heroAvatarHtml = heroSrc
      ? '<img class="tma-portal-hello__avatar" src="' + ui().esc(heroSrc) + '" alt="" width="56" height="56"' +
        ' data-home-add-picture title="' + ui().esc(picLinkLabel) + '">'
      : '<img class="tma-portal-hello__avatar tma-skeleton tma-skeleton--avatar" width="56" height="56"' +
        ' src="data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7" alt="">';

    var heroTitleHtml = me
      ? '<h2 class="tma-portal-hello__title">Hello ' + ui().esc(me.firstName) + '</h2>'
      : '<h2 class="tma-portal-hello__title tma-skeleton tma-skeleton--text"></h2>';

    var html =
      '<div class="tma-portal-page" data-node-id="portal-home">' +
      // The apps' copy for offline, first of all (offline-download.js fills
      // it; the morph leaves what it drew alone).
      '<div class="tma-offline-status-mount" data-offline-status-mount data-morph-skip data-key="offline-status"></div>' +
      renderHeroBanner(
      '<div class="tma-portal-hello">' +
      '<div class="tma-portal-hello__main">' +
      heroAvatarHtml +
      '<div class="tma-portal-hello__copy">' +
      heroTitleHtml +
      // No "Change profile picture" link: the face itself opens the picker.
      '</div></div>' +
      // Floating: the period, Customize and Send feedback live behind the
      // header's Dashboard button (openDashActions). Classic: the old row.
      (layoutIsClassic() ? renderClassicHelloActions() : '') +
      '</div>') +
      renderLogoPrompt() +
      renderKpis() +
      renderWfStrip() +
      '<div class="tma-portal-home-grid">' +
      renderHomeGrid(s, show) +
      '</div>' +
      (window.TMAPortalHomeLibrary ? window.TMAPortalHomeLibrary.render() : '') +
      '</div>';

    /*
     * Reconcile rather than replace.
     *
     * Assigning innerHTML here destroyed and rebuilt the whole Dashboard on
     * every render, including each Recent Files thumbnail and the profile
     * photo, which is what made the panel blink and the images re-request. The
     * panels and rows carry stable keys, so unchanged rows are now left
     * untouched and only genuinely changed ones are rewritten.
     */
    /*
     * …and don't reconcile at all when there is nothing to reconcile.
     *
     * Six background loaders answer on every visit to this view, and each one
     * called mount(). Morph made those cheap in DOM terms, but the work either
     * side of it was not: the masonry pass below tears every tile out of its
     * absolute position, forces a reflow to re-measure, and packs them again —
     * twice per render, six times per visit. Comparing the rendered string
     * first turns a no-op render into an actual no-op.
     *
     * The comparison is exact and the string is built from state, so anything
     * that genuinely changed still gets through.
     */
    var rendered = el.firstElementChild;
    var unchanged = el._homeHtml === html &&
      !!rendered && rendered.getAttribute('data-node-id') === 'portal-home';
    // Rescue Today before morph, hello actions HTML has no Today node, so a
    // patch would throw the parked control away and it would never come back.
    restoreTodayToShell();
    if (!unchanged) {
      if (window.TMAMorph) window.TMAMorph.patch(el, html);
      else el.innerHTML = html;
      el._homeHtml = html;
    }
    if (window.TMAOfflineDownload && window.TMAOfflineDownload.paint) window.TMAOfflineDownload.paint();

    homeRerender = rerender;
    paintHeaderHello(heroSrc, me);
    if (layoutIsClassic()) parkTodayInHello(el);

    // Wiring runs after every render, but the nodes it walks now survive across
    // renders, so each binding is registered once per element rather than once
    // per render. Without this, a single click would fire N times on the Nth
    // render. See TMAMorph.unwired.
    var pick = window.TMAMorph
      ? function (sel) { return window.TMAMorph.unwired(el, sel); }
      : function (sel) { return Array.prototype.slice.call(el.querySelectorAll(sel)); };
    var bind = window.TMAMorph
      ? window.TMAMorph.on
      : function (node, type, fn) { if (node) node.addEventListener(type, fn); };

    // A KPI card opens the page whose numbers it summarises.
    pick('[data-kpi-nav]').forEach(function (cardEl) {
      var go = function () {
        var nav = KPI_NAVS[cardEl.getAttribute('data-kpi-nav')];
        if (nav) navigate(nav);
      };
      bind(cardEl, 'click', go);
      bind(cardEl, 'keydown', function (e) {
        if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); go(); }
      });
    });

    if (window.TMAOverview && typeof window.TMAOverview.bindRoadActions === 'function') {
      window.TMAOverview.bindRoadActions(el);
    }
    if (!opts.fromLoad) refreshRoad(el);

    // Packed here, in the same task as the morph, so the CSS-grid fallback
    // is never painted. packHome decides whether anything has to move.
    packHome(el);

    el._homeLibRerender = function () { mount(el, { fromLoad: true }); };
    if (window.TMAPortalHomeLibrary) {
      window.TMAPortalHomeLibrary.wire(el);
    }

    pick('[data-home-shortcut]').forEach(function (b) {
      b.addEventListener('click', function () {
        var id = b.getAttribute('data-home-shortcut');
        var sc = SHORTCUTS.filter(function (x) { return x.id === id; })[0];
        if (!sc) return;
        if (sc.nav) { navigate(sc.nav); return; }
        if (id === 'share-files') shareFilesModal('share');
        if (id === 'request-files') requestFiles();
        if (id === 'new-user-folders') newUserFoldersModal(rerender);
      });
    });

    /*
     * A file opens where every other list in the portal opens one: the File
     * Library's viewer, through TMAFileActions — the same window, with the
     * file's comments, versions, approvals and details. Naming a row and then
     * dropping the reader into the folder it lives in, which is what these two
     * panels used to do, left them to find it again among everything else in
     * there.
     *
     * The panel's other files go with it, so the viewer's rail steps through
     * the list that was clicked, and anything an action changes in there (a
     * rename, a delete) is reloaded back into the panel.
     */
    function openHomeFile(list, id) {
      var actions = window.TMAFileActions;
      if (!actions || typeof actions.open !== 'function') return false;

      var files = (list || [])
        .filter(function (f) { return f.kind !== 'folder' && homeFilePayloads[f.id]; })
        .map(function (f) { return homeFilePayloads[f.id]; });
      var row = files.filter(function (f) { return String(f.id) === String(id); })[0];
      if (!row) return false;

      actions.open(row, function () { loadHomeFiles(el); }, files);

      return true;
    }

    pick('[data-home-file]').forEach(function (b) {
      b.addEventListener('click', function () {
        if (b.getAttribute('data-home-file-kind') === 'folder') {
          navigate({ navId: 'folders-all', view: 'folders', title: 'Folders', crumb: 'Folders', folderId: b.getAttribute('data-home-file') });
          return;
        }
        if (openHomeFile(data().state().recentFiles, b.getAttribute('data-home-file'))) return;
        // No viewer on the page: open the file's own folder, falling back to
        // the File Box when it has none.
        var folderId = b.getAttribute('data-home-file-folder');
        navigate(folderId
          ? { navId: 'folders-all', view: 'folders', title: 'Folders', crumb: 'Folders', folderId: folderId }
          : { navId: 'folders-filebox', view: 'folders', title: 'File Box', crumb: 'File Library / File Box' });
      });
      b.addEventListener('contextmenu', function (e) {
        if (b.getAttribute('data-home-file-kind') === 'folder') return;
        var row = homeFilePayloads[b.getAttribute('data-home-file')];
        var acts = window.TMAFileActions;
        if (!row || !acts || !acts.menu) return;
        e.preventDefault();
        acts.menu(e.clientX, e.clientY, row, function () { loadHomeFiles(el); });
      });
    });

    pick('[data-home-favorite]').forEach(function (b) {
      b.addEventListener('click', function () {
        var kind = b.getAttribute('data-home-favorite-kind');
        if (kind === 'folder') {
          // Open the favorited folder itself.
          navigate({ navId: 'folders-all', view: 'folders', title: 'Folders', crumb: 'Folders', folderId: b.getAttribute('data-home-favorite') });
          return;
        }
        var favs = (data().state().folders || {}).favorites;
        if (openHomeFile(favs, b.getAttribute('data-home-favorite'))) return;
        // Open the file's folder, or fall back to the Favorites section.
        var folderId = b.getAttribute('data-home-favorite-folder');
        navigate(folderId
          ? { navId: 'folders-all', view: 'folders', title: 'Folders', crumb: 'Folders', folderId: folderId }
          : { navId: 'folders-favorites', view: 'folders', title: 'Favorites', crumb: 'File Library / Favorites' });
      });
      b.addEventListener('contextmenu', function (e) {
        if (b.getAttribute('data-home-favorite-kind') === 'folder') return;
        var row = homeFilePayloads[b.getAttribute('data-home-favorite')];
        var acts = window.TMAFileActions;
        if (!row || !acts || !acts.menu) return;
        e.preventDefault();
        acts.menu(e.clientX, e.clientY, row, function () { loadHomeFiles(el); });
      });
    });

    pick('[data-home-email]').forEach(function (b) {
      b.addEventListener('click', function () {
        var id = b.getAttribute('data-home-email');
        navigate({
          navId: 'email',
          view: 'email',
          title: 'Email',
          crumb: 'Email',
          emailMessageId: id || null,
        });
      });
    });

    pick('[data-home-email-open]').forEach(function (b) {
      b.addEventListener('click', function () {
        navigate({ navId: 'email', view: 'email', title: 'Email', crumb: 'Email' });
      });
    });

    pick('[data-home-chat]').forEach(function (b) {
      b.addEventListener('click', function () {
        var id = b.getAttribute('data-home-chat');
        navigate({
          navId: 'so-messages',
          view: 'messages',
          title: 'Messages',
          crumb: 'Messages',
          openConversationId: id || null,
        });
      });
    });

    pick('[data-home-chat-open]').forEach(function (b) {
      b.addEventListener('click', function () {
        navigate({ navId: 'so-messages', view: 'messages', title: 'Messages', crumb: 'Messages' });
      });
    });

    pick('[data-home-comments-all]').forEach(function (b) {
      b.addEventListener('click', function () {
        navigate({
          navId: 'workflows-feedback',
          view: 'workflows',
          title: 'Feedback And Comments',
          crumb: 'Workflows / Feedback And Comments',
        });
      });
    });

    pick('[data-home-work-file]').forEach(function (b) {
      b.addEventListener('click', function () {
        markWorkCommentRead(b.getAttribute('data-home-work-comment'));
        openWorkFile(
          b.getAttribute('data-home-work-file'),
          b.getAttribute('data-home-work-folder')
        );
      });
    });

    pick('[data-home-cip-phase]').forEach(function (b) {
      bind(b, 'click', function (e) {
        e.preventDefault();
        e.stopPropagation();
        var phase = b.getAttribute('data-home-cip-phase');
        if (phase !== 'pre_approval' && phase !== 'post_approval' && phase !== 'add_on') return;
        if (phase === homeCipPhase) return;
        homeCipPhase = phase;
        mount(el, { fromLoad: true });
      });
    });

    pick('[data-home-cip-bucket]').forEach(function (b) {
      b.addEventListener('click', function () {
        openCipBucket(
          b.getAttribute('data-home-cip-bucket'),
          b.getAttribute('data-home-cip-lane')
        );
      });
    });

    pick('[data-home-employee-action]').forEach(function (b) {
      b.addEventListener('click', function (e) {
        e.preventDefault();
        e.stopPropagation();
        openEmployeeAction(
          b.getAttribute('data-home-employee'),
          b.getAttribute('data-home-employee-action')
        );
      });
    });

    /* The greeting and avatar are rendered directly in the markup above when
     * TMACurrentUser is ready. When it isn't yet, the skeleton stands until
     * current-user.js's own listener fires and re-renders this view, no
     * post-render patching of the DOM is needed here.
     * The picture picker itself is owned by current-user.js (delegated click). */

    bind(el.querySelector('[data-home-edit]'), 'click', function () { editDashboardModal(rerender); });
    bind(el.querySelector('[data-home-tutorial]'), 'click', function () {
      if (window.TMADashboardTour) window.TMADashboardTour.start();
    });
    bind(el.querySelector('[data-home-wf-strip]'), 'click', function () {
      var s = data().state();
      s.dashboardWorkflowStrip = !workflowStripVisible();
      data().save();
      queueLayoutServerSave();
      refreshWorkForTiles();
      rerender();
    });
    bind(el.querySelector('[data-home-logo-later]'), 'click', function () {
      var firm = providerFirm();
      try { if (firm) localStorage.setItem(LOGO_PROMPT_KEY + firm.id, String(Date.now())); } catch (e) { /* session only */ }
      rerender();
    });
    bind(el.querySelector('[data-home-logo-add]'), 'click', function () {
      var firm = providerFirm();
      if (!firm) return;
      // The profile opens the logo dialog for this firm as it paints.
      window.__tmaOpenLogoFor = firm.id;
      navigate({ navId: 'cip-providers', view: 'clients', title: 'Company Profile', crumb: 'CIP Applications / Company Profile' });
    });
    wireWfStrip(el, bind);

    fillShortcutCounts(el);
    watchLiveFiles();
    watchLiveCip();
    watchLiveWork();

    /*
     * Revalidate on a genuine mount, but only what has actually gone stale.
     *
     * This block used to run every endpoint unconditionally on every visit to
     * the Dashboard, force-refreshing the Default Folders as well. Leaving for
     * Email and coming back therefore cost six requests and six renders, for a
     * board that had not changed in the twenty seconds you were away. Each
     * loader is now asked only when its own data is past its window; anything
     * that changes in between arrives through TMALive instead.
     */
    if (!opts.fromLoad) {
      /* An explicit refresh, re-selecting the page you are on, or the
         pull-to-refresh gesture, is a request for the latest, so it ignores
         the windows above. They exist to stop idle navigation from polling,
         not to answer somebody who has just asked. */
      var force = !!opts.refresh;
      hydrateLayoutFromServer(function (changed) {
        // Re-render once when the account layout differs from local cache,
        // and ask for the work lists that layout wants if they differ from
        // the ones on their way.
        if (!changed || !el.isConnected) return;
        scheduleRender(el);
        refreshWorkForTiles();
      });
      var boardStale = force
        || !homeMetricsLoaded || stale(homeMetricsAt, METRICS_FRESH_MS)
        || !homeStaffLoaded || stale(homeStaffAt, PRESENCE_FRESH_MS)
        || !homeEmailLoaded || stale(homeEmailAt)
        || !homeChatsLoaded || stale(homeChatsAt)
        || !homeCipLoaded || stale(homeCipAt, CIP_FRESH_MS)
        || (canReach('workflows.view') && (!homeWorkLoaded || stale(homeWorkAt, WORK_FRESH_MS)));
      if (boardStale) loadHomeBoard(el, { force: force });
      else bindStaffUserListener();
      if (force || !homeFilesLoaded || stale(homeFilesAt)) loadHomeFiles(el);
      loadLibrarySoon(el, force);
    } else if (!boardInflight() && !bootOpen() && !homeStaffInflight &&
      (!homeStaffLoaded || (isStaffUser() && homeStaff && homeStaff.staff === false))) {
      // Retry when identity arrives after an early "not staff" guess, unless
      // the board that answers it is already on its way.
      loadHomeStaff(el);
    } else {
      bindStaffUserListener();
    }
    } finally {
      el._homeMounting = false;
      if (el._homeMountQueued) {
        el._homeMountQueued = false;
        mount(el, { fromLoad: true });
      }
    }
  }

  /*
   * The strip under the grid: Default Folders and the forty-row table.
   *
   * Its first load is eight requests (shortcuts, two listings, the library
   * settings, a preview per default folder) for a section that starts a
   * viewport and a half down the page, and at boot they queued in front of
   * the tiles the reader was actually looking at. So the first load waits:
   * for the strip to come near the viewport, or LIBRARY_DEFER_MS after the
   * first mount, whichever is first. Once the strip has loaded, revisits
   * revalidate on its own schedule as before, and an explicit refresh
   * loads at once.
   *
   * Only forced on an explicit refresh. A forced load replaced
   * state.defaults with preview-less folders straight away, so every card
   * on the strip read "Nothing in this folder yet" until the previews came
   * back, the Default Folders blanking on every visit. Left to itself the
   * strip revalidates on its own schedule and repaints only what changed.
   */
  var libraryLoadPending = false;

  function loadLibrarySoon(el, force) {
    var lib = window.TMAPortalHomeLibrary;
    if (!lib) return;

    var load = function () {
      libraryLoadPending = false;
      if (!el.isConnected) return;
      lib.load(function () {
        applyRecentFromLibrary();
        scheduleRender(el);
      }, force);
    };

    if (force || (lib.state && lib.state.loaded)) { load(); return; }
    if (libraryLoadPending) return;
    libraryLoadPending = true;

    var timer = setTimeout(load, LIBRARY_DEFER_MS);
    var strip = el.querySelector('[data-key="home-below"]');
    if (strip && typeof IntersectionObserver !== 'undefined') {
      var io = new IntersectionObserver(function (entries) {
        if (!entries.some(function (entry) { return entry.isIntersecting; })) return;
        io.disconnect();
        clearTimeout(timer);
        load();
      }, { rootMargin: '200px' });
      io.observe(strip);
    }
  }

  /*
   * Files change → the file tiles change, and nothing else does.
   *
   * The Dashboard's answer to "update automatically when new files are added"
   * is the signal the rest of the portal already uses (App\Support\Realtime\Live
   * → TMALive), not a shorter poll. An upload, a rename, a move or a delete
   * emits `files`; this refetches Recent Files, Favorites and the Default
   * Folders strip, and the render-diff above means nothing repaints unless the
   * rows genuinely differ.
   */
  var liveFilesBound = false;
  function watchLiveFiles() {
    if (liveFilesBound || !window.TMALive) return;
    liveFilesBound = true;

    function dashMount() {
      var el = document.querySelector('[data-view="dashboard"] [data-portal-mount]');
      return el && el.isConnected ? el : null;
    }

    window.TMALive.register(window.TMALive.RESOURCES.FILES, function () {
      var el = dashMount();
      if (!el) return null;
      // Force past the freshness window: this is a signal that the data has
      // actually changed, not a speculative revalidation.
      homeFilesAt = 0;
      loadHomeFiles(el);
      if (!window.TMAPortalHomeLibrary) return null;
      return window.TMAPortalHomeLibrary.refresh(function () {
        applyRecentFromLibrary();
        scheduleRender(dashMount());
      });
    }, {
      // Registered for the life of the page, so skip the work whenever the
      // Dashboard is not the view on screen.
      active: function () {
        var view = document.querySelector('.tma-dash__view[data-view="dashboard"]');
        return !!view && !view.hidden;
      },
    });
  }

  /*
   * A comment is written, a request is answered, or a CIP document is marked
   * Update required → the work tiles and the strip under the KPIs move.
   *
   * Workflows and CIP keep their own registrations for the same reason the
   * CIP row does: an approval does not touch Recent Files, and an upload does
   * not move a conversation. The strip reads both resources, so each signal
   * refetches the same `/portal/dashboard/work` list.
   *
   * The 60-second poll below stays as the backstop. This is the path that
   * makes the strip live; the timer is what covers a portal that cannot reach
   * Reverb at all, which is a configuration this app has shipped in more than
   * once.
   */
  var liveWorkBound = false;
  function dashPortalMount() {
    var el = document.querySelector('[data-view="dashboard"] [data-portal-mount]');
    return el && el.isConnected ? el : null;
  }

  function dashboardViewOpen() {
    var view = document.querySelector('.tma-dash__view[data-view="dashboard"]');
    return !!view && !view.hidden;
  }

  function refreshHomeWorkLive() {
    var el = dashPortalMount();
    if (!el) return null;

    // Force past the freshness window: this is a signal that something
    // actually changed, not a speculative revalidation.
    homeWorkAt = 0;

    /*
     * Off screen, zeroing that window IS the job — which is why this does
     * the check itself rather than handing TMALive an `active` guard. The
     * guard returns before any of this runs, so a comment written while the
     * reader was in Email left the board thinking it was fresh, and walking
     * back in under the minute showed them yesterday's strip. Refetching a
     * board nobody is looking at is still pure cost; mount() asks on the way
     * back instead.
     */
    if (!dashboardViewOpen()) return null;

    return loadHomeWork(el, { skipTimer: true });
  }

  function watchLiveWork() {
    if (liveWorkBound || !window.TMALive) return;
    liveWorkBound = true;

    window.TMALive.register(window.TMALive.RESOURCES.WORKFLOWS, refreshHomeWorkLive);
  }

  /*
   * An application or CIP document moves → the KPI counts and the strip move.
   *
   * Its own registration rather than a second job on the files entry, for the
   * reason clients.js gives for keeping its CIP entry separate: a status change
   * does not touch Recent Files and an upload does not move a bucket, so one
   * shared entry would make every write on either side refetch the other's.
   * This is the same `cip` signal the applications table listens to, which is
   * what keeps the card, the strip, and the list they open onto in step.
   */
  var liveCipBound = false;
  function watchLiveCip() {
    if (liveCipBound || !window.TMALive) return;
    liveCipBound = true;

    window.TMALive.register(window.TMALive.RESOURCES.CIP, function () {
      var el = dashPortalMount();
      if (!el) return null;
      // Force past the freshness window: this is a signal that a status
      // actually changed, not a speculative revalidation.
      homeCipAt = 0;

      if (!dashboardViewOpen()) {
        // Same bargain as the strip: remember it is stale, refetch on the
        // way back. The `active` guard used to skip this entirely, so a
        // document marked Update required while the reader was in Clients
        // left the strip claiming nothing had happened.
        homeWorkAt = 0;
        return null;
      }

      loadHomeCip(el);
      return refreshHomeWorkLive();
    });
  }

  /*
   * On DOMContentLoaded, not at parse, two orderings force it. The store's
   * reads are scoped to the account, and the account is set by
   * current-user.js, which parses AFTER this file: a read fired at parse
   * looks under the anonymous scope and misses everything. Deferred scripts
   * all parse before DCL fires, and the desktop's remembered /me applies
   * synchronously during current-user's parse, so at DCL the scope is set,
   * and the dashboard view mounts later still. (readyState guard because a
   * deferred script can, in odd embeddings, run after DCL already fired.)
   */
  /*
   * The deferred-script trap, in its precise form: while deferred scripts
   * execute, readyState is ALREADY 'interactive', but DOMContentLoaded has
   * NOT fired yet; it fires after the last deferred script returns. A guard
   * on `readyState === 'loading'` therefore runs immediately, at parse,
   * before current-user.js (later in the order) has told the store whose
   * scope to read, and every get() misses. 'complete' is the only state
   * that proves DCL is in the past. Both listeners, once-guarded, cover the
   * sliver between DCL and load.
   */
  var hydrated = false;
  var hydrateOnce = function () {
    if (hydrated) return;
    hydrated = true;
    hydrateHomeState();
    // The photos behind every page, fetched at start rather than on the
    // Dashboard's first paint.
    loadHeroImages(null);
    // Settings → Background Photos changed them: paint the new set at once.
    document.addEventListener('tma:backgrounds-changed', function () {
      var mountEl = document.querySelector('[data-view="dashboard"] [data-portal-mount]');
      loadHeroImages(mountEl && mountEl.childElementCount ? mountEl : null);
    });
  };
  if (document.readyState === 'complete') {
    hydrateOnce();
  } else {
    document.addEventListener('DOMContentLoaded', hydrateOnce);
    window.addEventListener('load', hydrateOnce);
  }

  if (window.TMAPortalViews) window.TMAPortalViews.register('dashboard', mount);

  window.TMAPortalHome = window.TMAPortalHome || {};
  window.TMAPortalHome.restoreTodayToShell = restoreTodayToShell;
  window.TMAPortalHome.setMetricsPeriod = setMetricsPeriod;
})();
