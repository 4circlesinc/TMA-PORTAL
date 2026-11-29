/*
 * Overview > Feedback (administrators): everything sent through Send
 * feedback, newest first. Each row says who sent it, when and what kind;
 * opening it shows the description and attachment, and lets the
 * administrator set its status, re-categorise it and keep internal notes.
 *
 * Global: window.TMAOverviewFeedback ({ mount })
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
    if (!container || container.hasAttribute('data-feedback-mounted')) return;
    container.setAttribute('data-feedback-mounted', '');
    var state = { items: [], statuses: {}, categories: {}, counts: {}, status: '', category: '', open: null, loading: true, error: '' };

    function options(map, value, blank) {
      return (blank ? '<option value="">' + esc(blank) + '</option>' : '') +
        Object.keys(map).map(function (k) {
          return '<option value="' + esc(k) + '"' + (k === value ? ' selected' : '') + '>' + esc(map[k]) + '</option>';
        }).join('');
    }

    function row(f) {
      var open = state.open === f.id;
      return '<div class="tma-feedback-row' + (open ? ' is-open' : '') + '" data-fb-row="' + esc(f.id) + '">' +
        '<button type="button" class="tma-feedback-row__head" data-fb-toggle="' + esc(f.id) + '" aria-expanded="' + open + '">' +
        '<span class="tma-feedback-row__subject">' + esc(f.subject) + '</span>' +
        '<span class="tma-feedback-row__meta">' + esc(f.categoryLabel) + ' · ' + esc(f.from ? f.from.name : 'Unknown') + ' · ' + esc(when(f.submittedAt)) + '</span>' +
        '<span class="tma-portal-status tma-portal-status--' + (TONE[f.status] || 'neutral') + ' tma-portal-status--inline">' + esc(f.statusLabel) + '</span>' +
        '</button>' +
        (open
          ? '<div class="tma-feedback-row__body">' +
            '<p class="tma-feedback-row__desc">' + esc(f.description) + '</p>' +
            '<p class="tma-feedback-row__facts">' +
            (f.from ? 'From ' + esc(f.from.name) + (f.from.email ? ' (' + esc(f.from.email) + ')' : '') : '') +
            (f.pageUrl ? ' · sent from <code>' + esc(f.pageUrl) + '</code>' : '') +
            (f.reviewedBy ? ' · last reviewed by ' + esc(f.reviewedBy) : '') + '</p>' +
            (f.attachment ? '<p><a class="tma-portal-link" href="' + esc(f.attachment.url) + '" target="_blank" rel="noopener">Open attachment: ' + esc(f.attachment.name) + '</a></p>' : '') +
            '<div class="tma-feedback-row__controls">' +
            '<label><span>Status</span><select class="tma-dash__clients-field-input" data-fb-status="' + esc(f.id) + '">' + options(state.statuses, f.status) + '</select></label>' +
            '<label><span>Category</span><select class="tma-dash__clients-field-input" data-fb-cat="' + esc(f.id) + '">' + options(state.categories, f.category) + '</select></label>' +
            '</div>' +
            '<label class="tma-feedback-row__notes"><span>Internal notes</span>' +
            '<textarea class="tma-dash__clients-field-textarea" rows="3" maxlength="5000" data-fb-notes="' + esc(f.id) + '"' +
            ' placeholder="Only administrators see these">' + esc(f.notes || '') + '</textarea></label>' +
            '<button type="button" class="tma-no-data__btn" data-fb-save="' + esc(f.id) + '">Save</button>' +
            '</div>'
          : '') +
        '</div>';
    }

    function render() {
      var counts = Object.keys(state.statuses).map(function (k) {
        return esc(state.statuses[k]) + ' ' + (state.counts[k] || 0);
      }).join(' · ');
      container.innerHTML =
        '<div class="tma-feedback-admin">' +
        '<div class="tma-feedback-admin__bar">' +
        '<select class="tma-dash__clients-field-input" data-fb-filter-status>' + options(state.statuses, state.status, 'All statuses') + '</select>' +
        '<select class="tma-dash__clients-field-input" data-fb-filter-category>' + options(state.categories, state.category, 'All categories') + '</select>' +
        '<span class="tma-feedback-admin__counts">' + counts + '</span>' +
        '</div>' +
        (state.loading ? '<p class="tma-feedback-admin__note">Loading feedback…</p>'
          : state.error ? '<p class="tma-feedback-admin__note">' + esc(state.error) + '</p>'
          : !state.items.length ? '<p class="tma-feedback-admin__note">No feedback yet.</p>'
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
        state.loading = false;
        state.error = '';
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
      if (save) {
        var fid = save.getAttribute('data-fb-save');
        var body = {
          status: container.querySelector('[data-fb-status="' + fid + '"]').value,
          category: container.querySelector('[data-fb-cat="' + fid + '"]').value,
          notes: container.querySelector('[data-fb-notes="' + fid + '"]').value,
        };
        save.disabled = true;
        api('PATCH', '/portal/feedback/' + encodeURIComponent(fid), body).then(function (j) {
          state.items = state.items.map(function (f) { return f.id === fid ? j.feedback : f; });
          toast('Feedback updated.', 'positive');
          load();
        }).catch(function (err) {
          save.disabled = false;
          toast(err.message || 'Could not save.', 'negative');
        });
      }
    });

    load();
  }

  window.TMAOverviewFeedback = { mount: mount };
})();
