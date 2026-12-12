/* Konekt Piso WiFi — Captive Portal Controller (display-only timer, mini-browser safe) */
(function () {
  'use strict';

  var STATUS_LABELS = {
    connected: 'Connected',
    paused: 'Paused',
    disconnected: 'Disconnected'
  };
  var COIN_WAIT_MAX = 30;
  var MOCK_VOUCHERS = { 'KNK-1HR': 3600, 'KNK-3HR': 10800, 'KNK-8HR': 28800, 'TEST': 600 };

  /* PHPNuxBill portal API (same origin when served from the billing host;
     override with window.KONEKT_API_BASE when the page is hosted elsewhere) */
  var API_BASE = (function () {
    if (window.KONEKT_API_BASE) return String(window.KONEKT_API_BASE).replace(/\/$/, '');
    return window.location.pathname.indexOf('/konekt/') === 0 ? '..' : '';
  })();
  var apiLive = false;

  function apiRequest(method, route, params, onDone) {
    var url = API_BASE + '/?_route=' + route;
    var body = null;
    var pairs = [];
    if (params) {
      for (var k in params) {
        if (params[k] !== undefined && params[k] !== null && params[k] !== '') {
          pairs.push(encodeURIComponent(k) + '=' + encodeURIComponent(params[k]));
        }
      }
    }
    if (method === 'GET') {
      if (pairs.length) url += '&' + pairs.join('&');
    } else {
      body = pairs.join('&');
    }
    var xhr = new XMLHttpRequest();
    xhr.open(method, url, true);
    if (body) xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
    xhr.onreadystatechange = function () {
      if (xhr.readyState !== 4) return;
      var json = null;
      try { json = JSON.parse(xhr.responseText); } catch (e) { json = null; }
      onDone(xhr.status, json, xhr.status === 0);
    };
    xhr.send(body);
  }

  function portalParams() {
    return { mac: getQueryParam('mac'), ip: getQueryParam('ip') };
  }

  var state = {
    status: 'connected',
    remainingSeconds: 5075,
    coinSessionPesos: 0,
    coinSessionSeconds: 0,
    coinWaitSeconds: COIN_WAIT_MAX,
    coinWaitHandle: null,
    coinSaving: false,
    pausePending: false,
    voucherPending: false,
    activeModal: null,
    lastFocused: null,
    tickHandle: null
  };

  /* Cached DOM lookups + last-rendered values to skip no-op DOM writes */
  var elTimer = document.getElementById('hero-timer');
  var elStatusPill = document.getElementById('status-pill');
  var elStatusText = document.getElementById('status-text');
  var btnOpenInfo = document.getElementById('btn-open-info');
  var btnInsertCoin = document.getElementById('btn-insert-coin');
  var btnTogglePause = document.getElementById('btn-toggle-pause');
  var elPauseLabel = document.getElementById('btn-toggle-pause-label');
  var modalInfo = document.getElementById('modal-info');
  var modalCoin = document.getElementById('modal-coin');
  var elNetMac = document.getElementById('net-mac');
  var elNetIp = document.getElementById('net-ip');
  var elCoinStatus = document.getElementById('coin-status');
  var elCoinStatusLabel = document.getElementById('coin-status-label');
  var elCoinTimeout = document.getElementById('coin-timeout');
  var elCoinProgress = document.getElementById('coin-progress-bar');
  var btnCoinDone = document.getElementById('btn-coin-done');
  var voucherForm = document.getElementById('voucher-form');
  var voucherInput = document.getElementById('voucher-input');
  var btnVoucherSubmit = document.getElementById('btn-voucher-submit');
  var voucherFeedback = document.getElementById('voucher-feedback');
  var devStateBtns = document.querySelectorAll('[data-set-state]');

  var modalCloseBtns = {};
  modalCloseBtns[modalInfo.id] = modalInfo.querySelector('[data-close-modal]');
  modalCloseBtns[modalCoin.id] = modalCoin.querySelector('[data-close-modal]');

  var rendered = {
    timer: '',
    status: '',
    coinState: '',
    coinLabel: '',
    coinTimeout: '',
    coinTransform: ''
  };

  function pad2(n) { return n < 10 ? '0' + n : String(n); }

  function formatDuration(totalSeconds) {
    var secs = Math.max(0, Math.floor(totalSeconds || 0));
    var h = Math.floor(secs / 3600);
    var m = Math.floor((secs % 3600) / 60);
    var s = secs % 60;
    return pad2(h) + ':' + pad2(m) + ':' + pad2(s);
  }

  function setTimerText(secs) {
    var txt = formatDuration(secs);
    if (txt !== rendered.timer) {
      rendered.timer = txt;
      elTimer.textContent = txt;
    }
  }

  function hasAttr(el, attr) {
    while (el && el.nodeType === 1) {
      if (el.hasAttribute(attr)) return el;
      el = el.parentNode;
    }
    return null;
  }

  function getQueryParam(name) {
    var s = window.location.search || '';
    if (s.charAt(0) === '?') s = s.slice(1);
    var pairs = s.split('&');
    for (var i = 0; i < pairs.length; i++) {
      var kv = pairs[i].split('=');
      if (decodeURIComponent(kv[0] || '') === name) {
        return decodeURIComponent((kv[1] || '').replace(/\+/g, ' '));
      }
    }
    return '';
  }

  function hydrateNetworkInfo() {
    if (elNetMac && elNetMac.textContent.indexOf('$(') === 0) elNetMac.textContent = 'AA:BB:CC:11:22:33';
    if (elNetIp && elNetIp.textContent.indexOf('$(') === 0) elNetIp.textContent = '10.0.0.42';
  }

  function stopDisplayTick() {
    if (state.tickHandle !== null) {
      window.clearInterval(state.tickHandle);
      state.tickHandle = null;
    }
  }

  function syncDisplayTick() {
    stopDisplayTick();
    if (!document.hidden && state.status === 'connected' && state.remainingSeconds > 0) {
      state.tickHandle = window.setInterval(function () {
        if (state.remainingSeconds > 0) {
          state.remainingSeconds -= 1;
          setTimerText(state.remainingSeconds);
        }
        if (state.remainingSeconds <= 0) stopDisplayTick();
      }, 1000);
    }
  }

  function syncDevBar() {
    for (var i = 0; i < devStateBtns.length; i++) {
      var btn = devStateBtns[i];
      var pressed = btn.getAttribute('data-set-state') === state.status ? 'true' : 'false';
      if (btn.getAttribute('aria-pressed') !== pressed) btn.setAttribute('aria-pressed', pressed);
    }
  }

  function renderState() {
    var status = STATUS_LABELS[state.status] ? state.status : 'disconnected';
    state.status = status;
    setTimerText(status === 'disconnected' ? 0 : state.remainingSeconds);

    if (status !== rendered.status) {
      rendered.status = status;
      elStatusPill.setAttribute('data-status', status);
      elStatusText.textContent = STATUS_LABELS[status];
      syncDevBar();
    }

    if (!state.pausePending) {
      if (status === 'disconnected') {
        btnTogglePause.disabled = true;
        btnTogglePause.classList.remove('is-resume');
        elPauseLabel.textContent = 'Pause Time';
      } else if (status === 'paused') {
        btnTogglePause.disabled = false;
        btnTogglePause.classList.add('is-resume');
        elPauseLabel.textContent = 'Resume Time';
      } else {
        btnTogglePause.disabled = false;
        btnTogglePause.classList.remove('is-resume');
        elPauseLabel.textContent = 'Pause Time';
      }
    }

    syncDisplayTick();
  }

  function stopCoinWaitTimer() {
    if (state.coinWaitHandle !== null) {
      window.clearInterval(state.coinWaitHandle);
      state.coinWaitHandle = null;
    }
  }

  function renderCoinWaitStatus() {
    var nextState = state.coinSaving ? 'saving' : (state.coinWaitSeconds <= 0 ? 'timeout' : 'waiting');
    var nextLabel = nextState === 'saving'
      ? 'Adding time to session...'
      : (nextState === 'timeout'
        ? 'Slot timed out'
        : (state.coinSessionPesos > 0 ? 'Coin received · Waiting for more...' : 'Waiting for coin...'));
    var nextTimeout = nextState === 'saving' ? '' : (Math.max(0, state.coinWaitSeconds) + 's');
    var nextTransform = nextState === 'saving'
      ? rendered.coinTransform
      : 'scaleX(' + (state.coinWaitSeconds <= 0 ? 0 : (state.coinWaitSeconds / COIN_WAIT_MAX).toFixed(4)) + ')';

    if (nextState !== rendered.coinState) {
      rendered.coinState = nextState;
      elCoinStatus.setAttribute('data-state', nextState);
    }
    if (nextLabel !== rendered.coinLabel) {
      rendered.coinLabel = nextLabel;
      elCoinStatusLabel.textContent = nextLabel;
    }
    if (nextTimeout !== rendered.coinTimeout) {
      rendered.coinTimeout = nextTimeout;
      elCoinTimeout.textContent = nextTimeout;
    }
    if (elCoinProgress && nextTransform && nextTransform !== rendered.coinTransform) {
      rendered.coinTransform = nextTransform;
      elCoinProgress.style.transform = nextTransform;
    }
  }

  function runCoinWaitInterval() {
    stopCoinWaitTimer();
    if (document.hidden || state.activeModal !== modalCoin || state.coinSaving || state.coinWaitSeconds <= 0) return;
    state.coinWaitHandle = window.setInterval(function () {
      if (state.coinWaitSeconds > 0) state.coinWaitSeconds -= 1;
      renderCoinWaitStatus();
      if (state.coinWaitSeconds <= 0) stopCoinWaitTimer();
    }, 1000);
  }

  function startCoinWaitTimer() {
    stopCoinWaitTimer();
    state.coinWaitSeconds = COIN_WAIT_MAX;
    if (elCoinProgress) {
      elCoinProgress.classList.add('is-resetting');
      rendered.coinTransform = 'scaleX(1)';
      elCoinProgress.style.transform = 'scaleX(1)';
      void elCoinProgress.offsetWidth;
      elCoinProgress.classList.remove('is-resetting');
    }
    renderCoinWaitStatus();
    runCoinWaitInterval();
  }

  function openModal(modalEl, focusTarget) {
    if (!modalEl) return;
    if (state.activeModal && state.activeModal !== modalEl) closeModal();
    state.lastFocused = document.activeElement;
    state.activeModal = modalEl;
    modalEl.hidden = false;
    document.body.classList.add('modal-open');

    var target = focusTarget || modalCloseBtns[modalEl.id];
    if (target && typeof target.focus === 'function') target.focus();
  }

  function closeModal() {
    if (!state.activeModal) return;
    if (state.activeModal === modalCoin) {
      stopCoinWaitTimer();
      state.coinSaving = false;
      btnCoinDone.disabled = false;
      btnCoinDone.textContent = 'Done';
    }
    state.activeModal.hidden = true;
    state.activeModal = null;
    document.body.classList.remove('modal-open');

    if (state.lastFocused && typeof state.lastFocused.focus === 'function') {
      state.lastFocused.focus();
    }
    state.lastFocused = null;
  }

  function setVoucherFeedback(message, tone) {
    if (!message) {
      voucherFeedback.hidden = true;
      voucherFeedback.textContent = '';
      voucherFeedback.removeAttribute('data-tone');
      voucherInput.removeAttribute('aria-invalid');
      return;
    }
    voucherFeedback.hidden = false;
    voucherFeedback.textContent = message;
    if (tone === 'success') {
      voucherFeedback.setAttribute('data-tone', 'success');
      voucherInput.removeAttribute('aria-invalid');
    } else {
      voucherFeedback.removeAttribute('data-tone');
      voucherInput.setAttribute('aria-invalid', 'true');
    }
  }

  function setVoucherPending(isPending) {
    state.voucherPending = isPending;
    voucherInput.disabled = isPending;
    btnVoucherSubmit.disabled = isPending;
    btnVoucherSubmit.textContent = isPending ? 'Applying...' : 'Apply';
  }

  function applyMockVoucher(code) {
    /* Offline preview only (dev bar present and API unreachable) */
    var addedSeconds = MOCK_VOUCHERS[code];
    if (!addedSeconds) {
      setVoucherPending(false);
      setVoucherFeedback('Invalid or expired voucher code. Try KNK-1HR in preview.', 'error');
      voucherInput.focus();
      return;
    }
    if (state.status === 'disconnected') {
      state.remainingSeconds = addedSeconds;
      state.status = 'connected';
    } else {
      state.remainingSeconds += addedSeconds;
    }
    setVoucherPending(false);
    renderState();
    voucherInput.value = '';
    setVoucherFeedback('Voucher applied! +' + formatDuration(addedSeconds) + ' added.', 'success');
    window.setTimeout(function () {
      setVoucherFeedback('');
    }, 1800);
  }

  function handleVoucherSubmit(e) {
    e.preventDefault();
    if (state.voucherPending) return;
    var code = (voucherInput.value || '').trim().toUpperCase();

    if (!code) {
      setVoucherFeedback('Please enter a voucher code.', 'error');
      voucherInput.focus();
      return;
    }
    if (code.length < 4 || !/^[A-Z0-9-]+$/.test(code)) {
      setVoucherFeedback('Voucher codes use letters, numbers, and dashes only.', 'error');
      voucherInput.focus();
      return;
    }

    setVoucherPending(true);
    setVoucherFeedback('');

    var params = portalParams();
    params.code = code;
    apiRequest('POST', 'plugin/konekt_portal_voucher', params, function (status, json, networkError) {
      if (!networkError && json && json.ok) {
        setVoucherPending(false);
        window.KonektPortal.applyServerState({
          status: json.status,
          remainingSeconds: json.remainingSeconds
        });
        voucherInput.value = '';
        var addedSeconds = (json.plan && json.plan.validitySeconds) || json.remainingSeconds || 0;
        setVoucherFeedback('Voucher applied! +' + formatDuration(addedSeconds) + ' added.', 'success');
        window.setTimeout(function () {
          setVoucherFeedback('');
        }, 1800);
        return;
      }
      if (networkError && devBar) {
        window.setTimeout(function () { applyMockVoucher(code); }, 250);
        return;
      }
      setVoucherPending(false);
      setVoucherFeedback((json && json.message) || 'Invalid or expired voucher code.', 'error');
      voucherInput.focus();
    });
  }

  function setPreviewState(nextStatus) {
    if (!STATUS_LABELS[nextStatus]) return;
    state.status = nextStatus;
    if (nextStatus === 'disconnected') {
      state.remainingSeconds = 0;
    } else if (state.remainingSeconds <= 0) {
      state.remainingSeconds = 5075;
    }
    renderState();
  }

  /* Event listeners */
  btnOpenInfo.addEventListener('click', function () { openModal(modalInfo); });

  btnInsertCoin.addEventListener('click', function () {
    state.coinSessionPesos = 0;
    state.coinSessionSeconds = 0;
    state.coinSaving = false;
    btnCoinDone.disabled = false;
    btnCoinDone.textContent = 'Done';
    openModal(modalCoin, btnCoinDone);
    startCoinWaitTimer();
  });

  btnCoinDone.addEventListener('click', function () {
    if (state.coinSaving) return;
    if (state.coinSessionSeconds > 0) {
      state.coinSaving = true;
      stopCoinWaitTimer();
      renderCoinWaitStatus();
      btnCoinDone.disabled = true;
      btnCoinDone.textContent = 'Saving...';

      window.setTimeout(function () {
        if (state.status === 'disconnected') {
          state.remainingSeconds = state.coinSessionSeconds;
          state.status = 'connected';
        } else {
          state.remainingSeconds += state.coinSessionSeconds;
        }
        renderState();
        closeModal();
      }, 300);
      return;
    }
    closeModal();
  });

  btnTogglePause.addEventListener('click', function () {
    if (state.status === 'disconnected' || state.pausePending) return;
    var targetStatus = state.status === 'paused' ? 'connected' : 'paused';
    state.pausePending = true;
    btnTogglePause.disabled = true;
    elPauseLabel.textContent = targetStatus === 'paused' ? 'Pausing...' : 'Resuming...';

    var revertPending = function () {
      state.pausePending = false;
      btnTogglePause.disabled = false;
      renderState();
    };

    if (!apiLive) {
      window.setTimeout(function () {
        state.pausePending = false;
        if (state.status !== 'disconnected') state.status = targetStatus;
        renderState();
      }, 250);
      return;
    }

    apiRequest('POST', 'plugin/konekt_portal_pause', { action: targetStatus === 'paused' ? 'pause' : 'resume' }, function (status, json) {
      state.pausePending = false;
      btnTogglePause.disabled = false;
      if (json && json.ok) {
        window.KonektPortal.applyServerState({
          status: json.status,
          remainingSeconds: json.remainingSeconds
        });
      } else {
        renderState();
      }
    });
  });

  voucherForm.addEventListener('submit', handleVoucherSubmit);
  voucherInput.addEventListener('input', function () { if (!voucherFeedback.hidden) setVoucherFeedback(''); });

  /* Delegated modal close & dev-bar clicks */
  function onBackdropClick(e) {
    if (e.target === e.currentTarget || hasAttr(e.target, 'data-close-modal')) closeModal();
  }
  modalInfo.addEventListener('click', onBackdropClick);
  modalCoin.addEventListener('click', onBackdropClick);

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && state.activeModal) closeModal();
  });

  var devBar = document.querySelector('.dev-bar');
  if (devBar) {
    devBar.addEventListener('click', function (e) {
      var btn = hasAttr(e.target, 'data-set-state');
      if (btn) setPreviewState(btn.getAttribute('data-set-state'));
    });
  }

  document.addEventListener('visibilitychange', function () {
    document.body.classList.toggle('is-hidden', document.hidden);
    if (document.hidden) {
      stopDisplayTick();
      stopCoinWaitTimer();
    } else {
      syncDisplayTick();
      runCoinWaitInterval();
    }
  });

  /* Public hook for router/backend state pushes */
  window.KonektPortal = {
    applyServerState: function (payload) {
      if (!payload) return;
      if (payload.status && STATUS_LABELS[payload.status]) state.status = payload.status;
      if (typeof payload.remainingSeconds === 'number') {
        state.remainingSeconds = Math.max(0, Math.floor(payload.remainingSeconds));
      }
      renderState();
    },
    onCoinInserted: function (pesos, seconds) {
      if (state.coinSaving) return;
      state.coinSessionPesos += Number(pesos) || 0;
      state.coinSessionSeconds += Number(seconds) || 0;
      startCoinWaitTimer();
    }
  };

  function renderRates(rates) {
    var tbody = document.querySelector('.rates-table tbody');
    if (!tbody || !rates || !rates.length) return;
    while (tbody.firstChild) tbody.removeChild(tbody.firstChild);
    rates.forEach(function (r) {
      var tr = document.createElement('tr');
      var tdPrice = document.createElement('td');
      tdPrice.className = 'rate-price';
      tdPrice.textContent = r.priceLabel;
      var tdDuration = document.createElement('td');
      tdDuration.className = 'text-right';
      tdDuration.textContent = r.durationLabel;
      tr.appendChild(tdPrice);
      tr.appendChild(tdDuration);
      tbody.appendChild(tr);
    });
  }

  function initPortalApi() {
    apiRequest('GET', 'plugin/konekt_portal_status', portalParams(), function (status, json, networkError) {
      if (networkError || !json || !json.ok) return;
      apiLive = true;
      if (devBar) devBar.style.display = 'none';
      renderRates(json.rates);
      window.KonektPortal.applyServerState({
        status: json.status,
        remainingSeconds: json.remainingSeconds
      });
      window.setInterval(function () {
        if (document.hidden || !apiLive) return;
        apiRequest('GET', 'plugin/konekt_portal_status', portalParams(), function (s2, j2) {
          if (j2 && j2.ok) {
            window.KonektPortal.applyServerState({
              status: j2.status,
              remainingSeconds: j2.remainingSeconds
            });
          }
        });
      }, 30000);
    });
  }

  /* Boot */
  hydrateNetworkInfo();
  var initialQueryState = getQueryParam('state').toLowerCase();
  if (STATUS_LABELS[initialQueryState]) {
    setPreviewState(initialQueryState);
  } else {
    renderState();
  }
  initPortalApi();
})();
