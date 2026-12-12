<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="color-scheme" content="light">
  <title>Konekt WiFi</title>
  <link rel="stylesheet" href="{$app_url}/system/plugin/ui/konekt/styles.css">
</head>
<body>
  <div class="portal-shell">
    <!-- 1. Header -->
    <header class="portal-header">
      <div class="brand" aria-label="Konekt WiFi">
        <span class="brand-name">FNDS</span>
      </div>

      <button
        type="button"
        id="btn-open-info"
        class="icon-btn"
        aria-label="WiFi rates and network info"
        aria-haspopup="dialog"
        aria-controls="modal-info"
      >
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
          <circle cx="12" cy="12" r="9.5"/>
          <path d="M12 16v-4.5"/>
          <circle cx="12" cy="8.25" r=".75" fill="currentColor" stroke="none"/>
        </svg>
      </button>
    </header>

    <!-- Main Portal Card -->
    <main class="portal-main">
      <!-- 2. Hero Timer & 3. Status Pill -->
      <section class="hero-card" aria-label="Session status">
        <p class="hero-label" id="timer-label">Time Remaining</p>
        <div
          id="hero-timer"
          class="hero-timer tabular-nums"
          role="timer"
          aria-labelledby="timer-label"
          aria-live="off"
        >00:00:00</div>

        <div class="status-wrap">
          <span id="status-pill" class="status-pill" data-status="disconnected" role="status" aria-live="polite">
            <span class="status-dot" aria-hidden="true"></span>
            <span id="status-text">Disconnected</span>
          </span>
        </div>
      </section>

      <!-- 4. Action Stack -->
      <section class="action-stack" aria-label="Portal actions">
        <button
          type="button"
          id="btn-insert-coin"
          class="btn btn-primary"
          aria-haspopup="dialog"
          aria-controls="modal-coin"
        >
          <span>Insert Coin</span>
        </button>

        <button
          type="button"
          id="btn-toggle-pause"
          class="btn btn-outline"
          disabled
        >
          <span id="btn-toggle-pause-label">Pause Time</span>
        </button>

        <div id="voucher-panel" class="voucher-panel">
          <form id="voucher-form" class="voucher-form" novalidate>
            <div class="voucher-row">
              <label for="voucher-input" class="sr-only">Voucher Code</label>
              <input
                type="text"
                id="voucher-input"
                name="voucher"
                class="text-input mono"
                placeholder="Enter voucher code"
                autocomplete="off"
                autocapitalize="characters"
                spellcheck="false"
                maxlength="24"
                aria-describedby="voucher-feedback"
              >
              <button type="submit" id="btn-voucher-submit" class="btn btn-primary voucher-apply-btn">Apply</button>
            </div>
            <p id="voucher-feedback" class="field-feedback" role="alert" aria-live="polite" hidden></p>
          </form>
        </div>
      </section>
    </main>

    <!-- DEV ONLY: Removable local preview state switcher -->
    <aside class="dev-bar" data-dev-only aria-label="Local preview state switcher">
      <span class="dev-label">Preview</span>
      <div class="dev-pills" role="group" aria-label="Simulate connection state">
        <button type="button" class="dev-btn" data-set-state="connected">Connected</button>
        <button type="button" class="dev-btn" data-set-state="paused">Paused</button>
        <button type="button" class="dev-btn" data-set-state="disconnected">Disconnected</button>
      </div>
    </aside>
  </div>

  <!-- Modal 1: Info (WiFi Rates + Network Info) -->
  <div id="modal-info" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="modal-info-title" hidden>
    <div class="modal-sheet">
      <div class="modal-header">
        <h2 id="modal-info-title" class="modal-title">WiFi Info</h2>
        <button type="button" class="icon-btn modal-close" data-close-modal aria-label="Close WiFi info">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
            <path d="M18 6 6 18M6 6l12 12" />
          </svg>
        </button>
      </div>

      <div class="modal-body">
        <section class="info-section" aria-labelledby="rates-heading">
          <h3 id="rates-heading" class="section-heading">WiFi Rates</h3>
          <table class="rates-table">
            <thead>
              <tr>
                <th scope="col">Amount</th>
                <th scope="col" class="text-right">Duration</th>
              </tr>
            </thead>
            <tbody class="tabular-nums">
              <tr>
                <td class="rate-price">₱1</td>
                <td class="text-right">10 mins</td>
              </tr>
              <tr>
                <td class="rate-price">₱5</td>
                <td class="text-right">1 hr</td>
              </tr>
              <tr>
                <td class="rate-price">₱10</td>
                <td class="text-right">3 hrs</td>
              </tr>
              <tr>
                <td class="rate-price">₱20</td>
                <td class="text-right">8 hrs</td>
              </tr>
            </tbody>
          </table>
        </section>

        <section class="info-section" aria-labelledby="network-heading">
          <h3 id="network-heading" class="section-heading">Network Info</h3>
          <dl class="net-list">
            <div class="net-row">
              <dt>MAC Address</dt>
              <dd id="net-mac" class="mono tabular-nums">$(mac)</dd>
            </div>
            <div class="net-row">
              <dt>IP Address</dt>
              <dd id="net-ip" class="mono tabular-nums">$(ip)</dd>
            </div>
          </dl>
        </section>
      </div>
    </div>
  </div>

  <!-- Modal 2: Insert Coin -->
  <div id="modal-coin" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="modal-coin-title" hidden>
    <div class="modal-sheet">
      <div class="modal-header">
        <h2 id="modal-coin-title" class="modal-title">Insert Coin</h2>
        <button type="button" class="icon-btn modal-close" data-close-modal aria-label="Close insert coin modal">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
            <path d="M18 6 6 18M6 6l12 12" />
          </svg>
        </button>
      </div>

      <div class="modal-body">
        <div class="coin-status-group">
          <div id="coin-status" class="coin-status" data-state="waiting" role="status" aria-live="polite">
            <span class="coin-pulse" aria-hidden="true"></span>
            <span id="coin-status-label" class="coin-status-text">Waiting for coin...</span>
            <span id="coin-timeout" class="coin-timeout tabular-nums">30s</span>
          </div>
          <div class="coin-progress-track" aria-hidden="true">
            <div id="coin-progress-bar" class="coin-progress-bar"></div>
          </div>
        </div>

        <p class="modal-desc">Drop ₱1, ₱5, ₱10, or ₱20 coins into the slot now.</p>

        <button type="button" id="btn-coin-done" class="btn btn-primary">Done</button>
      </div>
    </div>
  </div>

  <script src="{$app_url}/system/plugin/ui/konekt/app.js" defer></script>
</body>
</html>
