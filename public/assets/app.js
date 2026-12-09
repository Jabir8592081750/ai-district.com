(function () {
  'use strict';
  var root = document.documentElement;
  var media = window.matchMedia('(prefers-color-scheme: dark)');

  function applyTheme() {
    var t = root.getAttribute('data-theme') || 'system';
    var dark = t === 'dark' || (t === 'system' && media.matches);
    root.classList.toggle('dark', dark);
  }
  applyTheme();
  media.addEventListener('change', applyTheme);

  document.addEventListener('DOMContentLoaded', function () {
    var toggle = document.getElementById('theme-toggle');
    if (toggle) {
      toggle.addEventListener('click', function () {
        var next = root.classList.contains('dark') ? 'light' : 'dark';
        root.setAttribute('data-theme', next);
        applyTheme();
        var token = document.querySelector('meta[name="csrf-token"]');
        if (!token) return;
        var body = new URLSearchParams({ theme: next, _csrf: token.content });
        fetch('/settings/theme', { method: 'POST', body: body, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
          .then(function (r) { if (!r.ok) throw new Error(r.status); })
          .catch(function () { showToast('Theme changed here, but it could not be saved to your profile.'); });
      });
    }

    var navToggle = document.getElementById('nav-toggle');
    var sidebar = document.getElementById('sidebar');
    var scrim = document.getElementById('scrim');
    function setNav(open) {
      document.body.classList.toggle('nav-open', open);
      if (scrim) scrim.hidden = !open;
      if (navToggle) navToggle.setAttribute('aria-expanded', String(open));
    }
    if (navToggle && sidebar) {
      navToggle.addEventListener('click', function () { setNav(!document.body.classList.contains('nav-open')); });
      if (scrim) scrim.addEventListener('click', function () { setNav(false); });
      document.addEventListener('keydown', function (e) { if (e.key === 'Escape') setNav(false); });
    }

    // Prevent double submits and show a loading state on every form.
    document.querySelectorAll('form').forEach(function (f) {
      f.addEventListener('submit', function () {
        var b = f.querySelector('button[type="submit"]');
        if (b) { b.disabled = true; b.classList.add('loading'); }
      });
    });
  });

  function showToast(msg) {
    var t = document.createElement('div');
    t.className = 'toast';
    t.setAttribute('role', 'status');
    t.textContent = msg;
    document.body.appendChild(t);
    setTimeout(function () { t.remove(); }, 5000);
  }
})();
