/*
 * Feedback page: every message sent through Send feedback.
 *
 * Administrators see all of them, open one to read who sent it, and reply
 * on the page. Everyone else sees their own messages and that reply.
 *
 * Global: window.TMAOverviewFeedback ({ mount })
 * Portal view: feedback
 */
(function () {
  'use strict';
  if (window.TMAOverviewFeedback) return;

  var TONE = { new: 'sky', under_review: 'amber', in_progress: 'indigo', completed: 'success', declined: 'neutral' };

  function esc(s) {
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
    if (!container) return;
    if (container._fb) { container._fb.load(); return; }

    var opened = '';
    try { opened = new URLSearchParams(window.location.search).get('open') || ''; } catch (e) {}
    var state = {
      items: [], statuses: {}, categories: {}, counts: {},
      status: '', category: '', open: opened || null,
      loading: true, error: '', canManage: !!(window.TMACurrentUser && window.TMACurrentUser.get && window.TMACurrentUser.get() && window.TMACurrentUser.get().isAdmin),
    };

    function options(map, value, blank) {
      return (blank ? '<option value="">' + esc(blank) + '</option>' : '') +
        Object.keys(map).map(function (k) {
          return '<option value="' + esc(k) + '"' + (k === value ? ' selected' : '') + '>' + esc(map[k]) + '</option>';
        }).join('');
    }

    function replyBlock(f) {
      if (state.canManage) {
        return '<label class="tma-feedback-row__notes"><span>Reply</span>' +
          '<textarea class="tma-dash__clients-field-textarea" rows="3" maxlength="5000" data-fb-reply="' + esc(f.id) + '"' +
          ' placeholder="The person who sent this reads this reply here">' + esc(f.reply || '') + '</textarea></label>';
      }
      if (!f.reply) return '<p class="tma-feedback-row__facts">No reply yet.</p>';
      return '<div class="tma-feedback-row__reply"><span>Reply</span><p>' + esc(f.reply) + '</p></div>';
    }

    function row(f) {
      var open = state.open === f.id;
      var who = f.from ? f.from.name : 'Unknown';
      return '<div class="tma-feedback-row' + (open ? ' is-open' : '') + '" data-fb-row="' + esc(f.id) + '">' +
        '<button type="button" class="tma-feedback-row__head" data-fb-toggle="' + esc(f.id) + '" aria-expanded="' + open + '">' +
        '<span class="tma-feedback-row__subject">' + esc(f.subject) + '</span>' +
        '<span class="tma-feedback-row__meta">' + esc(f.categoryLabel) + ' · ' + esc(who) + ' · ' + esc(when(f.submittedAt)) + '</span>' +
        '<span class="tma-portal-status tma-portal-status--' + (TONE[f.status] || 'neutral') + ' tma-portal-status--inline">' + esc(f.statusLabel) + '</span>' +
        '</button>' +
        (open
          ? '<div class="tma-feedback-row__body">' +
            '<p class="tma-feedback-row__desc">' + esc(f.description) + '</p>' +
            '<p class="tma-feedback-row__facts">' +
            (f.from ? 'From ' + esc(f.from.name) + (f.from.email ? ' (' + esc(f.from.email) + ')' : '') : '') +
            (f.pageUrl ? ' · sent from <code>' + esc(f.pageUrl) + '</code>' : '') +
            (state.canManage && f.reviewedBy ? ' · last reviewed by ' + esc(f.reviewedBy) : '') +
            (f.repliedAt ? ' · replied ' + esc(when(f.repliedAt)) : '') + '</p>' +
            (f.attachment ? '<p><a class="tma-portal-link" href="' + esc(f.attachment.url) + '" target="_blank" rel="noopener">Open attachment: ' + esc(f.attachment.name) + '</a></p>' : '') +
            (state.canManage
              ? '<div class="tma-feedback-row__controls">' +
                '<label><span>Status</span><select class="tma-dash__clients-field-input" data-fb-status="' + esc(f.id) + '">' + options(state.statuses, f.status) + '</select></label>' +
                '<label><span>Category</span><select class="tma-dash__clients-field-input" data-fb-cat="' + esc(f.id) + '">' + options(state.categories, f.category) + '</select></label>' +
                '</div>' +
                '<label class="tma-feedback-row__notes"><span>Internal notes</span>' +
                '<textarea class="tma-dash__clients-field-textarea" rows="3" maxlength="5000" data-fb-notes="' + esc(f.id) + '"' +
                ' placeholder="Only administrators see these">' + esc(f.notes || '') + '</textarea></label>'
              : '') +
            replyBlock(f) +
            (state.canManage ? '<button type="button" class="tma-no-data__btn" data-fb-save="' + esc(f.id) + '">Save</button>' : '') +
            '</div>'
          : '') +
        '</div>';
    }

    function render() {
      var counts = Object.keys(state.statuses).map(function (k) {
        return esc(state.statuses[k]) + ' ' + (state.counts[k] || 0);
      }).join(' · ');
      var note = state.canManage
        ? 'Every message sent from the portal. Open one to read it and reply.'
        : 'Your feedback, and any reply from the team.';
      container.innerHTML =
        '<div class="tma-portal-page tma-feedback-admin">' +
        '<p class="tma-feedback-admin__note">' + note + '</p>' +
        '<div class="tma-feedback-admin__bar">' +
        '<select class="tma-dash__clients-field-input" data-fb-filter-status>' + options(state.statuses, state.status, 'All statuses') + '</select>' +
        '<select class="tma-dash__clients-field-input" data-fb-filter-category>' + options(state.categories, state.category, 'All categories') + '</select>' +
        '<span class="tma-feedback-admin__counts">' + counts + '</span>' +
        '</div>' +
        (state.loading ? '<p class="tma-feedback-admin__note">Loading feedback…</p>'
          : state.error ? '<p class="tma-feedback-admin__note">' + esc(state.error) + '</p>'
          : !state.items.length ? '<p class="tma-feedback-admin__note">' + (state.canManage ? 'No feedback yet.' : 'You have not sent any feedback yet.') + '</p>'
          : '<div class="tma-feedback-list">' + state.items.map(row).join('') + '</div>') +
        '</div>';
    }

    function load() {
      state.loading = true;
      render();
      var q = [];
      if (state.status) q.push('status=' + encodeURIComponent(state.status));
      if (state.category) q.push('category=' + encodeURIComponent(state.category));
      api('GET', '/portal/feedback' + (q.length ? '?' + q.join('&') : '')).then(function (j) {
        state.items = j.feedback || [];
        state.statuses = j.statuses || {};
        state.categories = j.categories || {};
        state.counts = j.counts || {};
        state.canManage = !!j.canManage;
        state.loading = false;
        state.error = '';
        if (state.open && !state.items.some(function (f) { return f.id === state.open; })) state.open = null;
        render();
      }).catch(function (err) {
        state.loading = false;
        state.error = err.message || 'Could not load feedback.';
        render();
      });
    }

    container.addEventListener('change', function (e) {
      if (e.target.matches('[data-fb-filter-status]')) { state.status = e.target.value; load(); }
      if (e.target.matches('[data-fb-filter-category]')) { state.category = e.target.value; load(); }
    });

    container.addEventListener('click', function (e) {
      var toggle = e.target.closest('[data-fb-toggle]');
      if (toggle) {
        var id = toggle.getAttribute('data-fb-toggle');
        state.open = state.open === id ? null : id;
        render();
        return;
      }
      var save = e.target.closest('[data-fb-save]');
      if (!save) return;
      var fid = save.getAttribute('data-fb-save');
      var body = {
        status: container.querySelector('[data-fb-status="' + fid + '"]').value,
        category: container.querySelector('[data-fb-cat="' + fid + '"]').value,
        notes: container.querySelector('[data-fb-notes="' + fid + '"]').value,
        reply: container.querySelector('[data-fb-reply="' + fid + '"]').value,
      };
      save.disabled = true;
      api('PATCH', '/portal/feedback/' + encodeURIComponent(fid), body).then(function () {
        toast('Feedback updated.', 'positive');
        load();
      }).catch(function (err) {
        save.disabled = false;
        toast(err.message || 'Could not save.', 'negative');
      });
    });

    container._fb = { load: load };
    load();
  }

  window.TMAOverviewFeedback = { mount: mount };
  if (window.TMAPortalViews) window.TMAPortalViews.register('feedback', mount);
})();
