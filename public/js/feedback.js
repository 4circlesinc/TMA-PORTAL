/*
 * Send feedback: a suggestion, an improvement, a bug or general feedback,
 * from anywhere in the portal. Opened by any [data-send-feedback] control
 * (the sidebar's profile block, the dashboard). Administrators review what
 * arrives in Overview > Feedback.
 *
 * Global: window.TMAFeedback ({ open })
 */
(function () {
  'use strict';
  if (window.TMAFeedback) return;

  var CATEGORIES = [
    ['feature', 'Feature Suggestion'],
    ['improvement', 'Improvement Request'],
    ['bug', 'Bug Report'],
    ['general', 'General Feedback'],
  ];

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

  function open() {
    var ui = window.TMAPortalUI;
    if (!ui || !ui.openModal) return;

    ui.openModal({
      title: 'Send feedback',
      body:
        '<p class="tma-portal-modal__text">Tell us what would make the portal better, or what is not working. The team reads every message.</p>' +
        '<div class="tma-dash__clients-form-grid tma-feedback-form">' +
        '<label class="tma-dash__clients-form-field tma-dash__clients-form-field--full"><span class="tma-dash__clients-form-label">Category</span>' +
        '<select class="tma-dash__clients-field-input" data-fb-category>' +
        '<option value="">Choose a category</option>' +
        CATEGORIES.map(function (c) { return '<option value="' + c[0] + '">' + esc(c[1]) + '</option>'; }).join('') +
        '</select></label>' +
        '<label class="tma-dash__clients-form-field tma-dash__clients-form-field--full"><span class="tma-dash__clients-form-label">Subject</span>' +
        '<input class="tma-dash__clients-field-input" data-fb-subject maxlength="200" autocomplete="off"></label>' +
        '<label class="tma-dash__clients-form-field tma-dash__clients-form-field--full"><span class="tma-dash__clients-form-label">Description</span>' +
        '<textarea class="tma-dash__clients-field-textarea" data-fb-description rows="5" maxlength="5000"' +
        ' placeholder="What happened, or what would you like to see?"></textarea></label>' +
        '<div class="tma-dash__clients-form-field tma-dash__clients-form-field--full"><span class="tma-dash__clients-form-label">Screenshot or file (optional)</span>' +
        '<label class="tma-feedback-attach"><input type="file" accept="image/*,application/pdf" data-fb-file hidden>' +
        '<img src="images/icons/phosphor/Paperclip.svg" alt="" width="16" height="16"><span data-fb-file-label>Attach a screenshot or PDF</span></label>' +
        '</div>' +
        '</div>' +
        '<div class="tma-portal-modal__foot">' +
        '<button type="button" class="tma-no-data__btn tma-portal-btn--ghost" data-fb-cancel>Cancel</button>' +
        '<button type="button" class="tma-no-data__btn" data-fb-send>Send feedback</button>' +
        '</div>',
      onMount: function (el) {
        var fileInput = el.querySelector('[data-fb-file]');
        var fileLabel = el.querySelector('[data-fb-file-label]');
        var send = el.querySelector('[data-fb-send]');
        el.querySelector('[data-fb-cancel]').addEventListener('click', function () { ui.closeModal(); });
        fileInput.addEventListener('change', function () {
          var f = fileInput.files && fileInput.files[0];
          fileLabel.textContent = f ? f.name : 'Attach a screenshot or PDF';
        });

        send.addEventListener('click', function () {
          var category = el.querySelector('[data-fb-category]').value;
          var subject = el.querySelector('[data-fb-subject]').value.trim();
          var description = el.querySelector('[data-fb-description]').value.trim();
          if (!category) { toast('Choose a category.', 'negative'); return; }
          if (!subject) { toast('Add a short subject.', 'negative'); return; }
          if (!description) { toast('Describe the suggestion or issue.', 'negative'); return; }

          var form = new FormData();
          form.append('category', category);
          form.append('subject', subject);
          form.append('description', description);
          form.append('pageUrl', window.location.pathname + window.location.search);
          if (fileInput.files && fileInput.files[0]) form.append('attachment', fileInput.files[0]);

          send.disabled = true;
          send.textContent = 'Sending…';
          fetch('/portal/feedback', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf(), 'X-Requested-With': 'XMLHttpRequest' },
            body: form,
          }).then(function (r) {
            return r.json().catch(function () { return {}; }).then(function (j) {
              if (!r.ok) throw new Error((j && j.message) || 'Could not send your feedback.');
              return j;
            });
          }).then(function () {
            ui.closeModal();
            toast('Thanks — your feedback was sent.', 'positive');
          }).catch(function (err) {
            send.disabled = false;
            send.textContent = 'Send feedback';
            toast(err.message || 'Could not send your feedback.', 'negative');
          });
        });
      },
    });
  }

  document.addEventListener('click', function (e) {
    if (!e.target.closest('[data-send-feedback]')) return;
    e.preventDefault();
    open();
  });

  window.TMAFeedback = { open: open };
})();
