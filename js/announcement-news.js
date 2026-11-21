// js/announcement-news.js — Announcements & News page
// (1) auto-submit filters  (2) featured banner arrows  (3) confirm prompts  (4) New/Edit announcement modal
(function () {
  var page = document.getElementById('sscAnnPage');
  if (!page) return;

  // (1) Category / status dropdowns submit the filter form immediately
  page.querySelectorAll('select[data-autosubmit]').forEach(function (sel) {
    sel.addEventListener('change', function () { sel.form.submit(); });
  });

  // (2) Featured banner previous / next
  var track = document.getElementById('sscAnnTrack');
  if (track) {
    page.querySelectorAll('.ssc-ann-nav button').forEach(function (btn) {
      btn.addEventListener('click', function () {
        track.scrollBy({ left: parseInt(btn.dataset.dir, 10) * track.clientWidth, behavior: 'smooth' });
      });
    });
  }

  // (3) Confirmation prompt for buttons carrying data-confirm (e.g. Archive)
  page.addEventListener('click', function (e) {
    var btn = e.target.closest('[data-confirm]');
    if (btn && !window.confirm(btn.getAttribute('data-confirm'))) {
      e.preventDefault();
    }
  });

  // (4) Modal (admin/staff only)
  var modal = document.getElementById('sscAnnModal');
  if (!modal) return;

  var form = document.getElementById('sscAnnForm');
  var heading = document.getElementById('sscAnnModalTitle');
  var summary = document.getElementById('sscSummary');
  var counter = document.getElementById('sscSummaryCount');
  var cover = document.getElementById('sscCover');
  var preview = document.getElementById('sscCoverPreview');
  var files = document.getElementById('sscFiles');
  var existing = document.getElementById('sscAnnExisting');
  var btnDraft = document.getElementById('sscBtnDraft');
  var btnPublish = document.getElementById('sscBtnPublish');
  var btnKeep = document.getElementById('sscBtnKeep');
  var lastFocus = null;

  function updateCounter() {
    if (summary && counter) counter.textContent = summary.value.length + '/500';
  }

  function setButtons(editingLive) {
    // Published / archived announcements are saved in place; drafts and new ones choose Draft or Publish.
    if (btnDraft) btnDraft.hidden = editingLive && !!btnKeep;
    if (btnPublish) btnPublish.hidden = editingLive;
    if (btnKeep) btnKeep.hidden = !editingLive;
  }

  function reset() {
    form.reset();
    form.elements['announcement_id'].value = '0';
    heading.textContent = 'New announcement';
    preview.hidden = true;
    preview.removeAttribute('src');
    existing.hidden = true;
    existing.textContent = '';
    delete form.dataset.busy;
    setButtons(false);
    updateCounter();
  }

  function fill(data) {
    ['title', 'category_id', 'visibility', 'summary', 'content', 'location', 'event_date', 'publish_at', 'expires_at'].forEach(function (name) {
      var el = form.elements[name];
      if (el && data[name] !== undefined && data[name] !== null) el.value = data[name];
    });
    if (form.elements['is_featured']) {
      form.elements['is_featured'].checked = !!Number(data.is_featured);
    }
    if (data.id) {
      form.elements['announcement_id'].value = String(data.id);
      var live = !!data.status && data.status !== 'draft';
      heading.textContent = live ? 'Edit announcement' : 'Edit draft';
      setButtons(live);
      var notes = [];
      if (data.has_cover) notes.push('a cover image');
      if (data.attachment_count) notes.push(data.attachment_count + ' attachment(s)');
      if (notes.length) {
        existing.textContent = 'This announcement already has ' + notes.join(' and ') + '. New uploads are added (a new cover replaces the old one).';
        existing.hidden = false;
      }
    }
    updateCounter();
  }

  function open(data) {
    lastFocus = document.activeElement;
    reset();
    if (data) fill(data);
    modal.hidden = false;
    var first = form.elements['title'];
    if (first) first.focus();
  }

  function close() {
    modal.hidden = true;
    if (lastFocus && lastFocus.focus) lastFocus.focus();
  }

  page.querySelectorAll('[data-open-modal]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var raw = btn.getAttribute('data-announcement');
      open(raw ? JSON.parse(raw) : null);
    });
  });

  modal.querySelectorAll('[data-close-modal]').forEach(function (btn) {
    btn.addEventListener('click', close);
  });

  // Click on the dimmed backdrop, or Esc, closes the modal
  modal.addEventListener('click', function (e) {
    if (e.target === modal) close();
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && !modal.hidden) close();
  });

  if (summary) summary.addEventListener('input', updateCounter);

  // File size hints (the server enforces the real limits)
  function checkSize(input, maxBytes, label) {
    if (!input) return;
    input.addEventListener('change', function () {
      for (var i = 0; i < input.files.length; i++) {
        if (input.files[i].size > maxBytes) {
          window.alert('"' + input.files[i].name + '" is larger than ' + label + '.');
          input.value = '';
          return;
        }
      }
    });
  }
  checkSize(cover, 3 * 1024 * 1024, '3 MB');
  checkSize(files, 5 * 1024 * 1024, '5 MB');

  if (cover && preview) {
    cover.addEventListener('change', function () {
      var f = cover.files && cover.files[0];
      if (!f) { preview.hidden = true; return; }
      preview.src = URL.createObjectURL(f);
      preview.hidden = false;
    });
  }

  // Prevent double submission
  form.addEventListener('submit', function (e) {
    if (form.dataset.busy === '1') { e.preventDefault(); return; }
    form.dataset.busy = '1';
  });

  // Re-open with the user's input after a failed save
  var old = modal.getAttribute('data-old');
  if (old) open(JSON.parse(old));
})();