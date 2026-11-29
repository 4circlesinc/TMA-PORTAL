/*
 * TMA - Right sidebar sections (section 1, section 5).
 *
 * Fills the existing right sidebar's three sections. Notifications, Activities,
 * Applications, with real data from the shared stores (notifications, activity)
 * and the CIP preview API. The layout, spacing, and card styles are untouched;
 * only the content is now live.
 *
 * The third section is the reader's own caseload, not the firm's directory. An
 * administrator sees the whole book capped at fifteen rows; everybody else sees
 * the applications assigned to them. The server decides that, see
 * CipApplicationController::preview - the sidebar only asks.
 *
 * Re-renders are per-section and scroll-preserving: a new notification updates
 * just that list, never the whole panel, and never resets the scroll position
 * (section 25). Items are clickable and open their record in place via the shell's
 * SPA navigator (section 5).
 *
 * Global: window.TMARightSidebar
 */
(function () {
  'use strict';

  var R = function () { return window.TMANotifyRender; };
  var ROOT = window.__TMA_SITE_ROOT || '';
  var APPS_MIN = 6;
  // The server caps at fifteen too; asking for more would be trimmed anyway.
  var APPS_MAX = 15;

  function mount(root) {
    var rightbar = root.querySelector('.tma-dash__rightbar');
    if (!rightbar || rightbar._rbMounted) return;
    rightbar._rbMounted = true;

    // Prefer the shell's hosts: their skeleton rows are already on screen and
    // stay there until real rows morph over them, so nothing is emptied and
    // refilled. Fall back to building them when an older page still has
    // prototype filler.
    var host = rightbar.querySelector('[data-rb-sections]');
    if (host) {
      ['notifications', 'activities'].forEach(function (kind) {
        var sec = host.querySelector('[data-rb-section="' + kind + '"]');
        if (sec && !sec.querySelector('[data-rb-footer="' + kind + '"]')) {
          var foot = document.createElement('div');
          foot.className = 'tma-dash__rb-footer';
          foot.setAttribute('data-rb-footer', kind);
          foot.hidden = true;
          sec.appendChild(foot);
        }
      });
    } else {
      Array.prototype.slice.call(rightbar.querySelectorAll('.tma-dash__rb-section')).forEach(function (n) { n.remove(); });
      host = document.createElement('div');
      host.className = 'tma-dash__rb-sections';
      host.setAttribute('data-rb-sections', '');
      host.innerHTML =
        section('notifications', 'Notifications') +
        section('activities', 'Activities') +
        section('applications', 'Applications');
      rightbar.appendChild(host);
    }

    // Online now sits first: who is here is what the rail is glanced at for.
    if (!host.querySelector('[data-rb-section="online"]')) {
      host.insertAdjacentHTML('afterbegin', section('online', 'Online now'));
    }

    var apps = { items: [], loaded: false, loading: false, error: false, forbidden: false };
    // Kept for load-more while a section is temporarily expanded; "See all"
    // navigates to the full Overview tabs instead of expanding in place.
    var expanded = { notifications: false, activities: false };

    /* Preview counts per section: more on a tall window, fewer on a short
       one so Applications still starts above the fold. The stylesheet is the
       authority (--rb-cap-* on .tma-dash__rightbar, dashboard.css): it
       reserves each section's height for exactly this many rows before the
       data is in, and reading the caps back from it is what keeps the two
       from disagreeing. The arithmetic below is the same ladder for a page
       whose stylesheet predates the tokens. */
    function previewLimits() {
      var style = window.getComputedStyle(rightbar);
      var fromCss = function (kind) {
        var n = parseInt(style.getPropertyValue('--rb-cap-' + kind), 10);
        return n > 0 ? n : 0;
      };
      var caps = {
        applications: fromCss('applications'),
        notifications: fromCss('notifications'),
        activities: fromCss('activities'),
      };
      if (caps.applications && caps.notifications && caps.activities) return caps;

      var h = rightbar.clientHeight || window.innerHeight || 800;
      var appsLimit = APPS_MIN;
      if (h >= 900) appsLimit = APPS_MAX;
      else if (h >= 780) appsLimit = 10;

      var notifLimit = 6;
      var actLimit = 6;
      if (h < 720) { notifLimit = 4; actLimit = 3; }
      else if (h < 820) { notifLimit = 5; actLimit = 4; }
      if (h < 640) { notifLimit = 3; actLimit = 2; }

      return {
        applications: caps.applications || appsLimit,
        notifications: caps.notifications || notifLimit,
        activities: caps.activities || actLimit,
      };
    }

    /* ── renderers ─────────────────────────────────────────────── */
    function bodyEl(kind) { return host.querySelector('[data-rb-body="' + kind + '"]'); }
    function footerEl(kind) { return host.querySelector('[data-rb-footer="' + kind + '"]'); }

    function withScroll(fn) {
      var top = rightbar.scrollTop;
      fn();
      rightbar.scrollTop = top;
    }

    /* Reconcile rather than rewrite: a re-render keeps the rows that did not
       change, so a person's photo is not re-fetched and the section is never
       empty between one paint and the next. The shell's skeleton rows are
       morphed over the same way. */
    function patch(el, html) {
      if (window.TMAMorph && window.TMAMorph.patch) window.TMAMorph.patch(el, html);
      else el.innerHTML = html;
    }

    function moreControl(kind, hasMore) {
      if (!expanded[kind] || !hasMore) return '';
      return '<button type="button" class="tma-dash__rb-more" data-rb-more="' + kind + '">Load more</button>';
    }

    function seeAllControl(kind) {
      var label = kind === 'notifications' ? 'See all notifications' : 'See all activities';
      return '<button type="button" class="tma-dash__rb-see-all" data-rb-see-all="' + kind + '">' + label + '</button>';
    }

    function syncFooter(kind, total, previewCount, hasMore) {
      var foot = footerEl(kind);
      if (!foot) return;
      // Always offer See all so users can open the full page even with few items.
      var html = seeAllControl(kind) + moreControl(kind, hasMore);
      patch(foot, html);
      foot.hidden = !html;
    }

    function renderNotifications() {
      var el = bodyEl('notifications');
      if (!el) return;
      var s = window.TMANotifications.state;
      var limits = previewLimits();
      withScroll(function () {
        // Not yet asked as well as still loading: the skeleton stays until
        // there is an answer, rather than "all caught up" for a frame.
        if (!s.loaded && !s.error) { patch(el, R().skeleton(3)); syncFooter('notifications', 0, limits.notifications, false); return; }
        if (s.error && !s.items.length) { patch(el, R().errorState('Could not load notifications.')); syncFooter('notifications', 0, limits.notifications, false); return; }
        if (!s.items.length) { patch(el, R().emptyState('You are all caught up.', 'Bell')); syncFooter('notifications', 0, limits.notifications, false); return; }
        var preview = limits.notifications;
        var rows = expanded.notifications ? s.items : s.items.slice(0, preview);
        patch(el, rows.map(function (it) { return R().notificationItem(it, 'sidebar'); }).join(''));
        syncFooter('notifications', s.items.length, preview, !!s.hasMore);
      });
    }

    function renderActivities() {
      var el = bodyEl('activities');
      if (!el) return;
      var s = window.TMAActivities.state;
      var limits = previewLimits();
      withScroll(function () {
        if (!s.loaded && !s.error) { patch(el, R().skeleton(3)); syncFooter('activities', 0, limits.activities, false); return; }
        if (s.error && !s.items.length) { patch(el, R().errorState('Could not load activity.')); syncFooter('activities', 0, limits.activities, false); return; }
        if (!s.items.length) { patch(el, R().emptyState('No recent activity.', 'ClockCounterClockwise')); syncFooter('activities', 0, limits.activities, false); return; }
        var preview = limits.activities;
        var rows = expanded.activities ? s.items : s.items.slice(0, preview);
        patch(el, rows.map(function (it) {
          return R().activityItem(it, 'sidebar');
        }).join(''));
        syncFooter('activities', s.items.length, preview, !!s.hasMore);
      });
    }

    function renderApplications() {
      var el = bodyEl('applications');
      if (!el) return;
      var limits = previewLimits();
      withScroll(function () {
        if (!apps.loaded && !apps.error) { patch(el, R().skeleton(3)); return; }
        if (apps.forbidden) {
          // No reach into the module (the feature is off, or this account is
          // not part of it). Hide the section rather than explain it.
          var sec = host.querySelector('[data-rb-section="applications"]');
          if (sec) sec.hidden = true;
          return;
        }
        if (apps.error && !apps.items.length) { patch(el, R().errorState('Could not load applications.')); return; }
        if (!apps.items.length) { patch(el, R().emptyState('No applications yet.', 'IdentificationCard')); return; }
        patch(el, apps.items.slice(0, limits.applications).map(applicationItem).join(''));
      });
    }

    function applicationItem(a) {
      var name = a.applicantName && a.applicantName !== '-' ? a.applicantName : 'Application';
      // The file number under the name, and the status when there is no number,
      // so a row is never just a face and a name.
      var sub = a.number || a.statusLabel || '';
      // The applicant's real portrait when one is filed; the initials tile
      // only stands in when there isn't (section 5).
      var initials = R().initialsUri(name);
      var photo = a.photo;
      var src = (photo && /^(https?:|\/(storage|media|portal)\/|data:)/.test(photo)) ? photo : initials;
      return '<div class="tma-dash__contact" role="button" tabindex="0" data-cip-app-uid="' + R().esc(a.clientUid || '') + '">' +
        '<img class="tma-dash__rb-avatar" src="' + R().esc(src) + '" alt="" ' +
          "onerror=\"this.onerror=null;this.src='" + initials + "'\">" +
        '<span class="tma-dash__contact-name">' + R().esc(name) +
        (sub ? '<span class="tma-dash__contact-company">' + R().esc(sub) + '</span>' : '') +
        '</span></div>';
    }

    /* ── applications data ───────────────────────── */
    function loadApplications() {
      if (apps.loaded || apps.loading) return;
      apps.loading = true;
      renderApplications();
      /*
       * Preview only: the sidebar paints at most fifteen rows, and the
       * endpoint refuses to return more. The full table lives at
       * /citizenship-applications and is a much heavier read.
       *
       * There is no client-side capability for the module, so reach is the
       * server's answer: a 404 (module off, or this account is not part of
       * it) hides the section the same way a 403 does.
       */
      var limit = Math.max(APPS_MAX, previewLimits().applications);
      /*
       * Last time's rows, kept on the device: painted at once instead of a
       * skeleton, and kept on screen with no connection instead of "Could
       * not load". The server's answer replaces them when it comes.
       */
      var answered = false;
      var store = window.TMAStore;
      var fromDevice = store && !apps.items.length
        ? store.get(APPS_KEPT).then(function (v) { return v || null; }, function () { return null; })
        : Promise.resolve(null);
      var adopt = function (rows) {
        if (!Array.isArray(rows) || apps.items.length) return false;
        apps.items = rows;
        apps.loaded = true;
        apps.error = false;
        renderApplications();
        return true;
      };
      fromDevice.then(function (rows) { if (!answered) adopt(rows); });
      window.TMANotifyAPI.api(ROOT + '/portal/cip/applications/preview?limit=' + encodeURIComponent(limit)).then(function (data) {
        answered = true;
        apps.items = (data && data.applications) || [];
        apps.loaded = true;
        apps.loading = false;
        apps.error = false;
        if (store) { try { store.put(APPS_KEPT, apps.items); } catch (e) { /* next time */ } }
        renderApplications();
      }).catch(function (err) {
        answered = true;
        apps.loading = false;
        if (err && (err.status === 404 || err.status === 403 || err.status === 401)) {
          apps.forbidden = true;
          apps.error = true;
          renderApplications();
          return;
        }
        fromDevice.then(function (rows) {
          if (!apps.items.length && !adopt(rows)) apps.error = true;
          renderApplications();
        });
      });
    }
    var APPS_KEPT = 'rail:applications';

    /* ── online now ────────────────────────────────────────────── */
    /*
     * Everyone signed in right now, from the same presence board the home
     * page's People panel reads (/portal/dashboard/staff), kept current by
     * the live presence events and a slow poll as the safety net. Accounts
     * without presence.view get { staff: false } and the section stays
     * hidden.
     */
    var ONLINE_CAP = 10;
    var ONLINE_POLL_MS = 60000;
    var people = { list: [], loaded: false, hidden: false };

    function onlineSection() { return host.querySelector('[data-rb-section="online"]'); }

    /* "Just now", "1 min ago", "2 hrs ago", "3 days ago". */
    function agoLabel(iso) {
      var t = iso ? new Date(iso).getTime() : NaN;
      if (isNaN(t)) return 'Recently';
      var mins = Math.max(0, Math.floor((Date.now() - t) / 60000));
      if (mins < 1) return 'Just now';
      if (mins < 60) return mins + (mins === 1 ? ' min ago' : ' mins ago');
      var hrs = Math.floor(mins / 60);
      if (hrs < 24) return hrs + (hrs === 1 ? ' hr ago' : ' hrs ago');
      var days = Math.floor(hrs / 24);
      if (days < 30) return days + (days === 1 ? ' day ago' : ' days ago');
      var months = Math.floor(days / 30);
      return months + (months === 1 ? ' month ago' : ' months ago');
    }

    /*
     * The ten people most recently here: everyone online first, then the
     * rest by when they were last seen. Somebody who has never signed in is
     * not "recent" and is left out.
     */
    function recentPeople() {
      var others = people.list.filter(function (p) { return !p.self && (p.online || p.lastSeenAt || p.lastSeen); });
      others.sort(function (a, b) {
        if (!!a.online !== !!b.online) return a.online ? -1 : 1;
        var ta = a.lastSeenAt ? new Date(a.lastSeenAt).getTime() : 0;
        var tb = b.lastSeenAt ? new Date(b.lastSeenAt).getTime() : 0;
        return tb - ta;
      });
      return others.slice(0, ONLINE_CAP);
    }

    function renderOnline() {
      var sec = onlineSection();
      var el = bodyEl('online');
      if (!sec || !el) return;
      sec.hidden = people.hidden;
      if (people.hidden) return;
      if (!people.loaded) { patch(el, R().skeleton(2)); return; }

      var onlineCount = people.list.filter(function (p) { return p.online && !p.self; }).length;
      var title = sec.querySelector('.tma-dash__rb-title');
      if (title) title.textContent = onlineCount ? 'Online now (' + onlineCount + ')' : 'Recently online';

      var rows = recentPeople();
      if (!rows.length) { patch(el, '<p class="tma-dash__rb-online-empty">Nobody else has signed in yet.</p>'); return; }
      patch(el, rows.map(personRow).join(''));
    }

    function personRow(p) {
      var name = p.name || 'Someone';
      var initials = R().initialsUri(name);
      var src = window.TMACurrentUser && window.TMACurrentUser.avatarSrc
        ? window.TMACurrentUser.avatarSrc(p.avatar, name) : (p.avatar || initials);
      var dot = p.online
        ? (window.TMAPresence && window.TMAPresence.dotColor ? window.TMAPresence.dotColor(p) : '#22c55e')
        : '#98a2b3';
      var when = p.online ? (p.statusLabel || 'Online') : agoLabel(p.lastSeenAt);
      return '<div class="tma-dash__contact tma-dash__rb-person" role="button" tabindex="0" data-key="online-' + R().esc(p.id) + '"' +
        ' data-rb-online-user="' + R().esc(p.id) + '" title="Message ' + R().esc(name) + '">' +
        '<span class="tma-dash__rb-online-face" style="--presence-dot:' + R().esc(dot) + '">' +
        '<img src="' + R().esc(src) + '" alt="" width="32" height="32" loading="lazy" ' +
        "onerror=\"this.onerror=null;this.src='" + initials + "'\">" +
        '</span>' +
        '<span class="tma-dash__contact-name"><span class="tma-dash__rb-person-name">' + R().esc(name) + '</span>' +
        '<span class="tma-dash__contact-company' + (p.online ? ' tma-dash__rb-person-online' : '') + '">' + R().esc(when) + '</span>' +
        '</span></div>';
    }

    function loadOnline() {
      fetch(ROOT + '/portal/dashboard/staff', {
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      }).then(function (r) { return r.ok ? r.json() : null; })
        .catch(function () { return null; })
        .then(function (json) {
          if (!json) { if (!people.loaded) people.hidden = true; renderOnline(); return; }
          people.hidden = json.staff === false;
          people.list = json.employees || [];
          people.loaded = true;
          renderOnline();
        });
    }

    document.addEventListener('tma:presence-status', function (ev) {
      var p = ev.detail;
      if (!p || !people.loaded) return;
      people.list = people.list.map(function (person) {
        if (person.id !== p.userId) return person;
        if (window.TMAPresence && window.TMAPresence.applyRemoteToPerson) {
          return window.TMAPresence.applyRemoteToPerson(Object.assign({}, person), p);
        }
        return Object.assign({}, person, {
          online: typeof p.online === 'boolean' ? p.online : p.status !== 'offline',
          statusLabel: p.label,
        });
      });
      renderOnline();
    });

    setInterval(function () { if (!document.hidden && !people.hidden) loadOnline(); }, ONLINE_POLL_MS);
    document.addEventListener('visibilitychange', function () { if (!document.hidden && !people.hidden) loadOnline(); });

    /* ── data wiring ───────────────────────────────────────────── */
    window.TMANotifications.subscribe(renderNotifications);
    window.TMAActivities.subscribe(renderActivities);

    function loadAll() {
      window.TMANotifications.ensureLoaded({ limit: 20 });
      window.TMAActivities.ensureLoaded({ limit: 20 });
      loadApplications();
      loadOnline();
    }

    // Paint whatever is already known, then ensure fresh data. A section with
    // nothing known yet keeps the shell's skeleton rows.
    renderNotifications();
    renderActivities();
    renderApplications();
    renderOnline();
    loadAll();

    var resizeTimer = null;
    window.addEventListener('resize', function () {
      clearTimeout(resizeTimer);
      resizeTimer = setTimeout(function () {
        if (!expanded.notifications) renderNotifications();
        if (!expanded.activities) renderActivities();
        renderApplications();
      }, 120);
    });

    /* ── clicks: open the record in place ──────────────────────── */
    host.addEventListener('click', function (e) {
      var retry = e.target.closest('[data-rb-retry]');
      if (retry) {
        e.preventDefault();
        var sec = retry.closest('[data-rb-section]');
        var kind = sec && sec.getAttribute('data-rb-section');
        if (kind === 'notifications') window.TMANotifications.load({ limit: 20 });
        else if (kind === 'activities') window.TMAActivities.load({ limit: 20 });
        else if (kind === 'applications') { apps.loaded = false; apps.error = false; loadApplications(); }
        return;
      }

      var seeAll = e.target.closest('[data-rb-see-all]');
      if (seeAll) {
        e.preventDefault();
        var seeKind = seeAll.getAttribute('data-rb-see-all');
        if (seeKind === 'notifications') navigate('/overview?tab=notifications');
        else if (seeKind === 'activities') navigate('/overview?tab=activity');
        return;
      }

      var more = e.target.closest('[data-rb-more]');
      if (more) {
        e.preventDefault();
        var mkind = more.getAttribute('data-rb-more');
        if (mkind === 'notifications') window.TMANotifications.loadMore();
        else if (mkind === 'activities') window.TMAActivities.loadMore();
        return;
      }

      var dismiss = e.target.closest('[data-notification-dismiss]');
      if (dismiss) { e.preventDefault(); e.stopPropagation(); window.TMANotifications.remove(dismiss.getAttribute('data-notification-dismiss')); return; }

      var notif = e.target.closest('[data-notification-id]');
      if (notif) { openNotification(notif.getAttribute('data-notification-id'), notif.getAttribute('data-action-url')); return; }

      var act = e.target.closest('[data-activity-id]');
      if (act) {
        // Into the full Activity table, with this entry scrolled to and lit.
        var actId = act.getAttribute('data-activity-id');
        window.__tmaActivityHighlight = actId;
        navigate('/overview?tab=activity&highlight=' + encodeURIComponent(actId));
        document.dispatchEvent(new CustomEvent('tma:activity-highlight', { detail: { id: actId } }));
        return;
      }

      /*
       * Open the file the way the table opens it: by the hub client's uid,
       * which is what /citizenship-applications/{uid} resolves. The row also
       * carries the application uuid, but that path does not take one.
       */
      var face = e.target.closest('[data-rb-online-user]');
      if (face) {
        e.preventDefault();
        if (window.innerWidth <= 1024) root.classList.remove('is-rb-open');
        if (window.TMADashboard && window.TMADashboard.navigate) {
          window.TMADashboard.navigate({
            navId: 'so-messages', view: 'messages', title: 'Messages', crumb: 'Messages',
            openDirectUserId: Number(face.getAttribute('data-rb-online-user')),
          });
        }
        return;
      }

      var app = e.target.closest('[data-cip-app-uid]');
      if (app) {
        var uid = app.getAttribute('data-cip-app-uid');
        if (uid) navigate('/citizenship-applications/' + encodeURIComponent(uid));
        return;
      }
    });

    // Keyboard access for the role="button" rows.
    host.addEventListener('keydown', function (e) {
      if (e.key !== 'Enter' && e.key !== ' ') return;
      var row = e.target.closest('[data-notification-id],[data-activity-id],[data-cip-app-uid],[data-rb-online-user]');
      if (!row) return;
      e.preventDefault();
      row.click();
    });

    function openNotification(uid, url) {
      window.TMANotifications.markRead(uid);
      navigate(url);
    }

    function navigate(url) {
      if (!url) return;
      // Close the mobile rightbar drawer as we leave.
      if (window.innerWidth <= 1024) root.classList.remove('is-rb-open');
      if (root._portalNavigate) root._portalNavigate(url);
      else window.location.assign((window.__TMA_SITE_ROOT || '') + url);
    }

    function expand(kind) {
      if (kind !== 'notifications' && kind !== 'activities') return;
      expanded[kind] = true;
      var store = kind === 'notifications' ? window.TMANotifications : window.TMAActivities;
      var limits = previewLimits();
      var preview = kind === 'notifications' ? limits.notifications : limits.activities;
      // Pull a fuller page if we only have the compact set so far.
      if (store.state.items.length <= preview && store.state.hasMore) store.loadMore();
      if (kind === 'notifications') renderNotifications(); else renderActivities();
      var sec = host.querySelector('[data-rb-section="' + kind + '"]');
      if (sec) sec.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    rightbar._rbControl = {
      loadAll: loadAll,
      renderNotifications: renderNotifications,
      renderActivities: renderActivities,
      expand: expand,
    };
  }

  /* Expand a sidebar section in place, from the header popup's "See all". */
  function expand(root, kind) {
    var rightbar = root.querySelector('.tma-dash__rightbar');
    if (rightbar && rightbar._rbControl && rightbar._rbControl.expand) rightbar._rbControl.expand(kind);
  }

  function section(kind, title) {
    // Preserve the original activities modifier (draws the connector line).
    var cls = 'tma-dash__rb-section' + (kind === 'activities' ? ' tma-dash__rb-section--activities' : '');
    return '<section class="' + cls + '" data-rb-section="' + kind + '">' +
      '<div class="tma-dash__rb-title">' + title + '</div>' +
      '<div class="tma-dash__rb-body" data-rb-body="' + kind + '"></div>' +
      ((kind === 'notifications' || kind === 'activities')
        ? '<div class="tma-dash__rb-footer" data-rb-footer="' + kind + '" hidden></div>'
        : '') +
    '</section>';
  }

  window.TMARightSidebar = { mount: mount, expand: expand };
})();
