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

  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!(form instanceof HTMLFormElement)) {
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
