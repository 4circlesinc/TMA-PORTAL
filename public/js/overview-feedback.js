/*
 * Feedback page: every message sent through Send feedback.
 *
 * Same list chrome as the other portal pages (toolbar, table, empty state).
 * A row opens the message. Administrators reply there; everyone else sees
 * their own messages and that reply.
 *
 * Global: window.TMAOverviewFeedback ({ mount })
 * Portal view: feedback
 */
(function () {
  'use strict';
  if (window.TMAOverviewFeedback) return;

  var TMA_ICON = 'images/icons/tma/';
  var TONE = { new: 'sky', under_review: 'amber', in_progress: 'indigo', completed: 'success', declined: 'neutral' };

  function ui() { return window.TMAPortalUI || null; }

  function esc(s) {
    if (ui() && ui().esc) return ui().esc(s == null ? '' : String(s));
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function xsrf() {
    var m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : '';
  }

  function toast(text, state) {
    if (window.TMAToast && window.TMAToast.showFloatingToast) window.TMAToast.showFloatingToast(text, { state: state });
  }

  function when(iso) {
    var d = iso ? new Date(iso) : null;
    return d && !isNaN(d) ? d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' }) : '';
  }

  function badge(f) {
    return '<span class="tma-portal-status tma-portal-status--' + (TONE[f.status] || 'neutral') +
      ' tma-portal-status--inline">' + esc(f.statusLabel) + '</span>';
  }

  function api(method, url, body) {
    return fetch(url, {
      method: method,
      credentials: 'same-origin',
      headers: {
        Accept: 'application/json', 'Content-Type': 'application/json',
        'X-XSRF-TOKEN': xsrf(), 'X-Requested-With': 'XMLHttpRequest',
      },
      body: body ? JSON.stringify(body) : undefined,
    }).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (j) {
        if (!r.ok) throw new Error((j && j.message) || 'Something went wrong.');
        return j;
      });
    });
  }

  function mount(container) {
    if (!container || !ui()) return;
    if (container._fb) { container._fb.load(); return; }

    var opened = '';
    try { opened = new URLSearchParams(window.location.search).get('open') || ''; } catch (e) {}
    var me = window.TMACurrentUser && window.TMACurrentUser.get && window.TMACurrentUser.get();
    var state = {
      items: [], statuses: {}, categories: {},
      status: '', category: '', q: '',
      open: opened || null,
      loading: true, error: '',
      canManage: !!(me && me.isAdmin),
    };

    function options(map) {
      return Object.keys(map).map(function (k) { return { value: k, label: map[k] }; });
    }

    function pairs(map, blankLabel) {
      return [{ value: '', label: blankLabel }].concat(options(map));
    }

    function visible() {
      var q = state.q.trim().toLowerCase();
      return state.items.filter(function (f) {
        if (state.status && f.status !== state.status) return false;
        if (state.category && f.category !== state.category) return false;
        if (!q) return true;
        var who = f.from ? (f.from.name + ' ' + (f.from.email || '')) : '';
        return (f.subject + ' ' + f.description + ' ' + f.categoryLabel + ' ' + who).toLowerCase().indexOf(q) !== -1;
      });
    }

    function toolBtn(label, active, extra) {
      return '<button type="button" class="tma-dash__tool-btn' + (active ? ' is-active' : '') +
        '" aria-label="' + esc(label) + '" title="' + esc(label) + '"' + (extra || '') + '>' +
        '<img src="' + TMA_ICON + 'FunnelSimple-16.svg" alt=""></button>';
    }

    function renderShell() {
      container.innerHTML =
        '<div class="tma-portal-page">' +
        '<div class="tma-dash__toolbar">' +
        '<div class="tma-dash__toolbar-actions">' +
        toolBtn('Filter', !!(state.status || state.category), ' data-fb-filter') +
        '</div>' +
        '<div class="tma-dash__toolbar-end">' +
        ui().searchInput('Search feedback', 'data-fb-search', state.q) +
        '</div></div>' +
        '<div data-fb-chips></div>' +
        '<div data-fb-body></div>' +
        '</div>';
      ui().wireToolbarSearch(container, '[data-fb-search]', function (value) {
        state.q = value;
        renderBody();
      });
    }

    function renderChips() {
      var host = container.querySelector('[data-fb-chips]');
      if (!host) return;
      var chips = [];
      if (state.status) chips.push({ key: 'status', label: state.statuses[state.status] || state.status });
      if (state.category) chips.push({ key: 'category', label: state.categories[state.category] || state.category });
      host.innerHTML = chips.length
        ? '<div class="tma-dash__filter-bar" role="list">' + chips.map(function (chip) {
          return '<div class="tma-dash__filter-tag" role="listitem">' +
            '<img src="' + TMA_ICON + 'FunnelSimple-16.svg" width="16" height="16" alt="" aria-hidden="true">' +
            '<span>' + esc(chip.label) + '</span>' +
            '<button type="button" class="tma-dash__filter-tag-remove" aria-label="Remove ' + esc(chip.label) +
            '" data-fb-chip="' + chip.key + '">' +
            '<img src="' + TMA_ICON + 'Close-12.svg" width="6" height="6" alt=""></button></div>';
        }).join('') + '</div>'
        : '';
      var filterBtn = container.querySelector('[data-fb-filter]');
      if (filterBtn) filterBtn.classList.toggle('is-active', !!(state.status || state.category));
    }

    function renderBody() {
      var host = container.querySelector('[data-fb-body]');
      if (!host) return;
      renderChips();
      if (state.loading) {
        host.innerHTML = ui().loading({ count: 8 });
        return;
      }
      if (state.error) {
        host.innerHTML = ui().emptyState({ title: 'Could not load feedback', subtitle: state.error });
        return;
      }
      var rows = visible();
      if (!rows.length) {
        var filtered = !!(state.q || state.status || state.category);
        host.innerHTML = ui().emptyState({
          title: filtered ? 'No matches' : (state.canManage ? 'No feedback yet' : 'You have not sent any feedback'),
          subtitle: filtered
            ? 'Try a different search or filter.'
            : (state.canManage ? 'Messages sent from the portal show up here.' : 'Send feedback from your profile, and any reply will show up here.'),
        });
        return;
      }
      var body = rows.map(function (f) {
        var who = f.from ? f.from.name : 'Unknown';
        return '<tr class="tma-feedback-table__row" data-fb-open="' + esc(f.id) + '" tabindex="0">' +
          '<td>' + esc(who) + '</td>' +
          '<td>' + esc(f.subject) + '</td>' +
          '<td>' + esc(f.categoryLabel) + '</td>' +
          '<td>' + esc(when(f.submittedAt)) + '</td>' +
          '<td>' + badge(f) + '</td>' +
          '</tr>';
      }).join('');
      host.innerHTML = ui().table(['From', 'Subject', 'Category', 'Sent', 'Status'], body);
    }

    function find(id) {
      for (var i = 0; i < state.items.length; i++) if (state.items[i].id === id) return state.items[i];
      return null;
    }

    function openDetail(id) {
      var f = find(id);
      if (!f) return;
      var facts = (f.from ? 'From ' + f.from.name + (f.from.email ? ' (' + f.from.email + ')' : '') : '') +
        (f.submittedAt ? ' · ' + when(f.submittedAt) : '') +
        (f.pageUrl ? ' · sent from ' + f.pageUrl : '') +
        (state.canManage && f.reviewedBy ? ' · last reviewed by ' + f.reviewedBy : '');
      var manage = state.canManage
        ? ui().field('Status', ui().select(options(state.statuses), f.status, 'data-fb-status', 'Status')) +
          ui().field('Category', ui().select(options(state.categories), f.category, 'data-fb-cat', 'Category')) +
          ui().field('Internal notes', ui().textarea({ attrs: 'rows="3" maxlength="5000" data-fb-notes', placeholder: 'Only administrators see these', value: f.notes || '' })) +
          ui().field('Reply', ui().textarea({ attrs: 'rows="4" maxlength="5000" data-fb-reply', placeholder: 'The person who sent this reads this reply here', value: f.reply || '' })) +
          '<div class="tma-portal-form-actions">' + ui().btn({ label: 'Save', attrs: 'data-fb-save' }) + '</div>'
        : '<div class="tma-portal-field"><span class="tma-portal-field__label">Reply</span>' +
          '<p class="tma-portal-modal__text">' + esc(f.reply || 'No reply yet.') + '</p></div>';
      ui().openModal({
        title: f.subject,
        body:
          '<p class="tma-portal-modal__text tma-feedback-detail__desc">' + esc(f.description) + '</p>' +
          '<p class="tma-portal-modal__text">' + esc(facts) + '</p>' +
          '<p>' + badge(f) + '</p>' +
          (f.attachment ? '<p><a class="tma-portal-link" href="' + esc(f.attachment.url) + '" target="_blank" rel="noopener">' + esc(f.attachment.name) + '</a></p>' : '') +
          manage,
        onMount: function (host) {
          var save = host.querySelector('[data-fb-save]');
          if (!save) return;
          save.addEventListener('click', function () {
            save.disabled = true;
            api('PATCH', '/portal/feedback/' + encodeURIComponent(f.id), {
              status: host.querySelector('[data-fb-status]').value,
              category: host.querySelector('[data-fb-cat]').value,
              notes: host.querySelector('[data-fb-notes]').value,
              reply: host.querySelector('[data-fb-reply]').value,
            }).then(function () {
              ui().closeModal();
              toast('Feedback updated.', 'positive');
              load();
            }).catch(function (err) {
              save.disabled = false;
              toast(err.message || 'Could not save.', 'negative');
            });
          });
        },
      });
    }

    function load() {
      state.loading = true;
      renderBody();
      api('GET', '/portal/feedback').then(function (j) {
        state.items = j.feedback || [];
        state.statuses = j.statuses || {};
        state.categories = j.categories || {};
        state.canManage = !!j.canManage;
        state.loading = false;
        state.error = '';
        renderBody();
        if (state.open) {
          var id = state.open;
          state.open = null;
          openDetail(id);
        }
      }).catch(function (err) {
        state.loading = false;
        state.error = err.message || 'Could not load feedback.';
        renderBody();
      });
    }

    function openFilters() {
      ui().openModal({
        title: 'Filter feedback',
        body:
          ui().field('Status', ui().select(pairs(state.statuses, 'All statuses'), state.status, 'data-filter-status', 'Status')) +
          ui().field('Category', ui().select(pairs(state.categories, 'All categories'), state.category, 'data-filter-category', 'Category')) +
          '<div class="tma-portal-form-actions">' +
          ui().btn({ label: 'Apply', attrs: 'data-filter-apply' }) +
          ui().btn({ label: 'Clear', variant: 'ghost', attrs: 'data-filter-clear' }) +
          '</div>',
        onMount: function (host) {
          host.querySelector('[data-filter-apply]').addEventListener('click', function () {
            state.status = host.querySelector('[data-filter-status]').value;
            state.category = host.querySelector('[data-filter-category]').value;
            ui().closeModal();
            renderBody();
          });
          host.querySelector('[data-filter-clear]').addEventListener('click', function () {
            state.status = '';
            state.category = '';
            ui().closeModal();
            renderBody();
          });
        },
      });
    }

    renderShell();
    container.addEventListener('click', function (e) {
      if (e.target.closest('[data-fb-filter]')) { openFilters(); return; }
      var chip = e.target.closest('[data-fb-chip]');
      if (chip) {
        state[chip.getAttribute('data-fb-chip')] = '';
        renderBody();
        return;
      }
      var row = e.target.closest('[data-fb-open]');
      if (row) openDetail(row.getAttribute('data-fb-open'));
    });
    container.addEventListener('keydown', function (e) {
      if (e.key !== 'Enter') return;
      var row = e.target.closest('[data-fb-open]');
      if (row) openDetail(row.getAttribute('data-fb-open'));
    });

    container._fb = { load: load };
    load();
  }

  window.TMAOverviewFeedback = { mount: mount };
  if (window.TMAPortalViews) window.TMAPortalViews.register('feedback', mount);
})();
