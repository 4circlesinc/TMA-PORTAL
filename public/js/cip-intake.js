/* TMA. CIP application intake (section 2–section 6)
 *
 * The form the firm actually files with: the government's own field set, in
 * the government's own order, so what is collected here is what gets
 * submitted. One page, like every other form in the hub, the reader fills
 * it top to bottom and sees the whole ask at once.
 *
 * Fields are keyed by the path the server validates them under —
 * `firstName`, `sponsor.firstName`, `dependents.2.dateOfBirth`. That is the
 * whole trick that lets one set of field helpers draw a main applicant, a
 * sponsor and any number of dependents: a 422 comes back keyed the same way,
 * so the server's objection lands on the exact control that caused it without
 * anything having to translate between the two.
 *
 * Three answers are never asked for. The region follows the country of
 * residence, the application number is minted server-side, and a qualified
 * dependent's number is computed from the dates of birth, the form shows all
 * three so the reader can see what the record will say without being invited
 * to contradict it.
 *
 * Uploads are real files on a multipart body, not base64 in JSON: a scanned
 * passport would grow by a third on the way and put the request through its
 * own size limit for nothing.
 */
(function () {
  'use strict';

  var ui = function () { return window.TMAPortalUI; };
  var MORPH = window.TMAMorph;

  var ICON = 'images/icons/phosphor/';
  /* 2 inches at 300dpi, the same floor App\Support\Cip\PassportPhoto keeps. */
  var PHOTO_MIN_PX = 600;
  /* Matches App\Support\Cip\PassportPhoto::MAX_BYTES. */
  var PHOTO_MAX_BYTES = 8 * 1024 * 1024;
  var MAX_DOCUMENT_MB = 10;
  /* Matches Intake::MAX_DOCUMENTS_PER_SLOT, the server is the authority.
     The Additional documents box is exempt on both sides: it takes as many
     files as there are (isOpenDocumentsPath). */
  var MAX_DOCUMENTS_PER_SLOT = 10;
  /* Matches Intake::UPLOADS_PER_REQUEST. PHP's max_file_uploads defaults to
     twenty and drops the rest of a request without a word, so scans go up
     this many at a time; the server refuses a request it did not get whole. */
  var MAX_UPLOADS_PER_REQUEST = 10;
  var MAX_DEPENDENTS = 20;
  /*
   * The document sections come from the requirement templates the admin
   * screen edits, the server sends them with the form options, so what this
   * wizard asks follows the settings without a deploy. Until the options
   * land, the section 2 trio stands in, which is also what an offline mount gets.
   *
   * Narrowed to one person when the caller says whose. Two templates carry a
   * condition the form can answer before the server ever sees the filing:
   * real_estate_only against the chosen investment, female_only against that
   * person's gender. Both are filtered live, as the answers change, because
   * the form is drawn once at the top and filled in afterwards.
   *
   * `prefix` is omitted where the caller wants the vocabulary rather than one
   * person's list — the validator's field names, for instance, which must
   * cover every control the form could draw.
   */
  function docFields(section, prefix) {
    var reqs = state.options && state.options.requirements;
    var list = reqs && reqs[section];
    if (!list || list.length === undefined) {
      list = section === 'principal'
        ? [
            { field: 'passportBioPage', key: 'passport_bio_page', label: 'Passport bio page', required: true, atFiling: true },
            { field: 'birthCertificate', key: 'birth_certificate', label: 'Birth certificate', required: true, atFiling: true },
          ]
        : [
            { field: 'passportBioPage', key: 'passport_bio_page', label: 'Passport bio page', required: true, atFiling: true },
            { field: 'birthCertificate', key: 'birth_certificate', label: 'Birth certificate', required: true, atFiling: true },
          ];
    }

    return list.filter(function (d) {
      if (d.realEstateOnly && state.draft.investmentType !== 'real_estate') return false;
      // Only when the caller named a person: with no gender to judge, the
      // field stays on the list rather than being hidden from everybody.
      if (d.femaleOnly && prefix !== undefined
        && String(state.draft[prefix + 'gender'] || '').toLowerCase() !== 'female') {
        return false;
      }

      return true;
    });
  }

  function requirementSections() {
    return ['principal', 'sponsor', 'spouse', 'dependent_under_16', 'dependent_16_over'];
  }

  function dependentCutoff() {
    return (state.options && state.options.dependentAgeCutoff) || 16;
  }

  /*
   * The day a dependant's age is measured on: the application's creation,
   * in UTC, which is how Intake and ApplicantType freeze the bracket. A
   * birthday while a draft sits open must not swap the checklist. A form
   * that has not been saved yet has no creation time, and today is that day.
   */
  function ageReference() {
    var raw = (state.record && state.record.createdAt) || state.createdAt || '';
    if (raw) {
      var parsed = new Date(raw);
      if (!isNaN(parsed.getTime())) return parsed;
    }

    return new Date();
  }

  function dependentAgeYears(dob) {
    if (!dob) return null;
    var parts = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(dob));
    if (!parts) return null;
    var ref = ageReference();
    var age = ref.getUTCFullYear() - Number(parts[1]);
    var month = ref.getUTCMonth() + 1 - Number(parts[2]);
    if (month < 0 || (month === 0 && ref.getUTCDate() < Number(parts[3]))) age -= 1;

    return age;
  }

  /* Which checklist a dependent owes, from the same facts the server uses. */
  function dependentSection(index) {
    var prefix = 'dependents.' + index + '.';
    if (state.draft[prefix + 'relationship'] === 'spouse') return 'spouse';
    var age = dependentAgeYears(state.draft[prefix + 'dateOfBirth']);
    if (age === null) return 'dependent_16_over';

    return age < dependentCutoff() ? 'dependent_under_16' : 'dependent_16_over';
  }

  /*
   * The words printed after a dependent's date of birth: "Under 16" or
   * "16 and over". Empty until the year looks like a birth year, so typing
   * 2 → 0002 does not flash a bracket, and empty for a spouse.
   */
  function dependentAgeBracketPhrase(dob) {
    if (!dobYearSettled(dob)) return '';
    var age = dependentAgeYears(dob);
    if (age === null) return '';
    var cutoff = dependentCutoff();

    return age < cutoff ? 'Under ' + cutoff : cutoff + ' and over';
  }

  function withDependentAgeBracket(title, dob) {
    var phrase = dependentAgeBracketPhrase(dob);

    return phrase ? title + ' — ' + phrase : title;
  }

  function dependentAgeBracketNote(dob) {
    var phrase = dependentAgeBracketPhrase(dob);
    if (!phrase) return '';

    return '<p class="tma-portal-note" data-cip-age-bracket>' +
      'This dependent is <strong>' + esc(phrase) + '</strong>.</p>';
  }

  function syncAddonTypeFromDob() {
    if (!isAddOnIntake()) return;
    if (state.draft.addonType === 'spouse') return;
    var phrase = dependentAgeBracketPhrase(state.draft.dateOfBirth);
    if (!phrase) return;
    var age = dependentAgeYears(state.draft.dateOfBirth);
    if (age === null) return;
    state.draft.addonType = age < dependentCutoff()
      ? 'dependent_under_16'
      : 'dependent_16_over';
  }

  function sectionForPath(path) {
    if (isAddOnIntake()) return addonSection();
    if (path.indexOf('sponsor.') === 0) return 'sponsor';
    var match = path.match(/^dependents\.(\d+)\./);
    if (match) return dependentSection(Number(match[1]));

    return 'principal';
  }

  /* Every list field either section carries, for the checks that need the
     full vocabulary rather than one section's. */
  function allDocFields() {
    var names = {};
    requirementSections().forEach(function (section) {
      docFields(section).forEach(function (d) { names[d.field] = true; });
    });

    return names;
  }

  /* One draft per mount, and one on the server behind it.
     A half-typed application used to live in this tab alone, so a closed
     laptop lost an afternoon of it. It is now saved as it is typed, keyed to
     the reader and the phase, and reopened the next time this form is opened
     on anything. See saveDraft() below for what is kept and what is not. */
  function emptyDraft() {
    return {
      providerId: '', firstName: '', lastName: '', gender: '',
      dateOfBirth: '', countryOfBirth: '', countryOfResidence: '',
      nationality: '', occupation: '', passportNumber: '',
      netWorth: '', email: '', emailNotifications: '1',
      investmentType: '', investmentTypeOther: '', sponsored: '',
      cipNumber: '', outcome: '', decided_at: '',
      parentCipNumber: '', parentCorNumber: '', parentApplicantName: '',
      addonType: '', relationship: '',
    };
  }

  var state = {
    draft: emptyDraft(),
    /* Chosen photos, keyed by the same path the server validates. Kept apart
       from the draft because a File cannot be re-rendered into an attribute
       the way a string can. */
    files: {},
    /* Each photo as it was chosen, by the same path: what the adjuster cuts
       from, so adjusting twice does not soften the picture twice. */
    originals: {},
    /* How each of those was last adjusted, so the dialog reopens there. */
    adjusted: {},
    /* Chosen documents, a LIST per path, because a requirement can be
       answered with more than one scan. Kept apart from `files` so nothing
       has to ask whether the value at a path is one file or several. */
    documents: {},
    /* Data URLs for the photo previews only, display, never the payload. */
    previews: {},
    /* Paths the server already holds a file for, when editing. An answer that
       is already filed is answered, the control asks for a replacement, and
       the check below stops demanding one. */
    filed: {},
    /* name:size of files a successful draft save already stored, per path.
       The next autosave sends only what is not in here, so a page added
       later goes up on its own and a scan already kept is not posted again. */
    savedFiles: {},
    /* Per-slot status from the server, whether a filed answer may be replaced
       here or only through Upload new version in the file viewer. */
    filedMeta: {},
    /* The application being edited, or null when this is a new one. */
    applicationId: null,
    /* When this application was created, once a row exists. Age brackets
       are measured against it. Null until the first save of a new filing. */
    createdAt: null,
    /* The draft row the autosave just created, when this form was opened as
       a new filing. Not `applicationId`: that would send Add to the edit
       URL and leave the row at Draft. Filing still posts to create, and
       names this row so the photo already kept on it counts as answered. */
    draftId: null,
    /* pre_approval, post_approval or add_on for a new filing; null when editing. */
    phase: 'pre_approval',
    /* Granted parent resolved from CIP + COR on an Add-On filing. */
    parent: null,
    parentError: '',
    openAddOn: null,
    /* Typeahead under the Add-On CIP number field. Kept off the draft so a
       re-render does not have to invent the open menu from saved answers. */
    parentSuggest: { items: [], open: false, active: -1, seq: 0 },
    parentSuggestTimer: null,
    /* The filed record the form was opened on. Kept so a save that has to be
       parked offline can say what the record will look like once it lands. */
    record: null,
    /* How many dependent blocks are on the page. The rows themselves live in
       the draft under dependents.N.*, so removing one has to close the gap. */
    dependents: 0,
    options: null,
    loading: false,
    error: '',
    saving: false,
    errors: {},
    onDone: null,
    /* Minted once per new filing. A retry after a timeout repeats this key,
       and the server answers with the application the first attempt already
       created instead of numbering a second one. */
    submissionKey: null,
    /* An administrator said "file it anyway" to the duplicate warning. */
    allowDuplicate: false,
    /* The reader was warned that this CIP number is not in the portal and
       chose to file the Add-On anyway. Cleared when the number changes. */
    allowUnmatchedParent: false,
    /* ── the autosave ──────────────────────────────────────────────
       New filings only. Editing a filed application is deliberately not
       autosaved: a resumed edit would lay hours-old answers over a record
       that has moved on, and there is no version of that a reader can check. */
    /* Pending timer, so typing saves once when it pauses rather than per key. */
    draftTimer: null,
    /* A save is in flight; another waits for it rather than racing it. */
    draftSaving: false,
    /* Something changed while that one was in flight. */
    draftDirty: false,
    /* What was last sent, so an unchanged form does not re-post every few
       seconds for the life of the page. */
    draftSent: '',
    /* When the server last acknowledged, for the line under the toolbar. */
    draftSavedAt: null,
    /* The autosave is off after a failure the reader can do nothing about,
       and after filing. Silence is the promise: a form that says "Saved" and
       is not is worse than one that never claimed to be. */
    draftOff: false,
    /* A draft was found and put back. Drives the notice at the top. */
    draftResumed: false,
    /* Save as draft was pressed while a silent save was already in flight,
       so the answer that save gets is owed to the reader. */
    draftAnnounce: false,
  };

  function esc(s) { return ui().esc(s); }

  /* ── what the form owes before it can be filed ─────────────────────
     Mirrors App\Support\Cip\Intake::rules, the server is the authority,
     this only spares the reader a round trip to find out. */
  var PERSON_FIELDS = ['firstName', 'lastName', 'gender', 'dateOfBirth',
    'countryOfBirth', 'countryOfResidence', 'occupation', 'passportNumber'];

  var LABELS = {
    providerId: 'Service provider', firstName: 'First name', lastName: 'Last name',
    gender: 'Gender', dateOfBirth: 'Date of birth', countryOfBirth: 'Country of birth',
    countryOfResidence: 'Country of residence', occupation: 'Occupation',
    passportNumber: 'Passport number', passportPhoto: 'Passport photo',
    netWorth: 'Net worth (USD)', email: 'Email address',
    emailNotifications: 'Email notifications',
    passportBioPage: 'Passport bio page', birthCertificate: 'Birth certificate',
    investmentType: 'Investment type', investmentTypeOther: 'Specify investment type',
    enterpriseCategory: 'Enterprise category',
    sponsored: 'Sponsored', relationship: 'Relationship',
    cipNumber: 'CIP application number',
    outcome: 'Decision',
    decided_at: 'Decision date',
    decision_note: 'Decision notes',
    decision_letter: 'Decision letter',
    internalNumber: 'Application number',
    parentCipNumber: 'Main application CIP number',
    parentCorNumber: 'Certificate of Registration (COR) number',
    parentApplicantName: 'Main applicant name',
    addonType: 'Add-On type',
    nationality: 'Nationality',
  };

  /* The label for a path: the template's wording where there is one, else
     the built-in map. The last segment names the field. */
  function labelFor(path) {
    var tail = path.split('.').pop();
    var fromTemplate = null;
    docFields(sectionForPath(path)).forEach(function (d) { if (d.field === tail) fromTemplate = d.label; });
    if (isAddOnIntake() && tail === 'relationship') return 'Relationship to Main Applicant';
    if (isAddOnIntake() && tail === 'parentApplicantName') return 'Main Applicant Name';
    if (/additionalDocumentG[123]Name$/.test(tail)) return 'Document name';

    if (isGSeriesPath(path)) {
      var named = String(state.draft[gNamePath(path)] || '').trim();
      var prefix = (fromTemplate || '').split(' - ')[0] || tail.replace(/^additionalDocument/, 'G');
      if (named) return prefix + ' - ' + named;
    }

    return fromTemplate || LABELS[tail] || tail;
  }

  function isGSeriesPath(path) {
    return /additionalDocumentG[123]$/.test(String(path || ''));
  }

  /*
   * The open Additional documents box, which every person carries.
   *
   * Every other drop box holds one answer, so it closes once it is filled and
   * a replacement has to go through the file viewer. This one is a drawer, not
   * an answer: it takes the papers no checklist named, as many as there are,
   * so it stays open after the first and each file keeps its own name. Note
   * the G-series (additionalDocumentG1) is a different thing entirely and does
   * not match here.
   */
  function isOpenDocumentsPath(path) {
    return /(^|\.)additionalDocuments$/.test(String(path || ''));
  }

  function gNamePath(path) {
    return path + 'Name';
  }

  function sponsored() { return String(state.draft.sponsored) === '1'; }

  function photoRequiredFor(path) {
    var settings = state.options && state.options.photoRequired;
    if (path === 'passportPhoto') {
      if (isAddOnIntake()) {
        var section = addonSection();
        return settings ? !!settings[section] : true;
      }
      return settings ? !!settings.principal : true;
    }

    if (path === 'sponsor.passportPhoto') {
      return sponsored() && (settings ? !!settings.sponsor : true);
    }

    var match = path.match(/^dependents\.(\d+)\.passportPhoto$/);
    if (match) {
      var section = dependentSection(Number(match[1]));
      return !!(settings && settings[section]);
    }

    return false;
  }

  /* A face on the control is an answer. The File can be gone after Morph
     rebuilds the input, and a reopened draft has a URL rather than a File;
     either way demanding the field again is the form showing the picture
     and calling it missing. */
  function photoChosen(path) {
    if (state.files[path] || state.filed[path] || state.previews[path]) return true;
    // A scan already sitting on the slot is an answer, even when this form
    // never held the File. The checklist and a reopened draft both describe
    // it that way. Update required still wants a new file.
    var meta = state.filedMeta[path];

    return !!(meta && meta.status !== 'update_required' && (meta.uploaded || meta.fileId));
  }

  /* Copy bytes out of the file picker before Morph tears the input down.
     Keeping the input's own File leaves WebKit sending an empty upload,
     which Laravel treats as "the field is required" while the preview —
     already read into a data URL — is still on screen. */
  function keepFile(file) {
    if (!file) return null;
    try {
      return new File([file.slice(0, file.size, file.type || '')], file.name || 'upload', {
        type: file.type || 'application/octet-stream',
        lastModified: file.lastModified || Date.now(),
      });
    } catch (err) {
      return file;
    }
  }

  function blobFromDataUrl(dataUrl, name) {
    var match = String(dataUrl || '').match(/^data:([^;]+);base64,(.+)$/);
    if (!match) return null;
    var binary = atob(match[2]);
    var bytes = new Uint8Array(binary.length);
    for (var i = 0; i < binary.length; i++) bytes[i] = binary.charCodeAt(i);
    var type = match[1] || 'image/jpeg';
    var ext = type.indexOf('png') !== -1 ? 'png' : (type.indexOf('webp') !== -1 ? 'webp' : 'jpg');
    try {
      return new File([bytes], name || ('photo.' + ext), { type: type });
    } catch (err) {
      return new Blob([bytes], { type: type });
    }
  }

  /*
   * Photos drawn from an address (a reopened draft, a person's stored
   * picture) that this form holds no bytes for and the server has not
   * filed. parts() cannot send an address, so the filing went without the
   * photo and came back "required" beside the face; Adjust photo only
   * "fixed" it because the adjuster downloads the picture first.
   */
  function addressOnlyPhotos() {
    state.photoUrlTried = state.photoUrlTried || {};
    return Object.keys(state.previews).filter(function (path) {
      var src = state.previews[path];
      return /passportPhoto$/.test(path) && src && !/^data:/.test(src) &&
        !state.files[path] && !state.filed[path] && state.photoUrlTried[path] !== src;
    });
  }

  /* Download those photos into Files, then carry on. A failed download leaves the slot as it was. */
  function adoptPhotoUrls(paths, done) {
    Promise.all(paths.map(function (path) {
      var src = state.previews[path];
      state.photoUrlTried[path] = src;
      return fetch(src, { credentials: 'same-origin' }).then(function (res) {
        return res.ok ? res.blob() : null;
      }).then(function (blob) {
        if (!blob || !/^image\//.test(blob.type || '')) return;
        var ext = blob.type.indexOf('png') !== -1 ? 'png' : (blob.type.indexOf('webp') !== -1 ? 'webp' : 'jpg');
        state.files[path] = new File([blob], 'passport-photo.' + ext, { type: blob.type });
      }).catch(function () { /* the server will say what is missing */ });
    })).then(done);
  }

  /*
   * The server says a photo is required that this form is showing. Whatever
   * the form believed was already saved (an autosave, a draft's preview), it
   * is sent again: forget it was "saved" and let parts() carry the bytes.
   */
  function resendShownPhotos(errors) {
    var again = false;
    Object.keys(errors || {}).forEach(function (path) {
      if (!/passportPhoto$/.test(path)) return;
      if (!state.files[path] && !state.previews[path]) return;
      if (state.savedFiles) delete state.savedFiles[path];
      state.filed[path] = false;
      if (state.photoUrlTried) delete state.photoUrlTried[path];
      again = true;
    });

    return again;
  }

  /* Every path this form must have an answer for, given what it now says. */
  function requiredPaths() {
    if (isAddOnIntake()) {
      var addOnPaths = ['parentApplicantName', 'parentCipNumber',
        'addonType', 'firstName', 'lastName', 'dateOfBirth', 'nationality',
        'countryOfResidence', 'relationship', 'passportNumber'];
      // COR is only owed when the confirmed parent already has one on file —
      // otherwise the certificate was never staged and the field stays blank.
      if (parentCorRequired()) addOnPaths.splice(2, 0, 'parentCorNumber');
      // Staff with more than one firm must name which one; a fixed firm is
      // already on the draft. Filing still inherits the parent's provider,
      // but Save as draft needs one up front to mint the row.
      if (isFiling() && !(state.options && state.options.providerFixed)) {
        addOnPaths.unshift('providerId');
      }
      return addOnPaths;
    }

    var paths = ['providerId'].concat(PERSON_FIELDS)
      .concat(['investmentType', 'sponsored']);

    // A new post-approval file, including one saved as a draft and reopened,
    // records the Unit's decision before anything else. A filed edit does
    // not ask again: the decision is already on the row.
    if (asksOpeningDecision()) paths.push('cipNumber', 'outcome', 'decided_at');

    if (sponsored()) {
      paths = paths.concat(PERSON_FIELDS.map(function (f) { return 'sponsor.' + f; }));
    }

    for (var i = 0; i < state.dependents; i++) {
      paths = paths.concat(['firstName', 'lastName', 'dateOfBirth', 'relationship']
        .map(function (f) { return 'dependents.' + i + '.' + f; }));
    }

    return paths;
  }

  /* Files are required in their own right, an empty one is not a blank
     string, so it cannot be checked the same way. */
  function requiredFiles() {
    var paths = [];
    if (isAddOnIntake()) {
      if (photoRequiredFor('passportPhoto')) paths.push('passportPhoto');
      return paths;
    }
    if (asksOpeningDecision()) paths.push('decision_letter');
    if (photoRequiredFor('passportPhoto')) paths.push('passportPhoto');
    if (photoRequiredFor('sponsor.passportPhoto')) paths.push('sponsor.passportPhoto');
    for (var i = 0; i < state.dependents; i++) {
      var photoPath = 'dependents.' + i + '.passportPhoto';
      if (photoRequiredFor(photoPath)) paths.push(photoPath);
    }

    return paths;
  }

  /* The requirements that take a list, and must have at least one. */
  function requiredDocuments() {
    var paths = [];
    var add = function (section, prefix) {
      docFields(section, prefix).forEach(function (d) {
        if (d.required) paths.push(prefix + d.field);
      });
    };

    if (isAddOnIntake()) {
      add(addonSection(), '');
      return paths;
    }

    add('principal', '');
    if (sponsored()) add('sponsor', 'sponsor.');
    for (var i = 0; i < state.dependents; i++) {
      add(dependentSection(i), 'dependents.' + i + '.');
    }

    return paths;
  }

  function todayLocal() {
    var d = new Date();
    var mm = String(d.getMonth() + 1);
    var dd = String(d.getDate());
    if (mm.length < 2) mm = '0' + mm;
    if (dd.length < 2) dd = '0' + dd;
    return d.getFullYear() + '-' + mm + '-' + dd;
  }

  /* Native date inputs treat each year digit as a finished year. 0002 is
     not a birth year; 2004 is. */
  function dobYearSettled(value) {
    return parseInt(String(value || '').slice(0, 4), 10) >= 1900;
  }

  /* Sponsor and dependent gaps name the person. "Oath of Allegiance is
     required" on its own reads as the main applicant's copy, which is
     already filed, while a dependent's copy is the one still open. */
  function owned(path, sentence) {
    if (String(path).indexOf('sponsor.') === 0) return 'Sponsor: ' + sentence;
    var match = String(path).match(/^dependents\.(\d+)\./);
    if (match) return 'Dependent ' + (Number(match[1]) + 1) + ': ' + sentence;

    return sentence;
  }

  /* A required scan already on the form or already on the slot. */
  function documentSatisfied(path) {
    var files = state.documents[path];
    if (files && files.length) return true;
    if (state.filed[path]) return true;
    var meta = state.filedMeta[path];

    return !!(meta && meta.status !== 'update_required' && (meta.uploaded || meta.fileId));
  }

  function missing() {
    var found = {};

    requiredPaths().forEach(function (path) {
      var value = String(state.draft[path] || '').trim();
      if (value === '') {
        found[path] = owned(path, labelFor(path) + ' is required');
        return;
      }
      // Same rule as Intake::rules `before:today`. Not enforced with min/max
      // on the input — those reject year digits while 2004 is still 0002.
      if (/dateOfBirth$/.test(path) && value >= todayLocal()) {
        found[path] = owned(path, 'A date of birth has to be in the past.');
      }
    });

    // Pack scans gate Add, not Save on a file already on record. Outstanding
    // rows stay on the checklist; sending one on an edit still files it.
    if (!packageLocked() && isFiling()) {
      requiredFiles().forEach(function (path) {
        if (photoChosen(path)) return;
        found[path] = path === 'decision_letter'
          ? 'Upload the decision letter as a PDF.'
          : owned(path, labelFor(path) + ' is required');
      });

      requiredDocuments().forEach(function (path) {
        if (!documentSatisfied(path)) {
          found[path] = owned(path, labelFor(path) + ' is required');
        }
      });
    }

    if (state.draft.investmentType === 'other'
      && String(state.draft.investmentTypeOther || '').trim() === '') {
      found.investmentTypeOther = 'Say which investment type this is';
    }

    if (state.draft.investmentType === 'enterprise_project'
      && String(state.draft.investmentTypeOther || '').trim() === '') {
      found.investmentTypeOther = 'Choose an enterprise category';
    }

    return found;
  }

  function regionFor(country) {
    var list = (state.options && state.options.countries) || [];
    for (var i = 0; i < list.length; i++) if (list[i].value === country) return list[i].region;
    return '';
  }

  function providerName(id) {
    var list = (state.options && state.options.providers) || [];
    for (var i = 0; i < list.length; i++) if (list[i].id === id) return list[i].name;
    return '';
  }

  /*
   * Who is qualified dependent number what.
   *
   * Drawn, not asked: section 5 numbers qualified dependents by age and the server
   * computes the same order on save. Showing it here means the reader sees
   * the answer the record will hold rather than discovering it afterwards.
   */
  function ordinals() {
    var rows = [];
    for (var i = 0; i < state.dependents; i++) {
      if (state.draft['dependents.' + i + '.relationship'] !== 'qualified_dependent') continue;
      var dob = state.draft['dependents.' + i + '.dateOfBirth'];
      if (!dob) continue;
      rows.push({ index: i, dob: dob });
    }

    // Youngest first, the later the date of birth, the lower the number.
    rows.sort(function (a, b) { return a.dob < b.dob ? 1 : a.dob > b.dob ? -1 : 0; });

    var out = {};
    rows.forEach(function (row, n) { out[row.index] = n + 1; });

    return out;
  }

  /* ── fields ────────────────────────────────────────────────────── */

  function fieldError(path) {
    var msg = state.errors[path];
    return msg ? '<span class="tma-portal-field__error">' + esc(msg) + '</span>' : '';
  }

  /*
   * Whether this control is one the form will not file without.
   *
   * Read from the same lists {@see missing} checks rather than a flag passed
   * in beside each field, so a mark can never promise something the check
   * does not enforce. It follows the form as it changes: a sponsor's fields
   * are required only once Sponsored is Yes, "Specify investment type" only
   * once Other is picked, and "Enterprise category" only once Enterprise
   * Project is. Document Requirements settings decide which
   * uploads carry an asterisk and gate Add — for the applicant, the sponsor,
   * and every dependent on the form. Save as draft does not ask for them.
   */
  /*
   * Is the submitted package frozen?
   *
   * This is the document question: once confirm stamps locked_at, the scans
   * the Unit was handed cannot be replaced from here, and that never changes.
   */
  function packageLocked() {
    return !!(state.record && state.record.locked);
  }

  /*
   * Are this person's DETAILS frozen too?
   *
   * They used to be the same question, and that was wrong. The freeze exists
   * to protect the package that went to the Unit — the scans — and it was
   * quietly also freezing every name, date and passport number on the file.
   * On a post-approval file that left the firm with no way to correct a
   * misspelt name at all: every control on Edit application rendered as
   * static text, whatever the reader's permission.
   *
   * So the server says who may edit the people (canEditPeople), and that
   * answer overrides the freeze for fields only. Documents keep asking
   * packageLocked() and stay exactly as frozen as they were.
   */
  function fieldsLocked() {
    if (state.record && state.record.canEditApplication === false) return true;
    if (state.record && state.record.canEditPeople) return false;

    return packageLocked();
  }

  function isRequired(path) {
    if (fieldsLocked()) return false;
    if (path === 'investmentTypeOther') {
      return state.draft.investmentType === 'other'
        || state.draft.investmentType === 'enterprise_project';
    }

    return requiredPaths().indexOf(path) !== -1
      || requiredFiles().indexOf(path) !== -1
      || requiredDocuments().indexOf(path) !== -1;
  }

  /* A label, and the mark if there is one. Hidden from screen readers, which
     are told by aria-required on the control itself. */
  function fieldLabel(path, text) {
    return '<span class="tma-portal-field__label">' + esc(text) +
      (isRequired(path)
        ? '<span class="tma-portal-field__required" aria-hidden="true">*</span>'
        : '') +
      '</span>';
  }

  function requiredAttr(path) {
    return isRequired(path) ? ' aria-required="true"' : '';
  }

  /* Money is typed as $20,000 but stored as plain digits (20000). */
  function isMoneyPath(path) {
    return /(^|\.)netWorth$/.test(String(path || ''));
  }

  function groupThousands(value) {
    var digits = String(value == null ? '' : value).replace(/\D/g, '');

    if (!digits) return '';

    return '$' + digits.replace(/^0+(?=\d)/, '').replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  }

  /* Re-group what is in the box, keeping the caret after the same digit. */
  function formatMoneyInput(el) {
    var caret = typeof el.selectionStart === 'number' ? el.selectionStart : el.value.length;
    var digitsBefore = el.value.slice(0, caret).replace(/\D/g, '').length;
    var next = groupThousands(el.value);
    if (next !== el.value) el.value = next;
    var pos = 0;
    for (var seen = 0; pos < next.length && seen < digitsBefore; pos++) {
      if (/\d/.test(next[pos])) seen++;
    }
    if (next && pos < 1) pos = 1; // never before the dollar sign
    try { el.setSelectionRange(pos, pos); } catch (err) {}

    return next.replace(/\D/g, '');
  }

  function isNamePath(path) {
    return /(^|\.)(firstName|lastName|parentApplicantName)$/.test(String(path || ''));
  }

  function upperName(value) {
    return String(value == null ? '' : value).toLocaleUpperCase();
  }

  function forceUpperInput(el) {
    if (!el) return;
    var start = el.selectionStart;
    var end = el.selectionEnd;
    var prev = el.value;
    var next = upperName(prev);
    if (next === prev) return;
    el.value = next;
    if (typeof start === 'number' && typeof el.setSelectionRange === 'function') {
      var delta = next.length - prev.length;
      try { el.setSelectionRange(Math.max(0, start + delta), Math.max(0, end + delta)); } catch (err) {}
    }
  }

  function lockedField(path, shown, opts) {
    opts = opts || {};
    var display = isNamePath(path) ? upperName(shown) : shown;
    return '<div class="tma-portal-field tma-portal-field--locked' +
      (isNamePath(path) ? ' tma-portal-field--name' : '') + '">' +
      '<span class="tma-portal-field__label">' + esc(opts.label || labelFor(path)) + '</span>' +
      '<p class="tma-portal-field__static">' + esc(display || '—') + '</p>' +
      '</div>';
  }

  function selectShown(path, options) {
    var value = String(state.draft[path] || '');
    for (var i = 0; i < options.length; i++) {
      if (String(options[i].value) === value) return options[i].label;
    }
    return value;
  }

  function textField(path, opts) {
    opts = opts || {};
    if (path === 'parentCipNumber') return parentCipField(opts);
    var name = isNamePath(path);
    var money = isMoneyPath(path);
    var shown = name ? upperName(state.draft[path] || '')
      : money ? groupThousands(state.draft[path]) : (state.draft[path] || '');
    if (fieldsLocked()) return lockedField(path, shown, opts);
    // Keyed by path for the same reason selectField is: a row that grows or
    // loses a field must not hand one control's wired handler to another.
    return '<label class="tma-portal-field' + (state.errors[path] ? ' is-invalid' : '') +
      (name ? ' tma-portal-field--name' : '') + '"' +
      ' data-key="field:' + esc(path) + '">' +
      fieldLabel(path, opts.label || labelFor(path)) +
      '<input class="tma-portal-input' + (name ? ' tma-portal-input--name' : '') + '"' +
      ' type="' + (money ? 'text' : (opts.type || 'text')) + '"' +
      (money ? ' inputmode="numeric"' : '') +
      ' data-key="input:' + esc(path) + '"' +
      ' data-cip-field="' + esc(path) + '"' +
      ' value="' + esc(shown) + '"' +
      (opts.placeholder ? ' placeholder="' + esc(opts.placeholder) + '"' : '') +
      (opts.max ? ' max="' + esc(opts.max) + '"' : '') +
      (name ? ' autocapitalize="characters" spellcheck="false"' : '') +
      requiredAttr(path) +
      ' autocomplete="off">' +
      fieldError(path) +
      '</label>';
  }

  function normalizeCipNumber(value) {
    return String(value || '').toLowerCase().replace(/[\s\-]+/g, '');
  }

  function parentCipFound() {
    if (!state.parent || !state.parent.cipNumber) return false;

    return normalizeCipNumber(state.parent.cipNumber) ===
      normalizeCipNumber(state.draft.parentCipNumber);
  }

  /* COR is owed only when a matched parent already carries one. An unmatched
     CIP is still allowed through — detection is a courtesy, not a gate. */
  function parentCorRequired() {
    if (!parentCipFound()) return false;

    return !!(state.parent && String(state.parent.corNumber || '').trim());
  }

  function parentFoundTick() {
    return '<span class="tma-portal-cip-lookup__tick" title="Application found" aria-hidden="true">' +
      '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 256 256" width="18" height="18" fill="currentColor">' +
      '<path d="M173.66,98.34a8,8,0,0,1,0,11.32l-56,56a8,8,0,0,1-11.32,0l-24-24a8,8,0,0,1,11.32-11.32L112,148.69l50.34-50.35A8,8,0,0,1,173.66,98.34ZM232,128A104,104,0,1,1,128,24,104.11,104.11,0,0,1,232,128Zm-16,0a88,88,0,1,0-88,88A88.1,88.1,0,0,0,216,128Z"/>' +
      '</svg></span>';
  }

  function parentSuggestFace(item) {
    var photo = item && item.photo;
    if (photo) {
      return '<img class="tma-portal-cip-suggest__face" src="' + esc(photo) +
        '" alt="" width="32" height="32">';
    }

    var name = (item && item.applicantName) || '';
    var initials = name.replace(/[^A-Za-z0-9]+/g, ' ').trim().split(/\s+/)
      .filter(Boolean).slice(0, 2).map(function (part) {
        return part.charAt(0).toUpperCase();
      }).join('') || '?';

    return '<span class="tma-portal-cip-suggest__face tma-portal-cip-suggest__face--initial" aria-hidden="true">' +
      esc(initials) + '</span>';
  }

  function parentSuggestRowHtml(item, active) {
    var label = (item.cipNumber || '') +
      (item.applicantName ? ' — ' + item.applicantName : '');
    var meta = item.corNumber
      ? 'COR ' + item.corNumber + (item.statusLabel ? ' · ' + item.statusLabel : '')
      : (item.statusLabel || '');

    return parentSuggestFace(item) +
      '<span class="tma-portal-cip-suggest__text">' +
      '<span class="tma-portal-cip-suggest__label">' + esc(label) + '</span>' +
      (meta ? '<span class="tma-portal-cip-suggest__meta">' + esc(meta) + '</span>' : '') +
      '</span>';
  }

  /*
   * The CIP number field on an Add-On filing. Typing opens a short list of
   * granted parents so the reader can confirm the file; a tick says the
   * typed number already resolves to one.
   */
  function parentCipField(opts) {
    opts = opts || {};
    var shown = state.draft.parentCipNumber || '';
    if (fieldsLocked()) return lockedField('parentCipNumber', shown, opts);
    var found = parentCipFound();
    var suggest = state.parentSuggest || { items: [], open: false, active: -1 };
    var menu = '';
    if (suggest.open && suggest.items && suggest.items.length) {
      menu = '<ul class="tma-portal-cip-suggest" role="listbox" data-cip-parent-suggest>' +
        suggest.items.map(function (item, i) {
          return '<li role="option"' +
            (i === suggest.active ? ' aria-selected="true" class="is-active"' : '') +
            ' data-cip-parent-pick="' + esc(String(i)) + '">' +
            parentSuggestRowHtml(item, i === suggest.active) +
            '</li>';
        }).join('') +
        '</ul>';
    }

    return '<div class="tma-portal-field tma-portal-field--cip-lookup' +
      (state.errors.parentCipNumber ? ' is-invalid' : '') +
      (found ? ' is-found' : '') + '">' +
      fieldLabel('parentCipNumber', opts.label || labelFor('parentCipNumber')) +
      '<div class="tma-portal-cip-lookup">' +
      '<div class="tma-portal-cip-lookup__control">' +
      '<input class="tma-portal-input" type="text"' +
      ' data-cip-field="parentCipNumber" data-cip-parent-cip' +
      ' value="' + esc(shown) + '"' +
      (opts.placeholder ? ' placeholder="' + esc(opts.placeholder) + '"' : '') +
      ' aria-autocomplete="list" aria-expanded="' + (suggest.open ? 'true' : 'false') + '"' +
      requiredAttr('parentCipNumber') +
      ' autocomplete="off" spellcheck="false">' +
      (found ? parentFoundTick() : '') +
      '</div>' +
      menu +
      '</div>' +
      fieldError('parentCipNumber') +
      '</div>';
  }

  function selectField(path, options, placeholder, opts) {
    opts = opts || {};
    if (fieldsLocked()) return lockedField(path, selectShown(path, options), opts);
    var list = [{ value: '', label: placeholder }].concat(options);
    /*
     * data-key names which field this is, so Morph pairs controls by identity
     * rather than by position.
     *
     * Every select in a row carries the same data attributes, so a row that
     * grows a field in the middle looked to Morph like the ones after it had
     * simply changed. It reused the node — and its wired change handler — for
     * a different field: picking Enterprise Project inserts the category
     * select before Sponsored, so Sponsored's node became the category box
     * and every category pick ran Sponsored's handler. The answer went into
     * the wrong draft field and the re-render drew the category empty again,
     * which read on screen as a select that refused to hold an answer.
     */
    return '<label class="tma-portal-field' + (state.errors[path] ? ' is-invalid' : '') + '"' +
      ' data-key="field:' + esc(path) + '">' +
      fieldLabel(path, opts.label || labelFor(path)) +
      '<select class="tma-portal-select" data-key="select:' + esc(path) + '"' +
      ' data-cip-field="' + esc(path) + '"' + requiredAttr(path) + '>' +
      list.map(function (o) {
        return '<option value="' + esc(o.value) + '"' +
          (String(state.draft[path]) === String(o.value) ? ' selected' : '') + '>' +
          esc(o.label) + '</option>';
      }).join('') +
      '</select>' + fieldError(path) +
      '</label>';
  }

  /* The client form's photo control, wearing the passport photo's rules. The
     same component so a person's picture is added the way every other
     person's is; only the constraint is different, and the constraint is the
     one thing worth saying out loud. The --passport modifier is the size:
     here the photo IS the document being filed, so the control is big enough
     to judge the scan on, not an avatar disc. */
  function photoField(path) {
    var preview = state.previews[path];
    // Keyed by the field path so a re-render cannot reuse the main
    // applicant's photo node for a dependent, or one child for another.
    var key = ' data-key="cip-photo:' + esc(path) + '"';
    if (fieldsLocked() || packageLocked()) {
      return '<div class="tma-dash__clients-photo tma-dash__clients-photo--passport is-locked"' + key + '>' +
        fieldLabel(path, labelFor(path)) +
        '<div class="tma-dash__clients-photo-wrap">' +
        '<div class="tma-dash__clients-photo-btn"' +
        (preview ? ' data-has-image="true"' : '') + '>' +
        '<img src="' + ICON + 'User.svg" alt="" class="tma-dash__clients-photo-placeholder" width="120" height="120">' +
        '<img alt="" class="tma-dash__clients-photo-preview" width="360" height="360"' +
        (preview ? ' src="' + esc(preview) + '"' : '') + '>' +
        '</div></div></div>';
    }
    return '<div class="tma-dash__clients-photo tma-dash__clients-photo--passport' +
      (state.errors[path] ? ' is-invalid' : '') + '"' + key + '>' +
      fieldLabel(path, labelFor(path)) +
      '<input type="file" accept="image/jpeg,image/png,image/webp"' +
      ' class="tma-dash__clients-photo-input" data-cip-photo="' + esc(path) + '" aria-hidden="true">' +
      '<div class="tma-dash__clients-photo-wrap">' +
      '<button type="button" class="tma-dash__clients-photo-btn"' +
      (preview ? ' data-has-image="true"' : '') + ' data-cip-photo-btn="' + esc(path) + '">' +
      '<img src="' + ICON + 'User.svg" alt="" class="tma-dash__clients-photo-placeholder" width="120" height="120">' +
      '<img alt="" class="tma-dash__clients-photo-preview" width="360" height="360"' +
      (preview ? ' src="' + esc(preview) + '"' : '') + '>' +
      '</button>' +
      '<button type="button" class="tma-dash__clients-photo-remove"' +
      ' data-cip-photo-remove="' + esc(path) + '" aria-label="Remove photo">' +
      '<img src="' + ICON + 'Xcircle.svg" alt="" class="tma-dash__clients-photo-remove-icon" width="20" height="20">' +
      '</button></div>' +
      // Offered once there is a photo to adjust: straighten, turn, zoom and
      // reposition it inside the 2×2 square it has to be.
      (preview && window.TMAPhotoAdjuster
        ? '<button type="button" class="tma-no-data__btn tma-portal-btn--ghost tma-dash__clients-photo-adjust"' +
          ' data-cip-photo-adjust="' + esc(path) + '">Adjust photo</button>'
        : '') +
      '<p class="tma-dash__clients-photo-hint">2×2 inches, square, ' +
      PHOTO_MIN_PX + '×' + PHOTO_MIN_PX + ' pixels or larger.</p>' +
      fieldError(path) +
      '</div>';
  }

  /*
   * A scan, dropped or chosen, and there can be more than one.
   *
   * One requirement is not one sheet of paper: a bio page is often a
   * passport's two pages, a birth certificate arrives with its translation.
   * So the zone keeps saying "drop a file here" after the first, and what has
   * been chosen is listed under it rather than replacing the prompt, the way
   * to add a second must not disappear the moment there is a first.
   *
   * No preview: a reader recognises a document by its filename and its kind,
   * and rendering the first page of a PDF here would be a viewer rather than a
   * form control. The whole zone is the button, so the target for a dropped
   * file and the target for a click are the same shape, a drop area that is
   * smaller than it looks is worse than none.
   */
  function documentHelp(path) {
    var tail = path.split('.').pop();
    var help = '';
    docFields(sectionForPath(path)).forEach(function (d) {
      if (d.field === tail && d.help) help = d.help;
    });

    return help ? '<p class="tma-portal-drop__meta">' + esc(help) + '</p>' : '';
  }

  function documentField(path) {
    var files = state.documents[path] || [];
    var meta = state.filedMeta[path];
    var packageFrozen = packageLocked();
    var locked = packageFrozen
      || (!isOpenDocumentsPath(path) && meta && meta.uploaded && meta.status !== 'update_required');
    var updateReason = meta && meta.status === 'update_required' && meta.updateReason
      ? '<p class="tma-portal-drop__update-reason"><strong>Update required.</strong> ' +
        esc(meta.updateReason) + '</p>'
      : '';

    if (locked) {
      var lockedFile = meta && meta.fileId
        ? '<button type="button" class="tma-portal-drop__file tma-portal-drop__file--locked" data-cip-open-file="' + esc(meta.fileId) + '">' +
          '<img class="tma-portal-drop__file-icon" src="' + esc(fileIcon(meta.fileName || '')) + '" alt="" width="20" height="20">' +
          '<span class="tma-portal-drop__file-name">' + esc(meta.fileName || 'Filed document') + '</span>' +
          (meta.fileSize ? '<span class="tma-portal-drop__file-size">' + esc(fileSize(meta.fileSize)) + '</span>' : '') +
          '</button>'
        : '';
      return '<div class="tma-portal-drop' + (meta && meta.uploaded ? ' is-filled' : '') + ' is-locked' +
        (state.errors[path] ? ' is-invalid' : '') + '">' +
        fieldLabel(path, labelFor(path)) +
        documentHelp(path) +
        lockedFile +
        '<p class="tma-portal-drop__locked-note">' +
        (packageFrozen
          ? (meta && meta.uploaded
            ? 'This document is part of the confirmed original package and cannot be replaced.'
            : 'No file was filed in this slot.')
          : 'Filed and in ' +
            esc((meta && meta.statusLabel) || 'application review') +
            '. Use <strong>Upload new version</strong> in the file viewer to replace.') +
        '</p>' +
        fieldError(path) +
        '</div>';
    }

    return '<div class="tma-portal-drop' + (state.errors[path] ? ' is-invalid' : '') +
      (files.length ? ' is-filled' : '') + '" data-key="cip-drop:' + esc(path) + '" data-cip-drop="' + esc(path) + '">' +
      fieldLabel(path, labelFor(path)) +
      documentHelp(path) +
      (isGSeriesPath(path) && !locked
        ? textField(gNamePath(path), { placeholder: 'Additional Document Name' })
        : '') +
      updateReason +
      '<input type="file" accept=".pdf,image/*" multiple class="tma-dash__clients-photo-input"' +
      ' data-cip-file="' + esc(path) + '" aria-hidden="true">' +
      '<button type="button" class="tma-portal-drop__zone" data-cip-file-btn="' + esc(path) + '"' + requiredAttr(path) + '>' +
      '<img src="' + ICON + 'UploadSimple.svg" alt="" width="20" height="20">' +
      '<span class="tma-portal-drop__hint">' +
      (files.length || state.filed[path]
        ? 'Drop another file here, or choose one'
        : isOpenDocumentsPath(path)
          ? 'Drop files here, or choose them'
          : 'Drop a file here, or choose one') +
      '</span>' +
      '<span class="tma-portal-drop__meta">PDF or image, up to ' + MAX_DOCUMENT_MB + 'MB</span>' +
      '</button>' +
      // An edit opens with the answer already on the server. Saying so is the
      // difference between "this is filed" and "this was never uploaded" —
      // the control looks identical otherwise.
      (state.filed[path] && !files.length
        ? '<p class="tma-portal-drop__meta">' +
          (isOpenDocumentsPath(path)
            ? 'Filed. Add another whenever you need to.'
            : 'Already filed. Choose a file to replace it.') +
          '</p>'
        : '') +
      documentList(path, files) +
      fieldError(path) +
      '</div>';
  }

  /* What has been chosen, under the box it was dropped on. */
  function documentList(path, files) {
    if (!files.length) return '';

    return '<ul class="tma-portal-drop__files">' +
      files.map(function (file, index) {
        return '<li class="tma-portal-drop__file">' +
          '<img class="tma-portal-drop__file-icon" src="' + esc(fileIcon(file.name)) +
          '" alt="" width="20" height="20">' +
          '<span class="tma-portal-drop__file-name">' + esc(file.name) + '</span>' +
          '<span class="tma-portal-drop__file-size">' + esc(fileSize(file.size)) + '</span>' +
          '<button type="button" class="tma-portal-drop__file-remove"' +
          ' data-cip-file-remove="' + esc(path) + '" data-cip-file-index="' + index + '"' +
          ' aria-label="Remove ' + esc(file.name) + '">' +
          '<img src="' + ICON + 'Xcircle.svg" alt="" width="16" height="16"></button>' +
          '</li>';
      }).join('') +
      '</ul>';
  }

  /* The File Library's own icon map, so a PDF here is the PDF mark everywhere
     else in the portal rather than a second opinion about what a file is. */
  function fileIcon(name) {
    if (window.TMAFileIcons) return window.TMAFileIcons.fileIconSrc('', name);

    return ICON + 'File.svg';
  }

  function fileSize(bytes) {
    if (!bytes) return '';
    if (bytes < 1024) return bytes + ' B';
    if (bytes < 1024 * 1024) return Math.round(bytes / 1024) + ' KB';

    return (bytes / (1024 * 1024)).toFixed(1) + ' MB';
  }

  /* ── cards ─────────────────────────────────────────────────────── */

  function card(title, body, opts) {
    opts = opts || {};
    return '<section class="tma-dash__clients-card' +
      (opts.modifier ? ' ' + opts.modifier : '') + '">' +
      '<header class="tma-dash__clients-card-head">' +
      '<h3 class="tma-dash__clients-card-title">' + esc(title) + '</h3>' +
      (opts.action || '') +
      '</header>' +
      body +
      '</section>';
  }

  /*
   * A card whose name is held above it rather than inside.
   *
   * Only the two that name a PERSON on the application, the main applicant
   * and the dependents. Those are the groupings a reader navigates by, and
   * whose fields they are wanting saying before the box rather than within
   * it. Everything else is a card with a title, which is what a card with a
   * title looks like.
   */
  function titledCard(title, body, opts) {
    opts = opts || {};
    return '<section class="tma-portal-section' +
      (opts.modifier ? ' ' + opts.modifier : '') + '">' +
      '<h3 class="tma-portal-section__title">' + esc(title) + '</h3>' +
      '<div class="tma-portal-section__card">' + body + '</div>' +
      '</section>';
  }

  function countryOptions() {
    return ((state.options && state.options.countries) || []).map(function (c) {
      return { value: c.value, label: c.label };
    });
  }

  function genderOptions() {
    return ((state.options && state.options.genders) || []).map(function (g) {
      return { value: g, label: g };
    });
  }

  /* The eight fields section 2 asks of a person, and section 4 asks again of a sponsor. */
  function personFields(prefix) {
    var countries = countryOptions();
    var region = regionFor(state.draft[prefix + 'countryOfResidence']);

    // Two to a row: the card sits beside a single column of drop targets,
    // and a pair of fields fills the width without crowding them.
    return '<div class="tma-portal-form-grid tma-portal-form-grid--person">' +
      textField(prefix + 'firstName') +
      textField(prefix + 'lastName') +
      selectField(prefix + 'gender', genderOptions(), 'Select') +
      textField(prefix + 'dateOfBirth', { type: 'date' }) +
      selectField(prefix + 'countryOfBirth', countries, 'Select a country') +
      selectField(prefix + 'countryOfResidence', countries, 'Select a country') +
      textField(prefix + 'occupation') +
      textField(prefix + 'passportNumber', { placeholder: 'As printed on the bio page' }) +
      '</div>' +
      (region
        ? '<p class="tma-portal-note" data-cip-region="' + esc(prefix) + '">Region: <strong>' +
          esc(region) + '</strong></p>'
        : '');
  }

  /* The main applicant's alone: a sponsor or dependant is not who the firm writes to. */
  var CONTACT_FIELDS = ['netWorth', 'email', 'emailNotifications'];

  function notificationsField() {
    var on = state.draft.emailNotifications !== '0';
    if (fieldsLocked()) return lockedField('emailNotifications', on ? 'On' : 'Off');

    return '<div class="tma-portal-field" data-key="field:emailNotifications">' +
      fieldLabel('emailNotifications', labelFor('emailNotifications')) +
      ui().toggle(on, 'data-cip-toggle="emailNotifications"', 'Email the main applicant about this application') +
      '</div>';
  }

  function contactFields() {
    return '<div class="tma-portal-form-grid tma-portal-form-grid--person">' +
      textField('netWorth', { type: 'number', placeholder: 'Whole US dollars' }) +
      textField('email', { type: 'email' }) +
      notificationsField() +
      '</div>';
  }

  function applicantCard() {
    return titledCard('Main applicant',
      photoField('passportPhoto') + personFields('') + contactFields(),
      { modifier: 'tma-portal-section--person' });
  }

  /* The uploads beside the person they belong to, one drop target per
     template the settings ask of that person. One to a row: two columns of
     targets fought the fields for width. */
  function documentsCard(prefix, section) {
    if (filedPadEdit()) return padDocumentsCard(prefix);
    if (!showsIntakeDocuments()) return '';

    var fields = docFields(section || (prefix === 'sponsor.' ? 'sponsor' : 'principal'), prefix);
    if (!fields.length) return '';

    var note = '';
    if (isAddOnIntake()) {
      note = '<p class="tma-portal-note">These uploads follow the selected Add-On type. G1, G2 and G3 are optional supplemental papers: name the document, then file it into Additional Documents as <strong>G1 - Additional Document Name</strong>.</p>';
    }

    var title = 'Documents';
    var dobPath = prefix + 'dateOfBirth';
    if ((section === 'dependent_under_16' || section === 'dependent_16_over')
      && dependentAgeBracketPhrase(state.draft[dobPath])) {
      title = 'Documents — ' + dependentAgeBracketPhrase(state.draft[dobPath]);
    }

    return card(title,
      note +
      '<div class="tma-portal-drops">' +
      fields.map(function (doc) { return documentField(prefix + doc.field); }).join('') +
      '</div>',
      { modifier: 'tma-dash__clients-card--docs', action: requestDocumentsAction(prefix) });
  }

  /*
   * "Request documents" on a filed application: ask the service provider
   * (or anyone) for this person's outstanding papers in one link; each is
   * renamed and filed in its slot as it arrives. Staff and the service
   * provider, and only once the application exists, since the request is
   * aimed at its slots.
   */
  function requestDocumentsAction(prefix) {
    if (!state.applicationId || editingDraft() || !state.record || !window.TMACipDocumentRequests) return '';
    var me = window.TMACurrentUser && window.TMACurrentUser.get && window.TMACurrentUser.get();
    var access = window.TMAPortalAccess;
    var provider = (me && me.isProviderContact) || (access && access.isProviderContact && access.isProviderContact());
    // Staff, and the service provider asking the applicant for its own file's papers.
    if (!me || !(me.isStaff || provider)) return '';
    var who = padPersonForPrefix(prefix);
    if (!who || !who.id) return '';
    var outstanding = (who.documents || []).some(function (d) {
      return d && d.id && d.type !== 'additional_documents'
        && (!d.status || d.status === 'pending_upload' || d.status === 'update_required');
    });
    if (!outstanding) return '';

    return '<button type="button" class="tma-portal-link tma-dash__clients-card-action" data-cip-request-docs' +
      ' data-cip-app="' + esc(state.record.id) + '" data-cip-client="' + esc(state.record.clientUid || '') + '"' +
      ' data-cip-person="' + esc(who.id) + '">Request documents</button>';
  }

  /*
   * Whose firm this filing sits under.
   *
   * Shared by pre/post-approval Investment and the Add-On parent card: one
   * firm and nothing to choose is a static name; staff with more than one
   * pick from the same list the server offered the form.
   */
  function providerField() {
    var providers = ((state.options && state.options.providers) || []).map(function (p) {
      return { value: p.id, label: p.name + ' (' + p.code + ')' };
    });
    /*
     * On a filed application the firm is an administrator's to change: the
     * select is the Transfer dialog in another place, folder move and all.
     * Everyone else sees the firm as a fact rather than a control the
     * server would turn away.
     */
    /*
     * At any stage, an Add-On included: a filed Add-On is with its main
     * application's firm, so the administrator's choice here moves the
     * whole family, the same move as the table's row menu, and the card
     * says so once another firm is picked.
     */
    var fixed = (state.options && state.options.providerFixed)
      || (editingFiled() && !(state.record && state.record.canTransferProvider));
    if (fixed) {
      // On a filed application the record is the fact; the draft key can
      // still hold the main application's firm from the prefill.
      var shown = (editingFiled() && state.record && state.record.provider)
        || providerName(state.draft.providerId)
        || (state.record && state.record.provider) || '';
      return '<div class="tma-portal-field"><span class="tma-portal-field__label">' + esc(LABELS.providerId) + '</span>' +
        '<p class="tma-portal-field__static">' + esc(shown || '—') + '</p></div>';
    }

    return selectField('providerId', providers, 'Select a service provider');
  }

  /* Save on an application somebody has filed: not a new form, not a draft. */
  function editingFiled() {
    return !!(state.applicationId && state.record && state.record.status !== 'draft');
  }

  /*
   * The firm's own number, shown and never asked for.
   *
   * It is generated: minted when the application is filed, and minted again
   * under the new firm's code when the service provider changes. Nobody
   * types it, so this is a fact on the form rather than a control. The
   * Unit's CIP number is the one a reader corrects, in its own field.
   */
  function internalNumberField() {
    // Only on a form opened on an application: a brand-new form has no
    // number until its first save, and a field that pops in under somebody
    // typing is worse than one that is not there.
    if (!state.applicationId || !state.record) return '';

    var shown = shownNumber();
    if (!shown) return '';

    return '<div class="tma-portal-field" data-key="field:internalNumber">' +
      '<span class="tma-portal-field__label">' + esc(LABELS.internalNumber) + '</span>' +
      '<p class="tma-portal-field__static" data-cip-number>' + esc(shown) + '</p></div>';
  }

  /*
   * The number the application wears, and the firm it was minted under.
   *
   * What the server last said: the record the form opened on, or the latest
   * draft save, which is where a draft's number changes when its firm does.
   */
  function numberBasis() {
    if (state.numbered) return state.numbered;
    if (state.numberDiscarded) return null;
    if (state.record && state.record.internalNumber) {
      return { number: state.record.internalNumber, providerId: state.record.providerId || '' };
    }

    return null;
  }

  /*
   * What the Application number field says right now.
   *
   * The number follows the firm, so the moment the select names a firm other
   * than the one the number was minted under, the old number is no longer
   * the answer. The next one under the picked firm is asked for and drawn
   * in its place (see previewNumber); "Assigned on save" stands in only for
   * the instant before that answer arrives, or when it cannot be had.
   */
  function shownNumber() {
    var basis = numberBasis();
    if (!basis) return '';

    var picked = state.draft.providerId || '';
    if (!picked || picked === basis.providerId) return basis.number;
    if (state.numberPreview && state.numberPreview.providerId === picked) return state.numberPreview.number;

    return 'Assigned on save';
  }

  /*
   * Drop the table pages the hub keeps for a fast first paint.
   *
   * The hub holds each tab's last page in the device store and paints it
   * while the list is asked again. Its own writes pass through a seam that
   * drops those pages; this form's writes do not, so after a save here the
   * table came back showing the firm and the number from before the save
   * for as long as the list took to answer. Every write this form lands
   * drops them, the same rule from the other side.
   */
  function dropStoredListings() {
    if (!window.TMAStore || !window.TMAStore.invalidate) return;
    try {
      var gone = window.TMAStore.invalidate('cip:applications:');
      if (gone && gone.catch) gone.catch(function () {});
    } catch (e) { /* a page that could not be dropped is only a slower table */ }
  }

  /* Rewrite the one node, not the form: this lands while somebody is typing. */
  function paintNumber() {
    var node = state.root && state.root.querySelector('[data-cip-number]');
    if (node) node.textContent = shownNumber();
  }

  /*
   * Ask what number the picked firm would give this application, and show it.
   *
   * Asked on every change of firm rather than remembered: the answer is the
   * firm's next free number as of now. It is a preview and reserves nothing;
   * the save mints the real one, and says so if it came out different.
   */
  function previewNumber() {
    var basis = numberBasis();
    var picked = state.draft.providerId || '';
    state.numberPreview = null;

    if (!basis || !state.applicationId || !picked || picked === basis.providerId) {
      paintNumber();

      return;
    }

    state.numberAsk = picked;
    api('GET', '/portal/cip/applications/number-preview?providerId=' + encodeURIComponent(picked) +
      '&application=' + encodeURIComponent(state.applicationId))
      .then(function (res) { return res.ok ? res.json() : null; })
      .then(function (json) {
        // Answered late: the reader has picked again, or left the form.
        if (!json || !json.number || state.numberAsk !== picked || state.draft.providerId !== picked) return;
        state.numberPreview = { providerId: picked, number: json.number };
        paintNumber();
      })
      .catch(function () { /* "Assigned on save" stays, and is true. */ });
  }

  /* On a filed application: has the reader picked a firm other than its own? */
  /*
   * Picked, not merely different. The record under an open form can be
   * replaced (a document filed from this screen refetches it), and after a
   * colleague's transfer the firm the form was opened with would then read
   * as this reader's own choice: an officer's every Save refused, an
   * administrator's Save quietly moving the file back.
   */
  function providerChanged() {
    return editingFiled() && !!state.providerPicked && !!state.draft.providerId &&
      !!state.record.providerId && state.draft.providerId !== state.record.providerId;
  }

  function investmentCard() {
    var types = ((state.options && state.options.investmentTypes) || []).map(function (t) {
      return { value: t.value, label: t.label };
    });
    var enterpriseCategories = ((state.options && state.options.enterpriseCategories) || []).map(function (t) {
      return { value: t.value, label: t.label };
    });

    return card('Investment',
      // Its own grid: this row is three, four or five fields depending on the
      // answers, so it fits what it has rather than stranding the last one.
      '<div class="tma-portal-form-grid tma-portal-form-grid--investment">' +
      providerField() +
      internalNumberField() +
      selectField('investmentType', types, 'Select an investment type') +
      (state.draft.investmentType === 'other' ? textField('investmentTypeOther') : '') +
      (state.draft.investmentType === 'enterprise_project'
        ? selectField('investmentTypeOther', enterpriseCategories, 'Select a category', {
          label: LABELS.enterpriseCategory,
        })
        : '') +
      selectField('sponsored', [{ value: '0', label: 'No' }, { value: '1', label: 'Yes' }], 'Select') +
      // The Unit's number, asked for only where it exists. A post-approval
      // filing is a file the Unit already decided, so the number is on the
      // letter being worked from; a pre-approval one gets its number at
      // submission and the server refuses one sent early.
      (showsCipNumber()
        ? textField('cipNumber', {
          placeholder: isPostApprovalIntake() ? 'As printed on the approval letter' : 'If the Unit has issued one',
        })
        : '') +
      '</div>');
  }

  /*
   * Section 4: a sponsored application has a sponsor, asked for now rather than
   * later, the brief calls it part of the same save, and a step that comes
   * afterwards is a step somebody leaves undone.
   */
  function sponsorCard() {
    if (!sponsored()) return '';

    // A person is a person: the sponsor gets the main applicant's row, name
    // above the box, photo, fields one under the last, documents beside them.
    // Required uploads follow Document Requirements the same way the
    // applicant's do; Save as draft is what does not demand them.
    return titledCard('Sponsor',
      photoField('sponsor.passportPhoto') + personFields('sponsor.'),
      { modifier: 'tma-portal-section--person' }) +
      documentsCard('sponsor.', 'sponsor');
  }

  /* Section 5: one person per dependent, with the same photo and documents the
     settings ask of their type, spouse, under the cutoff, or over it. */
  function dependentsCard() {
    var numbers = ordinals();
    var rows = '';

    for (var i = 0; i < state.dependents; i++) {
      rows += dependentRow(i, numbers[i]);
    }

    var add = !fieldsLocked() && state.dependents < MAX_DEPENDENTS
      ? '<div class="tma-dash__clients-intake-add"><button type="button" class="tma-no-data__btn tma-portal-btn--ghost" data-cip-dependent-add>' +
        'Add dependent</button></div>'
      : '';

    if (!state.dependents) {
      return titledCard('Dependents',
        '<p class="tma-portal-note tma-portal-note--empty">No dependents on this application.</p>' +
        (fieldsLocked()
          ? ''
          : '<div class="tma-portal-form-actions">' +
            '<button type="button" class="tma-no-data__btn tma-portal-btn--ghost" data-cip-dependent-add>Add dependent</button>' +
            '</div>'));
    }

    return rows + add;
  }

  function dependentRow(i, ordinal) {
    var prefix = 'dependents.' + i + '.';
    var relationship = state.draft[prefix + 'relationship'];
    var dob = state.draft[prefix + 'dateOfBirth'];
    var title = relationship === 'spouse'
      ? 'Spouse'
      : withDependentAgeBracket(ordinal ? 'Qualified Dependent ' + ordinal : 'Dependent', dob);
    // Key by the server person id when we have one, so Morph does not reuse
    // another dependent's photo node when the list reorders or re-renders.
    var morphKey = state.draft[prefix + 'id'] || ('new-' + i);

    return '<section class="tma-portal-section tma-portal-section--person" data-key="cip-dependent-' + esc(morphKey) + '">' +
      '<h3 class="tma-portal-section__title tma-portal-repeat__title">' + esc(title) + '</h3>' +
      '<div class="tma-portal-section__card">' +
      '<div class="tma-portal-repeat" data-cip-dependent="' + i + '">' +
      (fieldsLocked()
        ? ''
        : '<div class="tma-portal-repeat__head">' +
          '<button type="button" class="tma-portal-repeat__remove" data-cip-dependent-remove="' + i + '"' +
          ' aria-label="Remove ' + esc(title) + '">' +
          '<img src="' + ICON + 'Xcircle.svg" alt="" width="18" height="18"></button>' +
          '</div>') +
      photoField(prefix + 'passportPhoto') +
      '<div class="tma-portal-form-grid tma-portal-form-grid--person">' +
      textField(prefix + 'firstName') +
      textField(prefix + 'lastName') +
      textField(prefix + 'dateOfBirth', { type: 'date' }) +
      selectField(prefix + 'relationship', [
        { value: 'spouse', label: 'Spouse' },
        { value: 'qualified_dependent', label: 'Qualified dependent' },
      ], 'Select') +
      '</div>' +
      (relationship === 'spouse' ? '' : dependentAgeBracketNote(dob)) +
      '</div></div></section>' +
      documentsCard(prefix, dependentSection(i));
  }

  /* The whole ask on one page. Investment first, it is whose file this is
     and what they are filing for, then the people on it. */
  function isPostApprovalIntake() {
    if (state.record && state.record.phase === 'post_approval') return true;

    return state.phase === 'post_approval';
  }

  /* Staff record the decision on the form. A service provider does not. */
  function recordsDecision() {
    return !!(state.options && state.options.recordsDecision);
  }

  /*
   * A post-approval file that has not been filed yet, opened by staff.
   * The decision is on the form. A service provider's Add does not ask.
   */
  function asksOpeningDecision() {
    return isFiling() && isPostApprovalIntake() && !isAddOnIntake() && recordsDecision();
  }

  /*
   * The decision, in a card of its own above Investment (item 5).
   *
   * A post-approval file staff add is one the Unit has already decided, so
   * the decision is the first thing on the form: Approved or Denied, notes
   * on it, the day, and the Unit's letter, which is required. The same four
   * the status menu's Record decision asks, labelled the same way, and the
   * letter taken in the same drop box. A service provider's form never has
   * this card (recordsDecision).
   */
  function decisionCard() {
    if (!asksOpeningDecision()) return '';

    // Named above its card, the way Main applicant is.
    return titledCard('Decision',
      '<div class="tma-cip-decision">' +
      '<div class="tma-cip-decision__main">' +
      '<div class="tma-cip-decision__pair">' +
      decisionOutcomeField() +
      textField('decided_at', { type: 'date' }) +
      '</div>' +
      decisionNoteField() +
      '</div>' +
      '<div class="tma-cip-decision__letter">' + decisionLetterField() + '</div>' +
      '</div>',
      { modifier: 'tma-portal-section--decision' });
  }

  /* Approved or Denied, the radios Record decision asks with. */
  function decisionOutcomeField() {
    var value = state.draft.outcome || '';
    if (fieldsLocked()) {
      return lockedField('outcome', value === 'approved' ? 'Approved' : (value === 'denied' ? 'Denied' : ''));
    }

    var option = function (choice, label) {
      return '<label class="tma-portal-radio tma-portal-radio--tile">' +
        '<input type="radio" name="cip-opening-outcome" value="' + choice + '"' +
        ' data-cip-field="outcome" data-key="input:outcome:' + choice + '"' +
        (value === choice ? ' checked' : '') + requiredAttr('outcome') + '>' +
        '<span class="tma-portal-radio__dot" aria-hidden="true"></span>' + esc(label) + '</label>';
    };

    return '<div class="tma-portal-field' + (state.errors.outcome ? ' is-invalid' : '') + '"' +
      ' data-key="field:outcome" role="radiogroup" aria-label="' + esc(labelFor('outcome')) + '">' +
      fieldLabel('outcome', labelFor('outcome')) +
      '<div class="tma-portal-radio-row tma-portal-radio-row--tiles">' +
      option('approved', 'Approved') +
      option('denied', 'Denied') +
      '</div>' +
      fieldError('outcome') +
      '</div>';
  }

  function decisionNoteField() {
    var value = state.draft.decision_note || '';
    if (fieldsLocked()) return lockedField('decision_note', value);

    return '<label class="tma-portal-field' + (state.errors.decision_note ? ' is-invalid' : '') + '"' +
      ' data-key="field:decision_note">' +
      fieldLabel('decision_note', labelFor('decision_note')) +
      '<textarea class="tma-portal-textarea" rows="3" maxlength="2000"' +
      ' data-key="input:decision_note" data-cip-field="decision_note"' +
      ' placeholder="Optional notes on this decision">' + esc(value) + '</textarea>' +
      fieldError('decision_note') +
      '</label>';
  }

  /*
   * The Unit's letter, in the drop box every decision letter in the portal
   * is taken in (clients.js, Record decision): "Decision letter (PDF)", the
   * zone, PDF only, and the chosen file as a row that can be taken away.
   */
  function decisionLetterField() {
    var chosen = state.files.decision_letter || null;
    var onFile = !chosen && state.filed.decision_letter ? (state.decisionLetterName || 'Decision letter.pdf') : '';
    if (fieldsLocked()) {
      return lockedField('decision_letter', chosen ? chosen.name : onFile, { label: 'Decision letter' });
    }

    var icon = (window.TMAFileIcons && window.TMAFileIcons.fileIconSrc && chosen)
      ? window.TMAFileIcons.fileIconSrc('', chosen.name)
      : ICON + 'File.svg';

    return '<div class="tma-portal-drop' + (chosen || onFile ? ' is-filled' : '') +
      (state.errors.decision_letter ? ' is-invalid' : '') + '"' +
      ' data-key="field:decision_letter" data-cip-letter-drop>' +
      fieldLabel('decision_letter', 'Decision letter (PDF)') +
      (onFile ? '<p class="tma-portal-drop__meta">On file: ' + esc(onFile) + '</p>' : '') +
      '<input type="file" accept="application/pdf,.pdf" class="tma-dash__clients-photo-input"' +
      ' data-cip-letter data-key="letter:decision" aria-hidden="true" tabindex="-1"' + requiredAttr('decision_letter') + '>' +
      '<button type="button" class="tma-portal-drop__zone" data-cip-letter-btn>' +
      '<img src="' + ICON + 'UploadSimple.svg" alt="" width="20" height="20">' +
      '<span class="tma-portal-drop__hint">Drop the letter here, or choose one</span>' +
      '<span class="tma-portal-drop__meta">PDF only</span>' +
      '</button>' +
      (chosen
        ? '<ul class="tma-portal-drop__files">' +
          '<li class="tma-portal-drop__file">' +
          '<img class="tma-portal-drop__file-icon" src="' + esc(icon) + '" alt="" width="20" height="20">' +
          '<span class="tma-portal-drop__file-name">' + esc(chosen.name) + '</span>' +
          '<button type="button" class="tma-portal-drop__file-remove" data-cip-letter-remove' +
          ' aria-label="Remove ' + esc(chosen.name) + '">' +
          '<img src="' + ICON + 'Xcircle.svg" alt="" width="16" height="16"></button>' +
          '</li></ul>'
        : '') +
      fieldError('decision_letter') +
      '</div>';
  }

  /* What Record decision accepts as a letter: a PDF, never a Word file. */
  function isPdfLetter(file) {
    if (!file) return false;
    var name = String(file.name || '').toLowerCase();
    if (/\.(docx?|rtf|pages|odt)$/.test(name)) return false;
    if (/\.pdf$/.test(name)) return true;

    return String(file.type || '').toLowerCase() === 'application/pdf';
  }

  function openingGaps() {
    var found = {};
    ['providerId', 'investmentType', 'sponsored', 'cipNumber', 'outcome', 'decided_at'].forEach(function (path) {
      if (String(state.draft[path] || '').trim() === '') {
        found[path] = labelFor(path) + ' is required';
      }
    });
    if (!photoChosen('decision_letter')) {
      found.decision_letter = 'Upload the decision letter as a PDF.';
    }

    return found;
  }

  function isAddOnIntake() {
    if (state.record && state.record.phase === 'add_on') return true;

    return state.phase === 'add_on';
  }

  function addonSection() {
    var type = state.draft.addonType;
    if (type === 'spouse') return 'spouse';
    if (type === 'dependent_under_16') return 'dependent_under_16';
    if (type === 'dependent_16_over') return 'dependent_16_over';
    return '';
  }

  function addOnDocumentsCard() {
    var section = addonSection();
    if (!section) {
      return card('Documents',
        '<p class="tma-portal-note">Choose the Add-On type to see the Document Requirements for that person.</p>',
        { modifier: 'tma-dash__clients-card--docs' });
    }

    return documentsCard('', section);
  }

  /*
   * Filed post-approval Edit uses the person-slot drops (canUpload), not
   * the intake pack. Confirm submission would freeze every PAD control
   * here, and Save cannot carry a replacement scan on a locked file.
   * Those slots still sit in this column, beside the person, the same
   * two-column row pre-approval Edit already uses.
   */
  function filedPadEdit() {
    return !!(state.applicationId && !editingDraft() && isPostApprovalIntake());
  }

  function padPersonForPrefix(prefix) {
    var rec = state.record;
    if (!rec) return null;
    if (!prefix) return rec.applicant || null;
    if (prefix === 'sponsor.') return rec.sponsor || null;
    var match = String(prefix).match(/^dependents\.(\d+)\./);
    if (!match) return null;
    var id = state.draft[prefix + 'id'];
    var deps = rec.dependents || [];
    if (id) {
      for (var i = 0; i < deps.length; i++) {
        if (deps[i] && deps[i].id === id) return deps[i];
      }

      // An id that is not on the file must not fall through to whoever
      // happens to sit at this index. That handed one child another's photo.
      return null;
    }

    return deps[Number(match[1])] || null;
  }

  function padDocumentsCard(prefix) {
    if (window.TMACipSlots && window.TMACipSlots.docsCard) {
      return window.TMACipSlots.docsCard(padPersonForPrefix(prefix), state.record, {
        note: prefix === '',
      });
    }

    return card('Documents',
      '<p class="tma-dash__clients-checklist-empty">Save the application to open this person’s document slots.</p>',
      { modifier: 'tma-dash__clients-card--docs' });
  }

  function showsIntakeDocuments() {
    if (filedPadEdit()) return false;

    return true;
  }

  /*
   * Is the CIP number this form's to ask for?
   *
   * On a new filing, only a post-approval one: pre-approval has no number
   * yet. On an edit, the record says whether the file is numbered — a
   * post-approval file always is, any other lane (family or Add-On) once the
   * submission step recorded it — and only a reader the server says may
   * change it is offered the control, since Submission::correct would turn
   * anyone else away. state.phase is null on an edit, because an existing
   * application's phase is not the form's to choose.
   */
  function showsCipNumber() {
    /*
     * An administrator may enter or change the Unit's number at any stage
     * and any status, a new filing and a draft included. An Add-On being
     * filed is the exception: its own number comes with its submission, and
     * it can be entered on the filed Add-On straight after.
     */
    if (assignsCipNumber() && !(isAddOnIntake() && (!state.applicationId || editingDraft()))) return true;

    // A draft is a filing that has not happened yet, so it asks what a new
    // filing asks: a post-approval file was decided before the portal saw it,
    // and the Unit's number is on the letter in front of the reader.
    if (!state.applicationId || editingDraft()) return isPostApprovalIntake();

    return !!(state.record
      && state.record.canEditCipNumber
      && (state.record.phase === 'post_approval' || state.record.cipNumber));
  }

  /* The firm's administrators: CipAccess::canAssignCipNumber on the server. */
  function assignsCipNumber() {
    if (state.record && typeof state.record.canAssignCipNumber === 'boolean') return state.record.canAssignCipNumber;
    var me = window.TMACurrentUser && window.TMACurrentUser.get && window.TMACurrentUser.get();

    return !!(me && me.isAdmin);
  }

  /*
   * Saving an edit can tell the file's service provider and assigned staff,
   * for an administrator who ticks it (CipAccess::skipsRequirements). Off by
   * default: most edits are the firm tidying its own record.
   */
  function notifiesOnSave() {
    if (!editingFiled()) return false;
    if (state.record && typeof state.record.skipsRequirements === 'boolean') return state.record.skipsRequirements;
    var me = window.TMACurrentUser && window.TMACurrentUser.get && window.TMACurrentUser.get();

    return !!(me && me.isAdmin);
  }

  function notifyCard() {
    if (!notifiesOnSave()) return '';

    return titledCard('Notify',
      '<label class="tma-portal-check-row">' +
      '<input type="checkbox" class="tma-dash__check" data-cip-intake-notify' + (state.notifyOnSave ? ' checked' : '') + '>' +
      '<span>Notify the service provider and assigned staff when I save</span>' +
      '</label>' +
      (state.notifyOnSave
        ? '<div class="tma-dash__clients-field tma-dash__clients-field--stacked">' +
          '<label class="tma-dash__clients-field-label" for="cip-intake-notify-note">What changed (optional)</label>' +
          '<textarea id="cip-intake-notify-note" class="tma-dash__clients-field-textarea" data-cip-intake-notify-note' +
          ' rows="3" maxlength="2000" placeholder="Shown in the email and the notification">' +
          esc(state.notifyNote || '') + '</textarea>' +
          '</div>'
        : ''));
  }

  function preApprovalFormBody() {
    return '<div class="tma-dash__clients-cards tma-dash__clients-cards--intake">' +
      decisionCard() +
      investmentCard() +
      applicantCard() +
      documentsCard('') +
      sponsorCard() +
      dependentsCard() +
      '</div>';
  }

  /*
   * The same page as pre-approval, with the Decision card above Investment
   * while the file is still a filing. See decisionCard().
   */
  function postApprovalFormBody() {
    return preApprovalFormBody();
  }

  function formBody() {
    if (isAddOnIntake()) return addOnFormBody();
    if (isPostApprovalIntake()) return postApprovalFormBody();

    return preApprovalFormBody();
  }

  function addOnFormBody() {
    var types = ((state.options && state.options.addonTypes) || []).map(function (t) {
      return { value: t.value, label: t.label };
    });
    var type = state.draft.addonType;
    var relationships = ((state.options && state.options.addonRelationships) || [])
      .filter(function (t) {
        if (type === 'spouse') return t.value === 'spouse';
        if (type === 'dependent_under_16' || type === 'dependent_16_over') {
          return t.value !== 'spouse';
        }
        return true;
      })
      .map(function (t) { return { value: t.value, label: t.label }; });
    var countries = countryOptions();
    var openNote = '';
    if (state.openAddOn && !(state.applicationId && state.openAddOn.id === state.applicationId)
      && !(state.draftId && state.openAddOn.id === state.draftId)) {
      openNote = '<p class="tma-portal-modal__error" role="alert">' +
        esc('An Add-On application is already in progress for this file (' +
          state.openAddOn.number + '). Finish or close it before starting another.') +
        '</p>';
    }

    return '<div class="tma-dash__clients-cards tma-dash__clients-cards--intake">' +
      card('Parent application',
        '<div class="tma-portal-form-grid tma-portal-form-grid--investment">' +
        providerField() +
        textField('parentApplicantName', { placeholder: 'As on the granted application' }) +
        textField('parentCipNumber', { placeholder: 'As printed on the approval letter' }) +
        textField('parentCorNumber', { placeholder: 'As printed on the certificate' }) +
        selectField('addonType', types, 'Select Add-On type') +
        '</div>' +
        '<div class="tma-portal-form-actions" style="margin-top:12px">' +
        '<button type="button" class="tma-no-data__btn tma-portal-btn--ghost" data-cip-addon-lookup>Look up parent</button>' +
        '</div>' +
        (state.parentError
          ? '<p class="tma-portal-note" role="status">' + esc(state.parentError) + '</p>'
          : '') +
        (providerChanged()
          ? '<p class="tma-portal-note" role="status">Saving moves this Add-On, its main application and the ' +
            'family’s other Add-Ons to ' + esc(providerName(state.draft.providerId) || 'the new service provider') +
            '. Each gets a new number and the current service provider loses access.</p>'
          : '') +
        openNote) +
      // The Add-On's own CIP number, once the Unit has issued it. Its own
      // card, so it is never read as the parent's number above it.
      (showsCipNumber()
        ? card('Add-On application',
          '<div class="tma-portal-form-grid tma-portal-form-grid--investment">' +
          textField('cipNumber', { placeholder: 'As issued to this Add-On by the Unit' }) +
          '</div>')
        : '') +
      titledCard(type === 'spouse'
          ? 'Add-On applicant'
          : withDependentAgeBracket('Add-On applicant', state.draft.dateOfBirth),
        photoField('passportPhoto') +
        '<div class="tma-portal-form-grid tma-portal-form-grid--person">' +
        textField('firstName') +
        textField('lastName') +
        textField('dateOfBirth', { type: 'date' }) +
        selectField('nationality', countries, 'Select a nationality') +
        selectField('countryOfResidence', countries, 'Select a country') +
        selectField('relationship', relationships, 'Select relationship') +
        textField('passportNumber', { placeholder: 'As printed on the bio page' }) +
        '</div>' +
        (type === 'spouse' ? '' : dependentAgeBracketNote(state.draft.dateOfBirth)),
        { modifier: 'tma-portal-section--person' }) +
      addOnDocumentsCard() +
      '</div>';
  }

  /*
   * What a resumed form owes the reader.
   *
   * Two things: this is where they were, and what is still outstanding. The
   * scans come back with the draft now, so the second half is only said when
   * something is genuinely missing.
   */
  function resumedNotice() {
    if (!state.draftResumed) return '';

    return '<p class="tma-portal-note" data-cip-draft-resumed>' +
      esc('Pick up where you left off.') +
      ' <button type="button" class="tma-portal-link" data-cip-draft-discard>Start over</button></p>';
  }

  /*
   * Scroll positions to hold across a re-render.
   *
   * The intake form scrolls inside `.tma-dash__clients-form`, not
   * `.tma-dash__main` (that pane is often `overflow: hidden` on CIP). Saving
   * only the main pane left every date-of-birth / relationship re-render
   * jumping back to the top of the application.
   */
  function captureIntakeScroll(root) {
    var spots = [];
    var seen = [];
    var push = function (el) {
      if (!el || seen.indexOf(el) !== -1) return;
      seen.push(el);
      spots.push({ el: el, top: el.scrollTop });
    };

    push(root && root.querySelector('[data-cip-form]'));
    push(root && root.querySelector('.tma-dash__clients-form'));
    push(document.querySelector('.tma-dash__clients-detail'));
    push(document.querySelector('.tma-dash__main'));

    return spots;
  }

  function restoreIntakeScroll(spots, root) {
    if (!spots || !spots.length) return;
    spots.forEach(function (spot) {
      var el = spot.el;
      // The form node can be replaced by Morph; re-find it on the mount.
      if (root && el && el.getAttribute && el.getAttribute('data-cip-form') !== null) {
        el = root.querySelector('[data-cip-form]') || el;
      } else if (root && el && el.classList && el.classList.contains('tma-dash__clients-form')) {
        el = root.querySelector('.tma-dash__clients-form') || el;
      }
      if (el) el.scrollTop = spot.top;
    });
  }

  function render(root) {
    if (state.loading) { root.innerHTML = ui().loading(); return; }
    if (state.error) {
      root.innerHTML = '<p class="tma-portal-note">' + esc(state.error) + '</p>';
      return;
    }

    var count = Object.keys(state.errors).length;
    var keptScroll = captureIntakeScroll(root);
    // Remember which field had focus so a Morph rebuild of that control
    // (dependent ids landing, documents card appearing) does not leave the
    // caret on <body> and let the browser scroll the form to the top.
    var active = document.activeElement;
    var activePath = (active && root.contains(active) && active.getAttribute)
      ? active.getAttribute('data-cip-field')
      : null;

    MORPH.patch(root,
      '<div class="tma-dash__clients-form" data-cip-form data-cip-intake-phase="' +
      esc(state.phase || 'pre_approval') + '"' +
      (fieldsLocked() ? ' data-cip-locked="1"' : '') + '>' +
      // Two different notices, because they are two different situations. A
      // reader who may still fix a name must not be told nothing can change.
      (state.record && state.record.canEditApplication === false
        ? '<p class="tma-portal-note">You can view this application. Only the firm can change it after approval.</p>'
        : (fieldsLocked()
        ? '<p class="tma-portal-note">The original submission is locked. Submitted details and primary documents can be viewed but not changed. New files go in Additional Documents.</p>'
        : (packageLocked()
          ? '<p class="tma-portal-note">The submitted documents are locked. Details can still be corrected; new files go in Additional Documents.</p>'
          : ''))) +
      // One summary at the top: a reader who pressed Add and nothing
      // happened deserves to be told why without hunting the page.
      (count
        ? '<p class="tma-portal-modal__error" role="alert">' +
          esc(answerSummary(state.errors)) +
          '</p>'
        : '') +
      resumedNotice() +
      // Where the autosave says when it last saved, and nothing until it has.
      // Its own node so it can be written to without re-rendering the form
      // under somebody's hands.
      (draftable()
        ? '<p class="tma-portal-note tma-portal-note--quiet" data-cip-draft-status>' +
          esc(state.draftSavedAt ? 'Draft saved ' + savedAgo() : '') + '</p>'
        : '') +
      formBody() +
      notifyCard() +
      '</div>');
    wire(root);
    var point = state.pointAtGap;
    state.pointAtGap = false;
    if (!point) restoreIntakeScroll(keptScroll, root);
    if (!point && activePath) {
      var again = root.querySelector('[data-cip-field="' + cssEscape(activePath) + '"]');
      if (again && typeof again.focus === 'function') {
        try { again.focus({ preventScroll: true }); } catch (err) { again.focus(); }
      }
    }
    // Morph can briefly shrink the form so the browser clamps scrollTop to 0
    // before the new documents card lands. Put the reader back after layout,
    // unless this render exists to show them the gap they still owe.
    window.requestAnimationFrame(function () {
      if (point) pointAtFirstGap(root);
      else restoreIntakeScroll(keptScroll, root);
    });
  }

  /* The first control this render marked wrong, in the order the form is read. */
  function gapTarget(root) {
    if (!root) return null;

    return root.querySelector(
      '.tma-portal-field.is-invalid, .tma-portal-drop.is-invalid, .tma-dash__clients-photo.is-invalid'
    );
  }

  /*
   * Move the form to the missing answer and put the caret there.
   *
   * The intake form scrolls inside itself. scrollIntoView on the control
   * is then undone by the scroll restore that follows every render, so the
   * reader stayed on the documents and only saw "Check one answer."
   */
  function pointAtFirstGap(root) {
    var target = gapTarget(root);
    if (!target) return;
    var scroller = root.querySelector('.tma-dash__clients-form')
      || root.querySelector('[data-cip-form]');
    if (scroller) {
      var top = target.getBoundingClientRect().top
        - scroller.getBoundingClientRect().top
        + scroller.scrollTop
        - 24;
      scroller.scrollTop = top < 0 ? 0 : top;
    }
    var focusable = target.querySelector('[data-cip-field], input, select, textarea') || target;
    if (focusable && typeof focusable.focus === 'function') {
      try { focusable.focus({ preventScroll: true }); } catch (err) { focusable.focus(); }
    }
  }

  /* ── wiring ────────────────────────────────────────────────────── */

  function wire(root) {
    MORPH.unwired(root, '[data-cip-toggle]').forEach(function (box) {
      box.addEventListener('change', function () {
        state.draft[box.getAttribute('data-cip-toggle')] = box.checked ? '1' : '0';
        touchDraft();
      });
    });
    MORPH.unwired(root, '[data-cip-intake-notify]').forEach(function (box) {
      box.addEventListener('change', function () {
        state.notifyOnSave = !!box.checked;
        render(root);
      });
    });
    MORPH.unwired(root, '[data-cip-intake-notify-note]').forEach(function (note) {
      note.addEventListener('input', function () { state.notifyNote = note.value; });
    });

    MORPH.unwired(root, '[data-cip-field]').forEach(function (el) {
      var path = el.getAttribute('data-cip-field');
      el.addEventListener('input', function () {
        if (isNamePath(path)) forceUpperInput(el);
        state.draft[path] = isMoneyPath(path) ? formatMoneyInput(el) : el.value;
        delete state.errors[path];
        if (path === 'parentCipNumber') {
          clearParentIfCipChanged();
          queueParentSuggest(el.value);
        }
        touchDraft();
      });
      el.addEventListener('change', function () {
        if (isNamePath(path)) forceUpperInput(el);
        state.draft[path] = isMoneyPath(path) ? formatMoneyInput(el) : el.value;
        delete state.errors[path];
        touchDraft();
        // These change what the form shows: the derived region, the "Other"
        // free text, whether there is a sponsor at all, the dependent
        // numbering that follows a date of birth or a relationship, and the
        // documents asked only of women.
        //
        // Date of birth is special. The browser commits each year digit as a
        // finished date (type 2 → 0002-09-10). Re-rendering there wipes the
        // year buffer, so 2004 lands as 0004. Wait until the year looks like
        // a birth year, or until they leave the field.
        if (/countryOfResidence$|investmentType$|sponsored$|relationship$|gender$|addonType$|nationality$|^providerId$/.test(path)) {
          if (path === 'investmentType') state.draft.investmentTypeOther = '';
          // The number follows the firm: ask for the picked firm's next one
          // now, so it is on screen before the reader has moved on.
          if (path === 'providerId') {
            state.providerPicked = true;
            previewNumber();
          }
          if (path === 'addonType') {
            if (el.value === 'spouse') state.draft.relationship = 'spouse';
            else if (state.draft.relationship === 'spouse') state.draft.relationship = '';
            else syncAddonTypeFromDob();
          }
          render(root);
        } else if (/dateOfBirth$/.test(path) && dobYearSettled(el.value)) {
          syncAddonTypeFromDob();
          render(root);
        }
      });
      el.addEventListener('blur', function () {
        if (/parentCipNumber$/.test(path)) {
          // Delay so a mousedown on a suggestion still lands before the menu
          // is torn down.
          window.setTimeout(function () {
            closeParentSuggest();
            lookupParent();
          }, 150);
          return;
        }
        if (/parentCorNumber$|parentApplicantName$/.test(path)) {
          lookupParent();
          return;
        }
        if (!/dateOfBirth$/.test(path)) return;
        if (!el.value || dobYearSettled(el.value)) return;
        render(root);
      });
      if (path === 'parentCipNumber') {
        el.addEventListener('keydown', function (e) {
          onParentCipKeydown(e);
        });
      }
    });

    wirePhotos(root);
    wireDecisionLetter(root);
    wireDocuments(root);
    wireDependents(root);
    wireDraft(root);
    wireAddOnLookup(root);
    wireParentSuggest(root);
    if (window.TMACipSlots && window.TMACipSlots.wire) window.TMACipSlots.wire(root);
  }

  function wireAddOnLookup(root) {
    MORPH.unwired(root, '[data-cip-addon-lookup]').forEach(function (btn) {
      btn.addEventListener('click', function () { lookupParent({ announce: true }); });
    });
  }

  function wireParentSuggest(root) {
    MORPH.unwired(root, '[data-cip-parent-pick]').forEach(function (row) {
      row.addEventListener('mousedown', function (e) {
        e.preventDefault();
        var index = Number(row.getAttribute('data-cip-parent-pick'));
        pickParentSuggest(index);
      });
    });
  }

  function clearParentIfCipChanged() {
    if (!state.parent) return;
    if (normalizeCipNumber(state.parent.cipNumber) ===
      normalizeCipNumber(state.draft.parentCipNumber)) {
      return;
    }
    state.parent = null;
    state.openAddOn = null;
    state.parentError = '';
    state.allowUnmatchedParent = false;
    paintParentTick();
  }

  function queueParentSuggest(term) {
    if (!isAddOnIntake()) return;
    if (state.parentSuggestTimer) window.clearTimeout(state.parentSuggestTimer);
    var q = String(term || '').trim();
    if (q.length < 2) {
      closeParentSuggest();
      return;
    }
    state.parentSuggestTimer = window.setTimeout(function () {
      fetchParentSuggest(q);
    }, 180);
  }

  function fetchParentSuggest(term) {
    var seq = (state.parentSuggest.seq || 0) + 1;
    state.parentSuggest.seq = seq;
    var url = '/portal/cip/applications/add-on/parents?q=' + encodeURIComponent(term);
    fetch(url, { credentials: 'same-origin', headers: headers() }).then(function (res) {
      return res.json().catch(function () { return {}; }).then(function (json) {
        if (seq !== state.parentSuggest.seq) return;
        if (!res.ok) {
          closeParentSuggest();
          return;
        }
        var items = (json && json.parents) || [];
        state.parentSuggest.items = items;
        state.parentSuggest.active = items.length ? 0 : -1;
        state.parentSuggest.open = items.length > 0;
        paintParentSuggest();
        // Exact CIP match: fill name and COR from the parent immediately so
        // the reader does not have to click the row to confirm known facts.
        if (items.length === 1 &&
          normalizeCipNumber(items[0].cipNumber) === normalizeCipNumber(term)) {
          applyParentHit(items[0], { fillExtras: true, lookup: true });
        }
      });
    }).catch(function () {
      if (seq !== state.parentSuggest.seq) return;
      closeParentSuggest();
    });
  }

  function paintParentSuggest() {
    if (!state.root) return;
    var box = state.root.querySelector('.tma-portal-cip-lookup');
    var input = state.root.querySelector('[data-cip-parent-cip]');
    if (!box || !input) return;

    var existing = box.querySelector('[data-cip-parent-suggest]');
    if (existing) existing.remove();

    var suggest = state.parentSuggest || { items: [], open: false, active: -1 };
    input.setAttribute('aria-expanded', suggest.open && suggest.items.length ? 'true' : 'false');

    if (suggest.open && suggest.items && suggest.items.length) {
      var menu = document.createElement('ul');
      menu.className = 'tma-portal-cip-suggest';
      menu.setAttribute('role', 'listbox');
      menu.setAttribute('data-cip-parent-suggest', '');
      suggest.items.forEach(function (item, i) {
        var li = document.createElement('li');
        li.setAttribute('role', 'option');
        li.setAttribute('data-cip-parent-pick', String(i));
        if (i === suggest.active) {
          li.setAttribute('aria-selected', 'true');
          li.className = 'is-active';
        }
        li.innerHTML = parentSuggestRowHtml(item, i === suggest.active);
        li.addEventListener('mousedown', function (e) {
          e.preventDefault();
          pickParentSuggest(i);
        });
        menu.appendChild(li);
      });
      box.appendChild(menu);
    }

    paintParentTick();
  }

  function paintParentTick() {
    if (!state.root) return;
    var wrap = state.root.querySelector('.tma-portal-field--cip-lookup');
    var control = state.root.querySelector('.tma-portal-cip-lookup__control');
    if (!wrap || !control) return;
    var tick = control.querySelector('.tma-portal-cip-lookup__tick');
    if (parentCipFound()) {
      wrap.classList.add('is-found');
      if (!tick) {
        var tmp = document.createElement('div');
        tmp.innerHTML = parentFoundTick();
        if (tmp.firstChild) control.appendChild(tmp.firstChild);
      }
    } else {
      wrap.classList.remove('is-found');
      if (tick) tick.remove();
    }
  }

  function closeParentSuggest() {
    if (state.parentSuggestTimer) {
      window.clearTimeout(state.parentSuggestTimer);
      state.parentSuggestTimer = null;
    }
    if (!state.parentSuggest.open && !(state.parentSuggest.items || []).length) return;
    state.parentSuggest.open = false;
    state.parentSuggest.items = [];
    state.parentSuggest.active = -1;
    if (!state.root) return;
    var menu = state.root.querySelector('[data-cip-parent-suggest]');
    if (menu) menu.remove();
    var input = state.root.querySelector('[data-cip-parent-cip]');
    if (input) input.setAttribute('aria-expanded', 'false');
  }

  function onParentCipKeydown(e) {
    var suggest = state.parentSuggest;
    if (!suggest.open || !suggest.items.length) {
      if (e.key === 'Escape') closeParentSuggest();
      return;
    }
    if (e.key === 'ArrowDown') {
      e.preventDefault();
      suggest.active = (suggest.active + 1) % suggest.items.length;
      paintParentSuggest();
      return;
    }
    if (e.key === 'ArrowUp') {
      e.preventDefault();
      suggest.active = suggest.active <= 0 ? suggest.items.length - 1 : suggest.active - 1;
      paintParentSuggest();
      return;
    }
    if (e.key === 'Enter' && suggest.active >= 0) {
      e.preventDefault();
      pickParentSuggest(suggest.active);
      return;
    }
    if (e.key === 'Escape') {
      e.preventDefault();
      closeParentSuggest();
    }
  }

  function pickParentSuggest(index) {
    var item = (state.parentSuggest.items || [])[index];
    if (!item) return;
    applyParentHit(item, { fillExtras: true, lookup: true });
    closeParentSuggest();
    if (state.root) render(state.root);
    touchDraft();
  }

  function applyParentHit(item, opts) {
    opts = opts || {};
    if (!item) return;
    state.draft.parentCipNumber = item.cipNumber || state.draft.parentCipNumber || '';
    if (opts.fillExtras) {
      if (item.applicantName) state.draft.parentApplicantName = item.applicantName;
      // Always write COR from the parent when confirming — including clearing
      // a stale value from a previous pick when this file has none on record.
      state.draft.parentCorNumber = item.corNumber ? String(item.corNumber) : '';
    }
    if (item.providerId) state.draft.providerId = item.providerId;
    state.parent = item;
    state.parentError = '';
    paintParentTick();
    if (opts.fillExtras) syncParentExtraFields();
    if (opts.lookup) {
      lookupParent({ silent: true });
    } else if (opts.render && state.root) {
      render(state.root);
    }
  }

  /* Push confirmed name/COR into the live inputs without rebuilding the form
     under the reader's caret (exact CIP match while typing). */
  function syncParentExtraFields() {
    if (!state.root) return;
    var name = state.root.querySelector('[data-cip-field="parentApplicantName"]');
    if (name && document.activeElement !== name) {
      name.value = state.draft.parentApplicantName || '';
    }
    var cor = state.root.querySelector('[data-cip-field="parentCorNumber"]');
    if (cor && document.activeElement !== cor) {
      cor.value = state.draft.parentCorNumber || '';
    }
    var provider = state.root.querySelector('[data-cip-field="providerId"]');
    if (provider && state.draft.providerId) {
      provider.value = state.draft.providerId;
    }
  }

  function lookupParent(opts) {
    opts = opts || {};
    if (!isAddOnIntake()) return;
    var cip = String(state.draft.parentCipNumber || '').trim();
    var cor = String(state.draft.parentCorNumber || '').trim();
    if (!cip) {
      if (opts.announce) {
        state.parentError = 'Enter the CIP application number.';
        render(state.root);
      }
      return;
    }
    // When the parent is already confirmed and has no COR on file, CIP alone
    // is enough to refresh the payload. Otherwise COR is only needed to
    // match a stored certificate — and only when the reader asked to look up.
    if (!cor && parentCorRequired()) {
      if (opts.announce) {
        state.parentError = 'Enter the Certificate of Registration number.';
        render(state.root);
      }
      return;
    }

    var name = String(state.draft.parentApplicantName || '').trim();
    var url = '/portal/cip/applications/add-on/parent?cipNumber=' +
      encodeURIComponent(cip);
    if (cor) url += '&corNumber=' + encodeURIComponent(cor);
    if (name) url += '&applicantName=' + encodeURIComponent(name);

    fetch(url, { credentials: 'same-origin', headers: headers() }).then(function (res) {
      return res.json().catch(function () { return {}; }).then(function (json) {
        if (!res.ok) {
          // Not in the portal is fine: keep what they typed and let them
          // continue. Only the explicit Look up button says so out loud.
          state.parent = null;
          state.openAddOn = null;
          state.parentError = opts.announce
            ? 'No matching application in the portal. You can still continue.'
            : '';
          paintParentTick();
          if (opts.announce) render(state.root);
          else if (state.root) {
            var wrap = state.root.querySelector('.tma-portal-field--cip-lookup');
            if (wrap) wrap.classList.remove('is-found');
          }
          return;
        }
        state.parent = json.parent || null;
        state.openAddOn = json.openAddOn || null;
        state.parentError = '';
        if (state.parent && state.parent.providerId) {
          state.draft.providerId = state.parent.providerId;
        }
        if (state.parent) {
          if (state.parent.applicantName) {
            state.draft.parentApplicantName = state.parent.applicantName;
          }
          if (state.parent.corNumber) {
            state.draft.parentCorNumber = state.parent.corNumber;
          }
          syncParentExtraFields();
        }
        render(state.root);
        touchDraft();
      });
    }).catch(function () {
      if (!opts.announce) return;
      state.parentError = 'Could not look up that application. You can still continue.';
      render(state.root);
    });
  }

  /*
   * Throwing the resumed draft away.
   *
   * Asked about first: the whole point of the draft is that work is not lost
   * by accident, and a one-press Start over next to the notice explaining the
   * resume is exactly where a misclick would land.
   */
  function wireDraft(root) {
    MORPH.unwired(root, '[data-cip-draft-discard]').forEach(function (btn) {
      btn.addEventListener('click', function (e) {
        e.preventDefault();
        confirmDiscard(root);
      });
    });
  }

  /* The same modal shape the duplicate warning uses, for the same reason:
     one destructive answer, named by what it does rather than "OK". */
  function confirmDiscard(root) {
    ui().openModal({
      title: 'Start over',
      body: '<p class="tma-portal-modal__text">This empties the form. The application goes to the recycle bin, where it can be restored.</p>' +
        '<div class="tma-portal-modal__foot">' +
        '<button type="button" class="tma-no-data__btn tma-portal-btn--ghost" data-draft-keep>Keep it</button>' +
        '<button type="button" class="tma-no-data__btn" data-draft-discard>Start over</button>' +
        '</div>',
      onMount: function (host) {
        host.querySelector('[data-draft-keep]').addEventListener('click', function () {
          ui().closeModal();
        });
        host.querySelector('[data-draft-discard]').addEventListener('click', function () {
          ui().closeModal();
          discardDraft(root);
        });
      },
    });
  }

  /* Back to an empty form, with the saved draft gone from the server too —
     otherwise the next open would resume the work just thrown away. */
  function discardDraft(root) {
    clearDraft();
    state.draft = emptyDraft();
    state.files = {};
    state.originals = {};
    state.adjusted = {};
    state.previews = {};
    state.documents = {};
    state.filed = {};
    state.savedFiles = {};
    state.draftId = null;
    state.dependents = 0;
    state.errors = {};
    // Start over is a different application: ask approved or denied afresh.
    state.outcome = null;
    state.decision = null;
    // The number went with the row the server has just deleted. None is
    // shown until a save says what the next one is.
    state.numbered = null;
    state.numberPreview = null;
    state.numberAsk = null;
    state.numberDiscarded = true;
    // The one answer the form fills in for itself, put back.
    if (state.options && state.options.providers && state.options.providers.length === 1) {
      state.draft.providerId = state.options.providers[0].id;
    }
    render(root);
  }

  /*
   * A photo, measured before it is accepted.
   *
   * The server refuses the same pictures, but a reader who chose a portrait
   * snapshot should learn that while the file picker is still in mind rather
   * than after filling in eight more fields and pressing Add.
   */
  function wireDecisionLetter(root) {
    var take = function (file) {
      if (!file) return;
      if (!isPdfLetter(file)) {
        ui().toastError('Upload the decision letter as a PDF.');
        // A letter already chosen stays; only an empty box is marked.
        if (!state.files.decision_letter && !state.filed.decision_letter) {
          state.errors.decision_letter = 'Upload the decision letter as a PDF.';
          render(root);
        }

        return;
      }
      state.files.decision_letter = keepFile(file);
      state.decisionLetterName = file.name || 'Decision letter.pdf';
      state.filed.decision_letter = false;
      delete state.errors.decision_letter;
      touchDraft();
      render(root);
    };

    MORPH.unwired(root, '[data-cip-letter]').forEach(function (el) {
      el.addEventListener('change', function () {
        var file = el.files && el.files[0] ? el.files[0] : null;
        el.value = '';
        take(file);
      });
    });

    MORPH.unwired(root, '[data-cip-letter-btn]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var box = btn.closest('[data-cip-letter-drop]');
        var input = box && box.querySelector('[data-cip-letter]');
        if (input) input.click();
      });
    });

    MORPH.unwired(root, '[data-cip-letter-remove]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        state.files.decision_letter = null;
        touchDraft();
        render(root);
      });
    });

    MORPH.unwired(root, '[data-cip-letter-drop]').forEach(function (zone) {
      ['dragenter', 'dragover'].forEach(function (type) {
        zone.addEventListener(type, function (e) {
          e.preventDefault();
          e.stopPropagation();
          zone.classList.add('is-dragging');
        });
      });
      zone.addEventListener('dragleave', function (e) {
        if (zone.contains(e.relatedTarget)) return;
        zone.classList.remove('is-dragging');
      });
      zone.addEventListener('drop', function (e) {
        e.preventDefault();
        e.stopPropagation();
        zone.classList.remove('is-dragging');
        var files = e.dataTransfer && e.dataTransfer.files;
        take(files && files[0]);
      });
    });
  }

  function wirePhotos(root) {
    MORPH.unwired(root, '[data-cip-photo]').forEach(function (input) {
      var path = input.getAttribute('data-cip-photo');
      input.addEventListener('change', function () {
        var file = input.files && input.files[0];
        if (!file) return;
        if (file.size > PHOTO_MAX_BYTES) {
          state.errors[path] = 'That photo is too large. Keep it under '
            + Math.round(PHOTO_MAX_BYTES / (1024 * 1024)) + 'MB.';
          delete state.files[path];
          delete state.previews[path];
          input.value = '';
          render(root);
          return;
        }
        var kept = keepFile(file) || file;
        var reader = new FileReader();
        reader.onload = function (ev) {
          measure(ev.target.result, function (why, dataUrl, kind) {
            /*
             * Big enough, but not square. That used to be refused, and a
             * reader holding a perfectly good portrait had to leave the
             * portal to crop it. The adjuster cuts the square out here; the
             * photo already on the form stays until they use the new one.
             */
            if (kind === 'shape' && window.TMAPhotoAdjuster) {
              input.value = '';
              delete state.errors[path];
              adjustPhoto(root, path, [kept], file.name, kept);

              return;
            }
            if (why) {
              state.errors[path] = why;
              delete state.files[path];
              delete state.previews[path];
              delete state.originals[path];
              input.value = '';
              render(root);

              return;
            }
            // Already 2×2: taken as it is, byte for byte, and remembered so
            // an adjustment later is cut from the picture as it was chosen.
            state.originals[path] = kept;
            delete state.adjusted[path];
            acceptPhoto(root, path, kept, dataUrl);
          });
        };
        reader.readAsDataURL(file);
      });
    });

    MORPH.unwired(root, '[data-cip-photo-btn]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var path = btn.getAttribute('data-cip-photo-btn');
        var input = root.querySelector('[data-cip-photo="' + cssEscape(path) + '"]');
        if (input) input.click();
      });
    });

    MORPH.unwired(root, '[data-cip-photo-adjust]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var path = btn.getAttribute('data-cip-photo-adjust');
        var held = state.originals[path] || state.files[path];
        adjustPhoto(root, path, photoSources(path), held && held.name);
      });
    });

    MORPH.unwired(root, '[data-cip-photo-remove]').forEach(function (btn) {
      btn.addEventListener('click', function (e) {
        e.preventDefault();
        e.stopPropagation();
        var path = btn.getAttribute('data-cip-photo-remove');
        delete state.files[path];
        delete state.previews[path];
        delete state.filed[path];
        delete state.originals[path];
        delete state.adjusted[path];
        render(root);
        touchDraft();
      });
    });
  }

  function wireDocuments(root) {
    MORPH.unwired(root, '[data-cip-file]').forEach(function (input) {
      input.addEventListener('change', function () {
        // Read at event time. The requirement list changes after the first
        // paint (gender, investment, a dependent's age, the Add-On type),
        // and a listener that remembered the path from wiring files the
        // scan under whichever requirement used to sit in this box.
        takeDocuments(root, input.getAttribute('data-cip-file'), input.files, input);
      });
    });

    MORPH.unwired(root, '[data-cip-file-btn]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var path = btn.getAttribute('data-cip-file-btn');
        var input = root.querySelector('[data-cip-file="' + cssEscape(path) + '"]');
        if (input) input.click();
      });
    });

    MORPH.unwired(root, '[data-cip-file-remove]').forEach(function (btn) {
      btn.addEventListener('click', function (e) {
        e.preventDefault();
        e.stopPropagation();
        var path = btn.getAttribute('data-cip-file-remove');
        var list = state.documents[path] || [];
        list.splice(Number(btn.getAttribute('data-cip-file-index')), 1);
        if (!list.length) delete state.documents[path];
        render(root);
        touchDraft();
      });
    });

    MORPH.unwired(root, '[data-cip-open-file]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var fileId = btn.getAttribute('data-cip-open-file');
        if (!fileId || !window.TMAFileActions || !window.TMAFileActions.open) return;
        window.TMAFileActions.open({ id: fileId });
      });
    });

    wireDrops(root);
  }

  /*
   * Dropping a file on the zone.
   *
   * dragover has to be cancelled or the browser navigates to the file
   * instead, which loses the half-filled form, so this is the one listener
   * here that matters more for what it prevents than what it does.
   */
  function wireDrops(root) {
    MORPH.unwired(root, '[data-cip-drop]').forEach(function (zone) {
      ['dragenter', 'dragover'].forEach(function (type) {
        zone.addEventListener(type, function (e) {
          e.preventDefault();
          e.stopPropagation();
          zone.classList.add('is-dragging');
        });
      });

      zone.addEventListener('dragleave', function (e) {
        // Moving between the zone's own children fires dragleave too; only a
        // pointer that has actually left the box should clear the highlight.
        if (zone.contains(e.relatedTarget)) return;
        zone.classList.remove('is-dragging');
      });

      zone.addEventListener('drop', function (e) {
        e.preventDefault();
        e.stopPropagation();
        zone.classList.remove('is-dragging');
        // The zone's path is the one painted on it now, not the one it had
        // when the listener was attached. See wireDocuments.
        takeDocuments(root, zone.getAttribute('data-cip-drop'), e.dataTransfer && e.dataTransfer.files);
      });
    });
  }

  /*
   * One place documents are accepted, however they arrived.
   *
   * They ADD to what is already there, dropping a second page must not throw
   * away the first. An oversized file is refused by name, so the reader knows
   * which one to shrink, and the files that were fine still land.
   *
   * The input is always cleared: a file picked, removed and picked again is
   * the same value as far as the input is concerned, and `change` would not
   * fire the second time.
   */
  function takeDocuments(root, path, chosen, input) {
    if (packageLocked()) {
      if (input) input.value = '';
      return;
    }
    var meta = state.filedMeta[path];
    if (meta && meta.uploaded && meta.status !== 'update_required') {
      if (input) input.value = '';
      return;
    }

    var files = Array.prototype.slice.call(chosen || []);
    var list = state.documents[path] || [];
    var tooBig = [];

    files.forEach(function (file) {
      if (file.size > MAX_DOCUMENT_MB * 1024 * 1024) {
        tooBig.push(file.name);

        return;
      }
      // The same file twice is the reader clicking twice, not two documents.
      var seen = list.some(function (had) {
        return had.name === file.name && had.size === file.size;
      });
      if (!seen) list.push(keepFile(file) || file);
    });

    if (!isOpenDocumentsPath(path) && list.length > MAX_DOCUMENTS_PER_SLOT) {
      list = list.slice(0, MAX_DOCUMENTS_PER_SLOT);
      state.errors[path] = 'Up to ' + MAX_DOCUMENTS_PER_SLOT + ' files here.';
    } else if (tooBig.length) {
      state.errors[path] = tooBig.length === 1
        ? '“' + tooBig[0] + '” is too large. Keep each file under ' + MAX_DOCUMENT_MB + 'MB.'
        : tooBig.length + ' files are too large. Keep each one under ' + MAX_DOCUMENT_MB + 'MB.';
    } else if (list.length) {
      delete state.errors[path];
    }

    if (list.length) state.documents[path] = list;
    if (input) input.value = '';
    render(root);
    touchDraft();
  }

  function wireDependents(root) {
    var add = MORPH.unwiredOne(root, '[data-cip-dependent-add]');
    if (add) {
      add.addEventListener('click', function () {
        if (state.dependents >= MAX_DEPENDENTS) return;
        state.draft['dependents.' + state.dependents + '.relationship'] = 'qualified_dependent';
        state.dependents += 1;
        render(root);
        // A dependent added or dropped changes the shape of the draft, not
        // just an answer in it, so it is saved like any other change.
        touchDraft();
      });
    }

    MORPH.unwired(root, '[data-cip-dependent-remove]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        removeDependent(Number(btn.getAttribute('data-cip-dependent-remove')));
        render(root);
        touchDraft();
      });
    });
  }

  /*
   * Removing one closes the gap.
   *
   * The paths are positional. `dependents.2.firstName`, so leaving a hole
   * would send the server a list with a missing index, and every later
   * dependent's answers would belong to somebody else.
   */
  function removeDependent(index) {
    var fields = ['id', 'firstName', 'lastName', 'dateOfBirth', 'relationship'];

    for (var i = index; i < state.dependents - 1; i++) {
      fields.forEach(function (f) {
        state.draft['dependents.' + i + '.' + f] = state.draft['dependents.' + (i + 1) + '.' + f];
        delete state.errors['dependents.' + i + '.' + f];
      });
      clearDependentAssets(i);
      moveDependentAssets(i + 1, i);
    }

    fields.forEach(function (f) {
      delete state.draft['dependents.' + (state.dependents - 1) + '.' + f];
      delete state.errors['dependents.' + (state.dependents - 1) + '.' + f];
    });
    clearDependentAssets(state.dependents - 1);

    state.dependents -= 1;
  }

  function moveDependentAssets(from, to) {
    var re = new RegExp('^dependents\\.' + from + '\\.');
    var prefix = 'dependents.' + to + '.';
    [state.files, state.documents, state.previews, state.filed, state.originals, state.adjusted].forEach(function (bag) {
      Object.keys(bag).forEach(function (path) {
        if (!re.test(path)) return;
        bag[path.replace(re, prefix)] = bag[path];
        delete bag[path];
      });
    });
  }

  function clearDependentAssets(index) {
    var re = new RegExp('^dependents\\.' + index + '\\.');
    [state.files, state.documents, state.previews, state.filed, state.errors, state.originals, state.adjusted].forEach(function (bag) {
      Object.keys(bag).forEach(function (path) {
        if (re.test(path)) delete bag[path];
      });
    });
  }

  /* Attribute selectors have to survive the dots in a field path. */
  function cssEscape(value) {
    return window.CSS && window.CSS.escape ? window.CSS.escape(value) : value.replace(/\./g, '\\.');
  }

  /*
   * Square within a pixel or two, and big enough to print at 2 inches.
   *
   * Too small is refused: no amount of adjusting adds detail. Not square is
   * a different answer, `shape`, because that one the reader can put right
   * here: the adjuster cuts the square out of it. With nothing to adjust
   * with, it is refused in words as before.
   */
  function measure(dataUrl, done) {
    var img = new Image();
    img.onload = function () {
      var w = img.naturalWidth;
      var h = img.naturalHeight;
      if (w < PHOTO_MIN_PX || h < PHOTO_MIN_PX) {
        done('A passport photo has to be at least ' + PHOTO_MIN_PX + '×' + PHOTO_MIN_PX +
          ' pixels, this one is ' + w + '×' + h + '.');
        return;
      }
      if (Math.abs(w - h) / Math.max(w, h) > 0.02) {
        done('A passport photo has to be square (2×2 inches), this one is ' + w + '×' + h + '.',
          dataUrl, 'shape');
        return;
      }
      done(null, dataUrl);
    };
    img.onerror = function () { done('That image could not be read. Try a JPG, PNG, or WebP.'); };
    img.src = dataUrl;
  }

  /* ── the photo adjuster ────────────────────────────────────────── */

  /* A photo the form has accepted: kept, shown, and saved with the draft. */
  function acceptPhoto(root, path, file, dataUrl) {
    state.files[path] = keepFile(file) || file;
    state.previews[path] = dataUrl;
    delete state.errors[path];
    // A chosen scan is a change to the draft like any other, and the ONLY
    // change on a form somebody is filling from paper: without this the
    // photo waited for the next keystroke to be saved.
    touchDraft();
    render(root);
  }

  /*
   * The picture to adjust from, best first.
   *
   * The file as it was chosen, if this form still holds it: every
   * adjustment is cut again from that, so turning a photo back shows what
   * the last cut left out and nothing is softened by being saved twice.
   * Failing that, what is on the form now. Failing that, the photo as it
   * was filed, asked for by the person it belongs to, at the address that
   * hands back the bytes themselves; the picture drawn in the control may
   * be a thumbnail, or may come from storage a canvas is not allowed to
   * read back. A list, tried in order, because the filed photo is not
   * always where the first address looks.
   */
  function photoSources(path) {
    if (state.originals[path]) return [state.originals[path]];
    if (state.files[path]) return [state.files[path]];

    var kept = blobFromDataUrl(state.previews[path]);
    if (kept) return [kept];

    var out = [];
    var prefix = path.replace(/passportPhoto$/, '');
    var person = prefix === ''
      ? (state.record && state.record.applicant && state.record.applicant.id)
      : state.draft[prefix + 'id'] ||
        (prefix === 'sponsor.' && state.record && state.record.sponsor && state.record.sponsor.id);
    if (person) out.push('/portal/cip/people/' + encodeURIComponent(person) + '/passport-photo');
    // Last, the picture the control is drawing. It may be smaller than the
    // one filed, but it is better than telling the reader there is none.
    if (state.previews[path]) out.push(state.previews[path]);

    return out;
  }

  /*
   * Open the adjuster on a picture, and take what it hands back.
   *
   * What comes back is measured like any chosen photo before it is kept,
   * so the rule has one author: a square the adjuster cut is still a
   * square the form checked.
   */
  function adjustPhoto(root, path, sources, name, keepAsOriginal) {
    sources = (sources || []).slice();
    var source = sources.shift();
    if (!window.TMAPhotoAdjuster || !source) return;

    /*
     * Where the last adjustment of this same picture stopped. Only when the
     * picture being opened IS the one that adjustment was made on: the
     * original this form still holds. A newly chosen file, or the filed
     * copy (which is already the cut square), starts from the beginning.
     */
    var resumes = !keepAsOriginal && state.originals[path] && source === state.originals[path];

    window.TMAPhotoAdjuster.open(source, {
      name: name || 'passport-photo.jpg',
      minPx: PHOTO_MIN_PX,
      start: resumes ? state.adjusted[path] : null,
      onDone: function (file, dataUrl, info) {
        measure(dataUrl, function (why) {
          if (why) {
            state.errors[path] = why;
            render(root);

            return;
          }
          if (keepAsOriginal) state.originals[path] = keepAsOriginal;
          if (state.originals[path] && (keepAsOriginal || resumes)) {
            state.adjusted[path] = info && info.state;
          } else {
            delete state.adjusted[path];
          }
          acceptPhoto(root, path, file, dataUrl);
        });
      },
      onError: function () {
        // The next place the picture might be, before giving up on it.
        if (sources.length) {
          adjustPhoto(root, path, sources, name, keepAsOriginal);

          return;
        }
        ui().toastError('That photo could not be opened. Choose it again.');
      },
    });
  }

  /* ── the wire ──────────────────────────────────────────────────── */

  function xsrf() {
    var m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : '';
  }

  function headers(extra) {
    var out = {
      Accept: 'application/json',
      'X-XSRF-TOKEN': xsrf(),
      'X-Requested-With': 'XMLHttpRequest',
    };
    Object.keys(extra || {}).forEach(function (k) { out[k] = extra[k]; });
    // Skip our own echo of the live signal this write raises.
    if (window.TMALive && window.TMALive.headers) {
      var live = window.TMALive.headers();
      Object.keys(live || {}).forEach(function (k) { out[k] = live[k]; });
    }

    return out;
  }

  function api(method, url) {
    return fetch(url, {
      method: method,
      credentials: 'same-origin',
      headers: headers({ 'Content-Type': 'application/json' }),
    });
  }

  /*
   * The whole form, taken apart into the parts a multipart body is made of.
   *
   * The field paths are the form-data names, so `sponsor[firstName]` and
   * `dependents[0][dateOfBirth]` arrive as the nested arrays the validator
   * expects, and come back keyed the same way when it objects.
   *
   * A list rather than a FormData because the write queue has to be able to
   * put this on disk and rebuild it hours later, and a FormData cannot be
   * stored. body() below is the same thing assembled for a request that is
   * going out now.
   */
  function parts() {
    var out = [];

    Object.keys(state.draft).forEach(function (path) {
      var value = state.draft[path];
      if (value === '' || value === null || value === undefined) return;
      // Dependents past the visible count are leftovers from a removal.
      if (/^dependents\.(\d+)\./.test(path) && Number(RegExp.$1) >= state.dependents) return;
      // A sponsor's answers are not sent when there is no sponsor.
      if (!sponsored() && path.indexOf('sponsor.') === 0) return;
      // The CIP number goes up only when this form drew the control. The
      // server refuses one on a pre-approval file, and a reader who was never
      // offered the field must not post the value the record came with.
      if (path === 'cipNumber' && !showsCipNumber()) return;
      // The decision is sent with the filing request on its own, and with
      // the draft body. Leaving it in this loop would post it twice.
      if (path === 'outcome' || path === 'decided_at') return;
      /*
       * On a filed application the firm goes up only when the reader
       * changed it. The form used to post the firm it was opened with on
       * every save, and to the server a firm that differs from the file's
       * is a transfer: a form left open while a colleague moved the file
       * would move it straight back, and burn a number doing it.
       */
      if (path === 'providerId' && editingFiled() && !providerChanged()) return;
      out.push({ name: bracketed(path), value: value });
    });

    Object.keys(state.files).forEach(function (path) {
      if (!sponsored() && path.indexOf('sponsor.') === 0) return;
      if (/^dependents\.(\d+)\./.test(path) && Number(RegExp.$1) >= state.dependents) return;
      var file = state.files[path];
      if (file && !fileAlreadySaved(path, file)) {
        out.push({ name: bracketed(path), file: file, filename: file.name || 'upload', path: path });
      }
    });

    // The File did not survive Morph; the preview did. Rebuild the upload
    // from the data URL already on screen rather than posting an empty field
    // next to a face and hearing "the passport photo field is required."
    Object.keys(state.previews).forEach(function (path) {
      if (state.files[path] || state.filed[path]) return;
      if (!sponsored() && path.indexOf('sponsor.') === 0) return;
      if (/^dependents\.(\d+)\./.test(path) && Number(RegExp.$1) >= state.dependents) return;
      var rebuilt = blobFromDataUrl(state.previews[path]);
      if (rebuilt) {
        out.push({ name: bracketed(path), file: rebuilt, filename: rebuilt.name || 'photo.jpg' });
      }
    });

    // A requirement's scans go up as a list, in the order they were added.
    Object.keys(state.documents).forEach(function (path) {
      if (!sponsored() && path.indexOf('sponsor.') === 0) return;
      if (/^dependents\.(\d+)\./.test(path) && Number(RegExp.$1) >= state.dependents) return;
      state.documents[path].forEach(function (file) {
        if (fileAlreadySaved(path, file)) return;
        out.push({ name: bracketed(path) + '[]', file: file, filename: file.name, path: path });
      });
    });

    out.push({ name: 'sponsored', value: sponsored() ? '1' : '0' });

    // A draft being filed is posting to the create endpoint, so it sends
    // everything a new filing sends — and names the row it completes.
    var filing = isFiling();

    if (filing && state.phase) {
      out.push({ name: 'phase', value: state.phase });
    }

    if (filing && state.submissionKey) {
      out.push({ name: 'submissionId', value: state.submissionKey });
    }

    // What the reader said this post-approval filing is: see askOutcome().
    // The decision's own day, note and letter ride with the request that
    // files it, see decisionParts(): not here, where a letter would be
    // counted among the scans and sent to the draft with them.
    var outcome = state.outcome || (asksOpeningDecision() ? state.draft.outcome : '');
    if (filing && isPostApprovalIntake() && !isAddOnIntake() && outcome) {
      out.push({ name: 'outcome', value: outcome });
    }

    if (filing && state.allowDuplicate) {
      out.push({ name: 'allowDuplicate', value: '1' });
    }

    if (filing && state.allowUnmatchedParent) {
      out.push({ name: 'allowUnmatchedParent', value: '1' });
    }

    var draftUuid = (editingDraft() && state.applicationId) ? state.applicationId : state.draftId;
    if (filing && draftUuid) {
      out.push({ name: 'draftId', value: draftUuid });
      appendProviderWas(function (value) { out.push({ name: 'providerWas', value: value }); });
    }

    return out;
  }

  /*
   * The first `cap` scans of a request, and how many had to wait.
   *
   * Everything that is not a file still goes. The scans past the cap are
   * sent by the next request, once these are marked saved — see saveDraft()
   * and submit().
   */
  function limitFiles(list, cap) {
    var kept = [];
    var files = 0;
    var heldBack = 0;

    list.forEach(function (part) {
      if (!part.file) {
        kept.push(part);
      } else if (files < cap) {
        files++;
        kept.push(part);
      } else {
        heldBack++;
      }
    });

    return { parts: kept, files: files, heldBack: heldBack };
  }

  /* The scans in a parts list, as the saved-file record describes them. */
  function fileSigs(list) {
    return list.filter(function (part) { return part.file; }).map(function (part) {
      return { path: part.path, sig: oneFileSig(part.file) };
    });
  }

  /*
   * The decision a post-approval filing records as it is added: its day,
   * its note and the Unit's letter.
   *
   * Sent with the one request that files the application and nowhere else.
   * The letter is not one of the applicant's scans, so it is not among
   * parts(): it must not be held back behind the scans, flushed to the
   * draft with them, or remembered as a saved file. One more file on a
   * request that carries at most MAX_UPLOADS_PER_REQUEST is well inside
   * what the host takes, and it goes first so it is never the one cut.
   */
  function decisionParts() {
    var decision = state.decision;
    if (!isFiling() || !isPostApprovalIntake() || isAddOnIntake()) return [];
    if (!decision && asksOpeningDecision() && state.draft.outcome) {
      decision = {
        decidedAt: state.draft.decided_at || '',
        note: state.draft.decision_note || '',
        letter: state.files.decision_letter || null,
      };
    }
    if (!decision) return [];

    // Underscored on purpose: a document requirement is posted under the
    // camel case of its label, and one called "Decision Letter" would be
    // `decisionLetter`. See Intake::DECISION_LETTER.
    var out = [];
    if (decision.letter) {
      out.push({ name: 'decision_letter', file: decision.letter, filename: decision.letter.name || 'decision-letter.pdf' });
    }
    if (decision.decidedAt) out.push({ name: 'decided_at', value: decision.decidedAt });
    // Sent even when empty on the inline form, so clearing the box clears
    // the notes kept on the draft.
    if (decision.note || asksOpeningDecision()) {
      out.push({ name: 'decision_note', value: decision.note || '' });
    }

    return out;
  }

  /*
   * The server's words for the decision, said in the toast.
   *
   * The same error stays on the form so the field can be marked and
   * scrolled to. A letter the server would not take is dropped, or the
   * next Add would offer that file again.
   */
  function takeDecisionError(errors) {
    var said = '';
    // `decisionLetter` is the key the letter's own guard objects under.
    ['decision_letter', 'decisionLetter', 'decided_at', 'decision_note'].forEach(function (key) {
      if (!errors || errors[key] === undefined) return;
      var msg = errors[key];
      if (!said) said = Array.isArray(msg) ? String(msg[0] || '') : String(msg || '');
      if ((key === 'decision_letter' || key === 'decisionLetter') && state.decision) state.decision.letter = null;
    });

    return said;
  }

  function body(list) {
    var form = new FormData();
    list.forEach(function (part) {
      if (part.file) form.append(part.name, part.file, part.filename || 'upload');
      else form.append(part.name, part.value);
    });

    return form;
  }

  /*
   * The control a server error belongs on.
   *
   * A list's members are keyed by index. `birthCertificate.2`, and there is
   * no control by that name, so the message would land nowhere and the form
   * would refuse to submit with nothing marked. The list itself is the control.
   */
  function fieldForError(key) {
    // The letter's own guard objects as decisionLetter. The control is decision_letter.
    if (key === 'decisionLetter') return 'decision_letter';
    // The prefix travels with it: `sponsor.birthCertificate.2` belongs on the
    // sponsor's own control, not the main applicant's.
    var listed = key.match(/^(.+)\.\d+$/);

    return listed && allDocFields()[listed[1].split('.').pop()]
      ? listed[1]
      : key;
  }

  /* dependents.0.firstName → dependents[0][firstName] */
  function bracketed(path) {
    var parts = path.split('.');

    return parts[0] + parts.slice(1).map(function (p) { return '[' + p + ']'; }).join('');
  }

  /* ── the autosave ──────────────────────────────────────────────── */

  /* How long the typing has to stop before the form saves. Long enough that
     a name is one save rather than nine, short enough that a laptop closed
     mid-thought loses a sentence and not a section. */
  var DRAFT_IDLE_MS = 1200;

  var DRAFT_URL = '/portal/cip/applications/draft';

  /*
   * Where this form's autosave writes.
   *
   * A reopened draft names itself, so the save lands on THAT row rather than
   * on whatever the reader's newest draft of this phase happens to be — two
   * drafts open in two tabs must not overwrite each other.
   */
  function draftUrl() {
    var id = state.applicationId || state.draftId;
    return id
      ? DRAFT_URL + '?application=' + encodeURIComponent(id)
      : DRAFT_URL;
  }

  /* Only a new filing autosaves — see the note on state.draftOff. */
  /* The application on screen is one nobody has filed yet. */
  function editingDraft() {
    return !!(state.record && state.record.status === 'draft');
  }

  /* Add, or filing a draft from the table. Not Save on a file already on record. */
  function isFiling() {
    // A reopened draft names itself before its record arrives. Treat that
    // window as filing so Add posts to create/fileDraft — update would
    // write the answers and leave the row at Draft.
    if (state.applicationId && state.loading && !state.record) return true;

    return !state.applicationId || editingDraft();
  }

  function applyErrors(errors) {
    state.errors = {};
    Object.keys(errors || {}).forEach(function (k) {
      var msg = errors[k];
      state.errors[fieldForError(k)] = Array.isArray(msg) ? msg[0] : msg;
    });
  }

  function firstError(errors) {
    var keys = Object.keys(errors || {});
    if (!keys.length) return '';
    var msg = errors[keys[0]];

    return Array.isArray(msg) ? String(msg[0] || '') : String(msg || '');
  }

  /* The sentences already stored on the fields. One gap is said on its
     own. Several are said together, so a filled document list is not
     summed up as "Check one answer." */
  function answerLines(errors) {
    var lines = [];
    Object.keys(errors || {}).forEach(function (key) {
      var msg = errors[key];
      var text = Array.isArray(msg) ? String(msg[0] || '') : String(msg || '');
      if (text) lines.push(text);
    });

    return lines;
  }

  function answerSummary(errors) {
    var lines = answerLines(errors);
    if (!lines.length) return 'Check the form and try again.';
    if (lines.length === 1) return lines[0];

    return lines.join(' ');
  }

  function httpFailure(res, json) {
    if (json && json.message) return json.message;
    if (res.status === 413) return 'Those files are too large to send together. Upload fewer at a time.';
    if (res.status === 419) return 'Your session expired. Refresh and try again.';
    if (res.status === 408 || res.status === 502 || res.status === 504) {
      return 'The server timed out. Try again with fewer files.';
    }

    return isFiling() ? 'Could not file this application' : 'Could not save this application';
  }

  /*
   * Should this form be saving itself?
   *
   * A new filing, or a draft reopened from the table. NOT a filed
   * application: an autosaved edit would write a colleague's record from a
   * form somebody left open, and there is no version of that a reader can
   * check before it happens.
   */
  function draftable() {
    if (state.discarded || state.draftOff || fieldsLocked()) return false;
    // Add-On: needs a firm to mint the row. Matching a parent CIP in the
    // portal is optional — pick the provider when the number is not on file.
    if (isAddOnIntake() && isFiling() && !state.draft.providerId) return false;

    return !state.applicationId || editingDraft();
  }

  /*
   * The typed answers. The scans travel separately — see draftForm().
   */
  function draftAnswers() {
    var out = {};
    Object.keys(state.draft).forEach(function (path) {
      var value = state.draft[path];
      if (value === '' || value === null || value === undefined) return;
      // Dependents past the visible count are leftovers from a removal, the
      // same rule parts() applies to a filing.
      if (/^dependents\.(\d+)\./.test(path) && Number(RegExp.$1) >= state.dependents) return;
      // A sponsor's answers are not sent when there is no sponsor, or the
      // draft would keep a sponsor the form has stopped showing.
      if (!sponsored() && path.indexOf('sponsor.') === 0) return;
      out[path] = String(value);
    });

    return out;
  }

  /*
   * Has the reader typed anything, or is this the form as it was drawn?
   *
   * The wizard fills the provider in for itself when there is only one firm
   * to file under, so a form nobody has touched is not empty. The server
   * applies the same rule — it discards a draft with nothing but a provider
   * rather than numbering an application for it.
   */
  function typedAnything(answers) {
    if (fileSignature().length) return true;

    return Object.keys(answers).some(function (path) {
      return path !== 'providerId';
    });
  }

  /* name and size, the same pair fileSignature() uses to tell two scans apart. */
  function oneFileSig(file) {
    return (file.name || 'upload') + ':' + file.size;
  }

  function fileAlreadySaved(path, file) {
    var bag = (state.savedFiles && state.savedFiles[path]) || [];

    return bag.indexOf(oneFileSig(file)) !== -1;
  }

  function rememberSavedFiles(list) {
    state.savedFiles = state.savedFiles || {};
    (list || []).forEach(function (item) {
      if (!item || !item.path) return;
      var bag = state.savedFiles[item.path] || (state.savedFiles[item.path] = []);
      if (bag.indexOf(item.sig) === -1) bag.push(item.sig);
    });
  }

  /*
   * The draft body: the form's own answers, nested the way the server reads
   * them.
   *
   * `dependents.0.firstName` becomes dependents[0].firstName, because the
   * draft is validated by the same kind of rules a filing is and stored on a
   * real application row — so it arrives shaped like an application rather
   * than as a flat bag of paths.
   */
  /*
   * What files are currently chosen, as a comparable string.
   *
   * A File has no identity the change check can use, so it is described by
   * the things a reader would call different: which slot, what it is called,
   * and how big it is.
   */
  function fileSignature() {
    var out = [];

    Object.keys(state.files).sort().forEach(function (path) {
      var f = state.files[path];
      if (f) out.push(path + ':' + f.name + ':' + f.size);
    });

    Object.keys(state.documents).sort().forEach(function (path) {
      (state.documents[path] || []).forEach(function (f) {
        out.push(path + ':' + f.name + ':' + f.size);
      });
    });

    return out;
  }

  /*
   * The draft as a multipart body: the answers as JSON in one field, the
   * scans as themselves.
   *
   * A draft used to be answers only, because uploading into an unfiled
   * application would put an unreviewed document in a client's folders. It
   * keeps its scans now — losing six passports to a closed tab is the worse
   * of the two — and the folder question is answered by the draft being
   * deletable, which recycles the folder with it.
   */
  function draftForm(list) {
    var form = new FormData();
    var body = draftBody();

    Object.keys(body).forEach(function (key) {
      var value = body[key];
      if (value === null || value === undefined) return;
      // dependents and sponsor arrive as nested objects; the parts() naming
      // is what the validator already understands.
      if (typeof value === 'object') return;
      form.append(key, value);
    });

    // Name this form up front. parts() also sends it when filing, but a
    // draft save must never land on "whichever draft is newest" because the
    // key was omitted.
    if (state.submissionKey) {
      form.append('submissionId', state.submissionKey);
    }

    appendProviderWas(function (value) { form.append('providerWas', value); });

    list.forEach(function (part) {
      if (part.file) form.append(part.name, part.file, part.filename || 'upload');
      else form.append(part.name, part.value);
    });
    // The letter is part of recording the decision, not one of the
    // applicant's scans, so it is not in parts(). Once the draft holds it,
    // later saves leave the file where it is.
    if (asksOpeningDecision() && state.files.decision_letter && !state.filed.decision_letter) {
      var letter = state.files.decision_letter;
      form.append('decision_letter', letter, letter.name || 'decision-letter.pdf');
    }

    return form;
  }

  /*
   * The firm this form believes the draft is with, sent beside the firm it
   * names.
   *
   * A draft follows its select, but the form posts the select on every
   * autosave, and "differs from the row" is not the same as "the reader
   * changed it": a form opened before somebody else moved the draft would
   * move it straight back on the next keystroke. The server moves a draft
   * only when this belief is true of the row, so a form that is behind
   * changes nothing and is told where the draft is instead (see the save's
   * reply). Nothing is sent before the draft exists: there is no row to be
   * wrong about.
   */
  function appendProviderWas(add) {
    var basis = numberBasis();
    if (basis && basis.providerId) add(basis.providerId);
  }

  function draftBody() {
    var body = {
      phase: state.phase || 'pre_approval',
      sponsored: sponsored() ? 1 : 0,
    };
    var flat = draftAnswers();

    Object.keys(flat).forEach(function (path) {
      var dependent = path.match(/^dependents\.(\d+)\.(.+)$/);
      if (dependent) {
        body.dependents = body.dependents || [];
        var i = Number(dependent[1]);
        body.dependents[i] = body.dependents[i] || {};
        body.dependents[i][dependent[2]] = flat[path];

        return;
      }

      var sponsor = path.match(/^sponsor\.(.+)$/);
      if (sponsor) {
        body.sponsor = body.sponsor || {};
        body.sponsor[sponsor[1]] = flat[path];

        return;
      }

      body[path] = flat[path];
    });

    // A removed dependant leaves a hole, and a sparse array posts as an
    // object with numeric keys the validator will not read as a list.
    if (body.dependents) {
      body.dependents = body.dependents.filter(function (row) { return !!row; });
    }

    return body;
  }

  /* Save when the typing stops. Every field change calls this; the timer is
     what turns a burst of them into one write. */
  function touchDraft() {
    if (!draftable()) return;
    // A post-approval draft is not written until the decision is on the form.
    // Autosave before that would be refused, and the refusal would redraw
    // the row the reader is still filling in.
    if (asksOpeningDecision() && Object.keys(openingGaps()).length) return;
    state.draftDirty = true;
    if (state.draftTimer) clearTimeout(state.draftTimer);
    state.draftTimer = setTimeout(function () {
      state.draftTimer = null;
      saveDraft();
    }, DRAFT_IDLE_MS);
  }

  /*
   * Put the unfinished application on the server.
   *
   * Quiet on the way out and quiet on the way back: an autosave the reader
   * did not ask for must never take over the screen. The one thing it does
   * say is when it last succeeded, and it stops saying anything at all the
   * moment it stops being true.
   */
  /*
   * `opts.announce` is the difference between the timer and the button.
   *
   * The timer is meant to go unnoticed: it says nothing on the way out, and
   * on failure it goes quiet rather than interrupt somebody mid-sentence. A
   * reader who PRESSED Save as draft asked a question and is owed an answer,
   * either way — so an announced save toasts, and an announced failure says
   * plainly that the draft is not saved rather than leaving them to infer it
   * from a line that stopped updating.
   */
  function saveDraft(opts) {
    opts = opts || {};
    var announce = !!opts.announce;
    // A caller waiting on this save (submit() flushing scans first) is told
    // how it ended; the timer passes nothing and is told nothing.
    var settle = typeof opts.onSettled === 'function' ? opts.onSettled : function () {};
    /*
     * A silent failure switches the autosave off so it does not keep
     * failing. Pressing Save as draft is asking again — clear that latch
     * so the button can retry instead of saying the form is not a draft.
     */
    if (announce) state.draftOff = false;
    if (asksOpeningDecision() && Object.keys(openingGaps()).length) {
      if (announce) {
        state.errors = openingGaps();
        state.pointAtGap = true;
        if (state.root) render(state.root);
        ui().toastError(answerSummary(state.errors));
      }
      settle(false);

      return;
    }
    if (!draftable()) {
      // Pressed on a form that cannot be drafted at all. Only reachable if
      // the button outlives the state that drew it; say so rather than
      // appear to have worked. An Add-On still waiting on a firm is the
      // common case: the dropdown is there, but nothing is chosen yet.
      if (announce) {
        ui().toastError(
          isAddOnIntake() && isFiling() && !state.draft.providerId
            ? 'Choose a service provider to save a draft.'
            : 'This form isn’t saved as a draft.',
        );
      }
      settle(false);

      return;
    }
    // One in flight at a time. The one that finishes will see the flag and
    // send the newer answers itself, so nothing is lost by waiting.
    if (state.draftSaving) {
      state.draftDirty = true;
      if (announce) state.draftAnnounce = true;
      // The waiting caller asks again once that one lands.
      if (opts.onSettled) setTimeout(function () { saveDraft(opts); }, 250);

      return;
    }

    var answers = draftAnswers();
    /*
     * The signature the "nothing changed" check compares on. The answers,
     * plus a name-and-size line per chosen file: two different scans in the
     * same slot must not look like the same draft, or the second one would
     * never be sent.
     */
    var payload = JSON.stringify([draftBody(), fileSignature()]);
    /*
     * Nothing typed at all. The timer simply does nothing; a reader who
     * pressed the button is told why rather than shown a "Draft saved" for
     * an empty form — and an empty save would clear the draft they may be
     * trying to keep.
     */
    if (announce && !typedAnything(answers)) {
      ui().toastError('Fill in something to save first.');
      settle(false);

      return;
    }
    /*
     * Unchanged since the last save. The timer stops here — there is nothing
     * to write. The button does not: the answer to "is my work saved?" is
     * yes, and it should say so rather than appear to have done nothing.
     */
    if (payload === state.draftSent) {
      state.draftDirty = false;
      if (announce) {
        state.draftSavedAt = state.draftSavedAt || new Date();
        paintDraftStatus();
        ui().toast('Draft saved');
      }
      settle(true);

      return;
    }

    state.draftSaving = true;
    state.draftDirty = false;
    if (announce) setDraftButtonBusy(opts.button, true);

    /*
     * The files this request actually carries: the first batch of the
     * unsaved ones. A scan dropped while it is in flight is not in the list,
     * so the reply must not mark that one saved; nor may a scan held back
     * for the next batch be.
     */
    var batch = limitFiles(parts(), MAX_UPLOADS_PER_REQUEST);
    var pendingFiles = fileSigs(batch.parts);
    // The firm this request names, to tell afterwards whether the reader
    // has picked again while it was in the air.
    var sentProvider = state.draft.providerId || '';

    // Multipart, not JSON: the scans go with the answers. FormData sets its
    // own Content-Type boundary, so none is passed here.
    fetch(draftUrl(), {
      method: 'POST',
      credentials: 'same-origin',
      headers: headers(),
      body: draftForm(batch.parts),
    }).then(function (res) {
      return res.json().catch(function () { return {}; }).then(function (json) {
        state.draftSaving = false;
        if (announce) setDraftButtonBusy(opts.button, false);
        if (res.status === 422 && json.errors) {
          /*
           * The payload was wrong, not the save path. Autosave stays on — a
           * missing provider is something they can fix, and turning the timer
           * off for that left the next keystroke unsaved.
           *
           * But only a save the reader PRESSED may redraw the form. The timer
           * fires 1.2s after a keystroke, so an unprompted re-render landed
           * while somebody was still answering the next question and took
           * their half-made choice with it: pick Enterprise Project with no
           * provider yet, and the autosave's 422 redrew the Investment row
           * under the category select, so choosing a category appeared to do
           * nothing at all. A background save now stays silent and leaves the
           * screen alone.
           */
          var pressed = announce || state.draftAnnounce;
          if (pressed) {
            applyErrors(json.errors);
            render(state.root);
            ui().toastError(firstError(json.errors) || 'Could not save this draft');
          }
          state.draftAnnounce = false;
          settle(false);

          return;
        }
        if (!res.ok) {
          /*
           * The server refused. Not shouted about when it was the timer — the
           * reader is mid-form and can still file — but the autosave goes quiet
           * rather than carry on failing, and the line that said their work was
           * safe is removed, because by now it is not.
           */
          state.draftOff = true;
          state.draftSavedAt = null;
          paintDraftStatus();
          if (announce || state.draftAnnounce) {
            var refused = (json && json.message && json.message !== 'Server Error')
              ? json.message
              : 'Could not save this draft';
            ui().toastError(refused);
          }
          state.draftAnnounce = false;
          settle(false);

          return;
        }
        if (json.draft) rememberSavedFiles(pendingFiles);
        /*
         * Keep the dependent (and sponsor) ids the server just minted
         * before any photo is painted back.
         *
         * Without them every autosave creates the family again and soft-deletes
         * the last one: the new row reuses "Dependent 1" by name and inherits
         * the wrong passport photo. Photos are then matched by those ids.
         * Matching by list index put the main applicant's face, or an older
         * child's, on the wrong row whenever the form order and the saved
         * order were not the same list.
         */
        rememberPersonIds(json.draft);
        rememberFiled(json.draft);
        if (state.files.decision_letter) {
          state.decisionLetterName = state.files.decision_letter.name || state.decisionLetterName;
          state.filed.decision_letter = true;
          state.files.decision_letter = null;
        }
        if (json.draft && json.draft.id && !state.applicationId) {
          state.draftId = json.draft.id;
        }
        /*
         * Opened from the queue and now a draft on the server, with every
         * scan this save had to carry. From here the draft row in the table
         * is this application; the copy on the device would only show it
         * twice, once as a draft and once as "Not sent".
         */
        if (json.draft && json.draft.id && !batch.heldBack) forgetRestored();
        if (json.draft && json.draft.createdAt) {
          state.createdAt = json.draft.createdAt;
        }
        /*
         * A draft's number is the server's to say, and it changes with the
         * firm: this save is where a draft that named another firm was
         * numbered under it. Kept, and drawn into the one node that shows
         * it, so the preview the reader was looking at becomes the fact.
         */
        /*
         * The draft is with another firm than this form named, and the
         * reader has not picked again since: the form was behind (somebody
         * else moved the draft, or its main application decided the firm).
         * It takes the server's word rather than go on showing a firm the
         * draft is not with, and naming it on every save.
         */
        var serverFirm = (json.draft && json.draft.answers && json.draft.answers.providerId) || '';
        if (serverFirm && serverFirm !== sentProvider && (state.draft.providerId || '') === sentProvider) {
          state.draft.providerId = serverFirm;
          state.numberPreview = null;
          var firmSelect = state.root && state.root.querySelector('[data-cip-field="providerId"]');
          if (firmSelect) firmSelect.value = serverFirm;
        }
        if (json.draft && json.draft.number) {
          state.numbered = {
            number: json.draft.number,
            providerId: serverFirm || state.draft.providerId || '',
          };
          paintNumber();
        }
        /*
         * And the table behind this form hears it now. A draft's row draws
         * its firm, its number and the applicant's name, and all three are
         * decided by saves like this one; the reader who goes back to the
         * table should find what they just did, not the row from before.
         */
        // The hub corrects its own copies when it is listening; with
        // nobody listening the stored pages are simply dropped.
        if (!state.onChanged) dropStoredListings();
        if (json.draft && state.onChanged) {
          var answers = json.draft.answers || {};
          var named = [answers.firstName, answers.lastName].filter(Boolean).join(' ');
          var patch = {
            id: json.draft.id,
            clientUid: json.draft.clientUid || null,
            number: json.draft.displayNumber || json.draft.number,
            internalNumber: json.draft.number,
            provider: json.draft.provider,
            providerId: answers.providerId,
            providerCode: json.draft.providerCode,
            phase: json.draft.phase || '',
            status: json.draft.status || 'draft',
            statusLabel: json.draft.statusLabel || 'Draft',
            statusTone: json.draft.statusTone || 'neutral',
          };
          if (named) patch.applicantName = upperName(named);
          state.onChanged([patch]);
        }
        /*
         * Recompute after ids landed so the next "unchanged" check includes
         * them. Not when scans were held back: that signature would say the
         * draft is whole and the next save would stop before sending them.
         */
        if (batch.heldBack) state.draftDirty = true;
        else state.draftSent = JSON.stringify([draftBody(), fileSignature()]);
        state.draftSavedAt = new Date();
        paintDraftStatus();
        if (announce || state.draftAnnounce) ui().toast('Draft saved');
        state.draftAnnounce = false;
        settle(true);
        // Answers changed while that was in the air, or scans are waiting.
        if (state.draftDirty && !opts.onSettled) saveDraft();
      });
    }).catch(function () {
      /*
       * Never delivered — the offline case. The autosave is not queued: the
       * write queue is for work the reader asked for and is told about, and
       * filling it with a copy of a half-typed form every few seconds would
       * bury the filings that matter. It simply tries again on the next
       * change, and says nothing it cannot stand behind in the meantime.
       *
       * A pressed save is different: the reader asked, so they are told the
       * draft is on no server yet rather than left believing it is.
       */
      state.draftSaving = false;
      state.draftSavedAt = null;
      paintDraftStatus();
      if (announce) setDraftButtonBusy(opts.button, false);
      if (announce || state.draftAnnounce) {
        ui().toastError('Could not reach the server. This draft isn’t saved yet.');
      }
      state.draftAnnounce = false;
      settle(false);
    });
  }

  /*
   * Put the scans on the draft, a batch at a time, until no more than one
   * request's worth is left for the filing itself.
   *
   * A filing goes up as one request, and a request carries at most
   * MAX_UPLOADS_PER_REQUEST scans. The draft is where the rest go first: it
   * is the same row the filing completes, so a scan saved here is a scan
   * the filing does not send. `done(true)` when the filing may go.
   */
  function flushScans(done) {
    if (limitFiles(parts(), MAX_UPLOADS_PER_REQUEST).heldBack === 0) {
      done(true);

      return;
    }
    if (!draftable()) {
      done(false);

      return;
    }
    saveDraft({
      onSettled: function (ok) {
        if (ok) flushScans(done);
        else done(false);
      },
    });
  }

  /* The pressed button, while its save is in the air. */
  function setDraftButtonBusy(button, busy) {
    if (!button) return;
    button.disabled = !!busy;
    // The label only, so the button's icon stays.
    var label = button.querySelector('span') || button;
    if (busy) {
      button.dataset.cipDraftLabel = label.textContent;
      label.textContent = 'Saving…';
    } else {
      label.textContent = button.dataset.cipDraftLabel || 'Save as draft';
    }
  }

  /*
   * Stop saving this form as a draft, without touching the draft the server
   * holds. What a parked filing needs: see park().
   */
  function stopDraft() {
    if (state.draftTimer) { clearTimeout(state.draftTimer); state.draftTimer = null; }
    state.draftSent = '';
    state.draftSavedAt = null;
    state.draftResumed = false;
  }

  /*
   * The application was filed, or the reader threw the form away.
   *
   * Fire and forget: the filing has already landed and a draft that outlives
   * it would offer to resume work that is now an application. A failure here
   * is picked up by the next save, which overwrites it anyway.
   */
  function clearDraft() {
    var named = (editingDraft() && state.applicationId) ? state.applicationId : state.draftId;
    stopDraft();
    // A filed application has no draft to discard. A draft discards itself
    // by name. Deleting "the latest draft of this phase" threw away a
    // different person's unfinished application.
    if (!named || (state.applicationId && !editingDraft())) return;

    fetch(DRAFT_URL + '?application=' + encodeURIComponent(named), {
      method: 'DELETE',
      credentials: 'same-origin',
      headers: headers({ 'Content-Type': 'application/json' }),
    }).catch(function () {});
  }

  /*
   * Put a saved draft back into the form.
   *
   * The answers are the wizard's own field paths, so this is a copy rather
   * than a translation. The scans come back as filed slots and photo URLs,
   * so the controls mark them answered rather than asking for them again.
   */
  function restoreDraft(draft) {
    if (!draft || !draft.answers) return false;
    var paths = Object.keys(draft.answers);
    if (!paths.length) return false;

    paths.forEach(function (path) { state.draft[path] = draft.answers[path]; });
    state.dependents = Math.min(Number(draft.dependents) || 0, MAX_DEPENDENTS);
    state.draftSavedAt = draft.savedAt ? new Date(draft.savedAt) : null;
    state.draftResumed = true;

    rememberFiled(draft);

    if (isAddOnIntake() && state.draft.parentCipNumber && state.draft.parentCorNumber) {
      lookupParent();
    }

    // What was just put back is what the server holds, so an untouched
    // resume does not immediately re-post the same answers.
    state.draftSent = JSON.stringify([draftBody(), fileSignature()]);

    return true;
  }

  /*
   * Where a saved slot belongs on this form.
   *
   * Main applicant and sponsor paths are already their own. A dependent
   * path is positional on the server (`dependents.0` is whoever was saved
   * first), which is not always the row on screen (the file lists children
   * youngest-first). The person id is the link. A slot whose person is not
   * on this form is dropped rather than painted onto whoever sits at that
   * index.
   */
  function formPathForServerSlot(draft, path) {
    var match = String(path).match(/^dependents\.(\d+)\.(.+)$/);
    if (!match) return path;

    var serverId = draft.answers && draft.answers['dependents.' + match[1] + '.id'];
    if (!serverId) return 'dependents.' + match[1] + '.' + match[2];

    for (var i = 0; i < state.dependents; i++) {
      if (state.draft['dependents.' + i + '.id'] === serverId) {
        return 'dependents.' + i + '.' + match[2];
      }
    }

    return null;
  }

  function rememberFiled(draft) {
    if (!draft) return;
    (draft.filed || []).forEach(function (path) {
      var local = formPathForServerSlot(draft, path);
      if (local) state.filed[local] = true;
    });
    Object.keys(draft.previews || {}).forEach(function (path) {
      if (!draft.previews[path]) return;
      var local = formPathForServerSlot(draft, path);
      if (!local) return;
      if (!state.previews[local]) state.previews[local] = draft.previews[path];
      state.filed[local] = true;
    });
  }

  /**
   * Stamp person ids from a draft response into the form without clobbering
   * anything the reader is still typing.
   *
   * Only paths that name a person (`dependents.N.id`, `sponsor.id`) are
   * taken. Names, dates and the rest stay with the live draft.
   *
   * Dependents are matched by identity, not by list index. The server used
   * to return them sorted by qualified-dependent ordinal (youngest first),
   * which is not the order the form rows sit in. Stamping ids by index then
   * made the next autosave write each child's date of birth onto the other.
   */
  function rememberPersonIds(draft) {
    if (!draft || !draft.answers) return;

    var sponsorId = draft.answers['sponsor.id'];
    if (sponsorId) state.draft['sponsor.id'] = sponsorId;

    var serverRows = [];
    var count = Number(draft.dependents) || 0;
    for (var i = 0; i < count; i++) {
      var id = draft.answers['dependents.' + i + '.id'];
      if (!id) continue;
      serverRows.push({
        id: id,
        firstName: upperName(draft.answers['dependents.' + i + '.firstName'] || ''),
        lastName: upperName(draft.answers['dependents.' + i + '.lastName'] || ''),
        dateOfBirth: String(draft.answers['dependents.' + i + '.dateOfBirth'] || ''),
      });
    }
    if (!serverRows.length) return;

    var used = {};
    for (var formIndex = 0; formIndex < state.dependents; formIndex++) {
      var prefix = 'dependents.' + formIndex + '.';
      var existing = state.draft[prefix + 'id'];
      if (existing) {
        var kept = false;
        for (var k = 0; k < serverRows.length; k++) {
          if (serverRows[k].id === existing) { kept = true; break; }
        }
        if (kept) {
          used[existing] = true;
          continue;
        }
      }

      var formFirst = upperName(state.draft[prefix + 'firstName'] || '');
      var formLast = upperName(state.draft[prefix + 'lastName'] || '');
      var formDob = String(state.draft[prefix + 'dateOfBirth'] || '');

      var match = null;
      for (var s = 0; s < serverRows.length; s++) {
        var row = serverRows[s];
        if (used[row.id]) continue;
        if (row.firstName !== formFirst || row.lastName !== formLast) continue;
        if (formDob && row.dateOfBirth && formDob !== row.dateOfBirth) continue;
        match = row;
        break;
      }

      // Blank rows (name not typed yet) may still take the same index — there
      // is nothing to mis-assign a date of birth onto.
      if (!match && !formFirst && !formLast
        && serverRows[formIndex] && !used[serverRows[formIndex].id]) {
        match = serverRows[formIndex];
      }

      if (match) {
        state.draft[prefix + 'id'] = match.id;
        used[match.id] = true;
      }
    }
  }

  /* When the draft was last saved, in the reader’s own words. */
  function savedAgo() {
    if (!state.draftSavedAt) return '';
    var seconds = Math.round((Date.now() - state.draftSavedAt.getTime()) / 1000);
    if (seconds < 60) return 'just now';
    var minutes = Math.round(seconds / 60);
    if (minutes < 60) return minutes === 1 ? 'a minute ago' : minutes + ' minutes ago';
    if (window.TMAUserTime && window.TMAUserTime.time) return 'at ' + window.TMAUserTime.time(state.draftSavedAt);

    return 'earlier';
  }

  /*
   * The one line the autosave is allowed to write on the screen.
   *
   * Patched in place rather than re-rendered: a render while somebody is
   * typing rebuilds the controls under them, and this fires every few
   * seconds. There is no line at all until there is something true to say.
   */
  function paintDraftStatus() {
    var root = state.root;
    if (!root) return;
    var slot = root.querySelector('[data-cip-draft-status]');
    if (!slot) return;
    slot.textContent = state.draftSavedAt ? 'Draft saved ' + savedAgo() : '';
  }

  function submit() {
    var root = state.root;
    if (!root || state.saving) return;
    if (fieldsLocked()) {
      ui().toastError('This application’s original submission package is locked and cannot be modified.');
      return;
    }

    if (isAddOnIntake() && isFiling() && state.openAddOn
      && state.openAddOn.id !== state.draftId && state.openAddOn.id !== state.applicationId) {
      ui().toastError('An Add-On application is already in progress for this file.');
      return;
    }

    var found = missing();
    if (Object.keys(found).length) {
      state.errors = found;
      state.pointAtGap = true;
      render(root);
      ui().toastError(answerSummary(found));

      return;
    }

    var fromAddress = addressOnlyPhotos();
    if (fromAddress.length) {
      state.saving = true;
      adoptPhotoUrls(fromAddress, function () {
        state.saving = false;
        submit();
      });

      return;
    }

    /*
     * The decision was captured at the start of the form. Add sends that
     * answer with the filing. A letter already stored on the draft is not
     * uploaded again.
     */
    if (asksOpeningDecision() && state.draft.outcome) {
      state.outcome = state.draft.outcome;
      state.decision = {
        decision: state.draft.outcome === 'approved' ? 'granted' : 'denied',
        decidedAt: state.draft.decided_at || '',
        note: state.draft.decision_note || '',
        letter: state.filed.decision_letter ? null : (state.files.decision_letter || null),
      };
    }

    state.saving = true;
    if (state.onSaving) state.onSaving(true);

    /*
     * More scans than one request may carry.
     *
     * A filing sends them through the draft first (flushScans), because a
     * second request to the create endpoint would be a second application.
     * An edit of a filed application has no draft, so it posts to its own
     * URL as many times as it takes, the answers each time and the next
     * batch of scans with them: see the success branch below.
     */
    var batch = limitFiles(parts(), MAX_UPLOADS_PER_REQUEST);
    if (batch.heldBack && isFiling()) {
      // A silent autosave failure switched the timer off; filing is asking.
      state.draftOff = false;
      flushScans(function (ok) {
        state.saving = false;
        if (state.onSaving) state.onSaving(false);
        if (ok) submit();
        else ui().toastError('Could not upload the files. Try again.');
      });

      return;
    }

    // Editing posts to the application's own URL. Still POST, not PUT: PHP
    // parses a multipart body for POST only, and these carry files.
    /*
     * Filing a draft is a FILING, not an edit.
     *
     * A draft has never been filed, so it goes to the create endpoint — that
     * is where the full rules are asked and where the row is moved out of
     * Draft. It carries its own id in the body (see parts()), so the filing
     * completes that row rather than numbering a second one. Only an
     * application somebody has actually filed posts to its own URL.
     */
    var url = isFiling()
      ? '/portal/cip/applications'
      : '/portal/cip/applications/' + encodeURIComponent(state.applicationId);

    // Captured now, not inside the failure handler. The handler runs later,
    // and by then the form may have moved on. The queue has to replay this
    // request, the one the form already checked, not whatever is on screen
    // when the network finally gives up.
    var sent = decisionParts().concat(batch.parts);
    // An administrator's "notify when I save": once, on the request that
    // finishes the save, never on a batch of scans before it.
    if (notifiesOnSave() && state.notifyOnSave && !batch.heldBack) {
      sent = sent.concat([{ name: 'notify', value: '1' }]);
      if (state.notifyNote && state.notifyNote.trim()) {
        sent = sent.concat([{ name: 'notifyNote', value: state.notifyNote.trim() }]);
      }
    }

    var delivered = false;
    fetch(url, {
      method: 'POST',
      credentials: 'same-origin',
      // No Content-Type: the browser sets the multipart boundary itself.
      headers: headers(),
      // The request that files it carries the decision with it. A batch
      // with scans still held back is not that request: it is an edit
      // posting in turns, and a filing flushed its scans above.
      body: body(sent),
    }).then(function (res) {
      // The desktop app answers a dead network with its own 502: that is
      // "never arrived", like a rejected fetch, not the server saying no.
      if (res.headers && res.headers.get('x-tma-offline') === '1') throw new TypeError('offline');
      delivered = true;

      return res.json().catch(function () { return {}; }).then(function (json) {
        state.saving = false;
        if (state.onSaving) state.onSaving(false);

        /*
         * Refused, so nothing was filed and the answer to "approved or
         * denied?" is asked again with the next Add. Kept, it rode along
         * with whatever the reader typed next: correct the form into a
         * different applicant and they were filed as Denied, and emailed,
         * with no question asked. The one refusal that keeps it is the
         * duplicate, whose own dialog files this same application anyway.
         */
        if (!res.ok && !(res.status === 409 && json.duplicate) && !state.draft.outcome) state.outcome = null;

        if (res.status === 422 && json.errors) {
          // Once per press: a photo on screen the server did not get goes again.
          if (!state.photoResent && resendShownPhotos(json.errors)) {
            state.photoResent = true;
            submit();

            return;
          }
          state.photoResent = false;
          var decisionSaid = takeDecisionError(json.errors);
          // The server's word, field by field, already keyed to our paths,
          // except that one file in a list objects as `passportBioPage.0` and
          // the control it belongs to is `passportBioPage`.
          applyErrors(json.errors);
          state.pointAtGap = true;
          render(root);
          ui().toastError(decisionSaid || answerSummary(state.errors));

          return;
        }

        // The same person is already on file; only an administrator sees
        // this — everyone else was refused with a message above.
        if (res.status === 409 && json.duplicate) {
          confirmDuplicate(json.duplicate);

          return;
        }

        if (res.status === 409 && json.unmatchedParent) {
          confirmUnmatchedParent(json.unmatchedParent);

          return;
        }

        if (!res.ok) {
          ui().toastError(httpFailure(res, json));

          return;
        }

        // Landed: the table pages kept on this device are out of date.
        dropStoredListings();

        // The next batch of scans, on the same application.
        if (batch.heldBack) {
          rememberSavedFiles(fileSigs(batch.parts));
          // The first request is the one that changed the firm; what it
          // moved is kept for the caller, who hears only from the last.
          if (json.moved && json.moved.length) state.moved = json.moved;
          submit();

          return;
        }

        /*
         * Filed. The draft is thrown away here rather than left to expire:
         * it is now an application with a number, and a wizard that offered
         * to resume it would invite the reader to file the same person twice.
         */
        clearDraft();
        forgetRestored();
        // Told once: the next save starts unticked again.
        state.notifyOnSave = false;
        state.notifyNote = '';
        // The caller announces this, it knows where the reader lands next.
        var moved = (json.moved && json.moved.length) ? json.moved : (state.moved || null);
        state.moved = null;
        if (state.onDone) state.onDone(json.application, { moved: moved });
      });
    }).catch(function (err) {
      /*
       * The server answered and something after that went wrong here. That
       * is not offline: it used to be read as offline, and a filing the firm
       * already had was parked as "saved on this device". The table and the
       * form are put back in step with the firm instead.
       */
      if (delivered) {
        if (window.console) console.error('[cip-intake] after the answer', err);
        state.saving = false;
        if (state.onSaving) state.onSaving(false);
        dropStoredListings();
        ui().toastError(isFiling() ? 'Filed, but this screen could not catch up. Refresh to see it.' : 'Saved, but this screen could not catch up. Refresh to see it.');

        return;
      }
      /*
       * Nothing was delivered. Not "the server said no", the request never
       * arrived, which is the offline case and the whole reason the queue
       * exists. The form has already checked everything the server checks,
       * so parking it is a reasonable bet rather than a hope.
       */
      park(url, sent);
    });
  }

  /**
   * Approved or denied: the question Add asks before it files.
   *
   * Asked in the dialog the portal records every other decision in, which
   * the page that mounted this form lends it (askDecision): the day, the
   * outcome, the notes and the Unit's letter, with the same checks. What
   * comes back is kept here and sent with the filing.
   */
  function askOutcome() {
    // A service provider's Add files the application. The decision dialog
    // is the firm's, and this form does not open it for them.
    if (!recordsDecision()) {
      state.decision = null;
      state.outcome = 'post_approval';
      submit();

      return;
    }

    if (state.askDecision) {
      state.askDecision(state.decision, function (answer) {
        if (!answer) return;

        /*
         * Skipped: this file has no decision yet. It enters the lane
         * undecided, the way one moved across from Approved does, and is
         * asked for its Stage 1 documents; the decision is recorded from the
         * status menu when there is one.
         */
        if (answer.skipped) {
          state.decision = null;
          state.outcome = 'post_approval';
          submit();

          return;
        }

        state.decision = {
          decision: answer.decision,
          decidedAt: answer.decidedAt || '',
          note: answer.note || '',
          letter: answer.letter || null,
        };
        state.outcome = answer.decision === 'granted' ? 'approved' : 'denied';
        submit();
      });

      return;
    }

    // Mounted by a page that lends no dialog: the bare question. The
    // server asks for the letter, so this files nothing without one.
    ui().openModal({
      title: 'Post-approval application',
      body: '<p class="tma-portal-modal__text">Was this application approved or denied?</p>' +
        '<div class="tma-portal-modal__foot">' +
        '<button type="button" class="tma-no-data__btn tma-portal-btn--ghost" data-outcome-cancel>Cancel</button>' +
        '<button type="button" class="tma-no-data__btn tma-portal-btn--ghost" data-outcome="denied">Denied</button>' +
        '<button type="button" class="tma-no-data__btn" data-outcome="approved">Approved</button>' +
        '</div>',
      onMount: function (host) {
        host.querySelector('[data-outcome-cancel]').addEventListener('click', function () {
          ui().closeModal();
        });
        Array.prototype.forEach.call(host.querySelectorAll('[data-outcome]'), function (btn) {
          btn.addEventListener('click', function () {
            ui().closeModal();
            state.outcome = btn.getAttribute('data-outcome');
            submit();
          });
        });
      },
    });
  }

  /**
   * The server found this applicant already on file, and the reader is an
   * administrator, whose call it is. Filing anyway resubmits with their
   * approval on it; nobody else is ever offered the button.
   */
  function confirmDuplicate(duplicate) {
    ui().openModal({
      title: 'Already on file',
      body: '<p class="tma-portal-modal__text">' +
        esc((duplicate.name || 'This applicant') + ' already has application ' + duplicate.internalNumber + '.') +
        '</p>' +
        '<div class="tma-portal-modal__foot">' +
        '<button type="button" class="tma-no-data__btn tma-portal-btn--ghost" data-dup-cancel>Cancel</button>' +
        '<button type="button" class="tma-no-data__btn" data-dup-file>File anyway</button>' +
        '</div>',
      onMount: function (host) {
        host.querySelector('[data-dup-cancel]').addEventListener('click', function () {
          // Not filed after all: the answer goes with it (see submit()).
          state.outcome = null;
          ui().closeModal();
        });
        host.querySelector('[data-dup-file]').addEventListener('click', function () {
          ui().closeModal();
          state.allowDuplicate = true;
          submit();
        });
      },
    });
  }

  /**
   * The CIP number is not a file in the portal. Filing is still allowed,
   * but only after the reader says they want to go ahead with what they typed.
   */
  function confirmUnmatchedParent(unmatched) {
    var number = (unmatched && unmatched.cipNumber) || state.draft.parentCipNumber || 'This CIP number';
    ui().openModal({
      title: 'CIP number not in the portal',
      body: '<p class="tma-portal-modal__text">' +
        esc(number) + ' was not found in the portal. Go ahead and file this Add-On with the number you entered?' +
        '</p>' +
        '<div class="tma-portal-modal__foot">' +
        '<button type="button" class="tma-no-data__btn tma-portal-btn--ghost" data-unmatched-cancel>Go back</button>' +
        '<button type="button" class="tma-no-data__btn" data-unmatched-file>Go ahead</button>' +
        '</div>',
      onMount: function (host) {
        host.querySelector('[data-unmatched-cancel]').addEventListener('click', function () {
          ui().closeModal();
        });
        host.querySelector('[data-unmatched-file]').addEventListener('click', function () {
          ui().closeModal();
          state.allowUnmatchedParent = true;
          submit();
        });
      },
    });
  }

  /**
   * Save this application on the device instead.
   *
   * Reached only when the request could not be delivered. The reader is told
   * plainly that it is on this machine and not yet at the firm, a "Saved"
   * that meant two different things depending on the wifi would be the worst
   * possible outcome of this whole feature.
   */
  function park(url, sent) {
    var root = state.root;
    var editing = !!state.applicationId;
    var done = function () {
      state.saving = false;
      if (state.onSaving) state.onSaving(false);
    };

    if (!window.TMAQueue || !window.TMAQueue.usable()) {
      done();
      ui().toastError('Could not reach the server');

      return;
    }

    var queuedParts = sent || decisionParts().concat(parts());

    window.TMAQueue.add({
      kind: 'cip.application',
      label: editing
        ? 'Changes to application ' + ((state.record && state.record.number) || '')
        : 'A new application for ' + fullName(),
      method: 'POST',
      url: url,
      // With the decision a post-approval filing records, letter included:
      // the replay is the request that files it.
      parts: queuedParts,
      /*
       * A filing carries the key the wizard minted, and the server answers a
       * second landing of it with the first. So the queue may keep trying it
       * for as long as the firm cannot be reached, instead of giving up after
       * two tries on a wifi with no internet behind it.
       */
      repeatable: queuedParts.some(function (part) {
        return part && part.name === 'submissionId' && part.value;
      }),
      // Everything drawn from this application, wherever it was cached. Two
      // prefixes because two screens ask different questions of the same
      // record: the profile keys on the client, the wizard on the application.
      // And the hub caches: the replay files scans into the applicant's
      // folders and creates the client record itself, and it runs through the
      // queue's own fetch rather than TMAFilesNet or clientsFetch, so
      // neither seam that invalidates every other write ever sees this one.
      // And the table pages kept on this device: `cip:application:` is not a
      // prefix of `cip:applications:`, so they outlived the filing.
      invalidate: ['cip:application:', 'cip:application-record:', 'cip:applications:', 'files:listing:', 'clients:'],
    }).then(function () {
      done();
      /*
       * The form stops saving itself, and the draft on the server is LEFT.
       *
       * It used to be deleted here, on the theory that the DELETE would not be
       * delivered either. On a flaky line it was: the big filing failed, the
       * small DELETE got through, and the scans already saved on that draft
       * went with it. The filing waiting here does not re-send them (the
       * server has them), so when it landed it was refused for documents the
       * reader had attached, and was never filed. The queued filing names the
       * draft, and completes that same row when it lands
       * (CipApplicationController::store), so leaving it costs nothing and
       * keeps the firm a copy if this device never comes back.
       */
      stopDraft();
      forgetRestored();
      if (state.onDone) state.onDone(editing ? optimistic() : null, { queued: true });
    }).catch(function () {
      done();
      ui().toastError('Could not reach the server');
      if (root) render(root);
    });
  }

  /* ── a queued filing, back in the form ─────────────────────────── */

  var RESTORE_KEY = 'tma.cip.restoreQueued';

  /*
   * Fields that belong to one attempt at sending, not to the application.
   * The form mints its own submission key and finds its own draft; carrying
   * the old ones over would tie this filing to a send that already failed.
   */
  var RESTORE_SKIP = {
    submissionId: 1, draftId: 1, providerWas: 1, uploadCount: 1, phase: 1,
    allowDuplicate: 1, allowUnmatchedParent: 1, decision_note: 1,
  };

  /*
   * The queued entry the sync panel asked this form to open, if it is for
   * the application this form is opening. Read once: a later open of the
   * form is a fresh one.
   */
  function takeQueuedRestore(applicationId) {
    var raw = null;
    try {
      raw = window.sessionStorage.getItem(RESTORE_KEY);
      window.sessionStorage.removeItem(RESTORE_KEY);
    } catch (e) { return Promise.resolve(null); }
    if (!raw || !window.TMAQueue) return Promise.resolve(null);

    var asked = null;
    try { asked = JSON.parse(raw); } catch (e) { return Promise.resolve(null); }
    if (!asked || String(asked.applicationId || '') !== String(applicationId || '')) {
      return Promise.resolve(null);
    }

    var known = window.TMAQueue.ready ? window.TMAQueue.ready() : Promise.resolve();

    return known.then(function () { return window.TMAQueue.all(); }).then(function (entries) {
      return entries.filter(function (e) { return e.id === asked.id; })[0] || null;
    }).catch(function () { return null; });
  }

  function asFile(blob, filename) {
    if (!blob) return null;
    var name = filename || blob.name || 'upload';
    try {
      return new File([blob], name, { type: blob.type || 'application/octet-stream' });
    } catch (e) {
      return blob;
    }
  }

  /*
   * Lay a queued filing over the form: its answers into the draft, its scans
   * back into their slots, a photo with its preview. The reverse of parts().
   */
  function restoreQueued(entry) {
    var lastDependent = -1;
    (entry.parts || []).forEach(function (part) {
      if (!part || !part.name || RESTORE_SKIP[part.name]) return;
      var name = String(part.name);
      var list = /\[\]$/.test(name);
      if (list) name = name.slice(0, -2);
      var path = name.replace(/\[([^\]]*)\]/g, '.$1');
      var dependent = path.match(/^dependents\.(\d+)\./);
      if (dependent) lastDependent = Math.max(lastDependent, Number(dependent[1]));

      if (part.file) {
        var file = asFile(part.file, part.filename);
        if (list) {
          state.documents[path] = (state.documents[path] || []).concat([file]);
        } else {
          state.files[path] = file;
          previewFor(path, file);
        }

        return;
      }
      state.draft[path] = part.value == null ? '' : String(part.value);
    });
    if (lastDependent + 1 > state.dependents) {
      state.dependents = Math.min(lastDependent + 1, MAX_DEPENDENTS);
    }
    state.restoredFrom = entry.id;
  }

  function previewFor(path, file) {
    if (!/passportPhoto$/.test(path) || !file || !/^image\//.test(file.type || '')) return;
    try {
      var reader = new FileReader();
      reader.onload = function () {
        state.previews[path] = reader.result;
        if (state.root && !state.loading) render(state.root);
      };
      reader.readAsDataURL(file);
    } catch (e) { /* the file still goes up; only the thumbnail is missing */ }
  }

  /* Filed, or queued again from here: the old copy in the queue is done. */
  function forgetRestored() {
    var id = state.restoredFrom;
    state.restoredFrom = null;
    if (id != null && window.TMAQueue) window.TMAQueue.forget(id);
  }

  /* ── Delete ─────────────────────────────────────────────────────── */

  var DISCARD_WAIT_MS = 15000;

  /* An autosave already on the wire finishes first, or it would bring the
     draft straight back after the delete. */
  function whenDraftIdle() {
    var started = Date.now();

    return new Promise(function (resolve) {
      (function check() {
        if (!state.draftSaving || Date.now() - started > DISCARD_WAIT_MS) { resolve(); return; }
        setTimeout(check, 100);
      })();
    });
  }

  /*
   * Throw this application away: the draft on the server, if there is one,
   * and the copy waiting on this device, if it came from there. Only a new
   * filing or a draft can be deleted this way; a filed application is the
   * firm's record and is closed through its status, not deleted.
   *
   * Resolves true once nothing of it is left.
   */
  function discard() {
    if (state.applicationId && !editingDraft()) return Promise.resolve(false);
    state.discarded = true;
    if (state.draftTimer) { clearTimeout(state.draftTimer); state.draftTimer = null; }

    return whenDraftIdle().then(function () {
      forgetRestored();
      var named = (editingDraft() && state.applicationId) ? state.applicationId : state.draftId;
      if (!named) return true;

      return fetch(DRAFT_URL + '?application=' + encodeURIComponent(named), {
        method: 'DELETE',
        credentials: 'same-origin',
        headers: headers({ 'Content-Type': 'application/json' }),
      }).then(function (res) {
        // Already gone is what was asked for.
        if (res.ok || res.status === 404) {
          state.draftId = null;
          dropStoredListings();

          return true;
        }
        state.discarded = false;

        // Refused: not this reader's to delete. The server says why.
        return res.json().catch(function () { return {}; }).then(function (json) {
          return { ok: false, message: (json && json.message) || '' };
        });
      }, function () {
        state.discarded = false;

        return false;
      });
    });
  }

  function mintKey() {
    if (window.crypto && crypto.randomUUID) return crypto.randomUUID();

    return 'sub-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 10);
  }

  function fullName() {
    return [state.draft.firstName, state.draft.lastName]
      .filter(Boolean).join(' ') || 'an applicant';
  }

  /**
   * What the record will say once the queued change lands.
   *
   * The server builds the real one; this is the same answers laid over the
   * copy the form was opened with, so the profile behind the reader shows
   * what they just typed rather than what they just replaced. It carries
   * `pendingSync` so every screen that draws it can say so, a local copy
   * that looked identical to a filed one would be a lie by omission.
   *
   * Files are deliberately not reflected. A scan chosen offline is in the
   * queue, not on the server, and marking a requirement answered before it
   * has been uploaded would tell the reader a checklist is complete when the
   * firm cannot see the document.
   */
  function optimistic() {
    if (!state.record) return null;

    var record = JSON.parse(JSON.stringify(state.record));
    var apply = function (person, prefix) {
      if (!person) return person;
      PERSON_FIELDS.forEach(function (f) {
        if (state.draft[prefix + f] !== undefined) person[f] = state.draft[prefix + f];
      });
      person.name = [person.firstName, person.lastName].filter(Boolean).join(' ');

      return person;
    };

    record.providerId = state.draft.providerId || record.providerId;
    record.investmentTypeValue = state.draft.investmentType || '';
    record.investmentTypeOther = state.draft.investmentTypeOther || '';
    record.investmentType = investmentLabel();
    record.sponsored = sponsored();

    apply(record.applicant, '');
    if (record.applicant) {
      CONTACT_FIELDS.forEach(function (f) { record.applicant[f] = state.draft[f]; });
      record.applicant.emailNotifications = state.draft.emailNotifications !== '0';
    }
    // A sponsor added offline has no filed record to lay answers over, and
    // inventing one would put a person on the screen the server has never
    // heard of. The queued write is what creates them.
    if (record.sponsor) apply(record.sponsor, 'sponsor.');
    if (!sponsored()) record.sponsor = null;

    record.dependents = [];
    for (var i = 0; i < state.dependents; i++) {
      var p = 'dependents.' + i + '.';
      var id = state.draft[p + 'id'];
      var filed = (state.record.dependents || []).filter(function (d) {
        return d.id && d.id === id;
      })[0];
      var dependent = filed ? JSON.parse(JSON.stringify(filed)) : { id: null, role: 'dependent', documents: [], outstanding: [] };
      dependent.firstName = state.draft[p + 'firstName'] || '';
      dependent.lastName = state.draft[p + 'lastName'] || '';
      dependent.dateOfBirth = state.draft[p + 'dateOfBirth'] || '';
      dependent.relationship = state.draft[p + 'relationship'] || 'qualified_dependent';
      dependent.name = [dependent.firstName, dependent.lastName].filter(Boolean).join(' ');
      record.dependents.push(dependent);
    }
    record.familySize = 1 + (record.sponsor ? 1 : 0) + record.dependents.length;

    record.pendingSync = true;

    return record;
  }

  /* The display string for the chosen investment type, the free text once
     somebody picked Other, the enterprise category beside Enterprise Project,
     the option's own label otherwise. */
  function investmentLabel() {
    var value = state.draft.investmentType || '';
    if (value === 'other') return state.draft.investmentTypeOther || 'Other';
    var option = ((state.options && state.options.investmentTypes) || [])
      .filter(function (o) { return o.value === value; })[0];
    var label = option ? option.label : value;
    if (value === 'enterprise_project' && state.draft.investmentTypeOther) {
      var category = ((state.options && state.options.enterpriseCategories) || [])
        .filter(function (o) { return o.value === state.draft.investmentTypeOther; })[0];
      if (category) return label + ' — ' + category.label;
    }

    return label;
  }

  /* ── mount ─────────────────────────────────────────────────────── */

  /*
   * Put a filed application back into the form.
   *
   * Every answer goes into the same draft keys the form writes, so editing is
   * the create form with values in it rather than a second screen that has to
   * be kept in step. What cannot come back as a value is a file: the uploads
   * are on the server, so the controls remember what is already filed and ask
   * for a replacement rather than an answer.
   */
  function prefill(app) {
    var into = function (prefix, person) {
      if (!person) return;
      PERSON_FIELDS.forEach(function (f) {
        var value = person[f] || '';
        state.draft[prefix + f] = (f === 'firstName' || f === 'lastName') ? upperName(value) : value;
      });
      /*
       * The photo is answered by its SLOT, or by the person's own stored
       * picture. `photo` is a display URL and falls back to the client's
       * avatar when the person has no passport photo of their own, so
       * reading it here asked the wrong question twice over: a person
       * wearing the client's face counted as answered, and a filed photo
       * whose slot the record described but whose URL was absent counted as
       * missing — which is the form showing the picture and demanding it in
       * the same breath.
       *
       * A draft keeps the scan on the person (`passportPhotoUrl`) even
       * before the checklist slot is what a filed application would call
       * filled, so that URL is enough: showing the client's avatar in the
       * control put a face on screen beside "The passport photo field is
       * required".
       */
      var photoSlot = (person.documents || []).filter(function (d) {
        return d.type === 'passport_photo';
      })[0];
      var photoFiled = !!(photoSlot && photoSlot.uploaded);
      /*
       * This person's own passport photo, and nothing else.
       *
       * `person.photo` on the main applicant falls back to the client
       * record's face. Using it here put that picture in the passport
       * control, and a later save could file it onto a dependent whose
       * row had been lined up with the wrong index.
       */
      var ownPhoto = person.passportPhotoUrl
        || (photoFiled && photoSlot && (photoSlot.previewUrl || photoSlot.thumbUrl))
        || (person.role !== 'main_applicant' ? (person.photo || null) : null);

      if (ownPhoto) {
        state.previews[prefix + 'passportPhoto'] = ownPhoto;
      }
      state.filed[prefix + 'passportPhoto'] = photoFiled || !!person.passportPhotoUrl;
      docFields(sectionForPath(prefix || 'x')).forEach(function (doc) {
        var slot = (person.documents || []).filter(function (d) {
          return d.type === doc.key;
        })[0];
        state.filed[prefix + doc.field] = !!(slot && slot.uploaded);
        state.filedMeta[prefix + doc.field] = slot ? {
          uploaded: !!slot.uploaded,
          status: slot.status || 'pending_upload',
          statusLabel: slot.statusLabel || '',
          updateReason: slot.updateReason || '',
          fileId: slot.fileId || null,
          fileName: slot.fileName || null,
          fileSize: slot.fileSize || null,
          fileExt: slot.fileExt || null,
        } : null;
      });
    };

    state.draft.providerId = app.providerId || '';
    state.draft.cipNumber = app.cipNumber || '';
    state.draft.investmentType = app.investmentTypeValue || '';
    state.draft.investmentTypeOther = app.investmentTypeOther || '';
    state.draft.sponsored = app.sponsored ? '1' : '0';
    if (app.decision === 'post_approved' || app.decision === 'granted') state.draft.outcome = 'approved';
    else if (app.decision === 'post_denied' || app.decision === 'denied') state.draft.outcome = 'denied';
    if (app.decidedAt) state.draft.decided_at = app.decidedAt;
    if (app.decisionNote) state.draft.decision_note = app.decisionNote;
    if (app.decisionLetter && app.decisionLetter.fileId) {
      state.filed.decision_letter = true;
      state.decisionLetterName = app.decisionLetter.fileName || 'Decision letter.pdf';
    }
    if (app.addonType) state.draft.addonType = app.addonType;
    if (app.parent) {
      /*
       * A parent block with resolved === false is what was TYPED against a
       * file the portal does not hold. The answers go back into the controls,
       * but it is not a confirmed parent: adopting it as state.parent would
       * draw the found tick (and demand a COR) against nothing.
       */
      state.parent = app.parent.resolved === false ? null : app.parent;
      state.draft.parentCipNumber = app.parent.cipNumber || '';
      state.draft.parentCorNumber = app.parent.corNumber || '';
      state.draft.parentApplicantName = app.parent.applicantName || '';
      if (app.parent.providerId) state.draft.providerId = app.parent.providerId;
    }

    into('', app.applicant);
    if (app.applicant) {
      state.draft.netWorth = app.applicant.netWorth || '';
      state.draft.email = app.applicant.email || '';
      state.draft.emailNotifications = app.applicant.emailNotifications === false ? '0' : '1';
    }
    if (app.applicant && app.applicant.nationality) {
      state.draft.nationality = app.applicant.nationality;
    }
    if (app.applicant && app.applicant.relationship) {
      state.draft.relationship = app.applicant.relationship;
    }
    into('sponsor.', app.sponsor);

    (app.dependents || []).forEach(function (d, i) {
      var p = 'dependents.' + i + '.';
      // The uuid rides along so the server changes this dependant rather than
      // replacing the family with a new one.
      state.draft[p + 'id'] = d.id;
      state.draft[p + 'firstName'] = upperName(d.firstName || '');
      state.draft[p + 'lastName'] = upperName(d.lastName || '');
      state.draft[p + 'dateOfBirth'] = d.dateOfBirth || '';
      state.draft[p + 'relationship'] = d.relationship || 'qualified_dependent';
      into(p, d);
    });
    state.dependents = (app.dependents || []).length;
  }

  function parseIntakePhase(phase, forNew) {
    if (phase === 'post_approval' || phase === 'add_on' || phase === 'pre_approval') return phase;
    return forNew ? 'pre_approval' : null;
  }

  function open(root, opts) {
    opts = opts || {};
    state.root = root;
    state.draft = emptyDraft();
    state.files = {};
    // Each photo as it was chosen, so an adjustment is cut from that and
    // not from the last adjustment, and where that adjustment stopped, so
    // the next one starts there. Memory only; gone with the form.
    state.originals = {};
    state.adjusted = {};
    state.previews = {};
    state.documents = {};
    state.filed = {};
    state.savedFiles = {};
    state.filedMeta = {};
    state.dependents = 0;
    state.errors = {};
    state.saving = false;
    state.error = '';
    state.applicationId = opts.applicationId || null;
    state.discarded = false;
    state.createdAt = null;
    state.draftId = null;
    /*
     * A new filing names its phase up front. An edit reads it off the
     * record, because the two phases ask for different document
     * requirements and guessing pre-approval drew the wrong pack.
     */
    state.phase = parseIntakePhase(opts.phase, !state.applicationId);
    state.parent = null;
    state.parentError = '';
    state.openAddOn = null;
    // One key for this filing, however many times Add is pressed or retried.
    state.submissionKey = state.applicationId ? null : mintKey();
    state.allowDuplicate = false;
    state.allowUnmatchedParent = false;
    state.outcome = null;
    state.decisionLetterName = '';
    // The decision that goes with that answer, and the dialog it is asked in.
    state.decision = null;
    state.askDecision = typeof opts.askDecision === 'function' ? opts.askDecision : null;
    state.numbered = null;
    state.numberPreview = null;
    state.numberAsk = null;
    state.numberDiscarded = false;
    state.providerPicked = false;
    state.moved = null;
    if (state.draftTimer) { clearTimeout(state.draftTimer); state.draftTimer = null; }
    state.draftSaving = false;
    state.draftDirty = false;
    state.draftSent = '';
    state.draftSavedAt = null;
    state.draftOff = false;
    state.draftResumed = false;
    state.draftAnnounce = false;
    state.record = null;
    state.onDone = opts.onDone || null;
    state.onSaving = opts.onSaving || null;
    state.onReady = opts.onReady || null;
    state.onChanged = opts.onChanged || null;
    state.loading = true;
    render(root);

    /*
     * A new application is a NEW application.
     *
     * Create New Application used to hand back whatever draft the reader had
     * going, which meant there was no way to start a second one: the form
     * arrived already full of somebody they had finished with. Drafts are
     * rows in the table now, and a row is opened by clicking it, so resuming
     * is something the reader asks for rather than something that happens to
     * them. This is deliberately not a lookup by reader — an unasked-for
     * resume is the bug.
     */
    var wantDraft = Promise.resolve(null);

    // Edit, from the "Waiting to sync" list: the queued filing comes back
    // into this form. See takeQueuedRestore().
    state.restoredFrom = null;
    var wantQueued = takeQueuedRestore(state.applicationId);

    var loadRecord = state.applicationId
      ? held(
        'cip:application-record:' + state.applicationId,
        '/portal/cip/applications/' + encodeURIComponent(state.applicationId),
      ).then(function (json) { return json.application; })
      : Promise.resolve(null);

    loadRecord.then(function (record) {
      state.record = record || null;
      window.TMACipIntakeRecord = state.record;
      if (record && (record.phase === 'post_approval' || record.phase === 'pre_approval' || record.phase === 'add_on')) {
        state.phase = record.phase;
      }
      // Keyed by phase: the two phases ask for different document
      // requirements, and one cache key for both served whichever was fetched
      // first to the other.
      var formUrl = '/portal/cip/applications/form';
      if (state.phase === 'post_approval' || state.phase === 'add_on') {
        formUrl += '?phase=' + encodeURIComponent(state.phase);
      }

      return Promise.all([
        held('cip:form:' + (state.phase || 'pre_approval'), formUrl),
        wantDraft,
        wantQueued,
      ]);
    }).then(function (both) {
      state.options = both[0];
      // Nothing to choose means the answer is already known.
      if (state.options.providers && state.options.providers.length === 1) {
        state.draft.providerId = state.options.providers[0].id;
      }
      // Kept, not just poured into the draft: a save that has to be parked
      // builds what the record will say by laying the draft over this.
      if (state.record) prefill(state.record);
      /*
       * A draft opened from the table is a filing that has not happened yet,
       * so the form behaves as a new one: it knows its phase (the filing
       * needs it, and an edit does not carry one), it says which scans it
       * could not keep, and it goes on saving itself.
       */
      if (editingDraft()) {
        state.phase = parseIntakePhase(state.record.phase, true);
        state.submissionKey = state.submissionKey || mintKey();
        state.draftResumed = true;
        state.draftSavedAt = state.record.updatedAt ? new Date(state.record.updatedAt) : null;
        state.draftSent = JSON.stringify([draftBody(), fileSignature()]);
      }
      /*
       * The saved draft goes in last, over the provider the form filled in
       * for itself and after the options are in hand — restoreDraft() reads
       * the requirement templates to work out which scans it could not keep.
       */
      if (both[1]) restoreDraft(both[1]);
      if (both[2]) restoreQueued(both[2]);
      state.loading = false;
      render(root);
      if (state.onReady) state.onReady(state.record);
      // Kept on the server as a draft while it is being corrected, the same
      // as anything typed by hand.
      if (both[2]) touchDraft();
    }).catch(function () {
      state.loading = false;
      state.error = state.applicationId
        ? 'Couldn’t load this application. Refresh to try again.'
        : 'Couldn’t load the application form. Refresh to try again.';
      render(root);
    });
  }

  /*
   * Ask the server, and fall back to what was held.
   *
   * Network first, unlike the read-through cache the rest of the portal
   * paints with. A form is about to be edited and then posted whole, so
   * opening it on a stale copy risks a reader overwriting a colleague's
   * change with an answer they never saw, worth the wait. The held copy is
   * the offline case, where the choice is that or nothing.
   *
   * Only the desktop keeps these across a restart; in a browser the store is
   * memory and the tab, so what can be edited with no network is what was
   * opened with one in this tab. That is the firm's decision about whose disk
   * holds a client's details, not an oversight, see portal-store.js.
   */
  function held(key, url) {
    var ask = function () {
      // Through the hub's reader where there is one: it is asking for this
      // same record in the same instant, and the two then share one request.
      // Still the network, still this moment's answer.
      if (window.TMAClients && window.TMAClients.read) return window.TMAClients.read(url);

      return api('GET', url).then(function (res) {
        if (!res.ok) throw new Error(url);

        return res.json();
      });
    };

    if (!window.TMAStore) return ask();

    return ask().then(function (json) {
      window.TMAStore.put(key, json);

      return json;
    }).catch(function (err) {
      return window.TMAStore.get(key).then(function (value) {
        if (value === undefined) throw err;

        return value;
      });
    });
  }

  // submit() is the page toolbar's Add button: the form looks and behaves
  // like every other form in the hub, so its actions live where they do.
  /* submit() is the page toolbar's Add; saveDraft() its Save as draft. Both
     live in the head with Cancel, so both are called from there. */
  function applyRecord(record) {
    if (!record || !state.root) return;
    // The firm follows the record unless the reader picked another one: a
    // colleague's transfer read back here is not this reader's choice.
    var was = (state.record && state.record.providerId) || '';
    var untouched = !state.providerPicked || !state.draft.providerId || state.draft.providerId === was;
    state.record = record;
    window.TMACipIntakeRecord = state.record;
    if (untouched && editingFiled()) {
      state.draft.providerId = record.providerId || '';
      state.providerPicked = false;
      state.numberPreview = null;
    }
    render(state.root);
  }

  window.TMACipIntake = {
    open: open, submit: submit, saveDraft: saveDraft, applyRecord: applyRecord, discard: discard,
  };
})();
