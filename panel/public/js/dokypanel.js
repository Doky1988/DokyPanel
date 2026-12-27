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
  var statusEl = document.querySelector('[data-pwa-status]');
  var iosEl = document.querySelector('[data-pwa-ios]');
  var doneEl = document.querySelector('[data-pwa-done]');

  function isStandalone() {
    return (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches)
      || window.navigator.standalone === true;
  }

  function setInstallVisible(visible) {
    installWraps.forEach(function (wrap) { wrap.hidden = !visible; });
  }

  if (isStandalone()) {
    if (statusEl) {
      statusEl.textContent = 'A DokyPanel alkalmazásként fut ezen az eszközön.';
    }
    if (doneEl) {
      doneEl.hidden = false;
    }
  } else {
    var ua = navigator.userAgent || '';
    var isIOS = /iphone|ipad|ipod/i.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    if (isIOS && iosEl) {
      iosEl.hidden = false;
    }
    window.addEventListener('beforeinstallprompt', function (event) {
      event.preventDefault();
      deferredPrompt = event;
      setInstallVisible(true);
      if (statusEl) {
        statusEl.textContent = 'A DokyPanel telepíthető erre az eszközre.';
      }
    });
    window.addEventListener('appinstalled', function () {
      deferredPrompt = null;
      setInstallVisible(false);
      if (iosEl) {
        iosEl.hidden = true;
      }
      if (doneEl) {
        doneEl.hidden = false;
      }
      if (statusEl) {
        statusEl.textContent = 'Az alkalmazás telepítve van.';
      }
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
            if (choice && choice.outcome === 'accepted' && statusEl) {
              statusEl.textContent = 'Az alkalmazás telepítve van.';
            }
          }).catch(function () { button.disabled = false; });
        } else {
          button.disabled = false;
        }
      });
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
