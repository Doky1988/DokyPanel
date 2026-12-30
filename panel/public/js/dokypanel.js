(function () {
  'use strict';

  function toast(message) {
    var el = document.createElement('div');
    el.className = 'toast';
    el.setAttribute('role', 'status');
    el.textContent = message;
    document.body.appendChild(el);
    requestAnimationFrame(function () { el.classList.add('show'); });
    setTimeout(function () {
      el.classList.remove('show');
      setTimeout(function () { el.remove(); }, 250);
    }, 1800);
  }

  function openHashDetails() {
    if (!window.location.hash) {
      return;
    }
    var target = document.getElementById(window.location.hash.slice(1));
    if (!target) {
      return;
    }
    var el = target;
    while (el && el !== document.body) {
      if (el.tagName === 'DETAILS') {
        el.open = true;
      }
      el = el.parentElement;
    }
  }

  window.addEventListener('hashchange', openHashDetails);
  openHashDetails();

  // Mobile navigation drawer
  var body = document.body;
  var toggle = document.getElementById('nav-toggle');
  var sidebar = document.getElementById('sidebar');
  var closeBtn = document.getElementById('nav-close');
  var backdrop = document.getElementById('nav-backdrop');
  var mobile = window.matchMedia('(max-width: 48em)');

  function isOpen() {
    return body.classList.contains('nav-open');
  }

  function setNav(open, moveFocus) {
    if (!toggle || !sidebar) {
      return;
    }
    body.classList.toggle('nav-open', open);
    toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    toggle.setAttribute('aria-label', open ? 'Menü bezárása' : 'Menü megnyitása');
    if (open) {
      var first = sidebar.querySelector('.nav-item.active') || sidebar.querySelector('a, button');
      if (first && moveFocus !== false) {
        first.focus({ preventScroll: true });
      }
    } else if (moveFocus !== false && sidebar.contains(document.activeElement)) {
      toggle.focus({ preventScroll: true });
    }
  }

  if (toggle && sidebar) {
    toggle.addEventListener('click', function () {
      setNav(!isOpen());
    });
    if (closeBtn) {
      closeBtn.addEventListener('click', function () { setNav(false); });
    }
    if (backdrop) {
      backdrop.addEventListener('click', function () { setNav(false); });
    }
    sidebar.addEventListener('click', function (event) {
      var link = event.target.closest('a.nav-item');
      if (link && mobile.matches) {
        setNav(false, false);
      }
    });
    document.addEventListener('keydown', function (event) {
      if (event.key === 'Escape' && isOpen()) {
        setNav(false);
      }
    });
    var onChange = function () {
      if (!mobile.matches && isOpen()) {
        body.classList.remove('nav-open');
        toggle.setAttribute('aria-expanded', 'false');
      }
    };
    if (mobile.addEventListener) {
      mobile.addEventListener('change', onChange);
    } else if (mobile.addListener) {
      mobile.addListener(onChange);
    }
  }

  // PWA: service worker + telepítés (beforeinstallprompt / iOS útmutató)
  if ('serviceWorker' in navigator) {
    window.addEventListener('load', function () {
      navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(function () {});
    });
  }

  var deferredPrompt = null;
  var installWraps = document.querySelectorAll('[data-pwa-install]');
  var installButtons = document.querySelectorAll('[data-pwa-install-button]');
  var badgeEl = document.querySelector('[data-pwa-badge]');
  var badgeTextEl = document.querySelector('[data-pwa-badge-text]');
  var statusEl = document.querySelector('[data-pwa-status]');
  var iosEl = document.querySelector('[data-pwa-ios]');

  function isStandalone() {
    return (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches)
      || window.navigator.standalone === true;
  }

  function setInstallVisible(visible) {
    installWraps.forEach(function (wrap) { wrap.hidden = !visible; });
  }

  function setPwaStatus(badgeText, badgeTone, message) {
    if (badgeEl) {
      badgeEl.className = 'badge ' + badgeTone;
    }
    if (badgeTextEl) {
      badgeTextEl.textContent = badgeText;
    }
    if (statusEl) {
      statusEl.textContent = message;
    }
  }

  if (isStandalone()) {
    setPwaStatus('Telepítve', 'green', 'Az alkalmazás ezen az eszközön fut.');
  } else {
    var ua = navigator.userAgent || '';
    var isIOS = /iphone|ipad|ipod/i.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    if (isIOS) {
      if (iosEl) {
        iosEl.hidden = false;
      }
      setPwaStatus('Telepíthető', 'teal', 'Telepítsd iPhone-on vagy iPaden a Safari Megosztás menüjéből.');
    }
    window.addEventListener('beforeinstallprompt', function (event) {
      event.preventDefault();
      deferredPrompt = event;
      setInstallVisible(true);
      setPwaStatus('Telepíthető', 'teal', 'Telepítsd saját ikonnal, külön ablakban.');
    });
    window.addEventListener('appinstalled', function () {
      deferredPrompt = null;
      setInstallVisible(false);
      if (iosEl) {
        iosEl.hidden = true;
      }
      setPwaStatus('Telepítve', 'green', 'Az alkalmazás telepítve van – a kezdőképernyőről vagy az alkalmazáslistából indítható.');
    });
    installButtons.forEach(function (button) {
      button.addEventListener('click', function () {
        if (!deferredPrompt) {
          return;
        }
        var prompt = deferredPrompt;
        deferredPrompt = null;
        button.disabled = true;
        setInstallVisible(false);
        prompt.prompt();
        if (prompt.userChoice && prompt.userChoice.then) {
          prompt.userChoice.then(function (choice) {
            button.disabled = false;
            if (choice && choice.outcome === 'accepted') {
              setPwaStatus('Telepítve', 'green', 'Az alkalmazás telepítve van – a kezdőképernyőről vagy az alkalmazáslistából indítható.');
            } else {
              setPwaStatus('Böngésző', 'gray', 'A telepítés most nem történt meg. Az oldal újratöltése után újra felajánlható.');
            }
          }).catch(function () { button.disabled = false; });
        } else {
          button.disabled = false;
        }
      });
    });
  }

  // Gyorskereső: oldalak és beállítási szekciók közötti navigációhoz.
  var searchDialog = document.querySelector('[data-search-dialog]');
  var searchInput = document.querySelector('[data-search-input]');
  var searchResults = document.querySelector('[data-search-results]');
  var searchIndexEl = document.getElementById('dp-search-index');
  var searchItems = [];
  if (searchIndexEl) {
    try { searchItems = JSON.parse(searchIndexEl.textContent || '[]'); } catch (e) { searchItems = []; }
  }
  var searchMatches = [];
  var searchActive = 0;

  function normalizeSearch(value) {
    var text = (value || '').toLowerCase();
    if (text.normalize) {
      text = text.normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    }
    return text;
  }

  function updateSearchActive() {
    if (!searchResults) {
      return;
    }
    var items = searchResults.querySelectorAll('.search-item');
    for (var i = 0; i < items.length; i++) {
      items[i].classList.toggle('active', i === searchActive);
    }
    if (items[searchActive]) {
      items[searchActive].scrollIntoView({ block: 'nearest' });
    }
  }

  function renderSearch(query) {
    if (!searchResults) {
      return;
    }
    var needle = normalizeSearch(query).trim();
    var tokens = needle ? needle.split(/\s+/) : [];
    searchMatches = searchItems.filter(function (item) {
      if (!tokens.length) {
        return true;
      }
      var haystack = normalizeSearch([item.label, item.group, item.keywords].join(' '));
      return tokens.every(function (token) { return haystack.indexOf(token) !== -1; });
    }).slice(0, 20);
    searchActive = 0;
    searchResults.innerHTML = '';
    if (!searchMatches.length) {
      var empty = document.createElement('div');
      empty.className = 'search-empty';
      empty.textContent = 'Nincs találat. Próbáld más szóval, például: jelszó, mentés, tanúsítvány.';
      searchResults.appendChild(empty);
      return;
    }
    searchMatches.forEach(function (item, index) {
      var link = document.createElement('a');
      link.className = 'search-item' + (index === 0 ? ' active' : '');
      link.href = item.url;
      link.setAttribute('role', 'option');
      var icon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
      icon.setAttribute('class', 'ic');
      var use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
      use.setAttribute('href', '#' + item.icon);
      icon.appendChild(use);
      var label = document.createElement('span');
      label.textContent = item.label;
      var group = document.createElement('small');
      group.textContent = item.group;
      link.appendChild(icon);
      link.appendChild(label);
      link.appendChild(group);
      searchResults.appendChild(link);
    });
  }

  function openSearch() {
    if (!searchDialog || !searchInput) {
      return;
    }
    searchDialog.hidden = false;
    document.body.classList.add('search-open');
    searchInput.value = '';
    renderSearch('');
    window.setTimeout(function () { searchInput.focus(); }, 0);
  }

  function closeSearch() {
    if (!searchDialog) {
      return;
    }
    searchDialog.hidden = true;
    document.body.classList.remove('search-open');
  }

  if (searchDialog && searchInput) {
    document.querySelectorAll('[data-search-open]').forEach(function (button) {
      button.addEventListener('click', openSearch);
    });
    searchInput.addEventListener('input', function () {
      renderSearch(searchInput.value);
    });
    searchDialog.addEventListener('click', function (event) {
      if (event.target === searchDialog) {
        closeSearch();
      }
    });
    document.addEventListener('keydown', function (event) {
      if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
        event.preventDefault();
        openSearch();
        return;
      }
      if (searchDialog.hidden) {
        return;
      }
      if (event.key === 'Escape') {
        event.preventDefault();
        closeSearch();
      } else if (event.key === 'ArrowDown' && searchMatches.length) {
        event.preventDefault();
        searchActive = (searchActive + 1) % searchMatches.length;
        updateSearchActive();
      } else if (event.key === 'ArrowUp' && searchMatches.length) {
        event.preventDefault();
        searchActive = (searchActive - 1 + searchMatches.length) % searchMatches.length;
        updateSearchActive();
      } else if (event.key === 'Enter' && searchMatches[searchActive]) {
        event.preventDefault();
        window.location.href = searchMatches[searchActive].url;
      }
    });
  }

  // Karbantartási feladat (frissítés) állapotának figyelése a Rendszerállapot oldalon
  var jobPoll = document.querySelector('[data-job-poll]');
  if (jobPoll) {
    var jobUrl = jobPoll.getAttribute('data-job-poll');
    var jobElapsed = jobPoll.querySelector('[data-job-elapsed]');
    var pollJob = function () {
      fetch(jobUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store' })
        .then(function (response) {
          var contentType = response.headers.get('content-type') || '';
          if (response.status === 503 || contentType.indexOf('application/json') === -1) {
            /* A panel frissítése közben a karbantartási oldalra váltunk. */
            window.location.reload();
            return null;
          }
          return response.json();
        })
        .then(function (data) {
          if (!data) {
            return;
          }
          if (data.job && data.job.running) {
            if (jobElapsed) {
              jobElapsed.textContent = 'Fut: ' + (data.elapsed || 0) + ' mp · az oldal automatikusan frissül, amikor elkészült.';
            }
            setTimeout(pollJob, 2500);
          } else {
            window.location.reload();
          }
        })
        .catch(function () { setTimeout(pollJob, 5000); });
    };
    setTimeout(pollJob, 2500);
  }

  // Bezárható lezárt feladat-riasztások (5 perc után automatikusan eltűnnek)
  function dismissAlert(alert, persist) {
    if (!alert) {
      return;
    }
    var id = alert.getAttribute('data-alert-id') || '';
    if (persist && id) {
      try {
        sessionStorage.setItem('dp.alert.dismissed.' + id, '1');
      } catch (e) {}
    }
    alert.hidden = true;
  }

  document.querySelectorAll('[data-dismissible-alert]').forEach(function (alert) {
    var id = alert.getAttribute('data-alert-id') || '';
    if (!id) {
      return;
    }
    try {
      if (sessionStorage.getItem('dp.alert.dismissed.' + id) === '1') {
        alert.hidden = true;
      }
    } catch (e) {}
  });

  // Csúszó panelek (űrlapok)
  var sheetOpeners = {};

  function openSheet(dialog, trigger) {
    if (!dialog || dialog.open) {
      return;
    }
    if (trigger) {
      sheetOpeners[dialog.id] = trigger;
    }
    if (typeof dialog.showModal === 'function') {
      try {
        dialog.showModal();
      } catch (e) {
        dialog.setAttribute('open', '');
      }
    } else {
      dialog.setAttribute('open', '');
    }
    document.body.classList.add('sheet-open');
    var target = null;
    var errorField = dialog.querySelector('.error-text');
    if (errorField) {
      var fieldWrap = errorField.closest('.field');
      if (fieldWrap) {
        target = fieldWrap.querySelector('input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled])');
      }
    }
    if (!target) {
      target = dialog.querySelector('[data-sheet-autofocus]');
    }
    if (!target) {
      target = dialog.querySelector('input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled])');
    }
    if (target) {
      window.setTimeout(function () {
        if (!dialog.open) {
          return;
        }
        try {
          target.focus({ preventScroll: true });
        } catch (e) {
          target.focus();
        }
        if (errorField && typeof target.scrollIntoView === 'function') {
          try {
            target.scrollIntoView({ block: 'center', inline: 'nearest' });
          } catch (e) {}
        }
      }, 0);
    }
  }

  function closeSheet(dialog) {
    if (!dialog || !dialog.open) {
      return;
    }
    if (typeof dialog.close === 'function') {
      try {
        dialog.close();
        return;
      } catch (e) {}
    }
    dialog.removeAttribute('open');
    document.body.classList.remove('sheet-open');
  }

  var sheetDialogs = document.querySelectorAll('dialog[data-sheet]');
  sheetDialogs.forEach(function (dialog) {
    dialog.addEventListener('close', function () {
      if (!document.querySelector('dialog[data-sheet][open]')) {
        document.body.classList.remove('sheet-open');
      }
      var opener = sheetOpeners[dialog.id];
      delete sheetOpeners[dialog.id];
      if (opener && document.contains(opener)) {
        try {
          opener.focus({ preventScroll: true });
        } catch (e) {}
      }
    });
    dialog.addEventListener('click', function (event) {
      if (event.target === dialog) {
        closeSheet(dialog);
      }
    });
  });

  if (sheetDialogs.length) {
    document.addEventListener('click', function (event) {
      var opener = event.target.closest('[data-sheet-open]');
      if (opener) {
        event.preventDefault();
        var dialog = document.getElementById(opener.getAttribute('data-sheet-open'));
        if (dialog) {
          openSheet(dialog, opener);
        }
        return;
      }
      var closer = event.target.closest('[data-sheet-close]');
      if (closer) {
        var openDialog = closer.closest('dialog[data-sheet]');
        if (openDialog) {
          closeSheet(openDialog);
        }
      }
    });
    document.querySelectorAll('dialog[data-sheet][data-auto-open]').forEach(function (dialog) {
      openSheet(dialog, null);
    });
  }

  function setPanelCheckFeedback(card, message, level) {
    if (!card) {
      return;
    }
    var box = card.querySelector('[data-panel-check-feedback]');
    if (!box || !message) {
      return;
    }
    var tone = level === 'success' ? ' success' : (level === 'error' ? ' error' : '');
    box.className = 'alert upd-app-alert' + tone;
    box.textContent = message;
    box.hidden = false;
  }

  function runPanelCheck(form) {
    if (form.dataset.busy === '1') {
      return;
    }
    form.dataset.busy = '1';
    var button = form.querySelector('button[type="submit"]');
    var original = button ? button.innerHTML : '';
    if (button) {
      button.disabled = true;
      button.setAttribute('aria-busy', 'true');
      button.textContent = 'Keresés…';
    }
    var restore = function () {
      if (!form.isConnected) {
        return;
      }
      delete form.dataset.busy;
      if (button && button.isConnected) {
        button.disabled = false;
        button.removeAttribute('aria-busy');
        button.innerHTML = original;
      }
    };
    fetch(form.action, {
      method: 'POST',
      headers: {
        'Accept': 'application/json',
        'X-Requested-With': 'XMLHttpRequest'
      },
      body: new FormData(form),
      credentials: 'same-origin',
      cache: 'no-store'
    }).then(function (response) {
      if (response.status === 429) {
        var rateErr = new Error('Túl sok keresés – próbáld újra egy perc múlva.');
        rateErr.userMessage = true;
        throw rateErr;
      }
      var contentType = response.headers.get('content-type') || '';
      if (contentType.indexOf('application/json') === -1) {
        var badErr = new Error('A frissítések keresése sikertelen. Próbáld újra.');
        badErr.userMessage = true;
        throw badErr;
      }
      return response.json();
    }).then(function (data) {
      var card = document.querySelector('[data-panel-update-card]');
      if (data && data.card_html) {
        if (!card) {
          var missingErr = new Error('A DokyPanel kártya nem található.');
          missingErr.userMessage = true;
          throw missingErr;
        }
        card.outerHTML = data.card_html;
        card = document.querySelector('[data-panel-update-card]');
      }
      if (card) {
        setPanelCheckFeedback(
          card,
          data && data.message ? data.message : '',
          data && data.level ? data.level : 'warning'
        );
      }
      restore();
    }).catch(function (error) {
      var card = document.querySelector('[data-panel-update-card]');
      if (card) {
        var message = (error && error.userMessage && error.message)
          ? error.message
          : 'A frissítések keresése sikertelen. Próbáld újra.';
        setPanelCheckFeedback(card, message, 'error');
      }
      restore();
    });
  }

  // Támogatási hozzáférés: mód választó, visszaszámláló és élő állapotfrissítés
  function initSupportForm(root) {
    if (!root) {
      return;
    }
    var modes = root.querySelectorAll('[data-support-mode]');
    var confirmBox = root.querySelector('[data-support-fix-confirm]');
    var confirmCheckbox = root.querySelector('[data-support-fix-checkbox]');
    if (!modes.length || !confirmBox || !confirmCheckbox) {
      return;
    }
    var sync = function () {
      var selected = root.querySelector('[data-support-mode]:checked');
      var isFix = !!(selected && selected.value === 'fix');
      confirmBox.hidden = !isFix;
      confirmCheckbox.required = isFix;
      if (!isFix) {
        confirmCheckbox.checked = false;
      }
    };
    modes.forEach(function (input) { input.addEventListener('change', sync); });
    sync();
  }

  function formatSupportCountdown(total) {
    var s = Math.max(0, Math.floor(total));
    var h = Math.floor(s / 3600);
    var m = Math.floor((s % 3600) / 60);
    var sec = s % 60;
    var pad = function (n) { return (n < 10 ? '0' : '') + n; };
    return pad(h) + ':' + pad(m) + ':' + pad(sec);
  }

  var supportStatusUrl = document.body.getAttribute('data-support-status-url');
  var supportCardSlot = document.querySelector('[data-support-card-slot]');
  var supportBannerSlot = document.querySelector('[data-support-banner-slot]');
  var supportTicker = null;
  var supportDeadline = null;
  var supportPolling = false;

  initSupportForm(supportCardSlot);

  function supportSlotIsActive(slot) {
    return !!(slot && slot.getAttribute('data-support-active') === '1');
  }

  function supportActiveNow() {
    return supportSlotIsActive(supportCardSlot) || supportSlotIsActive(supportBannerSlot);
  }

  function updateSupportCountdowns() {
    if (supportDeadline === null) {
      return;
    }
    var left = Math.max(0, Math.round((supportDeadline - Date.now()) / 1000));
    document.querySelectorAll('[data-support-countdown]').forEach(function (el) {
      el.textContent = formatSupportCountdown(left);
    });
    if (left <= 0 && supportActiveNow()) {
      pollSupportStatus();
    }
  }

  function refreshSupportDeadlineFromDom() {
    var countdown = document.querySelector('[data-support-countdown]');
    if (!countdown) {
      supportDeadline = null;
      return;
    }
    var seconds = parseInt(countdown.getAttribute('data-seconds') || '0', 10);
    if (isNaN(seconds)) {
      seconds = 0;
    }
    supportDeadline = Date.now() + Math.max(0, seconds) * 1000;
    updateSupportCountdowns();
    if (!supportTicker) {
      supportTicker = window.setInterval(updateSupportCountdowns, 1000);
    }
  }

  function applySupportStatus(data) {
    if (!data) {
      return;
    }
    var fingerprint = String(data.fingerprint || '');
    var active = !!data.active;

    if (supportCardSlot && supportCardSlot.getAttribute('data-support-fingerprint') !== fingerprint) {
      supportCardSlot.innerHTML = data.card_html || '';
      supportCardSlot.setAttribute('data-support-fingerprint', fingerprint);
      supportCardSlot.setAttribute('data-support-active', active ? '1' : '0');
      initSupportForm(supportCardSlot);
    }
    if (supportBannerSlot && supportBannerSlot.getAttribute('data-support-fingerprint') !== fingerprint) {
      var hideBanner = supportBannerSlot.getAttribute('data-support-banner-hidden') === '1';
      supportBannerSlot.innerHTML = hideBanner ? '' : (data.banner_html || '');
      supportBannerSlot.setAttribute('data-support-fingerprint', fingerprint);
      supportBannerSlot.setAttribute('data-support-active', active ? '1' : '0');
    }
    if (!active) {
      var keyCard = document.querySelector('[data-support-key-card]');
      if (keyCard) {
        keyCard.remove();
      }
    }
    if (active) {
      if (typeof data.remaining_seconds === 'number') {
        supportDeadline = Date.now() + Math.max(0, data.remaining_seconds) * 1000;
        updateSupportCountdowns();
      }
      if (!supportTicker) {
        supportTicker = window.setInterval(updateSupportCountdowns, 1000);
      }
    } else if (supportTicker) {
      window.clearInterval(supportTicker);
      supportTicker = null;
      supportDeadline = null;
    }
  }

  function pollSupportStatus() {
    if (!supportStatusUrl || supportPolling || !supportActiveNow()) {
      return;
    }
    supportPolling = true;
    fetch(supportStatusUrl, {
      headers: { 'Accept': 'application/json' },
      credentials: 'same-origin',
      cache: 'no-store'
    }).then(function (response) {
      if (!response.ok) {
        throw new Error('status');
      }
      return response.json();
    }).then(function (data) {
      supportPolling = false;
      applySupportStatus(data);
      if (supportActiveNow()) {
        window.setTimeout(pollSupportStatus, 5000);
      }
    }).catch(function () {
      supportPolling = false;
      if (supportActiveNow()) {
        window.setTimeout(pollSupportStatus, 8000);
      }
    });
  }

  if (supportActiveNow()) {
    refreshSupportDeadlineFromDom();
    window.setTimeout(pollSupportStatus, 5000);
  }

  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!(form instanceof HTMLFormElement)) {
      return;
    }
    if (form.matches('[data-async-panel-check]')) {
      event.preventDefault();
      runPanelCheck(form);
      return;
    }
    if (form.dataset.confirm && !window.confirm(form.dataset.confirm)) {
      event.preventDefault();
      return;
    }
    if (form.dataset.submitOnce) {
      form.querySelectorAll('button[type="submit"]').forEach(function (button) {
        button.disabled = true;
      });
    }
  });

  document.addEventListener('click', function (event) {
    var close = event.target.closest('[data-dismiss-alert]');
    if (close) {
      dismissAlert(close.closest('[data-dismissible-alert]'), true);
      return;
    }
    var button = event.target.closest('[data-copy]');
    if (!button) {
      return;
    }
    var target = document.getElementById(button.dataset.copy);
    if (!target) {
      return;
    }
    var text = target.textContent.trim();
    var done = function () { toast('Vágólapra másolva'); };
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(text).then(done).catch(function () {});
    } else {
      var area = document.createElement('textarea');
      area.value = text;
      document.body.appendChild(area);
      area.select();
      try { document.execCommand('copy'); done(); } catch (e) {}
      area.remove();
    }
  });
})();
