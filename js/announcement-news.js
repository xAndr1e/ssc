// js/announcement-news.js — featured banner prev/next scrolling
(function () {
  var track = document.getElementById('sscNewsTrack');
  if (!track) return;
  document.querySelectorAll('.ssc-news-nav button').forEach(function (btn) {
    btn.addEventListener('click', function () {
      track.scrollBy({ left: parseInt(btn.dataset.dir, 10) * track.clientWidth, behavior: 'smooth' });
    });
  });
})();

// New Announcement modal (admin/staff only): open/close, prefill for drafts, cover preview, counter
(function () {
  var dialog = document.getElementById('sscAnnModal');
  if (!dialog) return;

  var form = document.getElementById('sscAnnForm');
  var heading = document.getElementById('sscAnnModalTitle');
  var summary = document.getElementById('sscSummary');
  var counter = document.getElementById('sscSummaryCount');
  var cover = document.getElementById('sscCover');
  var preview = document.getElementById('sscCoverPreview');
  var files = document.getElementById('sscFiles');
  var existing = document.getElementById('sscAnnExisting');

  function updateCounter() {
    if (summary && counter) counter.textContent = summary.value.length + '/500';
  }

  function reset() {
    form.reset();
    form.elements['announcement_id'].value = '0';
    heading.textContent = 'New Announcement';
    preview.hidden = true;
    preview.removeAttribute('src');
    existing.hidden = true;
    existing.textContent = '';
    delete form.dataset.busy;
    updateCounter();
  }

  function fill(data) {
    var names = ['title', 'category_id', 'visibility', 'summary', 'content', 'location', 'event_date', 'publish_at', 'expires_at'];
    names.forEach(function (name) {
      var el = form.elements[name];
      if (el && data[name] !== undefined && data[name] !== null) el.value = data[name];
    });
    if (form.elements['is_featured']) {
      form.elements['is_featured'].checked = !!Number(data.is_featured);
    }
    if (data.id) {
      form.elements['announcement_id'].value = String(data.id);
      heading.textContent = 'Edit Draft';
      var notes = [];
      if (data.has_cover) notes.push('a cover image');
      if (data.attachment_count) notes.push(data.attachment_count + ' attachment(s)');
      if (notes.length) {
        existing.textContent = 'This draft already has ' + notes.join(' and ') + '. New uploads are added (a new cover replaces the old one).';
        existing.hidden = false;
      }
    }
    updateCounter();
  }

  function open(data) {
    reset();
    if (data) fill(data);
    dialog.showModal();
  }

  document.querySelectorAll('[data-open-modal]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var raw = btn.getAttribute('data-announcement');
      open(raw ? JSON.parse(raw) : null);
    });
  });

  dialog.querySelectorAll('[data-close-modal]').forEach(function (btn) {
    btn.addEventListener('click', function () { dialog.close(); });
  });

  // Click on the dimmed backdrop closes the modal
  dialog.addEventListener('click', function (e) {
    if (e.target === dialog) dialog.close();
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
  var old = dialog.getAttribute('data-old');
  if (old) open(JSON.parse(old));
})();