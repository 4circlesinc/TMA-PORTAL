/*
 * TMA - Portal Work (Workflows, Templates, Signatures)
 */
(function () {
  'use strict';

  function ui() { return window.TMAPortalUI; }
  function net() { return window.TMAFilesNet; }

  /* Signature Requests are server-backed; reuse the shared network helper
     (CSRF + JSON error shaping) rather than a second fetch implementation. */
  var SIG_BASE = (window.__TMA_SITE_ROOT || '') + '/portal/signatures';
  function sigUrl(path) { return SIG_BASE + path; }

  /* ── Workflows ───────────────────────────────────────────────────
   *
   * Requests and discussion across the whole library.
   *
   * The file viewer answers "what is happening to this file", which is only
   * useful once you already know which file. Nobody arrives knowing that: they
   * arrive wanting to know what is waiting on them. So this page is built the
   * other way round, everything addressed to you first, and the file named as
   * context underneath it.
   *
   * Nothing here has its own write endpoints. Every row carries the uuid of
   * the file it belongs to, and responding, cancelling, replying and resolving
   * all go back through the per-file routes that already authorize them.
   */
  var WF_PAGES = {
    'workflows-automated': 'requests',
    'workflows-feedback': 'comments',
    'workflows-updates': 'updates',
  };

  var WF_TABS = [
    { key: 'inbox', label: 'Waiting on you' },
    { key: 'sent', label: 'Sent by you' },
    { key: 'all', label: 'All requests', staffOnly: true },
    // Upload links staff sent for files and checklist documents, and how far
    // each has got (overview-requests.js draws the list).
    { key: 'files', label: 'Requested Files', fileRequests: true },
  ];

  var WF_FILE_STATES = [
    { value: 'open', label: 'Outstanding' },
    { value: 'done', label: 'Completed' },
    { value: 'all', label: 'All' },
  ];

  /* Staff and service providers send file requests, so they have the tab
     that tracks them (and sends the reminders). */
  function seesFileRequests() {
    var me = window.TMACurrentUser && window.TMACurrentUser.get && window.TMACurrentUser.get();
    if (me && (me.isStaff || me.isAdmin || me.isProviderContact)) return true;
    var access = window.TMAPortalAccess;
    if (access && access.isProviderContact && access.isProviderContact()) return true;

    return isAdminUser();
  }

  function onFileRequests() {
    return wf.page === 'requests' && wfActiveTab() === 'files';
  }

  var WF_COMMENT_TABS = [
    { key: 'mine', label: 'Involving you' },
    { key: 'unresolved', label: 'Open threads' },
    // Shown when Hub::canSeeAllComments, which is administrators only.
    { key: 'all', label: 'Everything', staffOnly: true },
  ];

  var WF_TYPES = [
    { value: '', label: 'All types' },
    { value: 'approval', label: 'Approval' },
    { value: 'feedback', label: 'Feedback' },
    { value: 'review', label: 'Review' },
    { value: 'acknowledgement', label: 'Acknowledgement' },
    { value: 'signature', label: 'Signature' },
  ];

  var WF_STATES = [
    { value: 'open', label: 'Open' },
    { value: 'closed', label: 'Finished' },
    { value: 'all', label: 'All' },
  ];

  var WF_ACTION_LABELS = {
    approve: 'Approve',
    decline: 'Decline',
    request_changes: 'Request changes',
    acknowledge: 'Acknowledge',
    submit_feedback: 'Send feedback',
    sign: 'Sign',
  };

  /*
   * Is this reader an administrator?
   *
   * /me is the authority, but it answers over the network and this is asked
   * at mount, before the first paint. The shell inlines the same fact, so a
   * cold load — a phone on a poor connection, the first visit of a session —
   * knows the answer immediately instead of guessing "no".
   *
   * Guessing "no" was the bug: an administrator landed on Involving you, the
   * request went out as scope=mine, and a reader who is on none of the firm's
   * threads got an empty page with the notification badge still lit.
   */
  function isAdminUser() {
    var me = window.TMACurrentUser && window.TMACurrentUser.get && window.TMACurrentUser.get();
    if (me && typeof me.isAdmin === 'boolean') return me.isAdmin;

    return window.TMABootIsAdmin === true || window.TMABootIsAdmin === 'true';
  }

  var wf = {
    el: null, page: 'requests', tab: 'inbox', commentTab: 'mine',
    commentTabPicked: false,
    search: '', type: '', state: 'open', fileState: 'open',
    items: [], comments: [], counts: null, canSeeAll: false,
    cursor: null, loading: false, loadingMore: false, loaded: false,
    error: null, seq: 0, replyingTo: null, searchTimer: null,
    expanded: {},
  };

  function mountWorkflows(el, opts) {
    var page = (opts && WF_PAGES[opts.navId]) || 'requests';
    var changed = wf.el !== el || wf.page !== page;

    wf.el = el;
    // A new row starts at its left edge: show the chosen tab on it once.
    wfRevealedTab = null;
    wf.page = page;

    // Arriving from the sidebar is a fresh instruction; re-rendering the same
    // page (a live update, a resize) must keep whatever was typed or picked.
    if (changed) {
      wf.search = '';
      wf.type = '';
      wf.state = 'open';
      wf.items = [];
      wf.comments = [];
      wf.cursor = null;
      wf.loaded = false;
      wf.error = null;
      wf.replyingTo = null;
      wf.expanded = {};
      wf.commentTabPicked = false;
      // Administrators land on every conversation; employees and providers
      // stay on threads that involve them.
      wf.commentTab = (page === 'comments' && isAdminUser()) ? 'all' : 'mine';
    }

    renderWorkflows();
    loadWorkflows();
  }

  /* Hand the counts to the shell so the Workflows badge agrees with the tabs. */
  function publishWorkflowCounts(counts) {
    if (!counts) return;
    try {
      document.dispatchEvent(new CustomEvent('tma-workflow-counts', { detail: counts }));
    } catch (e) { /* an old engine simply keeps the hourly figure */ }
  }

  function wfTabs() {
    var all = wf.page === 'comments' ? WF_COMMENT_TABS : WF_TABS;

    // The firm-wide tab is not merely hidden from clients, the server refuses
    // the scope, so offering it would be a button that quietly does something
    // else. Show Everything to an administrator before the first response
    // lands too: hiding it made wfActiveTab fall back to Involving you, and
    // the request went out as mine — which is why past comments vanished.
    return all.filter(function (t) {
      if (t.fileRequests) return wf.page === 'requests' && seesFileRequests();
      if (!t.staffOnly) return true;
      if (wf.canSeeAll) return true;
      return wf.page === 'comments' && t.key === 'all' && isAdminUser();
    });
  }

  function wfActiveTab() {
    var key = wf.page === 'comments' ? wf.commentTab : wf.tab;
    var tabs = wfTabs();

    for (var i = 0; i < tabs.length; i++) {
      if (tabs[i].key === key) return key;
    }

    return tabs.length ? tabs[0].key : key;
  }

  /* A count is only worth drawing when it is not zero: "Waiting on you (0)"
     spends the most prominent label on the page saying nothing is there. */
  function wfTabLabel(tab) {
    var c = wf.counts;
    if (!c) return tab.label;

    var n = tab.key === 'inbox' ? c.waiting
      : tab.key === 'sent' ? c.sent
        : (wf.page === 'comments' && tab.key === 'mine') ? c.unread
          : 0;

    return n > 0 ? tab.label + ' (' + n + ')' : tab.label;
  }

  function renderWorkflows() {
    if (!wf.el) return;

    var isComments = wf.page === 'comments';
    var isUpdates = wf.page === 'updates';
    var isFiles = onFileRequests();
    // Self-managing: the list draws and refreshes itself, so a repaint of the
    // page around it leaves it alone (data-morph-skip).
    var body = isUpdates ? wfUpdatesBody() : isComments ? wfCommentsBody()
      : isFiles ? '<div class="tma-portal-wf-file-requests" data-wfh-file-requests data-morph-skip></div>'
        : wfRequestsBody();
    var searchLabel = isUpdates ? 'Search by document or person'
      : isComments ? 'Search comments'
        : isFiles ? 'Search requests'
          : 'Search by file name';

    var html =
      '<div class="tma-portal-page tma-portal-page--workflows">' +
      (isUpdates ? '' :
        '<div data-wfh-tabs>' + ui().tabs(wfTabs().map(function (t) {
          return { key: t.key, label: wfTabLabel(t) };
        }), wfActiveTab()) + '</div>') +
      '<div class="tma-portal-toolbar">' +
      '<div class="tma-portal-toolbar__group tma-portal-toolbar__group--search">' +
      ui().searchInput(searchLabel, 'data-wfh-search', wf.search) +
      '</div>' +
      (isFiles
        ? '<div class="tma-portal-toolbar__group tma-portal-toolbar__group--filters">' +
          '<div class="tma-portal-field">' +
          '<span class="tma-portal-field__label">Show</span>' +
          ui().select(WF_FILE_STATES, wf.fileState, 'data-wfh-file-state', 'Which requested files to show') +
          '</div>' +
          '</div>'
        : '') +
      ((isComments || isUpdates || isFiles) ? '' :
        '<div class="tma-portal-toolbar__group tma-portal-toolbar__group--filters">' +
        '<div class="tma-portal-field">' +
        '<span class="tma-portal-field__label">Type</span>' +
        ui().select(WF_TYPES, wf.type, 'data-wfh-type', 'Request type') +
        '</div>' +
        '<div class="tma-portal-field">' +
        '<span class="tma-portal-field__label">Show</span>' +
        ui().select(WF_STATES, wf.state, 'data-wfh-state', 'Which requests to show') +
        '</div>' +
        '</div>') +
      '</div>' +
      '<div class="tma-portal-wf-body" data-wfh-body>' + body + '</div>' +
      '</div>';

    // patch(), not innerHTML: a reply half-typed into one card must survive
    // the repaint that another card's response triggers.
    if (window.TMAMorph) window.TMAMorph.patch(wf.el, html);
    else wf.el.innerHTML = html;

    wireWorkflows();
    wfRevealActiveTab();

    if (isFiles) {
      var host = wf.el.querySelector('[data-wfh-file-requests]');
      if (host && window.TMAOverviewRequests) {
        window.TMAOverviewRequests.mount(host, { embedded: true, filter: wf.fileState, search: wf.search });
      }
    }
  }

  /* On a phone the tab row scrolls sideways; keep the chosen tab in sight
     (Requested Files, the last of four, is otherwise off the edge). */
  /*
   * Only when the chosen tab has changed, and never under a finger.
   *
   * This ran on every repaint, and the page repaints whenever its lists load
   * or anything live arrives: the row jumped back to the chosen tab in the
   * middle of somebody swiping it, which read as a choppy, broken scroll on
   * the iPhone. A new choice is the one moment it is wanted.
   */
  var wfRevealedTab = null;
  var wfTabsTouched = false;

  function wfRevealActiveTab() {
    var group = wf.el && wf.el.querySelector('[data-wfh-tabs] .tma-tab-group');
    var active = group && group.querySelector('.tma-tab.is-active, [aria-selected="true"]');
    if (!group || !active) return;
    if (!group._wfTouchWatch) {
      group._wfTouchWatch = true;
      group.addEventListener('touchstart', function () { wfTabsTouched = true; }, { passive: true });
      var lift = function () { setTimeout(function () { wfTabsTouched = false; }, 400); };
      group.addEventListener('touchend', lift, { passive: true });
      group.addEventListener('touchcancel', lift, { passive: true });
    }
    var key = wfActiveTab();
    if (key === wfRevealedTab || wfTabsTouched) return;
    if (group.scrollWidth <= group.clientWidth) { wfRevealedTab = key; return; }
    wfRevealedTab = key;

    var g = group.getBoundingClientRect();
    var a = active.getBoundingClientRect();
    var by = 0;
    if (a.left < g.left) by = -((g.left - a.left) + 16);
    else if (a.right > g.right) by = (a.right - g.right) + 16;
    if (!by) return;
    try { group.scrollBy({ left: by, behavior: 'smooth' }); } catch (e) { group.scrollLeft += by; }
  }

  function wfRequestsBody() {
    if (wf.loading && !wf.loaded) return ui().loading({ count: 4 });
    if (wf.error) {
      return ui().banner('warning', ui().esc(wf.error) +
        ' <button type="button" class="tma-portal-link" data-wfh-retry>Try again</button>');
    }
    if (!wf.items.length) return wfEmptyRequests();

    return '<div class="tma-portal-wf-list">' + wf.items.map(wfRequestCard).join('') + '</div>' + wfMoreButton();
  }

  function wfCommentsBody() {
    if (wf.loading && !wf.loaded) return ui().loading({ count: 4 });
    if (wf.error) {
      return ui().banner('warning', ui().esc(wf.error) +
        ' <button type="button" class="tma-portal-link" data-wfh-retry>Try again</button>');
    }
    if (!wf.comments.length) return wfEmptyComments();

    return '<div class="tma-portal-wf-list">' + wf.comments.map(wfCommentCard).join('') + '</div>' + wfMoreButton();
  }

  function wfUpdatesBody() {
    if (wf.loading && !wf.loaded) return ui().loading({ count: 4 });
    if (wf.error) {
      return ui().banner('warning', ui().esc(wf.error) +
        ' <button type="button" class="tma-portal-link" data-wfh-retry>Try again</button>');
    }
    if (!wf.items.length) return wfEmptyUpdates();

    return '<div class="tma-portal-wf-list">' + wf.items.map(wfUpdateCard).join('') + '</div>' + wfMoreButton();
  }

  function wfMoreButton() {
    if (!wf.cursor) return '';

    return '<div class="tma-portal-wf-more">' +
      '<button type="button" class="tma-portal-link" data-wfh-more' + (wf.loadingMore ? ' disabled' : '') + '>' +
      (wf.loadingMore ? 'Loading…' : 'Show older') + '</button></div>';
  }

  /* Filters and tabs mean an empty list has several different causes, and
     "nothing here" is only true for one of them. */
  function wfEmptyRequests() {
    if (wf.search || wf.type || wf.state !== 'open') {
      return ui().emptyState({
        illustration: 'Illustration06',
        title: 'Nothing matches those filters',
        subtitle: 'Try a different type, or widen it to all requests.',
      });
    }

    var tab = wfActiveTab();

    if (tab === 'sent') {
      return ui().emptyState({
        illustration: 'Illustration06',
        title: 'You haven’t asked anyone for anything',
        subtitle: 'Open a file and send it for approval, feedback or review.',
      });
    }

    if (tab === 'all') {
      return ui().emptyState({
        illustration: 'Illustration06',
        title: 'No requests are open',
        subtitle: 'Nothing in the library is waiting on a decision.',
      });
    }

    return ui().emptyState({
      illustration: 'Illustration06',
      title: 'Nothing is waiting on you',
      subtitle: 'Approvals, reviews and acknowledgements addressed to you land here.',
    });
  }

  function wfEmptyComments() {
    if (wf.search) {
      return ui().emptyState({
        illustration: 'Illustration06',
        title: 'No comments match',
        subtitle: 'Try a different word, or a file name.',
      });
    }

    return ui().emptyState({
      illustration: 'Illustration06',
      title: wfActiveTab() === 'unresolved' ? 'No open threads' : 'No comments yet',
      subtitle: wfActiveTab() === 'all'
        ? 'Comments on files across the library land here.'
        : 'Comments on files you own, threads you’re in, and anywhere you’re mentioned.',
    });
  }

  function wfEmptyUpdates() {
    if (wf.search) {
      return ui().emptyState({
        illustration: 'Illustration06',
        title: 'Nothing matches',
        subtitle: 'Try a different document, person or application number.',
      });
    }

    return ui().emptyState({
      illustration: 'Illustration06',
      title: 'No documents need an update',
      subtitle: 'When a reviewer asks for a clearer scan, the reason lands here.',
    });
  }

  /* ── request card ──────────────────────────────── */

  function wfRequestCard(r, opts) {
    opts = opts || {};
    var preview = !!opts.preview;
    var esc = ui().esc;
    var sub = [r.typeLabel];

    if (r.isOpen && r.dueAt) sub.push((r.overdue ? 'overdue since ' : 'due ') + wfRelative(r.dueAt));
    else if (r.completedAt) sub.push(wfRelative(r.completedAt));

    /*
     * Per-person outcomes only where they add something.
     *
     * With one recipient the headline already says it, "Your response is
     * needed" above "Bea Adams · Waiting", or "Approved" above "Bea Adams ·
     * Approved", the same fact twice in two wordings, which invites the
     * reader to hunt for the difference. With several people it is the only
     * place you can see who did what. A comment is always worth showing: it is
     * the one thing the headline cannot carry.
     */
    var showOutcome = (r.people || []).length > 1;

    var people = (r.people || []).filter(function (p) {
      return showOutcome || p.comment;
    }).map(function (p) {
      return '<span class="tma-portal-wf-person' + (p.answered ? ' is-answered' : '') + '">' +
        wfAvatar(p) +
        '<span class="tma-portal-wf-person__name">' + esc(p.name || 'Someone') + '</span>' +
        (showOutcome ? '<span class="tma-portal-wf-person__state">' + esc(p.statusLabel) + '</span>' : '') +
        (p.comment ? '<span class="tma-portal-wf-person__comment">“' + esc(p.comment) + '”</span>' : '') +
        '</span>';
    }).join('');

    var respond = '';
    if (!preview && r.myStep && r.isOpen) {
      respond = '<div class="tma-portal-wf-respond" data-wfh-respond="' + esc(r.id) + '">' +
        '<textarea class="tma-portal-wf-input" data-wfh-comment="' + esc(r.id) + '" rows="2" placeholder="' +
        (r.requireComment ? 'A comment is required' : 'Add a comment (optional)') + '"></textarea>' +
        '<div class="tma-portal-wf-respond__actions">' +
        (r.myActions || []).map(function (a) {
          var primary = a === 'approve' || a === 'acknowledge' || a === 'submit_feedback' || a === 'sign';
          return ui().btn({
            label: WF_ACTION_LABELS[a] || a,
            small: true,
            variant: primary ? '' : 'ghost',
            attrs: 'data-wfh-act="' + esc(a) + '" data-wfh-id="' + esc(r.id) + '"',
          });
        }).join('') +
        '</div></div>';
    }

    var footer = [];
    if (!preview) {
      if (r.notYourTurn) footer.push('<span class="tma-portal-muted">It isn’t your turn yet, this request is answered one person at a time.</span>');
      if (r.canCancel) footer.push('<button type="button" class="tma-portal-link" data-wfh-cancel="' + esc(r.id) + '">Cancel request</button>');
    }

    var when = r.completedAt || r.sentAt;
    var whenLabel = r.sender && r.sender.isSelf ? 'sent ' + wfRelative(when) : wfRelative(when);
    var file = r.file || {};
    var headline = r.headline || {};

    return '<article class="tma-portal-wf-card' + (r.onMe && r.isOpen ? ' is-mine' : '') +
      (preview ? ' tma-portal-wf-card--preview' : '') + '"' +
      (preview && file.id ? ' data-wfh-open="' + esc(file.id) + '"' +
        (file.folderId ? ' data-wfh-folder="' + esc(file.folderId) + '"' : '') : '') + '>' +
      '<div class="tma-portal-wf-card__head">' +
      wfPersonHead(r.sender, whenLabel) +
      '<span class="tma-portal-wf-chips">' +
      '<span class="tma-portal-status tma-portal-status--' + esc(r.tone) + '">' + esc(r.statusLabel) + '</span>' +
      '</span></div>' +
      wfPreview(r.file) +
      '<p class="tma-portal-wf-card__headline tma-portal-wf-card__headline--' + esc(headline.tone || '') + '">' +
      esc(headline.text || '') + '</p>' +
      '<p class="tma-portal-wf-card__sub">' + esc(sub.join(' · ')) + '</p>' +
      wfExpandable(r.message, 'r-' + r.id, opts) +
      (r.supersededBy
        ? '<p class="tma-portal-wf-card__warn">Version ' + esc(r.supersededBy) +
          ' has been uploaded since. This request still refers to version ' + esc(r.version) + '.</p>'
        : '') +
      (!preview && r.total > 1 ? '<p class="tma-portal-wf-card__progress">' + r.answered + ' of ' + r.total + ' responded</p>' : '') +
      (!preview && people ? '<div class="tma-portal-wf-people">' + people + '</div>' : '') +
      respond +
      wfFileLine(r.file) +
      (footer.length ? '<div class="tma-portal-wf-card__foot">' + footer.join('') + '</div>' : '') +
      '</article>';
  }

  /* ── comment card ──────────────────────────────── */

  function wfCommentCard(c, opts) {
    opts = opts || {};
    var preview = !!opts.preview;
    var esc = ui().esc;
    var replying = !preview && wf.replyingTo === c.id;

    var chips = '';
    if (c.mentionsMe) chips += '<span class="tma-portal-status tma-portal-status--action">Mentioned you</span>';
    if (c.file && c.file.reviewStatus === 'update_required') {
      chips += '<span class="tma-portal-status tma-portal-status--danger">Update required</span>';
    }
    if (c.resolved) chips += '<span class="tma-portal-status tma-portal-status--success">Resolved</span>';
    else if (!c.isReply) chips += '<span class="tma-portal-status tma-portal-status--pending">Open</span>';

    var actions = [];
    if (!preview && c.can) {
      if (c.can.reply) {
        actions.push('<button type="button" class="tma-portal-link" data-wfh-reply="' + esc(c.id) + '">' +
          (replying ? 'Cancel' : 'Reply') + '</button>');
      }
      if (c.can.resolve) {
        actions.push('<button type="button" class="tma-portal-link" data-wfh-resolve="' + esc(c.id) + '" data-wfh-resolved="' +
          (c.resolved ? '1' : '0') + '">' + (c.resolved ? 'Reopen' : 'Resolve') + '</button>');
      }
    }

    /*
     * Read cards recede; unread ones stay white.
     *
     * `unread` comes from the server per row and is NOT spent by the listing
     * asking for it — a thread turns read when it is opened, replied to or
     * resolved. The accent edge is kept for unread mentions only: once you have
     * read it, it is no longer shouting at you.
     */
    var unread = c.unread !== false && !c.resolved;
    var when = wfRelative(c.createdAt) + (c.isReply ? ' · reply' : '');
    var file = c.file || {};

    return '<article class="tma-portal-wf-card' +
      (unread ? '' : ' is-read') +
      (c.mentionsMe && unread ? ' is-mine' : '') +
      (preview ? ' tma-portal-wf-card--preview' : '') +
      '" data-wfh-card="' + esc(c.id) + '"' +
      (preview && file.id ? ' data-wfh-open="' + esc(file.id) + '"' +
        (file.folderId ? ' data-wfh-folder="' + esc(file.folderId) + '"' : '') : '') + '>' +
      '<div class="tma-portal-wf-card__head">' +
      wfPersonHead(c.author, when) +
      '<span class="tma-portal-wf-chips">' + chips + '</span>' +
      '</div>' +
      wfPreview(c.file) +
      (c.deleted
        ? '<p class="tma-portal-wf-card__message tma-portal-muted">This comment was deleted.</p>'
        : wfExpandable(c.body || '', c.id, opts)) +
      wfFileLine(c.file) +
      (c.resolved && c.resolvedBy
        ? '<p class="tma-portal-wf-card__sub">Resolved by ' + esc(c.resolvedBy) + '</p>' : '') +
      (replying
        ? '<div class="tma-portal-wf-respond">' +
          '<textarea class="tma-portal-wf-input" data-wfh-reply-body="' + esc(c.id) + '" rows="2" placeholder="Write a reply"></textarea>' +
          '<div class="tma-portal-wf-respond__actions">' +
          ui().btn({ label: 'Send reply', small: true, attrs: 'data-wfh-reply-send="' + esc(c.id) + '"' }) +
          '</div></div>'
        : '') +
      (actions.length ? '<div class="tma-portal-wf-card__foot">' + actions.join('') + '</div>' : '') +
      '</article>';
  }

  /* ── update-required card ──────────────────────── */

  function wfUpdateCard(u, opts) {
    opts = opts || {};
    var preview = !!opts.preview;
    var esc = ui().esc;
    var app = u.application || {};
    var who = u.person ? { name: u.person } : null;
    var context = [];
    var file = u.file || {};

    if (app.number && app.clientUid) {
      context.push('<button type="button" class="tma-portal-link" data-wfh-open-app="' +
        esc(app.clientUid) + '">' + esc(app.number) + '</button>');
    } else if (app.number) {
      context.push(esc(app.number));
    }

    return '<article class="tma-portal-wf-card' + (preview ? ' tma-portal-wf-card--preview' : '') +
      '" data-wfh-update="' + esc(u.id) + '"' +
      (preview && file.id ? ' data-wfh-open="' + esc(file.id) + '"' +
        (file.folderId ? ' data-wfh-folder="' + esc(file.folderId) + '"' : '') : '') + '>' +
      '<div class="tma-portal-wf-card__head">' +
      (who
        ? wfPersonHead(who, wfRelative(u.updatedAt))
        : '<p class="tma-portal-wf-card__headline tma-portal-wf-card__headline--danger">' +
          esc(u.label || 'Document') + '</p>') +
      '<span class="tma-portal-wf-chips">' +
      '<span class="tma-portal-status tma-portal-status--danger">' +
      esc(u.statusLabel || 'Update required') + '</span></span>' +
      '</div>' +
      wfPreview(u.file) +
      (who
        ? '<p class="tma-portal-wf-card__headline tma-portal-wf-card__headline--danger">' +
          esc(u.label || 'Document') + '</p>'
        : '') +
      (context.length ? '<p class="tma-portal-wf-card__sub">' + context.join(' · ') + '</p>' : '') +
      wfExpandable(u.reason, 'u-' + u.id, opts) +
      wfFileLine(u.file) +
      '</article>';
  }

  /* Name over the timestamp, the way a file card names who touched it. */
  function wfPersonHead(person, when) {
    var esc = ui().esc;
    var name = (person && person.name) || 'Someone';
    var you = person && person.isSelf ? ' <span class="tma-portal-muted">(you)</span>' : '';

    return '<span class="tma-portal-wf-author">' +
      wfAvatar(person) +
      '<span class="tma-portal-wf-author__meta">' +
      '<span class="tma-portal-wf-author__name">' + esc(name) + you + '</span>' +
      (when ? '<span class="tma-portal-wf-author__when">' + esc(when) + '</span>' : '') +
      '</span></span>';
  }

  /*
   * Picture of the file, not a chip of its name.
   *
   * Images use the server thumbnail; PDFs paint page one through the same
   * helper the File Library grid uses. Anything else keeps its type icon, the
   * way a Word document does in that grid when there is no preview to show.
   */
  function wfPreview(file) {
    if (!file) return '';

    var esc = ui().esc;
    var icon = window.TMAFileIcons
      ? window.TMAFileIcons.fileIconSrc(null, file.name)
      : 'images/icons/phosphor/File.svg';
    var inner = window.TMAFileThumbs
      ? window.TMAFileThumbs.imgHtml(file, {
          size: null,
          iconSize: 48,
          cls: 'tma-portal-wf-card__thumb-img',
          iconCls: 'tma-portal-wf-card__thumb-icon',
          icon: icon,
          // The preview is a banner, not a row: ask for the page's full
          // width off the top rather than the square left-hand crop.
          wide: true,
        })
      : '<img class="tma-portal-wf-card__thumb-icon" src="' + esc(icon) + '" alt="" width="48" height="48">';

    return '<button type="button" class="tma-portal-wf-card__preview" data-wfh-open="' + esc(file.id) + '"' +
      (file.folderId ? ' data-wfh-folder="' + esc(file.folderId) + '"' : '') +
      ' aria-label="' + esc(file.name) + '">' + inner + '</button>';
  }

  /* Long notes stay on the card; Show more opens the rest without leaving. */
  function wfExpandable(text, id, opts) {
    if (!text) return '';

    var esc = ui().esc;
    var long = text.length > 280;
    var map = (opts && opts.expanded) || wf.expanded;
    var open = !!(map && map[id]);

    return '<div class="tma-portal-wf-card__copy' + (long && !open ? ' is-clamped' : '') +
      (open ? ' is-open' : '') + '">' +
      '<p class="tma-portal-wf-card__message">' + esc(text) + '</p>' +
      (long
        ? '<button type="button" class="tma-portal-link tma-portal-wf-card__more" data-wfh-expand="' +
          esc(id) + '">' + (open ? 'Show less' : 'Show more') + '</button>'
        : '') +
      '</div>';
  }

  /** The file a row is about, and the way back to it. */
  function wfFileLine(file) {
    if (!file) return '';

    var esc = ui().esc;

    return '<button type="button" class="tma-portal-wf-file" data-wfh-open="' + esc(file.id) + '"' +
      (file.folderId ? ' data-wfh-folder="' + esc(file.folderId) + '"' : '') + '>' +
      wfFileIcon(file) +
      '<span class="tma-portal-wf-file__text">' +
      '<span class="tma-portal-wf-file__name">' + esc(file.name) + '</span>' +
      (file.folder ? '<span class="tma-portal-wf-file__path">' + esc(file.folder) + '</span>' : '') +
      '</span></button>';
  }

  /*
   * The file's own type icon, from the shared set the File Library uses.
   *
   * This drew one grey sheet of paper for everything, which is the one thing a
   * small icon beside a filename is for: a PDF, a spreadsheet and a Word
   * document are told apart at a glance everywhere else in the portal, and had
   * to be read letter by letter here.
   *
   * TMAFileIcons resolves from the name, so nothing extra has to travel in the
   * payload, and unknown extensions land on its own default rather than on a
   * broken image.
   */
  function wfFileIcon(file) {
    var src = window.TMAFileIcons
      ? window.TMAFileIcons.fileIconSrc(null, file.name)
      : 'images/icons/phosphor/File.svg';

    return '<img class="tma-portal-wf-file__icon" src="' + ui().esc(src) + '" alt="" width="24" height="24">';
  }

  /* Real photo if there is one, otherwise the shared initials avatar, the
     same generator the rest of the portal uses, so one person is the same
     colour everywhere. */
  function wfAvatar(p) {
    var name = (p && p.name) || 'Someone';
    var src = (p && p.avatar) || (window.TMACurrentUser && window.TMACurrentUser.initialsFor
      ? window.TMACurrentUser.initialsFor(name)
      : '');

    if (!src) return '';

    return '<img class="tma-portal-wf-avatar" src="' + ui().esc(src) + '" alt="" width="32" height="32">';
  }

  /* "in 2 days", "2 days ago", "today", a deadline is a question about how
     long is left, not a timestamp to do arithmetic against. */
  function wfRelative(iso) {
    if (!iso) return '';

    var then = new Date(iso);
    if (isNaN(then)) return '';

    var days = Math.round((then - new Date()) / 86400000);

    if (days === 0) return 'today';
    if (days === 1) return 'tomorrow';
    if (days === -1) return 'yesterday';

    var n = Math.abs(days);
    if (n < 31) return days > 0 ? 'in ' + n + ' days' : n + ' days ago';

    var months = Math.round(n / 30);

    return days > 0
      ? 'in ' + months + (months === 1 ? ' month' : ' months')
      : months + (months === 1 ? ' month' : ' months') + ' ago';
  }

  /* ── loading ───────────────────────────────────── */

  /*
   * A list's last answer, kept under the address that was asked.
   *
   * Workflows and Signature requests each drew a skeleton and waited every
   * time they were opened. The answer to a list's plain view (no search) is
   * kept in the portal's store, and painted before the request that would
   * have fetched it has answered; that request still goes, and replaces it.
   * The address is the key, so a tab or a filter only ever opens on its own
   * last answer.
   */
  function keptListKey(url) { return 'work:list:' + url; }

  function keepList(url, res) {
    if (!window.TMAStore) return;
    try { window.TMAStore.put(keptListKey(url), res); } catch (e) { /* a cold start next time */ }
  }

  function paintKeptList(url, wanted, paint) {
    if (!window.TMAStore || !window.TMAStore.first) return false;

    return window.TMAStore.first(keptListKey(url), wanted, paint);
  }

  function wfUrl(path, cursor) {
    var params = new URLSearchParams();
    // Comments use the intended tab, not wfActiveTab(): that helper falls
    // back to Involving you while Everything is still hidden, which is how
    // an administrator's first request loaded only threads that named them.
    if (wf.page === 'comments') params.set('scope', wf.commentTab);
    else if (wf.page !== 'updates') params.set('scope', wfActiveTab());
    if (wf.search) params.set('q', wf.search);
    if (wf.page === 'requests') {
      if (wf.type) params.set('type', wf.type);
      params.set('state', wf.state);
    }
    if (cursor) params.set('cursor', cursor);

    return net().url(path + '?' + params.toString());
  }

  /* Responses are sequenced: switching tabs fires a second request, and a slow
     first one landing afterwards would repaint the tab the reader just left. */
  function loadWorkflows(opts) {
    opts = opts || {};
    var seq = ++wf.seq;

    // Requested Files reads its own list (/portal/files/requests); there is
    // no workflow scope for it to ask the server for.
    if (onFileRequests()) {
      wf.loading = false;
      wf.loadingMore = false;
      wf.loaded = true;
      wf.error = null;
      renderWorkflows();
      return Promise.resolve();
    }

    var path = wf.page === 'comments' ? '/workflows/comments'
      : wf.page === 'updates' ? '/workflows/updates'
        : '/workflows';
    var url = wfUrl(path, opts.more ? wf.cursor : null);
    var plain = !opts.more && !wf.search;
    var kept = false;
    // Whether this call put the kept copy up, whenever that happened.
    var paintedKept = false;

    if (!opts.silent && !opts.more) {
      wf.loading = true;
      wf.error = null;
      // What this list held last time, before the skeleton has a chance.
      if (plain) {
        kept = paintKeptList(url, function () { return seq === wf.seq && wf.loading; }, function (held) {
          if (!held || !held.items || seq !== wf.seq) return;
          if (wf.page === 'comments') wf.comments = held.items;
          else wf.items = held.items;
          wf.cursor = held.nextCursor || null;
          wf.counts = held.counts || wf.counts;
          wf.canSeeAll = !!held.canSeeAll;
          wf.loading = false;
          wf.loaded = true;
          paintedKept = true;
          renderWorkflows();
        });
      }
      if (!kept) renderWorkflows();
    }
    if (opts.more) {
      wf.loadingMore = true;
      renderWorkflows();
    }

    return net().fetchJSON(url)
      .then(function (res) {
        if (seq !== wf.seq) return;

        var items = res.items || [];
        if (plain) keepList(url, res);

        if (wf.page === 'comments') {
          wf.comments = opts.more ? wf.comments.concat(items) : items;
        } else {
          wf.items = opts.more ? wf.items.concat(items) : items;
        }

        wf.cursor = res.nextCursor || null;
        wf.counts = res.counts || wf.counts;
        // The sidebar shows the same figures. This page re-reads them after
        // every answer given here, so pushing them across keeps the badge from
        // still claiming work the reader just finished.
        publishWorkflowCounts(wf.counts);
        wf.canSeeAll = !!res.canSeeAll;
        /*
         * Identity can arrive after the first paint. An administrator who
         * landed on Involving you because /me was not ready yet would
         * otherwise keep that filtered list even after Everything appeared.
         */
        if (wf.page === 'comments' && wf.canSeeAll && !wf.commentTabPicked && wf.commentTab !== 'all') {
          wf.commentTab = 'all';
          wf.cursor = null;
          wf.loading = false;
          wf.loadingMore = false;
          return loadWorkflows({ silent: true });
        }
        wf.loading = false;
        wf.loadingMore = false;
        wf.loaded = true;
        wf.error = null;
        renderWorkflows();
      })
      .catch(function (err) {
        if (seq !== wf.seq) return;
        wf.loading = false;
        wf.loadingMore = false;
        wf.loaded = true;
        // A live refresh that fails leaves the list the reader already has —
        // erasing it would be worse than showing it a few seconds stale. The
        // same for a list opened on its kept copy.
        if (!opts.silent && !paintedKept) {
          wf.error = (err && err.message) || 'Could not load this list.';
        }
        renderWorkflows();
      });
  }

  function wfRecord(id) {
    var list = wf.page === 'comments' ? wf.comments : wf.items;

    for (var i = 0; i < list.length; i++) {
      if (list[i].id === id) return list[i];
    }

    return null;
  }

  /* ── actions (all through the per-file endpoints) ─ */

  function wfRespond(id, action) {
    var r = wfRecord(id);
    if (!r || !r.file) return;

    var box = wf.el.querySelector('[data-wfh-comment="' + CSS.escape(id) + '"]');
    var comment = box ? box.value.trim() : '';

    net().fetchJSON(
      net().url('/files/' + encodeURIComponent(r.file.id) + '/workflows/' + encodeURIComponent(id) + '/respond'),
      { method: 'POST', json: { action: action, comment: comment } }
    )
      .then(function (updated) {
        ui().toast(updated.statusLabel || 'Response recorded');
        loadWorkflows();
      })
      .catch(function (err) { ui().toastError((err && err.message) || 'Could not record that response.'); });
  }

  function wfCancel(id) {
    var r = wfRecord(id);
    if (!r || !r.file) return;

    ui().openModal({
      title: 'Cancel request',
      body: '<p class="tma-portal-modal__text">Cancel this request? The people asked will no longer be able to respond.</p>' +
        '<div class="tma-portal-modal__foot">' +
        '<button type="button" class="tma-no-data__btn tma-portal-btn--ghost" data-wfh-keep>Keep it</button>' +
        '<button type="button" class="tma-no-data__btn tma-portal-btn--danger" data-wfh-confirm>Cancel request</button>' +
        '</div>',
      onMount: function (host) {
        host.querySelector('[data-wfh-keep]').addEventListener('click', ui().closeModal);
        host.querySelector('[data-wfh-confirm]').addEventListener('click', function () {
          ui().closeModal();
          net().fetchJSON(
            net().url('/files/' + encodeURIComponent(r.file.id) + '/workflows/' + encodeURIComponent(id) + '/cancel'),
            { method: 'POST' }
          )
            .then(function () { ui().toast('Request cancelled'); loadWorkflows(); })
            .catch(function (err) { ui().toastError((err && err.message) || 'Could not cancel that request.'); });
        });
      },
    });
  }

  function wfSendReply(id) {
    // A second press while the first reply is still on the wire is the same
    // reply, not another one.
    if (wf.replySending) return;
    var c = wfRecord(id);
    if (!c || !c.file) return;

    var box = wf.el.querySelector('[data-wfh-reply-body="' + CSS.escape(id) + '"]');
    var body = box ? box.value.trim() : '';

    if (!body) { ui().toastError('Write something first.'); return; }

    wf.replySending = true;
    var btn = wf.el.querySelector('[data-wfh-reply-send="' + CSS.escape(id) + '"]');
    if (btn) btn.disabled = true;

    net().fetchJSON(net().url('/files/' + encodeURIComponent(c.file.id) + '/comments'), {
      method: 'POST',
      // The thread, not the comment: replies are one level deep, so answering
      // a reply belongs on the thread it is part of.
      json: { body: body, parent: c.threadId || c.id },
    })
      .then(function () {
        wf.replySending = false;
        wf.replyingTo = null;
        ui().toast('Reply posted');
        loadWorkflows();
      })
      .catch(function (err) {
        wf.replySending = false;
        if (btn) btn.disabled = false;
        ui().toastError((err && err.message) || 'Could not post that reply.');
      });
  }

  function wfResolve(id, resolved) {
    var c = wfRecord(id);
    if (!c || !c.file) return;

    net().fetchJSON(
      net().url('/files/' + encodeURIComponent(c.file.id) + '/comments/' + encodeURIComponent(id) + '/resolve'),
      { method: 'POST', json: { resolved: resolved } }
    )
      .then(function () { ui().toast(resolved ? 'Thread resolved' : 'Thread reopened'); loadWorkflows(); })
      .catch(function (err) { ui().toastError((err && err.message) || 'Could not update that thread.'); });
  }

  /*
   * The reader opened this thread, so it is read.
   *
   * The listing deliberately does not mark anything (see Hub::comments), which
   * is what lets a card arrive white. This is the other half.
   *
   * `keepalive` because the common case is opening the file, which navigates
   * away in the same tick — an ordinary fetch would be cancelled on the way
   * out and the card would still be white when the reader came back.
   */
  function wfMarkThreadRead(commentId, keepalive) {
    if (!commentId) return;

    var record = wfRecord(commentId);
    if (record) {
      if (record.unread === false) return; // already read; nothing to spend
      record.unread = false;
    }

    var card = wf.el && wf.el.querySelector('[data-wfh-card="' + CSS.escape(commentId) + '"]');
    if (card) {
      card.classList.add('is-read');
      card.classList.remove('is-mine');
    }

    // The shared helper's own token, read the way every other write on this
    // page reads it, rather than a second guess at where CSRF lives.
    fetch(net().url('/workflows/comments/' + encodeURIComponent(commentId) + '/read'), {
      method: 'POST',
      credentials: 'same-origin',
      keepalive: !!keepalive,
      headers: {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'X-XSRF-TOKEN': (net() && net().csrf) ? net().csrf() : '',
      },
    })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (j) {
        if (!j || !j.counts) return;
        wf.counts = j.counts;
        publishWorkflowCounts(j.counts);
        renderWorkflows();
      })
      .catch(function () { /* the badge settles on the next load */ });
  }

  /**
   * Back to the file, with its viewer open.
   *
   * In place, through the shell's router, which now hands the File Library
   * both the folder and the file (its /folders/ branch). A full navigation
   * reloaded the whole portal to show one file; it is kept only for a shell
   * that cannot draw the library here.
   */
  function wfOpenFile(fileId, folderId) {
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

  function wfOpenApplication(clientUid) {
    if (!clientUid) return;

    if (window.TMADashboard && window.TMADashboard.navigate) {
      window.TMADashboard.navigate({
        navId: 'clients',
        view: 'clients',
        title: 'Application',
        crumb: 'Citizenship Applications',
        contactId: clientUid,
        clientsScreen: 'detail',
      });
      return;
    }

    var root = window.__TMA_SITE_ROOT || '';
    window.location.assign(root + '/citizenship-applications/' + encodeURIComponent(clientUid));
  }

  /* ── wiring ────────────────────────────────────── */

  function wireWorkflows() {
    var root = wf.el;
    if (!root) return;

    /*
     * Underline chrome and keyboard arrows only.
     *
     * Switching is delegated below: PortalTabGroup binds a handler per button,
     * and patch() replaces those buttons whenever a tab count changes, so a
     * group wired that way stops responding the moment a number moves.
     */
    var tabHost = root.querySelector('.tma-tab-group');
    if (tabHost && !tabHost._wfTabsWired) {
      tabHost._wfTabsWired = true;
      if (window.PortalTabGroup) window.PortalTabGroup.init(tabHost);
    }

    // Per keystroke, not per request: the list is a server query, and firing
    // one for every letter of a file name would race its own results.
    ui().wireToolbarSearch(root, '[data-wfh-search]', function (value) {
      wf.search = value;
      wf.cursor = null;
      clearTimeout(wf.searchTimer);
      wf.searchTimer = setTimeout(function () { loadWorkflows(); }, 250);
    });

    var type = root.querySelector('[data-wfh-type]');
    if (type && !type._wfWired) {
      type._wfWired = true;
      type.addEventListener('change', function () {
        wf.type = type.value;
        wf.cursor = null;
        loadWorkflows();
      });
    }

    var fileState = root.querySelector('[data-wfh-file-state]');
    if (fileState && !fileState._wfWired) {
      fileState._wfWired = true;
      fileState.addEventListener('change', function () {
        wf.fileState = fileState.value;
        renderWorkflows();
      });
    }

    var stateSel = root.querySelector('[data-wfh-state]');
    if (stateSel && !stateSel._wfWired) {
      stateSel._wfWired = true;
      stateSel.addEventListener('change', function () {
        wf.state = stateSel.value;
        wf.cursor = null;
        loadWorkflows();
      });
    }

    // One delegated listener on the page root: the list is rebuilt on every
    // load, and per-button handlers would have to be re-bound each time.
    if (!root._wfClickWired) {
      root._wfClickWired = true;
      root.addEventListener('click', onWorkflowsClick);
    }
  }

  function onWorkflowsClick(e) {
    var t = e.target;
    var hit;

    if ((hit = t.closest('[data-tab-key]'))) {
      var key = hit.getAttribute('data-tab-key');
      if (key === wfActiveTab()) return;

      if (wf.page === 'comments') {
        wf.commentTab = key;
        wf.commentTabPicked = true;
      }
      else wf.tab = key;
      wf.cursor = null;
      wf.replyingTo = null;
      wf.loaded = false;
      loadWorkflows();

      return;
    }

    if ((hit = t.closest('[data-wfh-retry]'))) { loadWorkflows(); return; }
    if ((hit = t.closest('[data-wfh-more]'))) { loadWorkflows({ more: true }); return; }

    if ((hit = t.closest('[data-wfh-expand]'))) {
      var expandId = hit.getAttribute('data-wfh-expand');
      wf.expanded[expandId] = !wf.expanded[expandId];
      renderWorkflows();
      return;
    }

    if ((hit = t.closest('[data-wfh-open-app]'))) {
      wfOpenApplication(hit.getAttribute('data-wfh-open-app'));
      return;
    }

    if ((hit = t.closest('[data-wfh-open]'))) {
      // Opening the file from a comment card is reading that thread.
      var openCard = hit.closest('[data-wfh-card]');
      if (openCard && wf.page === 'comments') {
        wfMarkThreadRead(openCard.getAttribute('data-wfh-card'), true);
      }
      wfOpenFile(hit.getAttribute('data-wfh-open'), hit.getAttribute('data-wfh-folder'));
      return;
    }

    if ((hit = t.closest('[data-wfh-act]'))) {
      wfRespond(hit.getAttribute('data-wfh-id'), hit.getAttribute('data-wfh-act'));
      return;
    }

    if ((hit = t.closest('[data-wfh-cancel]'))) { wfCancel(hit.getAttribute('data-wfh-cancel')); return; }

    if ((hit = t.closest('[data-wfh-reply]'))) {
      var id = hit.getAttribute('data-wfh-reply');
      wf.replyingTo = wf.replyingTo === id ? null : id;
      renderWorkflows();
      var box = wf.el.querySelector('[data-wfh-reply-body="' + CSS.escape(id) + '"]');
      if (box) box.focus();
      return;
    }

    if ((hit = t.closest('[data-wfh-reply-send]'))) { wfSendReply(hit.getAttribute('data-wfh-reply-send')); return; }

    if ((hit = t.closest('[data-wfh-resolve]'))) {
      wfResolve(hit.getAttribute('data-wfh-resolve'), hit.getAttribute('data-wfh-resolved') !== '1');
      return;
    }
  }

  /* ── Templates
   *
   * System Emails: administrators only, every transactional email the portal
   * sends. Email Templates: staff (templates.email) keep their own compose
   * starting points; administrators can share a default with every mailbox.
   * Server: TemplatesController under /portal/templates.
   */
  var TPL = {
    el: null, loaded: false, loading: false, error: null, data: null,
    search: '', category: 'all', sort: null, dir: 'asc', previewSeq: 0,
  };

  function tplJson(method, path, body) {
    var root = net() ? net().base.replace(/\/portal\/files$/, '') : '';
    return fetch(root + '/portal/templates' + path, {
      method: method,
      credentials: 'same-origin',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'X-XSRF-TOKEN': net() && net().csrf ? net().csrf() : '',
      },
      body: body === undefined ? undefined : JSON.stringify(body),
    }).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (d) {
        if (!r.ok) {
          var msg = d.message || 'Something went wrong.';
          if (d.errors) {
            var first = Object.keys(d.errors)[0];
            if (first && d.errors[first] && d.errors[first][0]) msg = d.errors[first][0];
          }
          throw new Error(msg);
        }
        return d;
      });
    });
  }

  function mountTemplates(el, opts) {
    TPL.el = el;
    // Two subpages share this view, the Workflows pattern: the nav id (or a
    // hard-refreshed deep link) says which pane this mount is.
    var navId = (opts && opts.navId) || '';
    var path = window.location.pathname || '';
    // The nav id first. During an in-app click the address bar still shows
    // the page being left, so a click on System Emails while the URL is
    // /templates/email would reopen Email Templates. The path is only for a
    // hard refresh, which arrives with no nav id.
    TPL.pane = navId === 'templates-welcome' || (!navId && path.indexOf('/templates/welcome') === 0)
      ? 'welcome'
      : navId === 'templates-email' || (!navId && path.indexOf('/templates/email') === 0)
        ? 'email'
        : navId === 'templates-letters' || (!navId && path.indexOf('/templates/letters') === 0)
          ? 'letters'
          : navId === 'templates-documents' || (!navId && path.indexOf('/templates/documents') === 0)
            ? 'documents' : 'system';
    renderTemplates();
    if (TPL.pane === 'welcome') {
      if (!WTPL.loaded && !WTPL.loading) loadWelcomeMessage();
    } else if (TPL.pane === 'email') {
      if (!ETPL.loaded && !ETPL.loading) loadEmailTemplates();
    } else if (TPL.pane === 'system' && !TPL.loaded && !TPL.loading) {
      loadTemplates();
    }
  }

  function loadTemplates() {
    TPL.loading = true;
    TPL.error = null;
    tplJson('GET', '/system-emails')
      .then(function (d) { TPL.data = d; TPL.loaded = true; })
      .catch(function (e) { TPL.error = e.message; })
      .then(function () { TPL.loading = false; renderTemplates(); });
  }

  function tplTemplateFor(key) {
    var found = null;
    ((TPL.data && TPL.data.templates) || []).forEach(function (t) {
      if (t.key === key) found = t;
    });
    return found;
  }

  function tplCategories() {
    var seen = [];
    ((TPL.data && TPL.data.templates) || []).forEach(function (t) {
      if (seen.indexOf(t.category) === -1) seen.push(t.category);
    });
    return seen;
  }

  function tplFiltered() {
    var q = TPL.search.toLowerCase();
    var list = ((TPL.data && TPL.data.templates) || []).filter(function (t) {
      if (TPL.category !== 'all' && t.category !== TPL.category) return false;
      if (!q) return true;
      return (t.name + ' ' + t.when + ' ' + t.category + ' ' + (t.fields.subject || '')).toLowerCase().indexOf(q) !== -1;
    });
    if (!TPL.sort) return list; // no column picked: keep catalog order

    function keyOf(t) {
      if (TPL.sort === 'edited') return t.updatedAt || ''; // defaults sort together, before any edit
      if (TPL.sort === 'when') return t.when.toLowerCase();
      if (TPL.sort === 'category') return t.category.toLowerCase();
      return t.name.toLowerCase();
    }

    return list.slice().sort(function (a, b) {
      var x = keyOf(a);
      var y = keyOf(b);
      var cmp = x < y ? -1 : (x > y ? 1 : 0);
      return TPL.dir === 'desc' ? -cmp : cmp;
    });
  }

  /*
   * One sortable header, the CIP applications table's pattern: the button
   * fills the cell so a click on the padding still sorts, and aria-sort
   * lives on the th.
   */
  function tplSortHeader(key, label) {
    var active = TPL.sort === key;
    var dir = active && TPL.dir === 'desc' ? 'desc' : 'asc';
    var aria = !active ? 'none' : (dir === 'desc' ? 'descending' : 'ascending');
    var arrow = active
      ? '<span class="tma-portal-table__sort-arrow" aria-hidden="true">' +
        (dir === 'desc' ? '\u2193' : '\u2191') + '</span>'
      : '';

    return {
      html: '<button type="button" class="tma-portal-table__sort' + (active ? ' is-sorted' : '') +
        '" data-tpl-sort="' + key + '">' + ui().esc(label) + arrow + '</button>',
      attrs: ' class="tma-portal-table__th-sort" aria-sort="' + aria + '"',
    };
  }

  function tplWhen(iso) {
    if (!iso) return '';
    try {
      return new Date(iso).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' });
    } catch (e) { return ''; }
  }

  function tplBody() {
    if (TPL.error) {
      return '<p class="tma-portal-note">Couldn\u2019t load the templates: ' + ui().esc(TPL.error) + '</p>' +
        ui().btn({ label: 'Try again', variant: 'ghost', attrs: ' data-tpl-retry' });
    }
    if (!TPL.loaded) return ui().loading();

    var rows = tplFiltered().map(function (t) {
      return '<tr>' +
        '<td>' + ui().esc(t.name) +
          (t.customized ? ' <span class="tma-portal-tag">Custom</span>' : '') + '</td>' +
        '<td class="tma-portal-table__muted">' + ui().esc(t.when) + '</td>' +
        '<td class="tma-portal-table__muted">' + ui().esc(t.category) + '</td>' +
        '<td class="tma-portal-table__muted">' +
          (t.customized ? ui().esc((t.editor ? t.editor + ', ' : '') + tplWhen(t.updatedAt)) : 'Default') + '</td>' +
        '<td><div class="tma-portal-row-actions">' +
          '<button type="button" class="tma-portal-icon-btn" data-tpl-edit="' + ui().esc(t.key) + '" title="Edit template" aria-label="Edit template"><img src="images/icons/phosphor/PencilSimple.svg" alt=""></button>' +
        '</div></td></tr>';
    }).join('');

    if (!rows) {
      rows = '<tr><td colspan="5" class="tma-portal-table__empty">Nothing matches.</td></tr>';
    }

    return ui().table([
      tplSortHeader('name', 'Email'),
      tplSortHeader('when', 'Sent when'),
      tplSortHeader('category', 'Category'),
      tplSortHeader('edited', 'Last edited'),
      '',
    ], rows);
  }

  /* ── Granted And Denied Letters (the Templates-side door) ─────────
   * The data and editor live with the CIP admin pages — portal-admin.js
   * exports them as TMACipLetters — so both doors open the same modal.
   */
  function renderCipLetters() {
    var el = TPL.el;
    if (!el) return;
    var lettersApi = window.TMACipLetters;
    if (!lettersApi) {
      el.innerHTML = '<p class="tma-portal-note">Couldn’t load the letters. Refresh to try again.</p>';
      return;
    }
    el.innerHTML = '<div class="tma-portal-page tma-portal-page--templates">' + ui().loading() + '</div>';
    lettersApi.load(function (d, err) {
      if (!TPL.el || TPL.pane !== 'letters') return;
      if (err || !d) {
        TPL.el.innerHTML = '<p class="tma-portal-note">Couldn’t load the letters: ' + ui().esc(err || 'try again') + '</p>';
        return;
      }
      // One flat table, so the lane is a column rather than a heading: the
      // same Granted exists twice and the row has to say which it is.
      var rows = (d.types || []).map(function (t) {
        return (t.phases || []).map(function (p) {
          return (p.letters || []).map(function (l) {
            return '<tr>' +
              '<td>' + ui().esc(t.label) + '</td>' +
              '<td>' + ui().esc(p.label) + '</td>' +
              '<td>' + ui().esc(l.decisionLabel) +
                (l.customized ? ' <span class="tma-portal-tag">Custom</span>' : '') + '</td>' +
              '<td class="tma-portal-table__muted">' + ui().esc(l.title) + '</td>' +
              '<td><div class="tma-portal-row-actions">' +
              '<button type="button" class="tma-portal-icon-btn" data-cipl-edit="' + ui().esc(l.id) + '" title="Edit letter" aria-label="Edit letter"><img src="images/icons/phosphor/PencilSimple.svg" alt=""></button>' +
              '</div></td></tr>';
          }).join('');
        }).join('');
      }).join('');
      TPL.el.innerHTML =
        '<div class="tma-portal-page tma-portal-page--templates">' +
        ui().table(['Investment type', 'Lane', 'Decision', 'Title', ''], rows) +
        '</div>';
      TPL.el.querySelectorAll('[data-cipl-edit]').forEach(function (b) {
        b.addEventListener('click', function () {
          lettersApi.open(b.getAttribute('data-cipl-edit'), function () { renderCipLetters(); });
        });
      });
    });
  }

  /* ── Document Requirements (the Templates-side door) ──────────────
   * The whole page lives with the CIP admin pages — portal-admin.js
   * exports it as TMACipDocuments — so both doors show the same tables
   * and repaint each other's saves.
   */
  function renderCipDocuments() {
    var el = TPL.el;
    if (!el) return;
    if (!window.TMACipDocuments) {
      el.innerHTML = '<p class="tma-portal-note">Couldn’t load the requirements. Refresh to try again.</p>';
      return;
    }
    window.TMACipDocuments.mount(el);
  }

  function renderTemplates() {
    var el = TPL.el;
    if (!el) return;
    if (TPL.pane === 'welcome') { renderWelcomeMessage(); return; }
    if (TPL.pane === 'email') { renderEmailTemplates(); return; }
    if (TPL.pane === 'letters') { renderCipLetters(); return; }
    if (TPL.pane === 'documents') { renderCipDocuments(); return; }

    var active = document.activeElement;
    var restoreSearch = active && active.matches && active.matches('[data-tpl-search]');
    var searchCaret = restoreSearch ? active.selectionStart : null;

    el.innerHTML =
      '<div class="tma-portal-page tma-portal-page--templates">' +
      '<div class="tma-portal-toolbar">' +
      '<div class="tma-portal-toolbar__group tma-portal-toolbar__group--search">' +
      ui().searchInput('Search', 'data-tpl-search', TPL.search, { focused: restoreSearch }) +
      '</div>' +
      '<div class="tma-portal-toolbar__group tma-portal-toolbar__group--filters">' +
      ui().field('Category', ui().select(
        [{ value: 'all', label: 'All categories' }].concat(tplCategories().map(function (c) { return { value: c, label: c }; })),
        TPL.category,
        'data-tpl-category',
        'Category'
      )) +
      '</div></div>' +
      tplBody() +
      '</div>';

    ui().wireToolbarSearch(el, '[data-tpl-search]', function (val) {
      TPL.search = val;
      renderTemplates();
    });

    if (restoreSearch) {
      var search = el.querySelector('[data-tpl-search]');
      if (search) {
        search.focus();
        if (searchCaret != null) search.setSelectionRange(searchCaret, searchCaret);
      }
    }

    var category = el.querySelector('[data-tpl-category]');
    if (category) category.addEventListener('change', function () {
      TPL.category = category.value;
      renderTemplates();
    });

    var retry = el.querySelector('[data-tpl-retry]');
    if (retry) retry.addEventListener('click', function () { loadTemplates(); });

    el.querySelectorAll('[data-tpl-sort]').forEach(function (b) {
      b.addEventListener('click', function () {
        var key = b.getAttribute('data-tpl-sort');
        if (TPL.sort === key) {
          TPL.dir = TPL.dir === 'asc' ? 'desc' : 'asc';
        } else {
          TPL.sort = key;
          TPL.dir = 'asc';
        }
        renderTemplates();
      });
    });

    el.querySelectorAll('[data-tpl-edit]').forEach(function (b) {
      b.addEventListener('click', function () {
        var t = tplTemplateFor(b.getAttribute('data-tpl-edit'));
        if (t) tplEditorModal(t);
      });
    });
  }

  /* ── Email (compose) templates ──────────────────────────────────
   * The named starting points a mailbox user picks in compose. Full CRUD:
   * these are created here, not shipped, so the empty state is real.
   */
  var ETPL = { loaded: false, loading: false, error: null, items: [], search: '', previewSeq: 0, canShareDefaults: false };

  function loadEmailTemplates() {
    ETPL.loading = true;
    ETPL.error = null;
    tplJson('GET', '/email-templates')
      .then(function (d) {
        ETPL.items = d.templates || [];
        ETPL.canShareDefaults = !!d.canShareDefaults;
        ETPL.loaded = true;
      })
      .catch(function (e) { ETPL.error = e.message; })
      .then(function () { ETPL.loading = false; renderTemplates(); });
  }

  function etplFiltered() {
    var q = ETPL.search.toLowerCase();
    if (!q) return ETPL.items;
    return ETPL.items.filter(function (t) {
      return (t.name + ' ' + t.subject).toLowerCase().indexOf(q) !== -1;
    });
  }

  function etplBody() {
    if (ETPL.error) {
      return '<p class="tma-portal-note">Couldn\u2019t load the templates: ' + ui().esc(ETPL.error) + '</p>' +
        ui().btn({ label: 'Try again', variant: 'ghost', attrs: ' data-etpl-retry' });
    }
    if (!ETPL.loaded) return ui().loading();

    if (!ETPL.items.length) {
      return '<div class="tma-portal-page">' + ui().emptyState({
        illustration: 'Illustration05',
        title: 'No email templates yet',
        subtitle: 'Create one to start a message from. Administrators can also share a default with everyone.',
      }) + '</div>';
    }

    var rows = etplFiltered().map(function (t) {
      var type = t.shared ? 'Everyone' : 'Just me';
      var actions = t.canEdit
        ? '<button type="button" class="tma-portal-icon-btn" data-etpl-edit="' + ui().esc(t.id) + '" title="Edit template" aria-label="Edit template"><img src="images/icons/phosphor/PencilSimple.svg" alt=""></button>'
        : '';
      return '<tr>' +
        '<td>' + ui().esc(t.name) + '</td>' +
        '<td class="tma-portal-table__muted">' + ui().esc(t.subject) + '</td>' +
        '<td class="tma-portal-table__muted">' + ui().esc(type) + '</td>' +
        '<td class="tma-portal-table__muted">' + ui().esc((t.editor ? t.editor + ', ' : '') + tplWhen(t.updatedAt)) + '</td>' +
        '<td><div class="tma-portal-row-actions">' + actions + '</div></td></tr>';
    }).join('');

    if (!rows) rows = '<tr><td colspan="5" class="tma-portal-table__empty">Nothing matches.</td></tr>';

    return ui().table(['Template', 'Subject', 'Who can use it', 'Last edited', ''], rows);
  }

  function renderEmailTemplates() {
    var el = TPL.el;
    if (!el) return;

    var active = document.activeElement;
    var restoreSearch = active && active.matches && active.matches('[data-etpl-search]');
    var searchCaret = restoreSearch ? active.selectionStart : null;

    el.innerHTML =
      '<div class="tma-portal-page tma-portal-page--templates">' +
      '<div class="tma-portal-toolbar">' +
      '<div class="tma-portal-toolbar__group tma-portal-toolbar__group--search">' +
      ui().searchInput('Search', 'data-etpl-search', ETPL.search, { focused: restoreSearch }) +
      '</div>' +
      '<div class="tma-portal-toolbar__group tma-portal-toolbar__group--filters">' +
      ui().btn({ label: 'New template', attrs: ' data-etpl-new' }) +
      '</div></div>' +
      etplBody() +
      '</div>';

    ui().wireToolbarSearch(el, '[data-etpl-search]', function (val) {
      ETPL.search = val;
      renderTemplates();
    });

    if (restoreSearch) {
      var search = el.querySelector('[data-etpl-search]');
      if (search) {
        search.focus();
        if (searchCaret != null) search.setSelectionRange(searchCaret, searchCaret);
      }
    }

    var retry = el.querySelector('[data-etpl-retry]');
    if (retry) retry.addEventListener('click', function () { loadEmailTemplates(); });

    var create = el.querySelector('[data-etpl-new]');
    if (create) create.addEventListener('click', function () { etplEditorModal(null); });

    el.querySelectorAll('[data-etpl-edit]').forEach(function (b) {
      b.addEventListener('click', function () {
        var t = null;
        ETPL.items.forEach(function (x) { if (x.id === b.getAttribute('data-etpl-edit')) t = x; });
        if (t) etplEditorModal(t);
      });
    });
  }

  /* ── Rich template bodies ─────────────────────────────────────────
   * The compose toolbar (email.js exports it as TMAComposeEditor) over a
   * contenteditable, in place of the little-language textarea, so template
   * editing offers the same formatting as writing a mail. The server
   * renders either form and sanitises the HTML one (Markup::sanitize, at
   * save and at render).
   */
  function richAvailable() {
    return !!(window.TMAComposeEditor && window.TMAComposeEditor.toolbarHtml);
  }

  function looksLikeHtml(text) {
    return /<(p|div|br|strong|b|em|i|u|s|strike|ul|ol|li|a|font|span|blockquote)[\s\/>]/i.test(text || '');
  }

  /* The little language, shown as the email it sends: paragraphs, "- "
     bullets, **bold**, [label](url). Mirrors Markup::html so a default
     template opens formatted instead of as source. */
  function markupToHtml(text) {
    var escDiv = document.createElement('div');
    function escape(s) { escDiv.textContent = s; return escDiv.innerHTML; }
    function inline(line) {
      return escape(line)
        .replace(/\*\*([\s\S]+?)\*\*/g, '<strong>$1</strong>')
        .replace(/\[([^\]]+)\]\(([^)\s]+)\)/g, '<a href="$2">$1</a>');
    }
    return String(text || '').replace(/\r\n?/g, '\n').trim().split(/\n[ \t]*\n/)
      .map(function (p) {
        var lines = p.split('\n').map(function (l) { return l.trim(); }).filter(Boolean);
        if (!lines.length) return '';
        if (lines.every(function (l) { return l.indexOf('- ') === 0; })) {
          return '<ul>' + lines.map(function (l) { return '<li>' + inline(l.slice(2)) + '</li>'; }).join('') + '</ul>';
        }
        return '<p>' + lines.map(inline).join('<br>') + '</p>';
      }).join('');
  }

  function richFieldControl(attr, name, value) {
    // Stored HTML is sanitised at save, so it is safe to show as markup.
    var html = looksLikeHtml(value) ? value : markupToHtml(value);
    return '<div class="tma-portal-rich">' +
      window.TMAComposeEditor.toolbarHtml() +
      '<div class="tma-portal-rich__editor" contenteditable="true" data-tma-rich-editor ' +
      attr + '="' + ui().esc(name) + '" role="textbox" aria-multiline="true" aria-label="' + ui().esc(name) + '">' +
      html + '</div></div>';
  }

  /* Reads a field whichever control renders it. */
  function fieldValue(el) {
    return el.hasAttribute('data-tma-rich-editor') ? el.innerHTML : el.value;
  }

  /* Drop a {{token}} at the caret — or the end, when the caret is elsewhere —
     and let the field's own input listeners (draft, live preview) hear it. */
  function insertToken(el, token) {
    if (!el) return;
    if (el.hasAttribute && el.hasAttribute('data-tma-rich-editor')) {
      var sel = window.getSelection();
      if (!sel || !sel.rangeCount || !el.contains(sel.anchorNode)) {
        el.focus();
        var range = document.createRange();
        range.selectNodeContents(el);
        range.collapse(false);
        if (sel) { sel.removeAllRanges(); sel.addRange(range); }
      }
      document.execCommand('insertText', false, token);
    } else if ('value' in el) {
      // At the caret the reader left, which a text box keeps after it loses focus.
      var start = typeof el.selectionStart === 'number' ? el.selectionStart : el.value.length;
      var end = typeof el.selectionEnd === 'number' ? el.selectionEnd : start;
      el.focus();
      if (typeof el.setRangeText === 'function') el.setRangeText(token, start, end, 'end');
      else el.value += token;
    }
    el.dispatchEvent(new Event('input', { bubbles: true }));
  }

  /* Shared with the CIP letters editor (portal-admin.js), so every template
     body in the portal is written with the one rich control. */
  window.TMATplRich = { available: richAvailable, control: richFieldControl, value: fieldValue, insertToken: insertToken };

  /*
   * The codes a template may use, behind one button.
   *
   * A row of {{name}} {{url}} {{inviter}} {{site}} chips said nothing to
   * whoever was writing the email, and on the busier emails ran to a dozen.
   * Now one "Insert a code" button opens a short list: each code by a plain
   * name, what it is filled with, and the code itself, searchable when
   * there are many. Picking one drops it where the reader was typing — the
   * subject, a heading or the body — not only the body. Shared by the
   * system emails, the welcome message and the CIP decision letters.
   */
  var CODE_NAMES = {
    name: 'First name', recipient: 'First name', url: 'Button link', site: 'Firm name',
    email: 'Email address', newEmail: 'New email address', isProvider: 'Is a service provider',
    what: 'What arrived', whatLower: 'What arrived (mid-sentence)', decisionLower: 'Decision (lowercase)',
    docsNeed: 'Documents needing an update', sent: 'How many were sent back', by: 'Changes asked by',
    who: 'Who accepted', whatFor: 'What they can now see', file: 'File reference',
    number: 'Application or CIP number', application: 'Application number', actionLabel: 'Button label',
    letterTitle: 'Letter title', letterLead: 'Letter opening line', letterBody: 'Letter text',
    days: 'Days passed', item: 'File or folder name', group: 'Group name',
    applicationNumber: 'Application number', cipNumber: 'CIP number', applicant: 'Main applicant',
    applicantFirstName: 'Main applicant first name', spouse: 'Spouse', dependents: 'Dependants',
    dependentCount: 'Number of dependants', familyMembers: 'Everyone on the application',
    familySize: 'Family size', provider: 'Service provider', investmentType: 'Investment type',
    applicationStatus: 'Application status', phase: 'Phase', decisionDate: 'Decision date',
    corNumber: 'COR number', supportEmail: 'Support email', portalUrl: 'Portal link',
    today: "Today's date", year: 'Year',
  };

  /* Said once under a group's heading rather than on every code in it. */
  var CODE_GROUP_HINTS = {
    Application: 'Filled in when the email is about an application; empty otherwise.',
    Firm: 'Filled in on every email.',
  };

  function codeName(token) {
    if (CODE_NAMES[token]) return CODE_NAMES[token];
    var words = String(token).replace(/([a-z])([A-Z])/g, '$1 $2').toLowerCase();
    return words.charAt(0).toUpperCase() + words.slice(1);
  }

  function codesButton(codes) {
    if (!codes || !codes.length) return '';
    return '<div class="tma-portal-codes-bar">' +
      '<button type="button" class="tma-no-data__btn tma-portal-btn--ghost tma-portal-codes-btn" data-codes-open aria-haspopup="dialog">' +
      '<img class="tma-no-data__btn-icon" src="images/icons/phosphor/BracketsCurly.svg" alt="" width="16" height="16">' +
      '<span>Insert a code</span><span class="tma-tab__count">' + codes.length + '</span></button>' +
      '<span class="tma-portal-codes-hint">Codes are filled in for each person when the email is sent.</span>' +
      '</div>';
  }

  /**
   * @param {Element} host
   * @param {Array<{token: string, meaning: string}>} codes
   * @param {{targets: string, fallback: string, insert?: Function}} opts
   */
  function wireCodes(host, codes, opts) {
    var openBtn = host.querySelector('[data-codes-open]');
    if (!openBtn || !codes || !codes.length) return;
    var last = null;

    // Where the reader was last typing is where a code goes.
    host.addEventListener('focusin', function (e) {
      var field = e.target.closest && e.target.closest(opts.targets);
      if (field) last = field;
    });

    var menu = null;
    function close() {
      if (!menu) return;
      menu.remove();
      menu = null;
      document.removeEventListener('mousedown', outside, true);
      document.removeEventListener('keydown', onKey, true);
      openBtn.setAttribute('aria-expanded', 'false');
    }
    function outside(e) {
      if (menu && !menu.contains(e.target) && !openBtn.contains(e.target)) close();
    }
    function onKey(e) {
      if (e.key === 'Escape') { e.stopPropagation(); close(); openBtn.focus(); }
    }
    function rows(q) {
      var needle = String(q || '').trim().toLowerCase();
      // Name and code matches before a word that only turns up in a description.
      var rank = function (c) {
        if (!needle) return 0;
        var name = codeName(c.token).toLowerCase();
        if (name.indexOf(needle) === 0) return 0;
        if (name.indexOf(needle) !== -1 || c.token.toLowerCase().indexOf(needle) !== -1) return 1;
        return String(c.meaning || '').toLowerCase().indexOf(needle) !== -1 ? 2 : 3;
      };
      var order = [];
      codes.forEach(function (c) {
        var g = c.group || '';
        if (order.indexOf(g) === -1) order.push(g);
      });
      var hits = codes.filter(function (c) { return rank(c) < 3; })
        .map(function (c, i) { return { c: c, r: rank(c), i: i, g: order.indexOf(c.group || '') }; })
        // In their groups (this email, the application, the firm); within a
        // group, the best match first.
        .sort(function (a, b) { return a.g - b.g || a.r - b.r || a.i - b.i; })
        .map(function (x) { return x.c; });
      if (!hits.length) return '<p class="tma-portal-codes__empty">No code matches.</p>';
      var shownGroup = null;
      return hits.map(function (c) {
        var head = '';
        if (order.length > 1 && (c.group || '') !== shownGroup) {
          shownGroup = c.group || '';
          head = '<p class="tma-portal-codes__group">' + ui().esc(shownGroup || 'Codes') +
            (CODE_GROUP_HINTS[shownGroup]
              ? '<span class="tma-portal-codes__group-hint">' + ui().esc(CODE_GROUP_HINTS[shownGroup]) + '</span>'
              : '') + '</p>';
        }
        return head +
          '<button type="button" class="tma-portal-context-menu__item tma-portal-codes__item" data-code="' + ui().esc(c.token) + '">' +
          '<span class="tma-portal-codes__text">' +
          '<span class="tma-portal-codes__name">' + ui().esc(codeName(c.token)) + '</span>' +
          (c.meaning ? '<span class="tma-portal-codes__meaning">' + ui().esc(c.meaning) + '</span>' : '') +
          '</span>' +
          '<code class="tma-portal-codes__token">{{' + ui().esc(c.token) + '}}</code>' +
          '</button>';
      }).join('');
    }

    openBtn.addEventListener('click', function () {
      if (menu) { close(); return; }
      menu = document.createElement('div');
      menu.className = 'tma-portal-context-menu tma-portal-codes';
      menu.setAttribute('role', 'dialog');
      menu.setAttribute('aria-label', 'Insert a code');
      menu.innerHTML =
        (codes.length > 6
          ? '<div class="tma-portal-codes__search">' + window.TMADashSearchChrome.html({ placeholder: 'Search codes', attrs: 'data-codes-search', cls: 'tma-search-bar--block' }) + '</div>'
          : '') +
        '<div class="tma-portal-codes__list" data-codes-list>' + rows('') + '</div>';
      document.body.appendChild(menu);
      openBtn.setAttribute('aria-expanded', 'true');

      var box = openBtn.getBoundingClientRect();
      var width = Math.min(360, window.innerWidth - 16);
      menu.style.width = width + 'px';
      var left = Math.min(Math.max(8, box.left), window.innerWidth - width - 8);
      var below = window.innerHeight - box.bottom - 12;
      menu.style.left = left + 'px';
      if (below >= 240 || below >= box.top) {
        menu.style.top = (box.bottom + 6) + 'px';
        menu.style.maxHeight = Math.max(200, below) + 'px';
      } else {
        menu.style.bottom = (window.innerHeight - box.top + 6) + 'px';
        menu.style.maxHeight = Math.max(200, box.top - 12) + 'px';
      }

      var search = menu.querySelector('[data-codes-search]');
      var list = menu.querySelector('[data-codes-list]');
      if (search) {
        search.addEventListener('input', function () { list.innerHTML = rows(search.value); });
        search.focus();
      }
      // mousedown, so the field keeps the caret the code is going into.
      menu.addEventListener('mousedown', function (e) {
        var item = e.target.closest('[data-code]');
        if (!item) return;
        e.preventDefault();
        var target = (last && last.isConnected) ? last : host.querySelector(opts.fallback);
        var token = '{{' + item.getAttribute('data-code') + '}}';
        (opts.insert || insertToken)(target, token);
        close();
      });
      document.addEventListener('mousedown', outside, true);
      document.addEventListener('keydown', onKey, true);
    });
  }

  window.TMATplCodes = { button: codesButton, wire: wireCodes, name: codeName };

  function etplEditorModal(t) {
    var isNew = !t;
    t = t || { name: '', subject: '', body: '', shared: ETPL.canShareDefaults };
    var shareChecked = isNew ? ETPL.canShareDefaults : !!t.shared;
    var note = ETPL.canShareDefaults
      ? 'Start a message from this in compose. Share it with everyone to offer it as a firm default.'
      : 'This template is only for you. It appears when you compose a message.';

    ui().openModal({
      title: isNew ? 'New email template' : t.name,
      cls: 'tma-portal-modal__card--wide',
      body:
        '<div class="tma-portal-tpl-edit">' +
        '<div class="tma-portal-tpl-edit__form">' +
        '<p class="tma-portal-note">' + ui().esc(note) + '</p>' +
        ui().field('Name', ui().input({ value: t.name, attrs: 'data-etpl-field="name" maxlength="191"', ariaLabel: 'Template name' })) +
        ui().field('Subject', ui().input({ value: t.subject, attrs: 'data-etpl-field="subject" maxlength="500"', ariaLabel: 'Subject' })) +
        ui().field('Body', richAvailable()
          ? richFieldControl('data-etpl-field', 'body', t.body)
          : '<textarea class="tma-portal-textarea" data-etpl-field="body" rows="12" maxlength="20000">' + ui().esc(t.body) + '</textarea>') +
        (richAvailable() ? '' : '<p class="tma-portal-table__muted">Blank line for a new paragraph, "- " for bullets, **bold**, [label](url) for links.</p>') +
        (ETPL.canShareDefaults
          ? '<label class="tma-portal-checkbox">' +
            '<input type="checkbox" data-etpl-shared' + (shareChecked ? ' checked' : '') + '>' +
            '<span>Share with everyone</span></label>'
          : '') +
        '<div class="tma-portal-form-actions">' +
        ui().btn({ label: isNew ? 'Create' : 'Save', attrs: ' data-etpl-save' }) +
        (isNew ? '' : ui().btn({ label: 'Delete', variant: 'danger', attrs: ' data-etpl-delete' })) +
        '</div>' +
        '</div>' +
        '<div class="tma-portal-tpl-edit__preview">' +
        '<div class="tma-portal-tpl-edit__subject" data-etpl-preview-subject></div>' +
        '<iframe class="tma-portal-tpl-edit__frame" title="Template preview" data-etpl-preview-frame sandbox=""></iframe>' +
        '</div>' +
        '</div>',
      onMount: function (host) { wireEtplEditor(host, t, isNew); },
    });
  }

  function wireEtplEditor(host, t, isNew) {
    var timer = null;
    if (richAvailable()) window.TMAComposeEditor.wire(host);

    function draft() {
      var fields = {};
      host.querySelectorAll('[data-etpl-field]').forEach(function (input) {
        fields[input.getAttribute('data-etpl-field')] = fieldValue(input);
      });
      if (ETPL.canShareDefaults) {
        var box = host.querySelector('[data-etpl-shared]');
        fields.shared = !!(box && box.checked);
      }
      return fields;
    }

    function refreshPreview() {
      var d = draft();
      var seq = ++ETPL.previewSeq;
      tplJson('POST', '/email-templates/preview', { subject: d.subject, body: d.body })
        .then(function (r) {
          if (seq !== ETPL.previewSeq) return;
          var subject = host.querySelector('[data-etpl-preview-subject]');
          var frame = host.querySelector('[data-etpl-preview-frame]');
          if (subject) subject.textContent = r.subject;
          if (frame) {
            frame.srcdoc = '<body style="margin:0;padding:20px;font-family:Inter,system-ui,sans-serif;' +
              'font-size:15px;line-height:22px;color:#000;background:#fff;">' + r.html + '</body>';
          }
        })
        .catch(function () {});
    }

    host.querySelectorAll('[data-etpl-field]').forEach(function (input) {
      input.addEventListener('input', function () {
        clearTimeout(timer);
        timer = setTimeout(refreshPreview, 400);
      });
    });
    refreshPreview();

    function done(message) {
      ui().closeModal();
      ui().toast(message);
      ETPL.loaded = false;
      loadEmailTemplates();
    }

    host.querySelector('[data-etpl-save]').addEventListener('click', function () {
      var d = draft();
      var req = isNew
        ? tplJson('POST', '/email-templates', d)
        : tplJson('PATCH', '/email-templates/' + encodeURIComponent(t.id), d);
      req.then(function () { done(isNew ? 'Template created' : 'Template saved'); })
        .catch(function (e) { ui().toastError(e.message); });
    });

    var del = host.querySelector('[data-etpl-delete]');
    if (del) del.addEventListener('click', function () {
      tplJson('DELETE', '/email-templates/' + encodeURIComponent(t.id))
        .then(function () { done('Template deleted'); })
        .catch(function (e) { ui().toastError(e.message); });
    });
  }

  function tplEditorModal(t) {
    var labels = (TPL.data && TPL.data.fieldLabels) || {};
    var textareas = { body: 10, footNote: 2, lead: 2, quote: 2 };
    var htmlFields = {};
    ((TPL.data && TPL.data.htmlFields) || ['body', 'footNote']).forEach(function (f) { htmlFields[f] = true; });

    var fieldsHtml = t.editable.map(function (f) {
      var val = t.fields[f] || '';
      var control = htmlFields[f] && richAvailable()
        ? richFieldControl('data-tpl-field', f, val)
        : textareas[f]
          ? '<textarea class="tma-portal-textarea" data-tpl-field="' + f + '" rows="' + textareas[f] + '" maxlength="20000">' + ui().esc(val) + '</textarea>'
          : ui().input({ value: val, attrs: 'data-tpl-field="' + f + '" maxlength="2000"', ariaLabel: labels[f] || f });
      return ui().field(labels[f] || f, control);
    }).join('');


    ui().openModal({
      title: t.name,
      cls: 'tma-portal-modal__card--wide',
      body:
        '<div class="tma-portal-tpl-edit">' +
        '<div class="tma-portal-tpl-edit__form">' +
        '<p class="tma-portal-note">' + ui().esc(t.when) + '</p>' +
        fieldsHtml +
        codesButton(t.variables || []) +
        '<div class="tma-portal-form-actions">' +
        ui().btn({ label: 'Save', attrs: ' data-tpl-save' }) +
        (t.customized ? ui().btn({ label: 'Restore default', variant: 'ghost', attrs: ' data-tpl-restore' }) : '') +
        '</div>' +
        '</div>' +
        '<div class="tma-portal-tpl-edit__preview">' +
        '<div class="tma-portal-tpl-edit__subject" data-tpl-preview-subject></div>' +
        '<iframe class="tma-portal-tpl-edit__frame" title="Email preview" data-tpl-preview-frame sandbox=""></iframe>' +
        '</div>' +
        '</div>',
      onMount: function (host) { wireTplEditor(host, t); },
    });
  }

  function wireTplEditor(host, t) {
    var timer = null;
    if (richAvailable()) window.TMAComposeEditor.wire(host);

    // Codes go into whichever field the reader was writing in; the body
    // when they have not been in one yet.
    wireCodes(host, t.variables || [], {
      targets: '[data-tpl-field]',
      fallback: '[data-tma-rich-editor], [data-tpl-field="body"]',
    });

    function draft() {
      var fields = {};
      host.querySelectorAll('[data-tpl-field]').forEach(function (input) {
        fields[input.getAttribute('data-tpl-field')] = fieldValue(input);
      });
      return fields;
    }

    function refreshPreview() {
      var seq = ++TPL.previewSeq;
      tplJson('POST', '/system-emails/' + encodeURIComponent(t.key) + '/preview', { fields: draft() })
        .then(function (d) {
          if (seq !== TPL.previewSeq) return;
          var subject = host.querySelector('[data-tpl-preview-subject]');
          var frame = host.querySelector('[data-tpl-preview-frame]');
          if (subject) subject.textContent = d.subject;
          if (frame) frame.srcdoc = d.html;
        })
        .catch(function () {});
    }

    host.querySelectorAll('[data-tpl-field]').forEach(function (input) {
      input.addEventListener('input', function () {
        clearTimeout(timer);
        timer = setTimeout(refreshPreview, 400);
      });
    });
    refreshPreview();

    function apply(d) {
      t.customized = d.customized;
      t.updatedAt = d.updatedAt;
      t.editor = d.editor;
      t.fields = Object.assign({}, t.fields, d.fields || {});
      ui().closeModal();
      renderTemplates();
    }

    host.querySelector('[data-tpl-save]').addEventListener('click', function () {
      tplJson('PATCH', '/system-emails/' + encodeURIComponent(t.key), { fields: draft() })
        .then(function (d) { apply(d); ui().toast('Template saved'); })
        .catch(function (e) { ui().toastError(e.message); });
    });

    var restore = host.querySelector('[data-tpl-restore]');
    if (restore) restore.addEventListener('click', function () {
      tplJson('POST', '/system-emails/' + encodeURIComponent(t.key) + '/restore')
        .then(function (d) { apply(d); ui().toast('Restored to the default'); })
        .catch(function (e) { ui().toastError(e.message); });
    });
  }

  /* ── Welcome message ────────────────────────────────────────────
   * What a new person finds in their Messages inbox, from the administrator
   * chosen to send it. One message, so the page is its editor rather than a
   * table. Server: TemplatesController welcome*, WelcomeMessage.
   */
  var WTPL = { loaded: false, loading: false, saving: false, error: null, data: null, previewSeq: 0 };

  function loadWelcomeMessage() {
    WTPL.loading = true;
    WTPL.error = null;
    tplJson('GET', '/welcome-message')
      .then(function (d) { WTPL.data = d; WTPL.loaded = true; })
      .catch(function (e) { WTPL.error = e.message; })
      .then(function () { WTPL.loading = false; renderTemplates(); });
  }

  function wtplSender(id) {
    var found = null;
    ((WTPL.data && WTPL.data.senders) || []).forEach(function (p) {
      if (String(p.id) === String(id)) found = p;
    });
    return found;
  }

  function wtplPreviewHtml(text, sender) {
    var person = sender ? { name: sender.name, photo: sender.photo } : {};
    if (window.TMAMessages && window.TMAMessages.previewBubbleHtml) {
      return window.TMAMessages.previewBubbleHtml(person, text);
    }
    return '<p class="tma-portal-note">' + ui().esc(text) + '</p>';
  }

  function renderWelcomeMessage() {
    var el = TPL.el;
    if (!el) return;

    if (WTPL.error) {
      el.innerHTML = '<div class="tma-portal-page tma-portal-page--templates">' +
        '<p class="tma-portal-note">Couldn’t load the welcome message: ' + ui().esc(WTPL.error) + '</p>' +
        ui().btn({ label: 'Try again', variant: 'ghost', attrs: ' data-wtpl-retry' }) + '</div>';
      var retry = el.querySelector('[data-wtpl-retry]');
      if (retry) retry.addEventListener('click', function () { loadWelcomeMessage(); });
      return;
    }
    if (!WTPL.loaded) {
      el.innerHTML = '<div class="tma-portal-page tma-portal-page--templates">' + ui().loading() + '</div>';
      return;
    }

    var d = WTPL.data;
    var senders = d.senders || [];
    var chosen = wtplSender(d.senderId);
    // Nobody chosen yet: offer the administrator writing it.
    if (!chosen && d.senderId == null && window.TMACurrentUser && window.TMACurrentUser.get) {
      var me = window.TMACurrentUser.get();
      chosen = me ? wtplSender(me.id) : null;
    }
    var options = (chosen ? [] : [{ value: '', label: 'Choose an administrator' }]).concat(senders.map(function (p) {
      return { value: String(p.id), label: p.name + (p.jobTitle ? ' (' + p.jobTitle + ')' : '') };
    }));


    el.innerHTML =
      '<div class="tma-portal-page tma-portal-page--templates">' +
      '<div class="tma-portal-tpl-edit">' +
      '<div class="tma-portal-tpl-edit__form">' +
      '<p class="tma-portal-note">Sent once to each new account, in Messages.</p>' +
      '<div class="tma-portal-toggle-row"><span class="tma-portal-toggle-row__label">Send to new accounts</span>' +
      ui().toggle(!!d.enabled, 'data-wtpl-enabled', 'Send to new accounts') + '</div>' +
      ui().field('From', ui().select(options, chosen ? String(chosen.id) : '', 'data-wtpl-sender', 'From')) +
      ui().field('Message', '<textarea class="tma-portal-textarea" data-wtpl-body rows="12" maxlength="' +
        ui().esc(String(d.maxLength || 5000)) + '" aria-label="Message">' + ui().esc(d.body || '') + '</textarea>') +
      codesButton(d.variables || []) +
      '<div class="tma-portal-form-actions">' +
      ui().btn({ label: 'Save', attrs: ' data-wtpl-save' }) +
      ui().btn({ label: 'Restore default', variant: 'ghost', attrs: ' data-wtpl-restore' }) +
      '</div>' +
      (d.updatedAt
        ? '<p class="tma-portal-table__muted">Last edited ' + ui().esc((d.editor ? 'by ' + d.editor + ', ' : '') + tplWhen(d.updatedAt)) + '</p>'
        : '') +
      '</div>' +
      '<div class="tma-portal-tpl-edit__preview">' +
      '<div class="tma-portal-tpl-edit__subject" data-wtpl-preview-from></div>' +
      '<div class="tma-portal-tpl-edit__frame tma-portal-tpl-edit__chat" data-wtpl-preview></div>' +
      '</div>' +
      '</div>' +
      '</div>';

    wireWelcomeMessage(el);
  }

  function wireWelcomeMessage(el) {
    var timer = null;
    var body = el.querySelector('[data-wtpl-body]');
    var senderSelect = el.querySelector('[data-wtpl-sender]');
    var enabled = el.querySelector('[data-wtpl-enabled]');
    if (window.TMAMessages && window.TMAMessages.bindEmphasisKeys) window.TMAMessages.bindEmphasisKeys(body);

    function draft() {
      return {
        enabled: !!(enabled && enabled.checked),
        senderId: senderSelect && senderSelect.value ? Number(senderSelect.value) : null,
        body: body ? body.value : '',
      };
    }

    function refreshPreview() {
      var current = draft();
      var sender = wtplSender(current.senderId);
      var from = el.querySelector('[data-wtpl-preview-from]');
      if (from) from.textContent = sender ? sender.name : '';
      var seq = ++WTPL.previewSeq;
      tplJson('POST', '/welcome-message/preview', { body: current.body, senderId: current.senderId })
        .then(function (r) {
          if (seq !== WTPL.previewSeq) return;
          var frame = el.querySelector('[data-wtpl-preview]');
          if (frame) frame.innerHTML = wtplPreviewHtml(r.text || '', sender);
        })
        .catch(function () {});
    }

    function schedulePreview() {
      clearTimeout(timer);
      timer = setTimeout(refreshPreview, 400);
    }

    if (body) body.addEventListener('input', schedulePreview);
    if (senderSelect) senderSelect.addEventListener('change', refreshPreview);
    refreshPreview();

    // Into the message, at the caret.
    wireCodes(el.querySelector('.tma-portal-tpl-edit__form') || el, d.variables || [], {
      targets: '[data-wtpl-body]',
      fallback: '[data-wtpl-body]',
    });

    var restore = el.querySelector('[data-wtpl-restore]');
    if (restore) restore.addEventListener('click', function () {
      if (!body) return;
      body.value = (WTPL.data && WTPL.data.defaultBody) || '';
      body.dispatchEvent(new Event('input', { bubbles: true }));
    });

    var save = el.querySelector('[data-wtpl-save]');
    if (save) save.addEventListener('click', function () {
      if (WTPL.saving) return;
      WTPL.saving = true;
      save.disabled = true;
      tplJson('PATCH', '/welcome-message', draft())
        .then(function (d) {
          WTPL.data = d;
          renderTemplates();
          ui().toast('Welcome message saved');
        })
        .catch(function (e) { ui().toastError(e.message); })
        .then(function () {
          WTPL.saving = false;
          var again = TPL.el && TPL.el.querySelector('[data-wtpl-save]');
          if (again) again.disabled = false;
        });
    });
  }

  /* ── Signatures ──────────────────────────────────── */
  var sig = {
    el: null, search: '', status: 'all', adminView: false,
    editingId: null, wizardStep: 'files', wizardPage: 0,
    requests: [], loading: false, error: null, loaded: false,
    canAdminView: false, searchSeq: 0,
    recipients: [],
    // Editor state: the loaded document, the fields placed on it, and the
    // saved recipients fields can be assigned to (uuids, unlike the working
    // copy in `recipients`, which may hold unsaved typing).
    doc: null, docError: null, fields: [], fieldTypes: null,
    savedRecipients: [], selectedFieldId: null, fieldsDirty: false,
    // Editor zoom. `null` means fit-to-width, the default: the sheet tracks
    // the pane like it always did. A number is an explicit scale, and only
    // then does the sheet grow past the pane and the scroller start panning.
    zoom: null,
  };

  /* Zoom stops, in the order the -/+ buttons walk through them. */
  var SIG_ZOOM_STEPS = [0.5, 0.75, 1, 1.25, 1.5, 2, 3, 4];
  var SIG_ZOOM_MIN = SIG_ZOOM_STEPS[0];
  var SIG_ZOOM_MAX = SIG_ZOOM_STEPS[SIG_ZOOM_STEPS.length - 1];

  var SIG_WIZARD_STEPS = [
    { key: 'files', label: 'Files and recipients', icon: 'Users' },
    { key: 'fields', label: 'Place fields', icon: 'PencilSimple' },
    { key: 'review', label: 'Review and send', icon: 'EnvelopeSimple' },
  ];

  var SIG_STATUS_FILTERS = [
    { value: 'all', label: 'Show All' },
    { value: 'draft', label: 'Draft' },
    { value: 'sent', label: 'Sent' },
    { value: 'viewed', label: 'Viewed' },
    { value: 'in_progress', label: 'In Progress' },
    { value: 'completed', label: 'Completed' },
    { value: 'declined', label: 'Declined' },
    { value: 'expired', label: 'Expired' },
    { value: 'cancelled', label: 'Cancelled' },
  ];

  function sigNewDropdown() {
    return ui().headDropdown({
      label: 'Create signature request',
      primary: true,
      alignEnd: true,
      wrapAttrs: 'data-sig-new-dropdown',
      items: [
        { label: 'Send for signature', action: 'send' },
        { label: 'Sign a document yourself', action: 'self' },
      ],
    });
  }

  /* Loading / error / empty are distinct states: an empty list because the
     request failed must never look like an empty list because there's nothing
     to show. */
  function sigListBody(list) {
    if (sig.loading && !sig.loaded) {
      return ui().loading({ count: 4 });
    }
    if (sig.error) {
      return ui().banner('warning', ui().esc(sig.error) +
        ' <button type="button" class="tma-portal-link" data-sig-retry>Try again</button>');
    }
    if (list.length) {
      return '<div class="tma-portal-sig-list">' + list.map(signatureCard).join('') + '</div>';
    }
    if (sig.search || sig.status !== 'all') {
      return ui().emptyState({
        illustration: 'Illustration06',
        title: 'No signature requests match your filters',
        subtitle: 'Try a different status or search term.',
      });
    }
    return ui().emptyState({
      illustration: 'Illustration06',
      title: 'You don’t have any signature requests yet',
      subtitle: 'Need to get a signature? Create a request.',
      button: sigNewDropdown(),
    });
  }

  /* Keyed by the server's status value. The three original styles are kept
     byte-for-byte; the rest reuse documented palette tokens through the same
     --status-badge-color variable the badge component already exposes. */
  var SIG_MUTED = '--status-badge-color:rgba(0,0,0,0.45);--status-badge-pill-surface:rgba(0,0,0,0.04);';
  var SIG_STATUS_STYLE = {
    draft: SIG_MUTED,
    sent: '--status-badge-color:#6eb5ff;',
    completed: '--status-badge-color:#71dd8c;',
    viewed: '--status-badge-color:var(--color-cyan);',
    in_progress: '--status-badge-color:var(--color-orange);',
    declined: '--status-badge-color:var(--color-red);',
    expired: '--status-badge-color:var(--color-yellow);',
    cancelled: SIG_MUTED,
  };

  function sigStatusBadge(status, label) {
    var style = SIG_STATUS_STYLE[status] || SIG_STATUS_STYLE.draft;
    return '<span class="tma-status-badge tma-status-badge--pill tma-status-badge--muted" style="' + style + '">' +
      '<span class="tma-status-badge__label">' + ui().esc(label || status) + '</span></span>';
  }

  /* Searching and filtering happen server-side, so the list can't drift from
     what the database actually holds. Responses are sequenced because a slow
     early request must never overwrite a newer one's results. */
  function loadSignatures(opts) {
    opts = opts || {};
    var seq = ++sig.searchSeq;

    var params = new URLSearchParams();
    if (sig.search) params.set('search', sig.search);
    if (sig.status !== 'all') params.set('status', sig.status);
    if (sig.adminView) params.set('scope', 'all');
    var url = sigUrl('/?' + params.toString());
    var plain = !sig.search;
    // Whether this call put the kept copy up, whenever that happened.
    var paintedKept = false;

    if (!opts.silent) {
      sig.loading = true;
      sig.error = null;
      // What this list held last time, before the skeleton has a chance.
      var kept = plain && paintKeptList(url, function () { return seq === sig.searchSeq && sig.loading; }, function (held) {
        if (!held || !held.requests || seq !== sig.searchSeq) return;
        sig.requests = held.requests;
        sig.canAdminView = !!held.canAdminView;
        sig.loading = false;
        sig.loaded = true;
        paintedKept = true;
        renderSignatures();
      });
      if (!kept) renderSignatures();
    }

    return net().fetchJSON(url)
      .then(function (res) {
        if (seq !== sig.searchSeq) return;
        if (plain) keepList(url, res);
        sig.requests = res.requests || [];
        sig.canAdminView = !!res.canAdminView;
        sig.loading = false;
        sig.loaded = true;
        sig.error = null;
        renderSignatures();
      })
      .catch(function (err) {
        if (seq !== sig.searchSeq) return;
        sig.loading = false;
        sig.loaded = true;
        // A silent refresh is a live update, not a request from the reader —
        // a failed one leaves the list they have rather than erasing it. The
        // same for a list opened on its kept copy.
        if (!opts.silent && !paintedKept) {
          sig.error = (err && err.message) || 'Could not load signature requests.';
        }
        renderSignatures();
      });
  }

  function signatureRecord(id) {
    return sig.requests.filter(function (r) { return r.id === id; })[0] || null;
  }

  /* The wizard edits a working copy of the recipient list. Re-rendering on
     add/remove/reorder would throw away whatever is half-typed, so the DOM is
     read back into the working copy first, every time. */
  function sigReadRecipientInputs(root) {
    if (!root) return;
    sig.recipients.forEach(function (r, i) {
      var name = root.querySelector('[data-sig-r-name="' + i + '"]');
      var email = root.querySelector('[data-sig-r-email="' + i + '"]');
      var role = root.querySelector('[data-sig-r-role="' + i + '"]');
      if (name) r.name = name.value;
      if (email) r.email = email.value;
      if (role) r.role = role.value;
    });
  }

  function sigIsOnlySigner() {
    var me = window.TMACurrentUser ? window.TMACurrentUser.get() : null;
    if (!me || sig.recipients.length !== 1) return false;
    return String(sig.recipients[0].email || '').toLowerCase() ===
      String(me.email || '').toLowerCase();
  }

  function sigBlankRecipient() {
    return { name: '', email: '', role: 'signer' };
  }

  function sigPersonRow(p, index) {
    var avatar = p.avatar
      ? '<img class="tma-portal-sig-person__avatar" src="' + ui().esc(p.avatar) + '" alt="">'
      : '<span class="tma-portal-sig-person__avatar tma-portal-sig-person__avatar--initials" aria-hidden="true">' +
        ui().esc(p.initials) + '</span>';

    return '<button type="button" class="tma-portal-sig-person" data-sig-person="' + index + '">' +
      avatar +
      '<span class="tma-portal-sig-person__text">' +
      '<span class="tma-portal-sig-person__name">' + ui().esc(p.name || p.email) +
      (p.isYou ? ' <span class="tma-portal-muted">(you)</span>' : '') + '</span>' +
      '<span class="tma-portal-sig-person__meta">' + ui().esc(p.email) +
      (p.accountType ? ' · ' + ui().esc(p.accountType) : '') + '</span>' +
      '</span></button>';
  }

  /* Pick a recipient from the people already in the portal, rather than
     retyping a colleague's details and risking a typo in the address a
     contract gets sent to. */
  function sigPickPersonModal(index) {
    var timer = null;
    var people = [];

    ui().openModal({
      title: 'Choose a recipient',
      body:
        '<div class="tma-portal-sig-picker">' +
        ui().searchInput('Search people', 'data-sig-person-search') +
        '<div class="tma-portal-sig-picker__list" data-sig-person-list>' +
        ui().loading({ count: 3 }) +
        '</div></div>',
      onMount: function (host) {
        var list = host.querySelector('[data-sig-person-list]');

        function load(search) {
          var params = new URLSearchParams();
          if (search) params.set('search', search);

          net().fetchJSON(sigUrl('/people?' + params.toString()))
            .then(function (res) {
              people = res.people || [];
              if (!people.length) {
                list.innerHTML = ui().emptyState({
                  illustration: 'Illustration06',
                  title: search ? 'Nobody matches' : 'No people to choose from',
                  subtitle: search
                    ? 'Try a different name or email.'
                    : 'You can still type a recipient\'s details by hand.',
                });
                return;
              }
              list.innerHTML = people.map(sigPersonRow).join('');

              list.querySelectorAll('[data-sig-person]').forEach(function (row) {
                row.addEventListener('click', function () {
                  var person = people[parseInt(row.getAttribute('data-sig-person'), 10)];
                  if (!person) return;

                  // Read the DOM first: picking for recipient 2 must not
                  // discard what's already typed into recipient 1.
                  sigReadRecipientInputs(sig.el);
                  sig.recipients[index] = {
                    name: person.name || '',
                    email: person.email || '',
                    role: sig.recipients[index] ? sig.recipients[index].role : 'signer',
                  };
                  ui().closeModal();
                  renderSignatures();
                });
              });
            })
            .catch(function (err) {
              list.innerHTML = ui().banner('warning', ui().esc(
                (err && err.message) || 'Could not load people.'
              ));
            });
        }

        ui().wireToolbarSearch(host, '[data-sig-person-search]', function (val) {
          clearTimeout(timer);
          timer = setTimeout(function () { load(val.trim()); }, 250);
        });

        load('');
      },
    });
  }

  function sigClearFieldErrors(root) {
    root.querySelectorAll('.tma-portal-field--error').forEach(function (el) {
      el.classList.remove('tma-portal-field--error');
    });
    root.querySelectorAll('[data-sig-field-msg]').forEach(function (el) { el.remove(); });
  }

  /* Mark the offending input and say why, right underneath it. */
  function sigShowFieldError(root, bad) {
    sigClearFieldErrors(root);

    var input = root.querySelector('[data-sig-r-' + bad.field + '="' + bad.index + '"]');
    if (!input) return;

    var field = input.closest('.tma-portal-field') || input.parentNode;
    field.classList.add('tma-portal-field--error');
    field.insertAdjacentHTML('beforeend',
      '<span class="tma-portal-field__error" data-sig-field-msg role="alert">' +
      ui().esc(bad.message) + '</span>');

    input.focus();
    // Clear as soon as they start fixing it - a stale error is worse than none.
    input.addEventListener('input', function () { sigClearFieldErrors(root); }, { once: true });
  }

  /* Mirrors the server's rules so the user finds out here rather than in a
     422. The server still enforces all of it - this is courtesy, not trust. */
  function sigFirstInvalidRecipient() {
    var seen = {};
    for (var i = 0; i < sig.recipients.length; i++) {
      var r = sig.recipients[i];
      var name = String(r.name || '').trim();
      var email = String(r.email || '').trim();

      if (!name) {
        return { index: i, field: 'name', message: 'Add recipient name and email' };
      }
      if (!email) {
        return { index: i, field: 'email', message: 'Add recipient name and email' };
      }
      if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
        return { index: i, field: 'email', message: 'That email address doesn\'t look right' };
      }
      var key = email.toLowerCase();
      if (seen[key]) {
        return { index: i, field: 'email', message: 'Each recipient needs a different email address' };
      }
      seen[key] = true;
    }
    return null;
  }

  function sigRecipientSummary(r) {
    var list = r.recipients || [];
    if (!list.length) return '';
    if (list.length === 1) return list[0].email;
    return list[0].email + ' +' + (list.length - 1) + ' more';
  }

  function sigShortFilename(name, max) {
    var n = String(name || '');
    max = max || 28;
    if (n.length <= max) return n;
    return n.slice(0, max - 3) + '...';
  }

  function sigWizardStepper(activeKey) {
    return '<div class="tma-portal-sig-wizard__steps" role="list">' +
      SIG_WIZARD_STEPS.map(function (step, i) {
        var on = step.key === activeKey;
        var done = SIG_WIZARD_STEPS.findIndex(function (s) { return s.key === activeKey; }) > i;
        return (i ? '<span class="tma-portal-sig-wizard__step-line' + (done ? ' is-done' : '') + '" aria-hidden="true"></span>' : '') +
          '<div class="tma-portal-sig-wizard__step' + (on ? ' is-active' : done ? ' is-done' : '') + '" role="listitem">' +
          '<span class="tma-portal-sig-wizard__step-icon">' +
          (done
            ? '<img src="images/icons/phosphor/CheckCircle.svg" alt="">'
            : '<img src="images/icons/phosphor/' + step.icon + '.svg" alt="">') +
          '</span>' +
          '<span class="tma-portal-sig-wizard__step-label">' + ui().esc(step.label) + '</span>' +
          '</div>';
      }).join('') +
      '</div>';
  }

  /* ── document rendering ──────────────────────────── */

  /* pdf.js ships as ESM and weighs ~1.7 MB with its worker, so it is pulled in
     on first use rather than at page load - nobody who doesn't open the editor
     pays for it. */
  var pdfjsPromise = null;

  function loadPdfjs() {
    if (pdfjsPromise) return pdfjsPromise;
    var root = window.__TMA_SITE_ROOT || '';
    pdfjsPromise = import(root + '/js/vendor/pdf-loader.mjs?v=5').then(function (lib) {
      // The worker must be same-origin; pdf.js can't infer the path when it's
      // imported from a classic script.
      lib.GlobalWorkerOptions.workerSrc = root + '/js/vendor/pdf-worker.mjs?v=2';
      return lib;
    }).catch(function (err) {
      pdfjsPromise = null; // let a later attempt retry
      throw err;
    });
    return pdfjsPromise;
  }

  function sigIsImage(record) {
    return /\.(png|jpe?g)$/i.test(String(record.title || '') ) ||
      (record.document && /\.(png|jpe?g)$/i.test(String(record.document.name || '')));
  }

  function sigDocumentUrl(record) {
    return sigUrl('/' + encodeURIComponent(record.id) + '/document');
  }

  /* Loads the document once per wizard session and caches its page count and
     per-page aspect ratios - the field layer needs those to size the canvas
     before a page has finished painting. */
  function sigLoadDocument(record) {
    if (sig.doc && sig.doc.id === record.id) return Promise.resolve(sig.doc);

    if (sigIsImage(record)) {
      return new Promise(function (resolve, reject) {
        var img = new Image();
        img.onload = function () {
          sig.doc = {
            id: record.id,
            kind: 'image',
            pageCount: 1,
            ratios: [img.naturalHeight / img.naturalWidth],
            image: img,
          };
          resolve(sig.doc);
        };
        img.onerror = function () { reject(new Error('Could not load the document.')); };
        img.src = sigDocumentUrl(record);
      });
    }

    return loadPdfjs()
      .then(function (pdfjs) {
        return pdfjs.getDocument({ url: sigDocumentUrl(record), withCredentials: true }).promise;
      })
      .then(function (pdf) {
        var ratios = [];
        var jobs = [];
        for (var p = 1; p <= pdf.numPages; p++) {
          jobs.push(pdf.getPage(p).then(function (page) {
            var vp = page.getViewport({ scale: 1 });
            ratios[page.pageNumber - 1] = vp.height / vp.width;
          }));
        }
        return Promise.all(jobs).then(function () {
          sig.doc = { id: record.id, kind: 'pdf', pageCount: pdf.numPages, ratios: ratios, pdf: pdf };
          return sig.doc;
        });
      });
  }

  /* The width one page occupies at the current zoom.
     Fit-to-width (`zoom === null`) keeps the old behaviour exactly: the sheet
     is whatever the CSS gives it. A numeric zoom multiplies that same fitted
     width, so 100% means "as it looked before" rather than some absolute
     pixel size that would differ between a laptop and a wide monitor. */
  function sigFitWidth(root) {
    var pane = (root || sig.el || document).querySelector('[data-sig-canvas-scroll]');
    if (!pane) return 720;
    // Mirrors .tma-portal-sig-wizard__canvas-scroll's padding and the sheet's
    // 720px cap, so unzoomed stays pixel-identical to before.
    var usable = pane.clientWidth - 48;
    return Math.max(240, Math.min(720, usable));
  }

  /* Apply the zoom to the sheet. Only the sheet's width changes: the canvas is
     width:100% of it and the field layer is inset from it, so both follow, and
     every coordinate stays the page-relative fraction it always was. */
  function sigApplyZoom(root) {
    root = root || sig.el;
    if (!root) return;

    var label = root.querySelector('[data-sig-zoom-label]');
    var out = root.querySelector('[data-sig-zoom-out]');
    var into = root.querySelector('[data-sig-zoom-in]');
    var fit = root.querySelector('[data-sig-zoom-fit]');

    // Every page shares one width, so the stack stays a single column.
    var width = sig.zoom === null ? '' : Math.round(sigFitWidth(root) * sig.zoom) + 'px';
    root.querySelectorAll('[data-sig-page-host]').forEach(function (sheet) {
      sheet.style.width = width;
    });

    if (label) label.textContent = Math.round((sig.zoom || 1) * 100) + '%';
    if (out) out.disabled = sig.zoom !== null && sig.zoom <= SIG_ZOOM_MIN;
    if (into) into.disabled = sig.zoom !== null && sig.zoom >= SIG_ZOOM_MAX;
    if (fit) fit.classList.toggle('is-active', sig.zoom === null);

    // Canvases are bitmaps: widening one without repainting just blurs the
    // page, so re-rasterise each at the new size.
    if (sig.doc) {
      root.querySelectorAll('[data-sig-canvas]').forEach(function (c) {
        sigPaintPage(c, parseInt(c.getAttribute('data-sig-canvas'), 10) || 0);
      });
    }

    // Field previews are sized in pixels against the painted page, so they
    // have to be recomputed or the text would keep its old size as the page
    // grows and stop showing whether it fits.
    sigRestyleFieldPreviews(root);
  }

  /* Re-apply every preview's pixel size from its point size. */
  function sigRestyleFieldPreviews(root) {
    root = root || sig.el;
    if (!root) return;

    (sig.fields || []).forEach(function (f) {
      var el = root.querySelector('[data-sig-placed="' + f.id + '"] .tma-portal-sig-field__value');
      if (el) sigFitPreview(el, f);
    });
  }

  /* Shrink a preview until it fits its box, the way Stamper::drawText does:
     step down half a point at a time, never below the stamper's floor. Without
     this the editor would show text spilling out of a field that the PDF will
     actually render neatly inside it. */
  function sigFitPreview(el, f) {
    if (!el) return;
    var box = el.parentNode;
    if (!box) return;

    var host = box.closest ? box.closest('[data-sig-page-host]') : null;
    var pt = sigFieldPt(f);
    el.style.fontSize = sigPtToPx(pt, host).toFixed(2) + 'px';

    // Padding on the field means clientWidth overstates the room slightly;
    // 4px matches .tma-portal-sig-field's 2px each side.
    var room = box.clientWidth - 4;
    if (room <= 0) return;

    var guard = 0;
    while (pt > SIG_MIN_PT && el.scrollWidth > room && guard < 80) {
      pt -= 0.5;
      el.style.fontSize = sigPtToPx(pt, host).toFixed(2) + 'px';
      guard++;
    }
  }

  /* Move to the next stop in `dir`, keeping the point under the pointer put
     where possible so zooming feels anchored rather than jumpy. */
  function sigZoomBy(root, dir, anchor) {
    var current = sig.zoom === null ? 1 : sig.zoom;
    var next = current;

    for (var i = 0; i < SIG_ZOOM_STEPS.length; i++) {
      var step = SIG_ZOOM_STEPS[i];
      if (dir > 0 && step > current + 0.001) { next = step; break; }
      if (dir < 0 && step < current - 0.001) { next = step; }
    }
    if (dir < 0 && next === current) next = SIG_ZOOM_MIN;

    sigZoomTo(root, next, anchor);
  }

  function sigZoomTo(root, value, anchor) {
    root = root || sig.el;
    var pane = root && root.querySelector('[data-sig-canvas-scroll]');
    var before = null;

    if (pane && anchor) {
      var rect = pane.getBoundingClientRect();
      before = {
        // Where the anchor sits in the scrolled content, and where it sits in
        // the visible pane. Both are needed to put it back afterwards.
        x: (pane.scrollLeft + anchor.x - rect.left) / Math.max(1, pane.scrollWidth),
        y: (pane.scrollTop + anchor.y - rect.top) / Math.max(1, pane.scrollHeight),
        offsetX: anchor.x - rect.left,
        offsetY: anchor.y - rect.top,
      };
    }

    sig.zoom = value === null ? null : sigClamp(value, SIG_ZOOM_MIN, SIG_ZOOM_MAX);
    sigApplyZoom(root);

    if (pane && before) {
      pane.scrollLeft = before.x * pane.scrollWidth - before.offsetX;
      pane.scrollTop = before.y * pane.scrollHeight - before.offsetY;
    }
  }

  /* Paints one page into a canvas sized to the element's own width, so the
     document scales with the viewport while placement stays page-relative. */
  function sigPaintPage(canvas, pageIndex) {
    var doc = sig.doc;
    if (!doc || !canvas) return Promise.resolve();

    var cssWidth = canvas.clientWidth || canvas.parentNode.clientWidth || 800;
    var dpr = window.devicePixelRatio || 1;
    var ratio = doc.ratios[pageIndex] || 1.294;

    canvas.width = Math.floor(cssWidth * dpr);
    canvas.height = Math.floor(cssWidth * ratio * dpr);
    canvas.style.height = Math.floor(cssWidth * ratio) + 'px';

    if (doc.kind === 'image') {
      var ctx = canvas.getContext('2d');
      ctx.drawImage(doc.image, 0, 0, canvas.width, canvas.height);
      return Promise.resolve();
    }

    // Cancel any in-flight paint up front, then queue behind it. getPage() is
    // async, so cancelling only *inside* that callback lets two calls (a zoom
    // and the ResizeObserver it triggers) both get past the check before
    // either registers its task - and pdf.js throws on the shared canvas.
    if (canvas._sigRenderTask) {
      try { canvas._sigRenderTask.cancel(); } catch (e) { /* already finished */ }
      canvas._sigRenderTask = null;
    }

    var prior = canvas._sigPaintChain || Promise.resolve();
    var chain = prior
      .catch(function () { /* a cancelled predecessor must not stop us */ })
      .then(function () {
        // A newer paint queued up behind us while we waited: let it win.
        if (canvas._sigPaintChain !== chain) return;

        return doc.pdf.getPage(pageIndex + 1).then(function (page) {
          if (canvas._sigPaintChain !== chain) return;

          var unscaled = page.getViewport({ scale: 1 });
          var viewport = page.getViewport({ scale: (canvas.width) / unscaled.width });
          var task = page.render({ canvas: canvas, viewport: viewport });
          canvas._sigRenderTask = task;
          return task.promise.then(
            function () { canvas._sigRenderTask = null; },
            function (err) {
              canvas._sigRenderTask = null;
              // A cancelled paint is expected when the user pages or zooms quickly.
              if (!err || err.name !== 'RenderingCancelledException') throw err;
            }
          );
        });
      });

    canvas._sigPaintChain = chain;
    return chain;
  }

  /* ── field placement ─────────────────────────────── */

  var sigFieldSeq = 0;

  function sigNewFieldId() {
    sigFieldSeq++;
    return 'new-' + sigFieldSeq;
  }

  function sigDefaultRecipient() {
    // Fields default to the first person who actually signs; a CC never does.
    var signers = (sig.savedRecipients || []).filter(function (r) { return r.role !== 'cc'; });
    return (signers[0] || sig.savedRecipients[0] || {}).id || null;
  }

  function sigClamp(v, min, max) {
    return Math.min(max, Math.max(min, v));
  }

  /* Repaint only what a field change actually affects.
     A full renderSignatures() would rebuild the canvas element and force
     pdf.js to re-rasterise the page and every thumbnail - on every drag. */
  function sigRefreshFields() {
    var root = sig.el;
    if (!root) return;

    var layers = root.querySelectorAll('[data-sig-field-layer]');
    if (!layers.length) {
      renderSignatures();
      return;
    }

    // Every page is on screen, so every page's fields are redrawn. A field can
    // also be dragged onto a different page, and only rebuilding the one it
    // started on would leave a copy behind.
    layers.forEach(function (layer) {
      var i = parseInt(layer.getAttribute('data-sig-field-layer'), 10) || 0;
      layer.innerHTML = sigFieldsOnPage(i).map(sigPlacedField).join('');
      sigWireFieldLayer(layer);
    });
    // Fitting needs measured elements, so it runs after they're in the DOM.
    sigRestyleFieldPreviews(root);

    // The selected field's settings sit at the top of the panel's scroller,
    // so that block is replaced wholesale rather than appended to the panel.
    var tools = root.querySelector('.tma-portal-sig-wizard__fields-tools');
    if (tools) {
      tools.innerHTML = sigAssignPanel();
      sigWireAssignPanel(root);
    }

    sigRefreshThumbBadges(root);
  }

  /* Keep the per-page field counts honest without repainting the thumbnails. */
  function sigRefreshThumbBadges(root) {
    root.querySelectorAll('[data-sig-page]').forEach(function (btn) {
      var i = parseInt(btn.getAttribute('data-sig-page'), 10);
      var count = sigFieldsOnPage(i).length;
      var badge = btn.querySelector('.tma-portal-sig-wizard__page-badge');
      if (count && !badge) {
        btn.insertAdjacentHTML('afterbegin',
          '<span class="tma-portal-sig-wizard__page-badge">' + count + '</span>');
      } else if (count && badge) {
        badge.textContent = count;
      } else if (!count && badge) {
        badge.remove();
      }
      btn.setAttribute('aria-label', 'Page ' + (i + 1) + (count ? ', ' + count + ' field(s)' : ''));
    });
  }

  /* Where a click-placed field should land.
     Dropping every one at the page centre stacks them exactly on top of each
     other, and the topmost then swallows the clicks meant for the ones below,
     so they cascade instead. Drag-placed fields ignore this - the pointer
     already said where. */
  function sigFreeSpot(type) {
    var size = SIG_FIELD_SIZE[type] || SIG_FIELD_SIZE.text;
    var taken = sigFieldsOnPage(sig.wizardPage || 0);
    var x = 0.5;
    var y = 0.5;

    for (var attempt = 0; attempt < taken.length + 1; attempt++) {
      var clash = taken.some(function (f) {
        return Math.abs((f.x + f.width / 2) - x) < 0.02 && Math.abs((f.y + f.height / 2) - y) < 0.02;
      });
      if (!clash) break;
      x += 0.035;
      y += 0.045;
      // Wrap back near the top rather than march off the page.
      if (y + size.height / 2 > 0.95) { y = 0.2; x += 0.08; }
      if (x + size.width / 2 > 0.95) { x = 0.2; }
    }

    return { x: x, y: y };
  }

  /* Place a field at a page-relative point, centred on the cursor and kept
     wholly inside the page - the server rejects anything that overhangs. */
  /* The value an autofilled field will carry, worked out on the client so a
     just-placed field previews immediately. Mirrors FieldValue::autofill();
     the server still decides what actually gets stamped. */
  function sigLocalPreview(field) {
    if (!field.autofilled) return null;

    var r = (sig.savedRecipients || []).filter(function (x) {
      return x.id === field.recipient;
    })[0];
    if (!r) return null;

    if (field.type === 'name') return r.name || r.email || null;
    if (field.type === 'email') return r.email || null;
    if (field.type === 'date') {
      // The server sends today's date already rendered in every offered
      // format, so the preview reads the answer rather than reimplementing
      // PHP's date formatting in JavaScript and drifting from it.
      var opts = sig.dateFormats || [];
      if (!opts.length) return null;
      var chosen = opts.filter(function (o) { return o.key === field.dateFormat; })[0];
      return (chosen || opts[0]).label;
    }
    return null;
  }

  function sigPlaceField(type, xFrac, yFrac, pageIndex) {
    var recipient = sigDefaultRecipient();
    if (!recipient) {
      ui().toastError('Add a recipient before placing fields.');
      return;
    }
    var size = SIG_FIELD_SIZE[type] || SIG_FIELD_SIZE.text;
    var typeMeta = (sig.fieldTypes || []).filter(function (t) { return t.type === type; })[0];

    var field = {
      id: sigNewFieldId(),
      type: type,
      label: typeMeta ? typeMeta.label : type,
      autofilled: !!(typeMeta && typeMeta.autofilled),
      recipient: recipient,
      page: (pageIndex === undefined ? (sig.wizardPage || 0) : pageIndex) + 1,
      width: size.width,
      height: size.height,
      x: sigClamp(xFrac - size.width / 2, 0, 1 - size.width),
      y: sigClamp(yFrac - size.height / 2, 0, 1 - size.height),
      required: true,
    };
    // The server sends `preview` with saved fields; a brand-new one hasn't
    // been saved yet, so work it out here or the author would have to save
    // before they could see what the field will say.
    field.preview = sigLocalPreview(field);
    sig.fields.push(field);
    sig.selectedFieldId = field.id;
    sig.fieldsDirty = true;
    sigRefreshFields();
  }

  /* Pointer-driven move/resize. Works from a single handler for both so the
     clamping and the commit path can't drift apart. */
  function sigWireFieldDrag(layer) {
    if (!layer) return;

    layer.addEventListener('pointerdown', function (e) {
      var resizeHandle = e.target.closest('[data-sig-field-resize]');
      var el = e.target.closest('[data-sig-placed]');
      if (!el || e.target.closest('[data-sig-field-remove]')) return;

      var id = el.getAttribute('data-sig-placed');
      var field = sig.fields.filter(function (f) { return f.id === id; })[0];
      if (!field) return;

      sig.selectedFieldId = id;
      var mode = resizeHandle ? 'resize' : 'move';
      var rect = layer.getBoundingClientRect();
      var startX = e.clientX;
      var startY = e.clientY;
      var origin = { x: field.x, y: field.y, width: field.width, height: field.height };
      var moved = false;

      e.preventDefault();
      el.setPointerCapture(e.pointerId);

      function onMove(ev) {
        var dx = (ev.clientX - startX) / rect.width;
        var dy = (ev.clientY - startY) / rect.height;
        if (Math.abs(ev.clientX - startX) > 2 || Math.abs(ev.clientY - startY) > 2) moved = true;

        if (mode === 'move') {
          field.x = sigClamp(origin.x + dx, 0, 1 - field.width);
          field.y = sigClamp(origin.y + dy, 0, 1 - field.height);
        } else {
          // Never let a resize push the field past the page edge.
          field.width = sigClamp(origin.width + dx, 0.005, 1 - field.x);
          field.height = sigClamp(origin.height + dy, 0.005, 1 - field.y);
        }
        el.style.left = (field.x * 100) + '%';
        el.style.top = (field.y * 100) + '%';
        el.style.width = (field.width * 100) + '%';
        el.style.height = (field.height * 100) + '%';

        // A field sized to its box changes type size as it is resized; show
        // that while dragging rather than only on release.
        if (mode === 'resize') {
          sigFitPreview(el.querySelector('.tma-portal-sig-field__value'), field);
        }
      }

      function onUp(ev) {
        el.releasePointerCapture(ev.pointerId);
        layer.removeEventListener('pointermove', onMove);
        layer.removeEventListener('pointerup', onUp);
        layer.removeEventListener('pointercancel', onUp);
        if (moved) sig.fieldsDirty = true;
        // Refresh the selection outline / assign panel. A plain click (no
        // movement) still selects. Fields only, so the page isn't repainted.
        sigRefreshFields();
      }

      layer.addEventListener('pointermove', onMove);
      layer.addEventListener('pointerup', onUp);
      layer.addEventListener('pointercancel', onUp);
    });
  }

  function sigSaveFields(record) {
    if (!record || record.status !== 'draft') return Promise.resolve();
    if (!sig.fieldsDirty) return Promise.resolve();

    return net().fetchJSON(sigUrl('/' + encodeURIComponent(record.id) + '/fields'), {
      method: 'PUT',
      json: {
        fields: sig.fields.map(function (f) {
          return {
            type: f.type,
            recipient: f.recipient,
            page: f.page,
            x: f.x, y: f.y, width: f.width, height: f.height,
            required: f.required,
            // null = fit to the box / left, the server's own defaults.
            fontSize: f.fontSize || null,
            align: f.align || null,
            dateFormat: f.dateFormat || null,
          };
        }),
      },
    }).then(function (res) {
      sig.fields = res.fields;
      sig.fieldsDirty = false;
      return res.fields;
    }).catch(function (err) {
      ui().toastError((err && err.message) || 'Could not save the fields.');
      throw err;
    });
  }

  /* Load the document and the saved fields for the editor step. */
  function sigOpenEditor(record) {
    sig.docError = null;

    var wantFields = net().fetchJSON(sigUrl('/' + encodeURIComponent(record.id) + '/fields'))
      .then(function (res) {
        sig.fields = res.fields || [];
        sig.fieldTypes = res.types || [];
        sig.dateFormats = res.dateFormats || [];
        sig.fieldsDirty = false;
        // Reopening a draft with fields already on it used to show only the
        // palette, so the per-field settings looked as though they didn't
        // exist. Start on the first field instead.
        //
        // Saving replaces every field with a fresh server row, so a selection
        // held from before the save points at an id that no longer exists -
        // check that it still resolves rather than that it is merely set.
        var stillThere = sig.fields.some(function (f) { return f.id === sig.selectedFieldId; });
        if (!stillThere) {
          sig.selectedFieldId = sig.fields.length ? sig.fields[0].id : null;
        }
      });

    return Promise.all([sigLoadDocument(record), wantFields])
      .then(function () {
        // A page the document doesn't have (a shorter file was swapped in).
        if (sig.wizardPage >= sig.doc.pageCount) sig.wizardPage = 0;
        renderSignatures();
      })
      .catch(function (err) {
        sig.docError = (err && err.message) || 'Could not load the document.';
        renderSignatures();
      });
  }

  /* Everything interactive on the place-fields step. Called on every wizard
     render, against freshly created DOM. */
  function wireSignatureEditor(root) {
    var retry = root.querySelector('[data-sig-doc-retry]');
    if (retry) {
      retry.addEventListener('click', function () {
        sig.doc = null;
        sig.docError = null;
        renderSignatures();
        sigOpenEditor(signatureRecord(sig.editingId));
      });
    }

    var canvases = root.querySelectorAll('[data-sig-canvas]');
    if (!canvases.length || !sig.doc) return;

    // Paint after layout so clientWidth is real, and repaint on resize since
    // each canvas is sized from its rendered width.
    requestAnimationFrame(function () {
      canvases.forEach(function (c) {
        sigPaintPage(c, parseInt(c.getAttribute('data-sig-canvas'), 10) || 0);
      });
      sigPaintThumbs(root);
      sigRestyleFieldPreviews(root);
    });
    sigWatchResize(canvases[0]);
    sigWatchPageScroll(root);

    // Click a palette card to drop a field in the middle of the page in view.
    root.querySelectorAll('[data-sig-field]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var at = sigFreeSpot(btn.getAttribute('data-sig-field'));
        sigPlaceField(btn.getAttribute('data-sig-field'), at.x, at.y);
      });
      btn.addEventListener('dragstart', function (e) {
        e.dataTransfer.setData('text/plain', btn.getAttribute('data-sig-field'));
        e.dataTransfer.effectAllowed = 'copy';
      });
    });

    // ...or drag it exactly where you want it. Every page is a drop target of
    // its own, so a field lands on the page it was dropped over rather than
    // whichever page happened to be "current".
    root.querySelectorAll('[data-sig-field-layer]').forEach(function (layer) {
      var pageIndex = parseInt(layer.getAttribute('data-sig-field-layer'), 10) || 0;

      layer.addEventListener('dragover', function (e) {
        e.preventDefault();
        e.dataTransfer.dropEffect = 'copy';
      });
      layer.addEventListener('drop', function (e) {
        e.preventDefault();
        var type = e.dataTransfer.getData('text/plain');
        if (!type) return;
        var rect = layer.getBoundingClientRect();
        sigPlaceField(
          type,
          (e.clientX - rect.left) / rect.width,
          (e.clientY - rect.top) / rect.height,
          pageIndex
        );
      });

      sigWireFieldDrag(layer);
      sigWireFieldLayer(layer);
    });

    sigWireZoom(root);
    sigWireAssignPanel(root);
  }

  /* Which page is being read, from the scroll position - the same idea as the
     File Library viewer's tracker. Keeps the thumbnail rail's highlight and
     `sig.wizardPage` (which decides where a click-placed field lands) honest
     while the reader scrolls, without re-rendering anything. */
  function sigWatchPageScroll(root) {
    var pane = root.querySelector('[data-sig-canvas-scroll]');
    if (!pane) return;

    if (pane._sigScrollOff) { pane._sigScrollOff(); pane._sigScrollOff = null; }

    function onScroll() {
      var mid = pane.scrollTop + pane.clientHeight / 2;
      var best = 0;
      var bestDist = Infinity;

      root.querySelectorAll('[data-sig-page-host]').forEach(function (sheet) {
        var i = parseInt(sheet.getAttribute('data-sig-page-host'), 10) || 0;
        var centre = sheet.offsetTop + sheet.offsetHeight / 2;
        var dist = Math.abs(centre - mid);
        if (dist < bestDist) { bestDist = dist; best = i; }
      });

      if (best === sig.wizardPage) return;
      sig.wizardPage = best;

      root.querySelectorAll('[data-sig-page]').forEach(function (btn) {
        var n = parseInt(btn.getAttribute('data-sig-page'), 10);
        btn.classList.toggle('is-active', n === best);
        if (n === best) btn.scrollIntoView({ block: 'nearest' });
      });
    }

    pane.addEventListener('scroll', onScroll, { passive: true });
    pane._sigScrollOff = function () { pane.removeEventListener('scroll', onScroll); };
  }

  /* Zoom: the buttons, ctrl/⌘+scroll, and ⌘/Ctrl +/-/0. */
  function sigWireZoom(root) {
    var out = root.querySelector('[data-sig-zoom-out]');
    var into = root.querySelector('[data-sig-zoom-in]');
    var fit = root.querySelector('[data-sig-zoom-fit]');
    var pane = root.querySelector('[data-sig-canvas-scroll]');

    if (out) out.addEventListener('click', function () { sigZoomBy(root, -1, null); });
    if (into) into.addEventListener('click', function () { sigZoomBy(root, 1, null); });
    if (fit) fit.addEventListener('click', function () { sigZoomTo(root, null, null); });

    if (pane) {
      pane.addEventListener('wheel', function (e) {
        // Only with the modifier held: a bare wheel must still scroll the page.
        if (!e.ctrlKey && !e.metaKey) return;
        e.preventDefault();
        sigZoomBy(root, e.deltaY < 0 ? 1 : -1, { x: e.clientX, y: e.clientY });
      }, { passive: false });
    }

    // Keyboard. Bound to the document because the pane isn't focusable, and
    // removed when the wizard closes so it can't outlive the editor.
    if (sig.zoomKeyHandler) document.removeEventListener('keydown', sig.zoomKeyHandler);
    sig.zoomKeyHandler = function (e) {
      if (!e.ctrlKey && !e.metaKey) return;
      // Gone from the DOM: the wizard closed without us hearing about it.
      if (!sig.el || !document.contains(sig.el)) {
        document.removeEventListener('keydown', sig.zoomKeyHandler);
        sig.zoomKeyHandler = null;
        return;
      }
      if (!sig.el.querySelector('[data-sig-canvas-scroll]')) return;

      if (e.key === '+' || e.key === '=') { e.preventDefault(); sigZoomBy(sig.el, 1, null); }
      else if (e.key === '-' || e.key === '_') { e.preventDefault(); sigZoomBy(sig.el, -1, null); }
      else if (e.key === '0') { e.preventDefault(); sigZoomTo(sig.el, null, null); }
    };
    document.addEventListener('keydown', sig.zoomKeyHandler);

    sigApplyZoom(root);
  }

  function sigRemoveField(id) {
    sig.fields = sig.fields.filter(function (f) { return f.id !== id; });
    if (sig.selectedFieldId === id) sig.selectedFieldId = null;
    sig.fieldsDirty = true;
    sigRefreshFields();
  }

  /* Per-field handlers. Re-applied every time the layer is rebuilt. */
  function sigWireFieldLayer(layer) {
    layer.querySelectorAll('[data-sig-field-remove]').forEach(function (btn) {
      btn.addEventListener('click', function (e) {
        e.stopPropagation();
        sigRemoveField(btn.getAttribute('data-sig-field-remove'));
      });
    });

    layer.querySelectorAll('[data-sig-placed]').forEach(function (el) {
      el.addEventListener('keydown', function (e) {
        if (e.key !== 'Delete' && e.key !== 'Backspace') return;
        e.preventDefault();
        sigRemoveField(el.getAttribute('data-sig-placed'));
      });
    });
  }

  function sigWireAssignPanel(root) {
    var assign = root.querySelector('[data-sig-field-assign]');
    if (assign) {
      assign.addEventListener('change', function () {
        var f = sig.fields.filter(function (x) { return x.id === sig.selectedFieldId; })[0];
        if (!f) return;
        f.recipient = assign.value;
        // The preview is that recipient's own name/email, so it moves with the
        // assignment.
        if (f.autofilled) f.preview = sigLocalPreview(f);
        sig.fieldsDirty = true;
        sigRefreshFields();
      });
    }

    var required = root.querySelector('[data-sig-field-required]');
    if (required) {
      required.addEventListener('change', function () {
        var f = sig.fields.filter(function (x) { return x.id === sig.selectedFieldId; })[0];
        if (!f) return;
        f.required = required.checked;
        sig.fieldsDirty = true;
        // Only the "opt" marker on the field changes; no page repaint.
        sigRefreshFields();
      });
    }

    var dateFormat = root.querySelector('[data-sig-field-date-format]');
    if (dateFormat) {
      dateFormat.addEventListener('change', function () {
        var f = sigSelectedField();
        if (!f) return;
        f.dateFormat = dateFormat.value;
        // The preview is the date itself, so it has to be rewritten.
        f.preview = sigLocalPreview(f);
        sig.fieldsDirty = true;
        sigRefreshFields();
      });
    }

    var size = root.querySelector('[data-sig-field-size]');
    if (size) {
      var sizeLabel = root.querySelector('[data-sig-field-size-label]');
      // 'input' so the preview tracks the drag; the field is only redrawn on
      // release, because rebuilding the panel mid-drag would drop the slider.
      size.addEventListener('input', function () {
        var f = sigSelectedField();
        if (!f) return;
        f.fontSize = parseFloat(size.value);
        sig.fieldsDirty = true;
        if (sizeLabel) sizeLabel.textContent = String(f.fontSize).replace(/\.0$/, '') + 'pt';
        sigRestyleSelectedField();
      });
      size.addEventListener('change', function () { sigRefreshFields(); });
    }

    var sizeAuto = root.querySelector('[data-sig-field-size-auto]');
    if (sizeAuto) {
      sizeAuto.addEventListener('click', function () {
        var f = sigSelectedField();
        if (!f) return;
        f.fontSize = null; // back to fitting the box
        sig.fieldsDirty = true;
        sigRefreshFields();
      });
    }

    root.querySelectorAll('[data-sig-field-align]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var f = sigSelectedField();
        if (!f) return;
        f.align = btn.getAttribute('data-sig-field-align');
        sig.fieldsDirty = true;
        sigRefreshFields();
      });
    });
  }

  function sigSelectedField() {
    return sig.fields.filter(function (x) { return x.id === sig.selectedFieldId; })[0];
  }

  /* Restyle the selected field in place. Used while dragging the size slider:
     sigRefreshFields() rebuilds the panel, which would tear the slider out
     from under the pointer. */
  function sigRestyleSelectedField() {
    var f = sigSelectedField();
    if (!f || !sig.el) return;
    sigFitPreview(
      sig.el.querySelector('[data-sig-placed="' + f.id + '"] .tma-portal-sig-field__value'),
      f
    );
  }

  /* Repaint on width changes; the canvas is bitmap-sized from CSS width, so a
     sidebar toggle or window resize would otherwise leave it blurry.
     Only ever one observer: the canvas element is replaced on re-render, so a
     new observer per render would pile up watching detached canvases. */
  function sigWatchResize(canvas) {
    if (!window.ResizeObserver) return;
    if (sig.resizeObserver) sig.resizeObserver.disconnect();

    var last = 0;
    sig.resizeObserver = new ResizeObserver(function () {
      var w = canvas.clientWidth;
      // A detached canvas reports 0; nothing to repaint.
      if (!w || Math.abs(w - last) < 2) return;
      last = w;
      // One canvas is watched, but they all share a width, so they all need
      // re-rasterising - and the previews re-fitting against the new size.
      if (!sig.el) return;
      sig.el.querySelectorAll('[data-sig-canvas]').forEach(function (c) {
        sigPaintPage(c, parseInt(c.getAttribute('data-sig-canvas'), 10) || 0);
      });
      sigRestyleFieldPreviews(sig.el);
    });
    sig.resizeObserver.observe(canvas);
  }

  function sigPaintThumbs(root) {
    root.querySelectorAll('[data-sig-thumb]').forEach(function (thumb) {
      var i = parseInt(thumb.getAttribute('data-sig-thumb'), 10);
      sigPaintPage(thumb, i);
    });
  }

  /* Persist the draft. Only a draft is editable server-side, so a completed
     request's wizard is read-only and never PATCHes. Multi-recipient entry and
     signing order arrive with the compose flow; the payload is already a list
     so that step won't change this contract. */
  function saveSignatureWizardFields(root, record) {
    if (!root || !record || record.status !== 'draft') return Promise.resolve(record);

    sigReadRecipientInputs(root);

    var docName = root.querySelector('[data-sig-wizard-doc-name]');
    var subject = root.querySelector('[data-sig-wizard-subject]');
    var message = root.querySelector('[data-sig-wizard-message]');

    var payload = {};
    if (docName && docName.value.trim()) {
      // The review step edits the name without its extension; put the original
      // one back so saving can't quietly strip ".pdf" off the title.
      var ext = String(record.title || '').match(/\.[^.]+$/);
      payload.title = docName.value.trim() + (ext ? ext[0] : '');
    }
    if (subject) payload.subject = subject.value.trim() || null;
    if (message) payload.message = message.value.trim() || null;

    // Only send rows the user actually filled in; a blank trailing row is an
    // empty form field, not a recipient.
    var filled = sig.recipients.filter(function (r) {
      return String(r.name || '').trim() && String(r.email || '').trim();
    });
    if (filled.length) {
      payload.recipients = filled.map(function (r, i) {
        return {
          name: String(r.name).trim(),
          email: String(r.email).trim(),
          role: (r.role || 'signer').toLowerCase(),
          order: i + 1,
        };
      });
    }
    if (!Object.keys(payload).length) return Promise.resolve(record);

    return net().fetchJSON(sigUrl('/' + encodeURIComponent(record.id)), {
      method: 'PATCH',
      json: payload,
    }).then(function (res) {
      // Refresh in place so the list behind the wizard stays truthful.
      var i = sig.requests.findIndex(function (r) { return r.id === record.id; });
      if (i !== -1) sig.requests[i] = res.request;
      return res.request;
    }).catch(function (err) {
      ui().toastError((err && err.message) || 'Could not save the request.');
      throw err;
    });
  }

  var SIG_FIELD_ICON = {
    signature: 'PenNib',
    initials: 'PenNib',
    name: 'User',
    email: 'EnvelopeSimple',
    date: 'Calendar',
    text: 'TextAa',
    checkbox: 'CheckSquare',
  };

  /* Default size of a newly dropped field, as a fraction of the page. Roughly
     matches what each type needs to hold at print size. */
  var SIG_FIELD_SIZE = {
    signature: { width: 0.22, height: 0.055 },
    initials: { width: 0.08, height: 0.045 },
    name: { width: 0.22, height: 0.035 },
    email: { width: 0.24, height: 0.035 },
    date: { width: 0.14, height: 0.035 },
    text: { width: 0.2, height: 0.035 },
    checkbox: { width: 0.03, height: 0.02 },
  };

  function sigFieldCard(type, label) {
    var icon = SIG_FIELD_ICON[type] || 'TextAa';
    return '<button type="button" class="tma-portal-sig-wizard__field-card" draggable="true"' +
      ' data-sig-field="' + ui().esc(type) + '" title="Drag onto the document, or click to place">' +
      '<span class="tma-portal-sig-wizard__field-card-icon"><img src="images/icons/phosphor/' + icon + '.svg" alt=""></span>' +
      '<span class="tma-portal-sig-wizard__field-card-label">' + ui().esc(label) + '</span>' +
      '</button>';
  }

  /* Colour-code fields by recipient so it's obvious at a glance who signs what.
     Cycles through the documented palette rather than inventing colours. */
  var SIG_RECIPIENT_COLORS = [
    'var(--color-primary)', 'var(--color-orange)', 'var(--color-green)',
    'var(--color-pink)', 'var(--color-cyan)', 'var(--color-mint)',
  ];

  function sigRecipientColor(recipientId) {
    var list = sig.savedRecipients || [];
    var i = list.findIndex(function (r) { return r.id === recipientId; });
    return SIG_RECIPIENT_COLORS[(i < 0 ? 0 : i) % SIG_RECIPIENT_COLORS.length];
  }

  /* Typography, mirrored from App\Support\Signatures\Stamper so the editor and
     the stamped PDF agree. Points are the stamper's unit; the editor converts
     to pixels against the rendered page height. */
  var SIG_MM_PER_PT = 0.352777778;
  var SIG_TEXT_FIT = 0.62;
  var SIG_MIN_PT = 5;
  var SIG_MAX_PT = 22;
  /* A4 portrait is the page the fitted size is reasoned about in, matching
     Stamper::fitFont working in millimetres. */
  var SIG_PAGE_MM_H = 297;

  function sigClampPt(pt) {
    return Math.max(SIG_MIN_PT, Math.min(SIG_MAX_PT, pt));
  }

  /* The point size a field renders at: the author's choice, or fitted to the
     field's height exactly as Stamper::fitFont does. */
  function sigFieldPt(f) {
    if (f.fontSize) return sigClampPt(f.fontSize);
    var heightMm = (f.height || 0) * SIG_PAGE_MM_H;
    return sigClampPt((heightMm / SIG_MM_PER_PT) * SIG_TEXT_FIT);
  }

  /* Points -> screen pixels, against the page as it is currently painted. So
     the preview tracks zoom and stays honest at any scale. */
  function sigPtToPx(pt, host) {
    // Measured against the page the field sits on: a PDF may mix page sizes,
    // and a point is a point on whichever one it lands.
    host = host || (sig.el && sig.el.querySelector('[data-sig-page-host]'));
    var pageH = host ? host.getBoundingClientRect().height : 0;
    if (!pageH) return pt; // pre-paint: near enough for the first frame
    return pt * SIG_MM_PER_PT * (pageH / SIG_PAGE_MM_H);
  }

  /* What a placed field shows. Once we know the value that will be stamped -
     the recipient's name, their email, the date - draw *that*, at the size and
     alignment it will be stamped at, so an author can see it fits before they
     send. Fields the signer fills in have no answer yet and keep their label. */
  function sigFieldFace(f) {
    var preview = f.preview;

    if (preview) {
      // The stamper shrinks text that would overrun the box rather than let it
      // spill (Stamper::drawText). Showing it spilling here would be a lie
      // about the output, so the same rule is applied on screen: the box is
      // the truth, and the type gets smaller inside it.
      return '<span class="tma-portal-sig-field__value" data-sig-fit style="font-size:' +
        sigPtToPx(sigFieldPt(f)).toFixed(2) + 'px;text-align:' +
        (f.align || 'left') + '">' + ui().esc(preview) + '</span>';
    }

    return '<span class="tma-portal-sig-field__label">' +
      '<img src="images/icons/phosphor/' + (SIG_FIELD_ICON[f.type] || 'TextAa') + '.svg" alt="" width="12" height="12">' +
      '<span>' + ui().esc(f.label) + '</span>' +
      (f.required ? '' : '<span class="tma-portal-sig-field__optional">opt</span>') +
      '</span>';
  }

  function sigPlacedField(f) {
    var selected = f.id === sig.selectedFieldId;
    var color = sigRecipientColor(f.recipient);
    return '<div class="tma-portal-sig-field' + (selected ? ' is-selected' : '') + '"' +
      ' data-sig-placed="' + ui().esc(f.id) + '" tabindex="0" role="button"' +
      ' aria-label="' + ui().esc(f.label + ' field') + '"' +
      ' style="left:' + (f.x * 100) + '%;top:' + (f.y * 100) + '%;' +
      'width:' + (f.width * 100) + '%;height:' + (f.height * 100) + '%;' +
      '--sig-field-color:' + color + '">' +
      sigFieldFace(f) +
      '<button type="button" class="tma-portal-sig-field__remove" data-sig-field-remove="' + ui().esc(f.id) + '"' +
      ' aria-label="Remove ' + ui().esc(f.label) + ' field">' +
      '<img src="images/icons/phosphor/X.svg" alt="" width="10" height="10"></button>' +
      '<span class="tma-portal-sig-field__resize" data-sig-field-resize="' + ui().esc(f.id) + '" aria-hidden="true"></span>' +
      '</div>';
  }

  function sigFieldsOnPage(page) {
    return sig.fields.filter(function (f) { return f.page === page + 1; });
  }

  function sigAssignPanel() {
    var f = sig.fields.filter(function (x) { return x.id === sig.selectedFieldId; })[0];

    // Nothing selected: the settings below belong to one field, so say where
    // they come from. Without this the panel is just the palette and the size,
    // alignment and date-format controls look as though they don't exist.
    if (!f) {
      return sig.fields.length
        ? '<div class="tma-portal-sig-wizard__assign">' +
          '<p class="tma-portal-sig-wizard__assign-note">' +
          'Select a field on the document to set who fills it, its text size and alignment.' +
          '</p></div>'
        : '';
    }
    var recipients = sig.savedRecipients || [];
    return '<div class="tma-portal-sig-wizard__assign">' +
      '<h4 class="tma-portal-sig-wizard__assign-title">' + ui().esc(f.label) + '</h4>' +
      ui().field('Assigned to', ui().select(
        recipients.map(function (r) {
          return { value: r.id, label: (r.name || r.email) + ' (' + r.role + ')' };
        }),
        f.recipient,
        'data-sig-field-assign',
        'Assigned to'
      )) +
      (f.autofilled
        ? '<p class="tma-portal-sig-wizard__assign-note">Filled in automatically from the recipient.</p>'
        : '<label class="tma-portal-checkbox">' +
          '<input type="checkbox" data-sig-field-required' + (f.required ? ' checked' : '') + '>' +
          '<span>Required</span></label>') +
      sigDateFormatControl(f) +
      sigTypographyControls(f) +
      '</div>';
  }

  /* "Date signed" writes a real date, and documents disagree about how a date
     is written. Options are labelled with the date they produce, so the choice
     is made by example rather than by a format code. */
  function sigDateFormatControl(f) {
    if (f.type !== 'date') return '';

    var options = sig.dateFormats || [];
    if (!options.length) return '';

    return ui().field('Date format', ui().select(
      options.map(function (o) { return { value: o.key, label: o.label }; }),
      f.dateFormat || options[0].key,
      'data-sig-field-date-format',
      'Date format'
    ));
  }

  /* Signatures and initials are drawn images, and a checkbox is a glyph sized
     to its box - none of them have type to set. */
  function sigHasText(f) {
    return f.type !== 'signature' && f.type !== 'initials' && f.type !== 'checkbox';
  }

  function sigTypographyControls(f) {
    if (!sigHasText(f)) return '';

    var pt = sigFieldPt(f);
    var align = f.align || 'left';
    var aligns = [
      { value: 'left', icon: 'TextAlignLeft', label: 'Left' },
      { value: 'center', icon: 'TextAlignCenter', label: 'Centre' },
      { value: 'right', icon: 'TextAlignRight', label: 'Right' },
    ];

    return '<div class="tma-portal-sig-wizard__type">' +
      '<div class="tma-portal-field">' +
      '<span class="tma-portal-field__label">' +
      'Text size' +
      (f.fontSize
        ? ' <button type="button" class="tma-portal-link" data-sig-field-size-auto>Fit to box</button>'
        : '<span class="tma-portal-sig-wizard__type-auto" title="Sized to fit the box. Drag to override."> · auto</span>') +
      '</span>' +
      '<div class="tma-portal-sig-wizard__type-size">' +
      '<input type="range" min="' + SIG_MIN_PT + '" max="' + SIG_MAX_PT + '" step="0.5"' +
      ' value="' + pt.toFixed(1) + '" data-sig-field-size aria-label="Text size">' +
      '<span class="tma-portal-sig-wizard__type-pt" data-sig-field-size-label>' +
      pt.toFixed(1).replace(/\.0$/, '') + 'pt</span>' +
      '</div>' +
      '</div>' +
      '<div class="tma-portal-field">' +
      '<span class="tma-portal-field__label">Alignment</span>' +
      '<div class="tma-portal-sig-wizard__type-align">' +
      aligns.map(function (a) {
        return '<button type="button" class="tma-portal-sig-wizard__align-btn' +
          (align === a.value ? ' is-active' : '') + '" data-sig-field-align="' + a.value + '"' +
          ' title="' + a.label + '" aria-label="' + a.label + '"' +
          (align === a.value ? ' aria-pressed="true"' : ' aria-pressed="false"') + '>' +
          '<img src="images/icons/phosphor/' + a.icon + '.svg" alt="" width="16" height="16"></button>';
      }).join('') +
      '</div></div>' +
      '</div>';
  }

  /* Every page, stacked vertically, the way the File Library's viewer reads.
     Each page carries its own canvas and its own field layer, so a field is
     always placed on the page it is drawn over and the reader can scroll
     straight from one page to the next. */
  function sigPageStack() {
    var out = '';
    for (var i = 0; i < sig.doc.pageCount; i++) {
      out += '<div class="tma-portal-sig-wizard__doc-sheet" data-sig-page-host="' + i + '">' +
        '<canvas class="tma-portal-sig-wizard__doc-canvas" data-sig-canvas="' + i + '"></canvas>' +
        '<div class="tma-portal-sig-wizard__field-layer" data-sig-field-layer="' + i + '">' +
        sigFieldsOnPage(i).map(sigPlacedField).join('') +
        '</div>' +
        '<span class="tma-portal-sig-wizard__page-marker">' + (i + 1) + '</span>' +
        '</div>';
    }
    return out;
  }

  function renderSignatureWizardFieldsStep(record) {
    var page = sig.wizardPage || 0;
    var docTitle = sigShortFilename(record.title.replace(/\.[^.]+$/, ''), 24);
    var pageCount = sig.doc ? sig.doc.pageCount : 0;

    var panel = !sig.savedRecipients || !sig.savedRecipients.length
      ? ui().banner('warning', 'Add a recipient before placing fields.')
      : '<p class="tma-portal-sig-wizard__fields-desc">Drag a field onto the document, or click to place it.</p>' +
        '<div class="tma-portal-sig-wizard__field-list">' +
        (sig.fieldTypes || []).map(function (t) {
          return sigFieldCard(t.type, t.label);
        }).join('') +
        '</div>';

    var canvasInner = sig.docError
      ? ui().banner('warning', ui().esc(sig.docError) +
        ' <button type="button" class="tma-portal-link" data-sig-doc-retry>Try again</button>')
      : !sig.doc
        ? '<div class="tma-portal-sig-wizard__doc-loading">' + ui().loading({ count: 1 }) + '</div>'
        : sigPageStack();

    return '<div class="tma-portal-sig-wizard__workspace">' +
      '<aside class="tma-portal-sig-wizard__fields-panel">' +
      '<div class="tma-portal-sig-wizard__fields-head">' +
      '<h3 class="tma-portal-sig-wizard__fields-title">Fields</h3>' +
      '</div>' +
      // One scroller under the heading, holding the selected field's settings
      // and then the palette. The settings come first because they are what
      // you have just asked for by selecting a field; below seven field cards
      // they sat off the bottom where nobody found them. This scrolls on its
      // own - the document has its own scroller and the two never move
      // together.
      '<div class="tma-portal-sig-wizard__fields-body">' +
      '<div class="tma-portal-sig-wizard__fields-tools">' + sigAssignPanel() + '</div>' +
      panel +
      '</div>' +
      '</aside>' +
      '<div class="tma-portal-sig-wizard__canvas">' +
      (sig.doc ? sigZoomBar() : '') +
      '<div class="tma-portal-sig-wizard__canvas-scroll" data-sig-canvas-scroll>' + canvasInner + '</div>' +
      '</div>' +
      '<aside class="tma-portal-sig-wizard__pages-panel">' +
      '<p class="tma-portal-sig-wizard__pages-title" title="' + ui().esc(record.title) + '">' + ui().esc(docTitle) + '</p>' +
      '<div class="tma-portal-sig-wizard__page-list">' +
      sigPageThumbs(pageCount, page) +
      '</div></aside></div>';
  }

  /* Zoom controls for the placement canvas. Fine print on a scanned contract
     is unreadable at fit-width, and a field has to be placed exactly, so the
     editor needs to magnify without ever changing the stored coordinates. */
  function sigZoomBar() {
    return '<div class="tma-portal-sig-wizard__zoombar">' +
      '<button type="button" class="tma-portal-icon-btn" data-sig-zoom-out' +
      ' title="Zoom out (Ctrl -)" aria-label="Zoom out">' +
      '<img src="images/icons/phosphor/MagnifyingGlassMinus.svg" alt=""></button>' +
      '<span class="tma-portal-sig-wizard__zoom-level" data-sig-zoom-label aria-live="polite">100%</span>' +
      '<button type="button" class="tma-portal-icon-btn" data-sig-zoom-in' +
      ' title="Zoom in (Ctrl +)" aria-label="Zoom in">' +
      '<img src="images/icons/phosphor/MagnifyingGlassPlus.svg" alt=""></button>' +
      '<button type="button" class="tma-portal-sig-wizard__zoom-fit" data-sig-zoom-fit' +
      ' title="Fit to width (Ctrl 0)">Fit</button>' +
      '</div>';
  }

  /* One thumbnail per real page, each painted from the document itself. */
  function sigPageThumbs(pageCount, active) {
    var out = '';
    for (var i = 0; i < pageCount; i++) {
      var count = sigFieldsOnPage(i).length;
      out += '<button type="button" class="tma-portal-sig-wizard__page-thumb' +
        (i === active ? ' is-active' : '') + '" data-sig-page="' + i + '"' +
        ' aria-label="Page ' + (i + 1) + (count ? ', ' + count + ' field(s)' : '') + '">' +
        '<canvas class="tma-portal-sig-wizard__page-mini" data-sig-thumb="' + i + '"></canvas>' +
        (count ? '<span class="tma-portal-sig-wizard__page-badge">' + count + '</span>' : '') +
        '<span class="tma-portal-sig-wizard__page-num">' + (i + 1) + '</span>' +
        '</button>';
    }
    return out;
  }

  /* The name the signed copy will carry, shown without the extension - the
     stamped output decides its own. */
  function sigReviewDocumentName(record) {
    return String(record.title || '').replace(/\.[^.]+$/, '');
  }

  function renderSignatureWizardReviewStep(record) {
    var readOnly = record.status === 'completed';
    var docName = sigReviewDocumentName(record);
    // The real destination folder; "Personal Folders" is the library's own
    // name for the root, not a placeholder.
    var storageFolder = record.folder ? record.folder.name : 'Personal Folders';
    return '<section class="tma-portal-sig-wizard__review-step">' +
      '<div class="tma-portal-sig-wizard__review-form">' +
      ui().field('Document name*', ui().input({
        value: docName,
        attrs: 'data-sig-wizard-doc-name' + (readOnly ? ' readonly' : ''),
      })) +
      '<div class="tma-portal-field tma-portal-sig-wizard__storage-field">' +
      '<span class="tma-portal-field__label">Where would you like to store the Signed Document?</span>' +
      '<div class="tma-portal-sig-wizard__storage-row">' +
      '<span class="tma-portal-sig-wizard__storage-pick">' +
      '<img src="images/icons/phosphor/FolderFilled.svg" alt="" width="20" height="20">' +
      '<span data-sig-wizard-storage-label>' + ui().esc(storageFolder) + '</span>' +
      '</span>' +
      (readOnly ? '' : '<button type="button" class="tma-portal-link" data-sig-wizard-storage-edit>Edit</button>') +
      '</div></div>' +
      sigSignedDocumentField(record) +
      '</div></section>';
  }

  /* Open the signed copy in the File Library's viewer, without leaving the
     wizard. The signature payload only carries the file's id and name, and
     the viewer needs a real library row (category, previewUrl, permissions),
     so read it back from the files API - which also re-checks access. */
  function sigOpenSignedInViewer(fileId, btn) {
    if (!fileId) return;

    var acts = window.TMAFileActions;
    if (!acts || !acts.open) {
      ui().toastError('The file viewer isn\'t available on this page.');
      return;
    }

    if (btn) btn.disabled = true;

    net().fetchJSON((window.__TMA_SITE_ROOT || '') +
      '/portal/files/files/' + encodeURIComponent(fileId))
      .then(function (file) {
        // The endpoint returns the presented row itself, sometimes wrapped.
        var row = file && file.id ? file : (file && file.file);
        if (!row || !row.id) throw new Error('That document could not be opened.');
        acts.open(row, null, [row]);
      })
      .catch(function (err) {
        ui().toastError((err && err.message) || 'That document could not be opened.');
      })
      .then(function () {
        if (btn) btn.disabled = false;
      });
  }

  /* Once it's signed there is a second document - the stamped copy - and this
     is the only screen that shows it. Opening it in the File Library's own
     viewer keeps one reader for every file in the portal. */
  function sigSignedDocumentField(record) {
    if (!record.signedDocument) return '';

    return '<div class="tma-portal-field tma-portal-sig-wizard__storage-field">' +
      '<span class="tma-portal-field__label">Signed document</span>' +
      '<div class="tma-portal-sig-wizard__storage-row">' +
      '<span class="tma-portal-sig-wizard__storage-pick">' +
      '<img src="images/icons/phosphor/FilePdf.svg" alt="" width="20" height="20">' +
      '<span>' + ui().esc(record.signedDocument.name) + '</span>' +
      '</span>' +
      '<button type="button" class="tma-portal-link" data-sig-view-signed="' +
      ui().esc(record.signedDocument.id) + '">View</button>' +
      '</div></div>';
  }

  function renderSignatureWizardStep(record) {
    var readOnly = record.status === 'completed';
    if (sig.wizardStep === 'fields') {
      return renderSignatureWizardFieldsStep(record);
    }
    if (sig.wizardStep === 'review') {
      return renderSignatureWizardReviewStep(record);
    }

    var onlySigner = sigIsOnlySigner();
    return '<section class="tma-portal-sig-wizard__section">' +
      '<h3 class="tma-portal-sig-wizard__section-title">Document to send</h3>' +
      '<div class="tma-portal-sig-wizard__doc-card">' +
      '<div class="tma-portal-sig-wizard__doc-thumb">' +
      (readOnly ? '' : '<button type="button" class="tma-portal-sig-wizard__doc-remove" data-sig-wizard-remove-doc aria-label="Remove document"><img src="images/icons/phosphor/X.svg" alt=""></button>') +
      '<div class="tma-portal-sig-wizard__doc-preview" aria-hidden="true">' +
      '<span class="tma-portal-sig-wizard__doc-preview-title">' + ui().esc(sigShortFilename(record.title.replace(/\.[^.]+$/, ''), 42)) + '</span>' +
      '<span class="tma-portal-sig-wizard__doc-preview-line"></span>' +
      '<span class="tma-portal-sig-wizard__doc-preview-line"></span>' +
      '<span class="tma-portal-sig-wizard__doc-preview-line tma-portal-sig-wizard__doc-preview-line--short"></span>' +
      '</div></div>' +
      '<p class="tma-portal-sig-wizard__doc-name" title="' + ui().esc(record.title) + '">' + ui().esc(sigShortFilename(record.title)) + '</p>' +
      '</div></section>' +
      '<section class="tma-portal-sig-wizard__section">' +
      '<div class="tma-portal-sig-wizard__section-head">' +
      '<h3 class="tma-portal-sig-wizard__section-title">Who are the recipients?</h3>' +
      '<label class="tma-portal-checkbox tma-portal-sig-wizard__only-signer">' +
      '<input type="checkbox" data-sig-wizard-only-signer' + (onlySigner ? ' checked' : '') + (readOnly ? ' disabled' : '') + '>' +
      '<span>I\'m the only signer</span>' +
      '<span class="tma-portal-help" title="Send the document only to yourself for signing">&#9432;</span>' +
      '</label></div>' +
      '<div class="tma-portal-sig-wizard__recipients" data-sig-recipients>' +
      sig.recipients.map(function (r, i) {
        return sigRecipientBlock(r, i, sig.recipients.length, readOnly);
      }).join('') +
      '</div>' +
      (readOnly ? '' :
        '<button type="button" class="tma-portal-link tma-portal-sig-wizard__add-recipient" data-sig-add-recipient>' +
        '+ Add recipient</button>') +
      '</section>' +
      sigMessageSection(record, readOnly);
  }

  /* Optional subject/message that ride along with the signing invitation. */
  function sigMessageSection(record, readOnly) {
    return '<section class="tma-portal-sig-wizard__section">' +
      '<h3 class="tma-portal-sig-wizard__section-title">Add a message <span class="tma-portal-sig-wizard__optional">Optional</span></h3>' +
      ui().field('Subject', ui().input({
        value: record.subject || '',
        placeholder: 'Please sign: ' + sigShortFilename(record.title, 40),
        attrs: 'data-sig-wizard-subject' + (readOnly ? ' readonly' : ''),
      })) +
      '<div class="tma-portal-field">' +
      '<span class="tma-portal-field__label">Message</span>' +
      '<textarea class="tma-portal-input tma-portal-sig-wizard__message" rows="3"' +
      ' data-sig-wizard-message' + (readOnly ? ' readonly' : '') +
      ' placeholder="Add a note for your recipients"' +
      ' aria-label="Message">' + ui().esc(record.message || '') + '</textarea>' +
      '</div></section>';
  }

  /* One recipient. Order is the position in the list, shown explicitly only
     once there's more than one - a single signer has no order to speak of. */
  function sigRecipientBlock(r, index, count, readOnly) {
    var ordered = count > 1;
    return '<div class="tma-portal-sig-wizard__recipient" data-sig-recipient="' + index + '">' +
      '<div class="tma-portal-sig-wizard__recipient-head">' +
      '<span class="tma-portal-sig-wizard__recipient-label">Recipient ' + (index + 1) + '</span>' +
      (readOnly ? '' :
        '<div class="tma-portal-sig-wizard__recipient-tools">' +
        '<button type="button" class="tma-portal-link tma-portal-sig-wizard__pick-person"' +
        ' data-sig-pick-person="' + index + '">Choose from portal</button>' +
        (ordered
          ? '<button type="button" class="tma-portal-icon-btn" data-sig-move="up" data-sig-index="' + index + '"' +
            (index === 0 ? ' disabled' : '') + ' aria-label="Move recipient ' + (index + 1) + ' earlier">' +
            '<img src="images/icons/phosphor/ArrowUp.svg" alt=""></button>' +
            '<button type="button" class="tma-portal-icon-btn" data-sig-move="down" data-sig-index="' + index + '"' +
            (index === count - 1 ? ' disabled' : '') + ' aria-label="Move recipient ' + (index + 1) + ' later">' +
            '<img src="images/icons/phosphor/ArrowDown.svg" alt=""></button>'
          : '') +
        (count > 1
          ? '<button type="button" class="tma-portal-icon-btn" data-sig-remove-recipient="' + index + '"' +
            ' aria-label="Remove recipient ' + (index + 1) + '">' +
            '<img src="images/icons/phosphor/X.svg" alt=""></button>'
          : '') +
        '</div>') +
      '</div>' +
      '<div class="tma-portal-sig-wizard__recipient-fields">' +
      ui().field('Name*', ui().input({
        value: r.name || '',
        attrs: 'data-sig-r-name="' + index + '"' + (readOnly ? ' readonly' : ''),
      })) +
      ui().field('Email*', ui().input({
        type: 'email',
        value: r.email || '',
        attrs: 'data-sig-r-email="' + index + '"' + (readOnly ? ' readonly' : ''),
      })) +
      ui().field('Role', ui().select(
        [{ value: 'signer', label: 'Signer' }, { value: 'approver', label: 'Approver' }, { value: 'cc', label: 'CC' }],
        r.role || 'signer',
        'data-sig-r-role="' + index + '"' + (readOnly ? ' disabled' : ''),
        'Recipient role'
      )) +
      '</div></div>';
  }

  function renderSignatureWizard(record) {
    if (!record) return '';
    var readOnly = record.status === 'completed';
    var backLabel = sig.wizardStep !== 'files' && !readOnly ? 'Previous step' : '';
    var nextLabel = sig.wizardStep === 'review'
      ? (readOnly ? 'Download' : 'Send for signature')
      : 'Next step';
    var wizardMod = sig.wizardStep === 'fields'
      ? ' tma-portal-sig-wizard--place-fields'
      : sig.wizardStep === 'review'
        ? ' tma-portal-sig-wizard--review'
        : '';

    return '<div class="tma-portal-sig-wizard' + wizardMod + '">' +
      '<header class="tma-portal-sig-wizard__head">' +
      '<h2 class="tma-portal-sig-wizard__title">Signature request</h2>' +
      sigWizardStepper(sig.wizardStep) +
      '<button type="button" class="tma-portal-sig-wizard__close" data-sig-wizard-close aria-label="Close">' +
      '<img src="images/icons/phosphor/X.svg" alt=""></button>' +
      '</header>' +
      '<div class="tma-portal-sig-wizard__body">' + renderSignatureWizardStep(record) + '</div>' +
      '<footer class="tma-portal-sig-wizard__foot">' +
      (backLabel
        ? ui().btn({ label: backLabel, variant: 'ghost', attrs: 'data-sig-wizard-back' })
        : '<span></span>') +
      ui().btn({ label: nextLabel, attrs: 'data-sig-wizard-next' }) +
      '</footer></div>';
  }

  function wireSignatureWizard(root, record) {
    if (!root || !record) return;

    function closeWizard() {
      // Best-effort save on the way out; the list refreshes once it lands so
      // the card can't show a stale title or recipient. Placed fields are
      // saved too - closing the editor is not a reason to lose them.
      var pending = sig.wizardStep === 'fields'
        ? sigSaveFields(record)
        : saveSignatureWizardFields(root, record);

      pending
        .then(function () { loadSignatures({ silent: true }); })
        .catch(function () { /* toast already shown */ });

      sigResetEditor();
      sig.editingId = null;
      sig.wizardStep = 'files';
      sig.wizardPage = 0;
      clearSignaturesWizardLock();
      renderSignatures();
    }

    var closeBtn = root.querySelector('[data-sig-wizard-close]');
    if (closeBtn) closeBtn.addEventListener('click', closeWizard);

    var removeDoc = root.querySelector('[data-sig-wizard-remove-doc]');
    if (removeDoc) {
      removeDoc.addEventListener('click', function () {
        ui().toast('Document removed');
      });
    }

    root.querySelectorAll('[data-sig-pick-person]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        sigPickPersonModal(parseInt(btn.getAttribute('data-sig-pick-person'), 10));
      });
    });

    var addRecipient = root.querySelector('[data-sig-add-recipient]');
    if (addRecipient) {
      addRecipient.addEventListener('click', function () {
        sigReadRecipientInputs(root);
        sig.recipients.push(sigBlankRecipient());
        renderSignatures();
        var fresh = sig.el.querySelector('[data-sig-r-name="' + (sig.recipients.length - 1) + '"]');
        if (fresh) fresh.focus();
      });
    }

    root.querySelectorAll('[data-sig-remove-recipient]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        sigReadRecipientInputs(root);
        sig.recipients.splice(parseInt(btn.getAttribute('data-sig-remove-recipient'), 10), 1);
        if (!sig.recipients.length) sig.recipients = [sigBlankRecipient()];
        renderSignatures();
      });
    });

    root.querySelectorAll('[data-sig-move]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        sigReadRecipientInputs(root);
        var i = parseInt(btn.getAttribute('data-sig-index'), 10);
        var to = btn.getAttribute('data-sig-move') === 'up' ? i - 1 : i + 1;
        if (to < 0 || to >= sig.recipients.length) return;
        var moved = sig.recipients.splice(i, 1)[0];
        sig.recipients.splice(to, 0, moved);
        renderSignatures();
      });
    });

    // "I'm the only signer" fills in the signed-in user and drops any other
    // rows; unchecking gives back an empty form rather than their details.
    var onlySigner = root.querySelector('[data-sig-wizard-only-signer]');
    if (onlySigner) {
      onlySigner.addEventListener('change', function () {
        var me = window.TMACurrentUser ? window.TMACurrentUser.get() : null;
        if (onlySigner.checked && me) {
          sig.recipients = [{ name: me.name || '', email: me.email || '', role: 'signer' }];
        } else {
          sig.recipients = [sigBlankRecipient()];
        }
        renderSignatures();
      });
    }

    wireSignatureEditor(root);

    // Every page is on screen now, so a thumbnail scrolls to its page rather
    // than swapping which one is drawn. Re-rendering here would also throw
    // away the scroll position the reader just asked for.
    root.querySelectorAll('[data-sig-page]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var i = parseInt(btn.getAttribute('data-sig-page'), 10) || 0;
        var sheet = root.querySelector('[data-sig-page-host="' + i + '"]');
        if (sheet) sheet.scrollIntoView({ block: 'start', behavior: 'smooth' });
      });
    });

    var viewSigned = root.querySelector('[data-sig-view-signed]');
    if (viewSigned) {
      viewSigned.addEventListener('click', function () {
        sigOpenSignedInViewer(viewSigned.getAttribute('data-sig-view-signed'), viewSigned);
      });
    }

    var storageEdit = root.querySelector('[data-sig-wizard-storage-edit]');
    if (storageEdit) {
      storageEdit.addEventListener('click', function () {
        ui().openModal({
          title: 'Store signed document in',
          body: '<div data-sig-storage-body>' + ui().loading({ count: 1 }) + '</div>',
          onMount: function (host) {
            var body = host.querySelector('[data-sig-storage-body]');

            // Real folders from the library - the destination has to be a
            // place the signed copy can actually be written.
            net().fetchJSON((window.__TMA_SITE_ROOT || '') +
              '/portal/files/?section=my&perPage=200')
              .then(function (res) {
                var folders = (res.folders || []).map(function (f) {
                  return { value: f.id, label: f.name };
                });
                folders.unshift({ value: '', label: 'Personal Folders' });

                body.innerHTML =
                  ui().field('Folder', ui().select(
                    folders,
                    record.folder ? record.folder.id : '',
                    'data-sig-wizard-storage-select',
                    'Folder'
                  )) +
                  '<div class="tma-portal-form-actions">' +
                  ui().btn({ label: 'Save', attrs: 'data-sig-wizard-storage-save' }) +
                  '</div>';

                body.querySelector('[data-sig-wizard-storage-save]').addEventListener('click', function (e) {
                  var saveBtn = e.currentTarget;
                  var sel = body.querySelector('[data-sig-wizard-storage-select]');
                  saveBtn.disabled = true;

                  net().fetchJSON(sigUrl('/' + encodeURIComponent(record.id)), {
                    method: 'PATCH',
                    json: { folderId: sel && sel.value ? sel.value : null },
                  })
                    .then(function (res2) {
                      Object.assign(record, res2.request);
                      ui().closeModal();
                      renderSignatures();
                    })
                    .catch(function (err) {
                      saveBtn.disabled = false;
                      ui().toastError((err && err.message) || 'Could not save the folder.');
                    });
                });
              })
              .catch(function (err) {
                body.innerHTML = ui().banner('warning', ui().esc(
                  (err && err.message) || 'Could not load your folders.'
                ));
              });
          },
        });
      });
    }

    var backBtn = root.querySelector('[data-sig-wizard-back]');
    if (backBtn) {
      backBtn.addEventListener('click', function () {
        // Stepping back must not discard placed fields.
        var pending = sig.wizardStep === 'fields'
          ? sigSaveFields(record)
          : saveSignatureWizardFields(root, record)
            .then(function (updated) { Object.assign(record, updated); });

        pending.catch(function () { /* toast already shown */ });

        if (sig.wizardStep === 'review') {
          sig.wizardStep = 'fields';
          renderSignatures();
          sigOpenEditor(record);
          return;
        }
        if (sig.wizardStep === 'fields') sig.wizardStep = 'files';
        renderSignatures();
      });
    }

    var nextBtn = root.querySelector('[data-sig-wizard-next]');
    if (nextBtn) {
      nextBtn.addEventListener('click', function () {
        if (record.status === 'completed') {
          var signed = record.signedDocument || record.document;
          if (!signed) {
            ui().toastError('That document is no longer available.');
            return;
          }
          window.location.href = (window.__TMA_SITE_ROOT || '') +
            '/portal/files/files/' + encodeURIComponent(signed.id) + '/download';
          return;
        }

        if (sig.wizardStep === 'files') {
          sigReadRecipientInputs(root);
          var bad = sigFirstInvalidRecipient();
          if (bad) {
            // Inline, next to the field at fault. A toast alone is the wrong
            // place for a form error: it's transient, it's at the far end of
            // the screen from where you're typing, and it can be covered.
            sigShowFieldError(root, bad);
            ui().toastError(bad.message);
            return;
          }
          sigClearFieldErrors(root);
          saveSignatureWizardFields(root, record).then(function (updated) {
            Object.assign(record, updated);
            sig.recipients = (updated.recipients || []).map(function (r) {
              return { name: r.name, email: r.email, role: r.role };
            });
            // Fields are assigned to saved recipients by uuid, so the editor
            // reads the persisted list, not the in-progress working copy.
            sig.savedRecipients = updated.recipients || [];
            sig.wizardStep = 'fields';
            renderSignatures();
            sigOpenEditor(record);
          }).catch(function () { /* toast already shown */ });
          return;
        }

        if (sig.wizardStep === 'fields') {
          sigSaveFields(record).then(function () {
            sig.wizardStep = 'review';
            renderSignatures();
          }).catch(function () { /* toast already shown */ });
          return;
        }

        var docNameInput = root.querySelector('[data-sig-wizard-doc-name]');
        if (docNameInput && !docNameInput.value.trim()) {
          docNameInput.focus();
          ui().toast('Add a document name');
          return;
        }

        // Save first, then send: the server rejects anything unsendable
        // (no signer, no fields, a signer with nothing to do) and says why.
        nextBtn.disabled = true;
        saveSignatureWizardFields(root, record)
          .then(function () {
            return net().fetchJSON(sigUrl('/' + encodeURIComponent(record.id) + '/send'), {
              method: 'POST',
              json: {},
            });
          })
          .then(function (res) {
            var count = (res.request.recipients || []).length;
            // Take the sent status locally first: closeWizard tries one last
            // save, and a PATCH against a request that is no longer a draft
            // comes back 422 and toasts an error over the success message.
            Object.assign(record, res.request);
            sig.fieldsDirty = false;
            ui().toast('Sent to ' + count + ' recipient' + (count === 1 ? '' : 's'));
            closeWizard();
            loadSignatures({ silent: true });
          })
          .catch(function (err) {
            nextBtn.disabled = false;
            if (err && err.message) ui().toastError(err.message);
          });
      });
    }

    root.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') closeWizard();
    });
  }

  /* Drop the loaded document and everything derived from it. The pdf.js
     document holds a worker and page bitmaps, so leaving it attached to a
     closed wizard keeps that memory alive for nothing. */
  function sigResetEditor() {
    if (sig.resizeObserver) {
      sig.resizeObserver.disconnect();
      sig.resizeObserver = null;
    }
    if (sig.doc && sig.doc.pdf && sig.doc.pdf.destroy) {
      try { sig.doc.pdf.destroy(); } catch (e) { /* already gone */ }
    }
    if (sig.zoomKeyHandler) {
      document.removeEventListener('keydown', sig.zoomKeyHandler);
      sig.zoomKeyHandler = null;
    }
    sig.doc = null;
    sig.docError = null;
    sig.fields = [];
    sig.selectedFieldId = null;
    sig.fieldsDirty = false;
    // Back to fit-width: a zoom held over from the last document would apply
    // to a page of a different size.
    sig.zoom = null;
  }

  function openSignatureWizard(record) {
    if (!record) return;
    sigResetEditor();
    sig.editingId = record.id;
    sig.wizardStep = record.status === 'completed' ? 'review' : 'files';
    sig.wizardPage = 0;
    // Seed the working copy from the saved record; a fresh draft starts with
    // one empty row so there's something to type into.
    sig.recipients = (record.recipients || []).map(function (r) {
      return { name: r.name, email: r.email, role: r.role };
    });
    sig.savedRecipients = record.recipients || [];
    if (!sig.recipients.length) sig.recipients = [sigBlankRecipient()];
    renderSignatures();
  }

  function signatureCard(r) {
    var perms = r.permissions || {};
    var isDraft = r.status === 'draft';
    var isCompleted = r.status === 'completed';
    var first = (r.recipients || [])[0];
    var meta = isDraft
      ? '<span class="tma-portal-sig-card__meta">Auto-deletes in ' + (r.autoDeleteDays || 30) + ' day(s)</span>'
      : isCompleted && first
        ? '<div class="tma-portal-sig-card__assign">' +
          '<span class="tma-portal-sig-card__assign-label">Assigned to</span>' +
          '<span class="tma-portal-sig-card__avatar" aria-hidden="true">' + ui().esc(first.initials) + '</span>' +
          '<span class="tma-portal-sig-card__assign-name">' + ui().esc(first.name || first.email) + '</span>' +
          '</div>'
        : '<span class="tma-portal-sig-card__meta">' + ui().esc(sigRecipientSummary(r) || 'No recipients yet') + '</span>';

    // Actions follow the server's permission map, not a guess from the label,
    // so a status that forbids an action never shows its button.
    var action = perms.delete
      ? ui().btn({ label: 'Delete', variant: 'ghost', small: true, attrs: 'data-sig-delete="' + r.id + '"' })
      : perms.downloadSigned
        ? ui().btn({ label: 'Download', small: true, attrs: 'data-sig-download="' + r.id + '"' })
        : perms.remind
          ? ui().btn({ label: 'Remind', small: true, attrs: 'data-sig-remind="' + r.id + '"' })
          : '';

    // Everything else lives behind the row menu rather than crowding the card.
    var menu = '<button type="button" class="tma-portal-icon-btn tma-portal-sig-card__menu"' +
      ' data-sig-card-menu="' + r.id + '" title="More options" aria-label="More options for ' + ui().esc(r.title) + '">' +
      '<img src="images/icons/phosphor/DotsThree.svg" alt=""></button>';

    return '<article class="tma-portal-sig-card" data-sig-open="' + r.id + '" tabindex="0" aria-labelledby="sig-title-' + r.id + '">' +
      '<div class="tma-portal-sig-card__main">' +
      '<h3 class="tma-portal-sig-card__title" id="sig-title-' + r.id + '" title="' + ui().esc(r.title) + '">' + ui().esc(r.title) + '</h3>' +
      sigStatusBadge(r.status, r.statusLabel) +
      '</div>' +
      meta +
      '<div class="tma-portal-sig-card__actions">' + action + menu + '</div>' +
      '</article>';
  }

  /* The document must be a real File Library file - a typed name can't be sent
     for signature. The picker lists only formats the signing pipeline can
     actually handle, so an unsupported file is refused here rather than after
     a recipient has already opened a broken link. */
  function sigPickerRow(f, selectedId) {
    var on = f.id === selectedId;
    return '<button type="button" class="tma-portal-sig-picker__row' + (on ? ' is-selected' : '') + '"' +
      ' data-sig-pick="' + ui().esc(f.id) + '" aria-pressed="' + on + '">' +
      '<img class="tma-portal-sig-picker__icon" src="images/icons/phosphor/' +
      (f.extension === 'pdf' ? 'FilePdf' : 'FileImage') + '.svg" alt="" width="20" height="20">' +
      '<span class="tma-portal-sig-picker__text">' +
      '<span class="tma-portal-sig-picker__name">' + ui().esc(f.name) + '</span>' +
      (f.folder ? '<span class="tma-portal-sig-picker__folder">' + ui().esc(f.folder) + '</span>' : '') +
      '</span></button>';
  }

  function sigDownload(record, which) {
    var doc = record && (which === 'signed' ? (record.signedDocument || record.document) : record.document);
    if (!doc) {
      ui().toastError('That document is no longer available.');
      return;
    }
    window.location.href = (window.__TMA_SITE_ROOT || '') +
      '/portal/files/files/' + encodeURIComponent(doc.id) + '/download';
  }

  function sigRemind(id, btn) {
    if (btn) btn.disabled = true;
    net().fetchJSON(sigUrl('/' + encodeURIComponent(id) + '/remind'), { method: 'POST', json: {} })
      .then(function (res) {
        ui().toast('Reminder sent to ' + res.reminded + ' recipient' + (res.reminded === 1 ? '' : 's'));
      })
      .catch(function (err) {
        ui().toastError((err && err.message) || 'Could not send the reminder.');
      })
      .then(function () { if (btn) btn.disabled = false; });
  }

  /* Signing links are per-recipient, so "copy link" has to ask which one -
     handing over the wrong person's link would let them sign as someone else. */
  function sigCopyLink(record) {
    ui().openModal({
      title: 'Signing links',
      body: '<div data-sig-links>' + ui().loading({ count: 2 }) + '</div>',
      onMount: function (host) {
        var body = host.querySelector('[data-sig-links]');

        net().fetchJSON(sigUrl('/' + encodeURIComponent(record.id) + '/links'))
          .then(function (res) {
            var links = (res.links || []).filter(function (l) { return l.url; });
            if (!links.length) {
              body.innerHTML = ui().banner('info',
                'No live signing links. They expire once signed, cancelled, or past the expiry date.');
              return;
            }
            body.innerHTML = links.map(function (l, i) {
              return '<div class="tma-portal-field">' +
                '<span class="tma-portal-field__label">' + ui().esc(l.name || l.email) +
                (l.canSign ? '' : ', waiting their turn') + '</span>' +
                '<div class="tma-portal-sig-link-row">' +
                ui().input({ value: l.url, attrs: 'data-sig-link="' + i + '" readonly' }) +
                ui().btn({ label: 'Copy', small: true, attrs: 'data-sig-copy="' + i + '"' }) +
                '</div></div>';
            }).join('');

            body.querySelectorAll('[data-sig-copy]').forEach(function (btn) {
              btn.addEventListener('click', function () {
                var i = btn.getAttribute('data-sig-copy');
                var input = body.querySelector('[data-sig-link="' + i + '"]');
                input.select();
                var copied = false;
                if (navigator.clipboard && navigator.clipboard.writeText) {
                  navigator.clipboard.writeText(input.value);
                  copied = true;
                } else {
                  try { copied = document.execCommand('copy'); } catch (e) { copied = false; }
                }
                ui().toast(copied ? 'Signing link copied' : 'Press Ctrl/Cmd+C to copy');
              });
            });
          })
          .catch(function (err) {
            body.innerHTML = ui().banner('warning', ui().esc(
              (err && err.message) || 'Could not load the links.'
            ));
          });
      },
    });
  }

  var SIG_EVENT_LABEL = {
    created: 'Created', sent: 'Sent', reminded: 'Reminder sent', viewed: 'Opened',
    field_completed: 'Field completed', signed: 'Signed', completed: 'Completed',
    declined: 'Declined', cancelled: 'Cancelled', expired: 'Expired', downloaded: 'Downloaded',
  };

  /* The audit trail: who did what, when, and from where. */
  function sigActivityModal(record) {
    ui().openModal({
      title: 'Activity',
      body: '<div data-sig-activity>' + ui().loading({ count: 4 }) + '</div>',
      onMount: function (host) {
        var body = host.querySelector('[data-sig-activity]');

        net().fetchJSON(sigUrl('/' + encodeURIComponent(record.id)))
          .then(function (res) {
            var events = res.request.events || [];
            if (!events.length) {
              body.innerHTML = ui().banner('info', 'Nothing has happened yet.');
              return;
            }
            body.innerHTML = ui().table(
              ['Event', 'Who', 'When', 'IP'],
              events.map(function (e) {
                var when = e.at ? new Date(e.at) : null;
                return '<tr>' +
                  '<td>' + ui().esc(SIG_EVENT_LABEL[e.action] || e.action) +
                  (e.meta && e.meta.field ? ' <span class="tma-portal-muted">(' + ui().esc(e.meta.field) + ')</span>' : '') +
                  '</td>' +
                  '<td>' + ui().esc(e.actor || '-') + '</td>' +
                  '<td>' + (when ? ui().esc(when.toLocaleString()) : '-') + '</td>' +
                  '<td>' + ui().esc(e.ip || '-') + '</td>' +
                  '</tr>';
              }).join('')
            );
          })
          .catch(function (err) {
            body.innerHTML = ui().banner('warning', ui().esc(
              (err && err.message) || 'Could not load the activity.'
            ));
          });
      },
    });
  }

  function sigCardAction(action, record, btn) {
    if (action === 'copy') return sigCopyLink(record);
    if (action === 'remind') return sigRemind(record.id, btn);
    if (action === 'original') return sigDownload(record, 'original');
    if (action === 'signed') return sigDownload(record, 'signed');
    if (action === 'activity') return sigActivityModal(record);

    if (action === 'cancel') {
      net().fetchJSON(sigUrl('/' + encodeURIComponent(record.id) + '/cancel'), { method: 'POST', json: {} })
        .then(function () {
          ui().toast('Signature request cancelled');
          loadSignatures({ silent: true });
        })
        .catch(function (err) { ui().toastError((err && err.message) || 'Could not cancel the request.'); });
      return;
    }

    if (action === 'delete') {
      net().fetchJSON(sigUrl('/' + encodeURIComponent(record.id)), { method: 'DELETE' })
        .then(function () {
          ui().toast('Signature request deleted');
          loadSignatures({ silent: true });
        })
        .catch(function (err) { ui().toastError((err && err.message) || 'Could not delete the request.'); });
    }
  }

  function createSignatureModal() {
    var picked = null;
    var timer = null;

    ui().openModal({
      title: 'Create signature request',
      body:
        '<div class="tma-portal-sig-picker">' +
        ui().searchInput('Search your documents', 'data-sig-pick-search') +
        '<div class="tma-portal-sig-picker__list" data-sig-pick-list>' +
        ui().loading({ count: 3 }) +
        '</div></div>' +
        '<div class="tma-portal-form-actions">' +
        ui().btn({ label: 'Create', attrs: 'data-sig-new-create', disabled: true }) +
        '</div>',
      onMount: function (host) {
        var list = host.querySelector('[data-sig-pick-list]');
        var createBtn = host.querySelector('[data-sig-new-create]');

        function loadDocs(search) {
          var params = new URLSearchParams();
          if (search) params.set('search', search);

          net().fetchJSON(sigUrl('/documents?' + params.toString()))
            .then(function (res) {
              var files = res.files || [];
              if (!files.length) {
                list.innerHTML = ui().emptyState({
                  illustration: 'Illustration06',
                  title: search ? 'No documents match' : 'No documents ready to sign',
                  subtitle: search
                    ? 'Try a different search term.'
                    : 'Upload a ' + (res.accepts || []).join(', ').toUpperCase() +
                      ' file to the File Library first.',
                });
                return;
              }
              list.innerHTML = files.map(function (f) { return sigPickerRow(f, picked); }).join('');

              list.querySelectorAll('[data-sig-pick]').forEach(function (row) {
                row.addEventListener('click', function () {
                  picked = row.getAttribute('data-sig-pick');
                  list.querySelectorAll('[data-sig-pick]').forEach(function (other) {
                    var on = other === row;
                    other.classList.toggle('is-selected', on);
                    other.setAttribute('aria-pressed', on);
                  });
                  createBtn.disabled = false;
                });
              });
            })
            .catch(function (err) {
              list.innerHTML = ui().banner('warning', ui().esc(
                (err && err.message) || 'Could not load your documents.'
              ));
            });
        }

        ui().wireToolbarSearch(host, '[data-sig-pick-search]', function (val) {
          clearTimeout(timer);
          timer = setTimeout(function () { loadDocs(val.trim()); }, 250);
        });

        createBtn.addEventListener('click', function () {
          if (!picked) return;
          createBtn.disabled = true;

          net().fetchJSON(sigUrl('/'), { method: 'POST', json: { fileId: picked } })
            .then(function (res) {
              ui().closeModal();
              ui().toast('Signature request created');
              sig.requests.unshift(res.request);
              openSignatureWizard(res.request);
            })
            .catch(function (err) {
              createBtn.disabled = false;
              ui().toastError((err && err.message) || 'Could not create the request.');
            });
        });

        loadDocs('');
      },
    });
  }

  function clearSignaturesWizardLock() {
    var dash = document.querySelector('.tma-dash');
    if (dash) dash.classList.remove('tma-dash--signatures-wizard');
    document.documentElement.classList.remove('tma-dash--signatures-wizard');
    document.documentElement.style.overflow = '';
    document.documentElement.style.touchAction = '';
    document.body.style.overflow = '';
    document.body.style.touchAction = '';
  }

  function syncSignaturesWizardChrome() {
    var on = !!sig.editingId;
    var dash = document.querySelector('.tma-dash');
    if (dash) dash.classList.toggle('tma-dash--signatures-wizard', on);
    document.documentElement.classList.toggle('tma-dash--signatures-wizard', on);
    if (!on) clearSignaturesWizardLock();
  }

  function closeSignaturesWizardChrome() {
    var wasOpen = !!sig.editingId
      || document.documentElement.classList.contains('tma-dash--signatures-wizard')
      || !!(document.querySelector('.tma-dash') && document.querySelector('.tma-dash').classList.contains('tma-dash--signatures-wizard'))
      || !!document.querySelector('.tma-portal-sig-wizard');
    sig.editingId = null;
    sig.wizardStep = 'files';
    sig.wizardPage = 0;
    clearSignaturesWizardLock();
    if (sig.el && sig.el.querySelector('.tma-portal-sig-wizard')) {
      sig.el.innerHTML = '';
    }
    if (!wasOpen) return;
    renderSignatures();
  }

  function renderSignatures() {
    var el = sig.el;
    if (!el) return;

    if (sig.editingId) {
      var editing = signatureRecord(sig.editingId);
      if (!editing) {
        sig.editingId = null;
        sig.wizardStep = 'files';
      } else {
        el.innerHTML = renderSignatureWizard(editing);
        wireSignatureWizard(el, editing);
        syncSignaturesWizardChrome();
        return;
      }
    }

    syncSignaturesWizardChrome();

    var list = sig.requests;
    var active = document.activeElement;
    var restoreSearch = active && active.matches && active.matches('[data-sig-search]');
    var searchCaret = restoreSearch ? active.selectionStart : null;

    el.innerHTML =
      '<div class="tma-portal-page tma-portal-page--signatures">' +
      '<div class="tma-portal-toolbar">' +
      '<div class="tma-portal-toolbar__group tma-portal-toolbar__group--search">' +
      ui().searchInput('Search', 'data-sig-search', sig.search, { focused: restoreSearch }) +
      '</div>' +
      '<div class="tma-portal-toolbar__group tma-portal-toolbar__group--filters">' +
      ui().field('Status', ui().select(
        SIG_STATUS_FILTERS,
        sig.status,
        'data-sig-status',
        'Status'
      )) +
      (sig.canAdminView
        ? '<label class="tma-portal-checkbox tma-portal-checkbox--toolbar">' +
          '<input type="checkbox" data-sig-admin' + (sig.adminView ? ' checked' : '') + '>' +
          '<span>Admin View</span>' +
          '<span class="tma-portal-help" title="Show signature requests from all users on this account">&#9432;</span>' +
          '</label>'
        : '') +
      ui().btn({ label: 'Export list', variant: 'ghost', attrs: ' data-sig-export-list' }) +
      ui().btn({ label: 'Signature settings', variant: 'ghost', attrs: ' data-sig-settings' }) +
      sigNewDropdown() +
      '</div></div>' +
      sigListBody(list) +
      '</div>';

    ui().wireToolbarSearch(el, '[data-sig-search]', function (val) {
      sig.search = val;
      // Debounced: the search box hits the database on every keystroke
      // otherwise, and the responses can land out of order.
      clearTimeout(sig.searchTimer);
      sig.searchTimer = setTimeout(function () { loadSignatures({ silent: true }); }, 250);
    });

    var retry = el.querySelector('[data-sig-retry]');
    if (retry) retry.addEventListener('click', function () { loadSignatures(); });

    if (restoreSearch) {
      var searchInput = el.querySelector('[data-sig-search]');
      if (searchInput) {
        searchInput.focus();
        if (searchCaret != null) searchInput.setSelectionRange(searchCaret, searchCaret);
      }
    }

    var statusSelect = el.querySelector('[data-sig-status]');
    if (statusSelect) {
      statusSelect.addEventListener('change', function () {
        sig.status = statusSelect.value;
        loadSignatures();
      });
    }

    var adminCheck = el.querySelector('[data-sig-admin]');
    if (adminCheck) {
      adminCheck.addEventListener('change', function () {
        sig.adminView = adminCheck.checked;
        loadSignatures();
      });
    }

    el.querySelectorAll('[data-sig-open]').forEach(function (card) {
      function open() {
        openSignatureWizard(signatureRecord(card.getAttribute('data-sig-open')));
      }
      card.addEventListener('click', function (e) {
        if (e.target.closest('button')) return;
        open();
      });
      card.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' || e.key === ' ') {
          e.preventDefault();
          open();
        }
      });
    });

    el.querySelectorAll('[data-sig-delete]').forEach(function (btn) {
      btn.addEventListener('click', function (e) {
        e.stopPropagation();
        var id = btn.getAttribute('data-sig-delete');
        btn.disabled = true;
        net().fetchJSON(sigUrl('/' + encodeURIComponent(id)), { method: 'DELETE' })
          .then(function () {
            ui().toast('Signature request deleted');
            loadSignatures({ silent: true });
          })
          .catch(function (err) {
            btn.disabled = false;
            ui().toastError((err && err.message) || 'Could not delete the request.');
          });
      });
    });

    el.querySelectorAll('[data-sig-cancel]').forEach(function (btn) {
      btn.addEventListener('click', function (e) {
        e.stopPropagation();
        var id = btn.getAttribute('data-sig-cancel');
        btn.disabled = true;
        net().fetchJSON(sigUrl('/' + encodeURIComponent(id) + '/cancel'), { method: 'POST', json: {} })
          .then(function () {
            ui().toast('Signature request cancelled');
            loadSignatures({ silent: true });
          })
          .catch(function (err) {
            btn.disabled = false;
            ui().toastError((err && err.message) || 'Could not cancel the request.');
          });
      });
    });

    el.querySelectorAll('[data-sig-download]').forEach(function (btn) {
      btn.addEventListener('click', function (e) {
        e.stopPropagation();
        sigDownload(signatureRecord(btn.getAttribute('data-sig-download')), 'signed');
      });
    });

    el.querySelectorAll('[data-sig-remind]').forEach(function (btn) {
      btn.addEventListener('click', function (e) {
        e.stopPropagation();
        sigRemind(btn.getAttribute('data-sig-remind'), btn);
      });
    });

    el.querySelectorAll('[data-sig-card-menu]').forEach(function (btn) {
      var record = signatureRecord(btn.getAttribute('data-sig-card-menu'));
      if (!record) return;
      var perms = record.permissions || {};
      var items = [];

      if (perms.remind) items.push({ label: 'Copy signing link', action: 'copy' });
      if (perms.remind) items.push({ label: 'Send a reminder', action: 'remind' });
      if (perms.downloadOriginal) items.push({ label: 'Download original', action: 'original' });
      if (perms.downloadSigned) items.push({ label: 'Download signed copy', action: 'signed' });
      items.push({ label: 'View activity', action: 'activity' });
      if (perms.cancel) items.push({ label: 'Cancel request', action: 'cancel' });
      if (perms.delete) items.push({ label: 'Delete draft', action: 'delete' });

      ui().wireMenu(btn, items, function (pick) {
        sigCardAction(pick.action, record, btn);
      });
    });

    function sigComingSoon() { ui().toast('Coming soon'); }
    var exportList = el.querySelector('[data-sig-export-list]');
    if (exportList) exportList.addEventListener('click', sigComingSoon);
    var sigSettings = el.querySelector('[data-sig-settings]');
    if (sigSettings) sigSettings.addEventListener('click', sigComingSoon);

    ui().wireHeadDropdownAll(el, '[data-sig-new-dropdown]', function (pick) {
      if (pick.action === 'self') {
        ui().toast('Sign a document yourself…');
        return;
      }
      createSignatureModal();
    });
  }

  function mountSignatures(el, opts) {
    opts = opts || {};
    sig.el = el;
    // Remounting returns to the list; a wizard left open belongs to the
    // request the user was editing, not to this fresh navigation.
    sig.editingId = null;
    sig.wizardStep = 'files';

    /*
     * "Sign document" names the request it is about. Without this the
     * notification landed on the list and left the reader to find it.
     */
    var wanted = opts.signatureId || sigUrlParam('request');
    if (wanted) sig.pendingOpenId = wanted;

    renderSignatures();
    loadSignatures().then(function () {
      // Arriving from "Send for signature" in the File Library: open the draft
      // that hand-off just created.
      if (!sig.pendingOpenId) return;
      var record = signatureRecord(sig.pendingOpenId);
      sig.pendingOpenId = null;
      if (record) openSignatureWizard(record);
    });
  }

  /* The shell strips the query as it settles the route, so this is read at
     mount, the same trap the File Library's deep links hit. */
  function sigUrlParam(name) {
    try {
      return new URLSearchParams(window.location.search || '').get(name);
    } catch (e) {
      return null;
    }
  }

  /* Formats the signing pipeline can handle. Mirrors App\Support\Signatures\
     Signable on the server, which is the authority - this only decides whether
     to offer the menu item. */
  var SIG_SIGNABLE_EXT = ['pdf', 'png', 'jpg', 'jpeg'];

  function sigIsSignableName(name) {
    var m = String(name || '').match(/\.([^.]+)$/);
    return !!m && SIG_SIGNABLE_EXT.indexOf(m[1].toLowerCase()) !== -1;
  }

  /* Entry point for "Send for signature" from the File Library. Creates the
     draft, then hands off to the Signatures view with its wizard open. */
  function sendFileForSignature(fileId) {
    return net().fetchJSON(sigUrl('/'), { method: 'POST', json: { fileId: fileId } })
      .then(function (res) {
        sig.requests.unshift(res.request);
        sig.pendingOpenId = res.request.id;
        if (window.TMADashboard) {
          window.TMADashboard.navigate({
            navId: 'signatures',
            view: 'signatures',
            title: 'Signature Requests',
            crumb: 'Signatures',
          });
        }
        return res.request;
      })
      .catch(function (err) {
        ui().toastError((err && err.message) || 'Could not start a signature request.');
        throw err;
      });
  }

  window.TMAPortalSignatures = {
    closeWizardChrome: closeSignaturesWizardChrome,
    clearLock: clearSignaturesWizardLock,
    isSignableName: sigIsSignableName,
    sendFileForSignature: sendFileForSignature,
  };

  /*
   * Compact cards for the dashboard strip. Same markup as this page, minus
   * the respond/reply chrome — clicking a card opens the file.
   */
  window.TMAPortalWork = {
    homeCard: function (entry, opts) {
      if (!entry) return '';
      opts = Object.assign({ preview: true }, opts || {});
      var kind = entry.kind;
      var item = entry.item || entry;
      if (kind === 'comment') return wfCommentCard(item, opts);
      if (kind === 'update') return wfUpdateCard(item, opts);
      return wfRequestCard(item, opts);
    },
  };

  window.addEventListener('pageshow', function () {
    if (!sig.editingId) clearSignaturesWizardLock();
  });

  if (window.TMAPortalViews) {
    window.TMAPortalViews.register('workflows', mountWorkflows);
    window.TMAPortalViews.register('templates', mountTemplates);
    window.TMAPortalViews.register('signatures', mountSignatures);

    /*
     * Live updates for the signature list.
     *
     * Worth having even on a quiet screen: a request changes state when a
     * *recipient* signs, which happens in someone else's browser entirely, so
     * the sender would otherwise sit on "awaiting signature" long after it was
     * signed. loadSignatures already has the silent path.
     */
    if (window.TMALive) {
      window.TMALive.register(
        window.TMALive.RESOURCES.SIGNATURES,
        function () { return loadSignatures({ silent: true }); },
        { active: function () { return !!sig.el && document.contains(sig.el); } }
      );

      /*
       * Somebody else approving, commenting or replying happens in their
       * browser, and this page is precisely a list of what other people owe
       * you, left alone it would go stale while you watched it. Requests and
       * comments emit `workflows`, not `files`.
       */
      window.TMALive.register(
        window.TMALive.RESOURCES.WORKFLOWS,
        function () { return loadWorkflows({ silent: true }); },
        { active: function () { return !!wf.el && document.contains(wf.el); } }
      );

      window.TMALive.register(
        window.TMALive.RESOURCES.CIP,
        function () { return loadWorkflows({ silent: true }); },
        { active: function () { return !!wf.el && document.contains(wf.el) && wf.page === 'updates'; } }
      );
    }
  }
})();
