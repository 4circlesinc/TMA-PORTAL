/*
 * Send feedback: a suggestion, an improvement, a bug or general feedback,
 * from anywhere in the portal. Opened by any [data-send-feedback] control
 * (the sidebar's profile block, the dashboard). It is read and answered
 * on the Feedback page.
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
        ui.field('Category', ui.select([{ value: '', label: 'Select a category' }].concat(
          CATEGORIES.map(function (c) { return { value: c[0], label: c[1] }; })), '', 'data-fb-category', 'Category')) +
        ui.field('Subject', ui.input({ placeholder: 'A short summary', attrs: ' data-fb-subject maxlength="200" autocomplete="off"' })) +
        ui.field('Description', ui.textarea({ attrs: 'rows="5" maxlength="5000" data-fb-description', placeholder: 'What happened, or what would you like to see?' })) +
        ui.field('Screenshot or file (optional)',
          '<label class="tma-feedback-attach"><input type="file" accept="image/*,application/pdf" data-fb-file hidden>' +
          '<img src="images/icons/phosphor/Paperclip.svg" alt="" width="16" height="16"><span data-fb-file-label>Attach a screenshot or PDF</span></label>') +
        '<div class="tma-portal-form-actions">' +
        ui.btn({ label: 'Cancel', variant: 'ghost', attrs: ' data-fb-cancel' }) +
        ui.btn({ label: 'Send feedback', attrs: ' data-fb-send' }) +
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
          send.querySelector('span').textContent = 'Sending…';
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
            send.querySelector('span').textContent = 'Send feedback';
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
