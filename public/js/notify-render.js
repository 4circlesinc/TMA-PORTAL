/*
 * TMA - Shared rendering for notifications & activity items.
 *
 * The one place the visual rules live (section 3, section 4, section 5, section 14):
 *   - A person did it  -> their photo, or an initials tile when there's none.
 *                         Never a broken <img>; a failed photo falls back to
 *                         the same initials tile.
 *   - The system did it -> a Phosphor glyph inside a circular, level-toned
 *                          background. Never an emoji.
 * Every surface (right sidebar, header popups, overview log) renders through
 * these helpers so they always look and behave identically.
 *
 * Global: window.TMANotifyRender
 */
(function () {
  'use strict';

  var ICON = 'images/icons/phosphor/';

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c];
    });
  }

  function iconUrl(name) {
    return ICON + (name || 'Notification') + '.svg';
  }

  /* Initials tile as a data URI, same palette/algorithm as current-user.js /
     the email inbox (seed by email when available) so a person looks the same
     in the mailbox, the bell, the sidebar, and toasts. */
  function initialsUri(name, seed) {
    if (window.TMACurrentUser && typeof window.TMACurrentUser.initialsFor === 'function') {
      return window.TMACurrentUser.initialsFor(name, seed || name);
    }
    var initials = String(name || '?').trim().split(/\s+/).slice(0, 2)
      .map(function (w) { return w.charAt(0); }).join('').toUpperCase() || '?';
    var colors = ['#136da0', '#03a5e9', '#0f9d8c', '#3f9142', '#c77d18', '#b5497e', '#3b6fb8'];
    var n = 0, s = String(seed || name || '');
    for (var i = 0; i < s.length; i++) n = (n + s.charCodeAt(i)) % 997;
    var bg = colors[n % colors.length];
    // Explicit width/height keep the SVG square when CSS height:auto fights us.
    var svg = '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="40" viewBox="0 0 40 40">' +
      '<rect width="40" height="40" rx="20" fill="' + bg + '"/>' +
      '<text x="20" y="21" font-family="Inter, system-ui, sans-serif" font-size="15" font-weight="600" ' +
      'fill="#ffffff" text-anchor="middle" dominant-baseline="central">' + esc(initials) + '</text></svg>';
    return 'data:image/svg+xml,' + encodeURIComponent(svg);
  }

  function isRealPhoto(src) {
    // Portal-served sender photos (faces + brand marks) live under
    // /portal/mail/sender-photo/…, same URLs the inbox list uses.
    if (!src) return false;
    var s = String(src).trim();
    if (!s) return false;
    // Reject dead icon files that are not portal-served photos.
    if (/\.(ico)(\?|$)/i.test(s) && s.indexOf('/portal/mail/sender-photo/') === -1) return false;
    if (/^(https?:|data:)/i.test(s)) return true;
    if (/^\/(storage|media|portal)\//i.test(s)) return true;
    if (/^portal\/mail\/sender-photo\//i.test(s)) return true;
    if (/^media\/avatars\//i.test(s)) return true;
    return false;
  }

  function photoUrl(src, fallback) {
    return isRealPhoto(src) ? src : fallback;
  }

  function personImg(src, fallback, size, imgClass) {
    var url = photoUrl(src, fallback);
    var cls = imgClass ? ' class="' + imgClass + '"' : '';
    // Escape single quotes in the data-URI fallback so onerror stays valid.
    var safeFallback = String(fallback || '').replace(/'/g, '%27');
    return '<img' + cls +
      ' src="' + esc(url) + '" alt="" width="' + size + '" height="' + size + '" ' +
      'decoding="async" loading="lazy" ' +
      'style="width:100%;height:100%;object-fit:cover;object-position:center;display:block;border-radius:0;" ' +
      "onerror=\"this.onerror=null;this.removeAttribute('srcset');this.src='" + safeFallback + "'\">";
  }

  /* Section 14 level -> existing design-system tone. No new colours are invented;
     these all map to tokens the dashboard already ships. */
  var TONES = {
    info: 'blue', reminder: 'blue', success: 'green', warning: 'amber',
    error: 'red', security: 'purple', action_required: 'amber', approval_required: 'purple',
  };
  function levelTone(level) { return TONES[level] || 'blue'; }

  /* Relative time in the portal's existing phrasing ("Just now", "5 minutes
     ago", "Yesterday", "Feb 2, 2026"). */
  function timeLabel(iso) {
    if (!iso) return '';
    var d = new Date(iso);
    if (isNaN(d.getTime())) return '';
    var now = new Date();
    var diff = (now.getTime() - d.getTime()) / 1000;
    if (diff < 45) return 'Just now';
    if (diff < 90) return '1 minute ago';
    if (diff < 3600) { var m = Math.round(diff / 60); return m + ' minute' + (m > 1 ? 's' : '') + ' ago'; }
    if (diff < 5400) return '1 hour ago';
    if (diff < 86400) { var h = Math.round(diff / 3600); return h + ' hour' + (h > 1 ? 's' : '') + ' ago'; }
    var startToday = new Date(now.getFullYear(), now.getMonth(), now.getDate());
    var startYest = new Date(startToday); startYest.setDate(startYest.getDate() - 1);
    if (d >= startYest && d < startToday) return 'Yesterday';
    return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
  }

  /* The leading visual: a person's photo/initials, or a system glyph. Popups
     wrap the photo in a sized span (existing CSS); the sidebar uses a bare
     rb-avatar image, so the markup follows each surface's existing styles. */
  function senderEmail(item) {
    if (item.meta && item.meta.from_email) return String(item.meta.from_email);
    if (item.actor && item.actor.email) return String(item.actor.email);
    return '';
  }

  function senderName(item) {
    if (item.actor && item.actor.name) return item.actor.name;
    if (item.meta && item.meta.from_name) return item.meta.from_name;
    var title = String(item.title || '');
    var m = title.match(/^New email from\s+(.+)$/i)
      || title.match(/^(.+?)\s+sent you an email$/i)
      || title.match(/^(.+?)\s+replied to your email$/i);
    if (m) return m[1];
    m = String(item.message || '').match(/^From\s+(.+?)\s+[—-]/);
    return m ? m[1] : '';
  }

  function personVisual(item, cfg) {
    var name = senderName(item);
    var seed = senderEmail(item) || name;
    var fallback = initialsUri(name, seed);
    var src = item.image || (item.actor && item.actor.avatar) || '';
    var size = cfg.avatarSize || 40;
    var img = personImg(src, fallback, size, cfg.avatarImgClass || '');
    // Always clip inside a fixed square, bare <img> tags were stretching into
    // tall pills when height:auto won over the size rules. Inline size is the
    // last line of defence when a cached stylesheet lags behind the markup.
    var wrap = cfg.avatarWrap || 'tma-dash__person-avatar';
    var wrapStyle = 'width:' + size + 'px;height:' + size + 'px;min-width:' + size +
      'px;min-height:' + size + 'px;max-width:' + size + 'px;max-height:' + size +
      'px;flex:0 0 ' + size + 'px;border-radius:50%;overflow:hidden;display:block;line-height:0;';
    return '<span class="' + wrap + '" style="' + wrapStyle + '">' + img + '</span>';
  }

  function systemVisual(item, cfg) {
    var tone = levelTone(item.level);
    return '<span class="' + cfg.iconSpan + ' ' + cfg.iconSpan + '--' + tone + '" aria-hidden="true">' +
      '<img src="' + iconUrl(item.icon) + '" alt=""></span>';
  }

  /* A notification's leading element. A person is anyone with an actor (section 3);
     an explicit image (sender photo) also counts; email rows always show a
     face or initials, never the envelope glyph. */
  function notificationLeading(item, cfg) {
    var name = senderName(item);
    var isEmail = item.module === 'email' || (item.type && String(item.type).indexOf('email.') === 0);
    if (item.actor || item.image || (isEmail && name)) {
      return personVisual(item, cfg);
    }
    return systemVisual(item, cfg);
  }

  /* An activity's leading element follows the same rule (section 4). */
  function activityLeading(item, cfg) {
    if (item.actor) return personVisual(item, cfg);
    return systemVisual(item, cfg);
  }

  var VARIANTS = {
    popup: {
      item: 'tma-dash__header-popup-item',
      activityItem: 'tma-dash__header-popup-item',
      body: 'tma-dash__header-popup-copy',
      title: 'tma-dash__header-popup-title',
      desc: 'tma-dash__header-popup-desc',
      meta: 'tma-dash__header-popup-meta',
      cta: 'tma-dash__header-popup-cta',
      avatarWrap: 'tma-dash__header-popup-avatar',
      avatarImgClass: '',
      avatarSize: 28,
      iconSpan: 'tma-dash__header-popup-icon',
      unread: 'tma-dash__header-popup-item--unread',
    },
    sidebar: {
      item: 'tma-dash__notice',
      // Activities keep their own class so the connector-line design still hits.
      activityItem: 'tma-dash__activity',
      body: 'tma-dash__notice-body',
      title: 'tma-dash__notice-title',
      desc: 'tma-dash__notice-desc',
      meta: 'tma-dash__notice-meta',
      cta: 'tma-dash__notice-cta',
      avatarWrap: 'tma-dash__person-avatar',
      avatarImgClass: '',
      avatarSize: 40,
      iconSpan: 'tma-dash__notice-icon',
      unread: 'tma-dash__notice--unread',
    },
  };

  function notificationItem(item, variant) {
    var cfg = VARIANTS[variant] || VARIANTS.popup;
    var cls = cfg.item;
    // Right-sidebar notices do not show unread state (no blue dot / unread tint).
    var showUnread = variant !== 'sidebar' && !item.read;
    if (showUnread) cls += ' ' + cfg.unread;
    if (item.requiresAction) cls += ' ' + cfg.item + '--action';

    var desc = item.message ? '<div class="' + cfg.desc + '">' + esc(item.message) + '</div>' : '';
    var cta = (item.actionLabel && item.actionUrl)
      ? '<span class="' + cfg.cta + '">' + esc(item.actionLabel) + '</span>' : '';

    return '<div class="' + cls + '" role="button" tabindex="0" ' +
      'data-notification-id="' + esc(item.id) + '" ' +
      'data-action-url="' + esc(item.actionUrl || '') + '" ' +
      'data-level="' + esc(item.level) + '">' +
      notificationLeading(item, cfg) +
      '<div class="' + cfg.body + '">' +
        '<div class="' + cfg.title + '">' + esc(item.title) + '</div>' +
        desc +
        '<div class="' + cfg.meta + '">' + esc(timeLabel(item.createdAt)) + '</div>' +
        cta +
      '</div>' +
      (showUnread ? '<span class="tma-dash__unread-dot" aria-label="Unread"></span>' : '') +
      '<button type="button" class="tma-dash__notif-dismiss" data-notification-dismiss="' + esc(item.id) + '" aria-label="Dismiss notification" title="Dismiss">&times;</button>' +
    '</div>';
  }

  function activityItem(item, variant) {
    var cfg = VARIANTS[variant] || VARIANTS.popup;
    var who = item.actor && item.actor.name ? item.actor.name : (item.isSystem ? 'System' : '');
    var desc = item.description || '';
    if (who && desc.toLowerCase().indexOf(who.toLowerCase()) !== 0) desc = who + ' — ' + desc;
    // The actor reads as the subject; the rest of the sentence stays regular.
    var descHtml = who && desc.indexOf(who) === 0
      ? '<span class="tma-dash__notice-who">' + esc(who) + '</span>' + esc(desc.slice(who.length))
      : esc(desc);
    var facts = (item.details || []).map(function (d) {
      return d && d.value != null && d.value !== '' ? (d.label + ': ' + d.value) : '';
    }).filter(Boolean).join(' · ');
    return '<div class="' + (cfg.activityItem || cfg.item) + '" ' +
      'data-activity-id="' + esc(item.id) + '" ' +
      'data-action-url="' + esc(actionUrlForActivity(item)) + '" ' +
      'data-status="' + esc(item.status) + '">' +
      activityLeading(item, cfg) +
      '<div class="' + cfg.body + '">' +
        '<div class="' + cfg.title + '" title="' + esc(desc) + '">' + descHtml + '</div>' +
        (facts ? '<div class="' + cfg.meta + '" title="' + esc(facts) + '">' + esc(facts) + '</div>' : '') +
        '<div class="' + cfg.meta + '">' + esc(timeLabel(item.createdAt)) + '</div>' +
      '</div>' +
    '</div>';
  }

  /* Activity rows link to their subject where the module has a landing page. */
  function actionUrlForActivity(item) {
    var m = item.module;
    if (m === 'clients' && item.client) return '/citizenship-applications/' + encodeURIComponent(item.client.id);
    var MAP = {
      files: '/portal/files', calendar: '/calendar', email: '/email',
      messages: '/social/messages', signatures: '/signatures', clients: '/citizenship-applications',
      account: '/overview?tab=activity', security: '/account-settings?settings-page=security',
    };
    return MAP[m] || '';
  }

  function emptyState(message, iconName) {
    return '<div class="tma-dash__rb-empty">' +
      '<span class="tma-dash__rb-empty-icon"><img src="' + iconUrl(iconName || 'Notification') + '" alt=""></span>' +
      '<span class="tma-dash__rb-empty-text">' + esc(message) + '</span>' +
    '</div>';
  }

  function errorState(message) {
    return '<div class="tma-dash__rb-empty tma-dash__rb-empty--error">' +
      '<span class="tma-dash__rb-empty-icon"><img src="' + iconUrl('WarningCircle') + '" alt=""></span>' +
      '<span class="tma-dash__rb-empty-text">' + esc(message || 'Could not load. Try again.') + '</span>' +
      '<button type="button" class="tma-dash__rb-retry" data-rb-retry>Retry</button>' +
    '</div>';
  }

  function skeleton(rows) {
    var out = '';
    for (var i = 0; i < (rows || 3); i++) {
      out += '<div class="tma-dash__rb-skel"><span class="tma-dash__rb-skel-avatar"></span>' +
        '<span class="tma-dash__rb-skel-lines"><span></span><span></span></span></div>';
    }
    return out;
  }

  window.TMANotifyRender = {
    esc: esc,
    iconUrl: iconUrl,
    initialsUri: initialsUri,
    isRealPhoto: isRealPhoto,
    levelTone: levelTone,
    timeLabel: timeLabel,
    notificationItem: notificationItem,
    activityItem: activityItem,
    actionUrlForActivity: actionUrlForActivity,
    emptyState: emptyState,
    errorState: errorState,
    skeleton: skeleton,
  };
})();
