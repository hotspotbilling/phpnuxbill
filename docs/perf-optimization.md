# Performance optimization summary (custom branch)

Profiled first on a seeded dataset (500 customers / 500 recharges /
2,000 transactions / 1,000 vouchers / 3 unreachable routers) against the
local MariaDB + PHP dev server, then fixed in priority order.
All changes stay inside this fork; no billing/voucher/activation/cron/
plugin-hook behaviour is changed (two pre-existing bugs fixed en route:
`$ptur` typo in sync logs, ambiguous `ORDER BY id` in period-view).

## Before → after (measured on the test instance)

| Endpoint / operation | Before | After |
|---|---|---|
| `autoload/customer_is_active` vs unreachable router (cold) | 5.08 s (60 s worst case on customer `isLogin`) | 3.08 s cold, **0.06 s cached** (TTL 45 s) |
| Reports AJAX `plan` (10 plans) | 4 catalog + 10 COUNT queries, full scans | 4 catalog + **1 GROUP BY** |
| Reports AJAX `line` | O(days × categories × rows) rescans | single pass O(rows × categories) |
| Dashboard voucher widget (cold cache) | 1 + 2×plans queries | plans + **1 GROUP BY** |
| Dashboard total queries | 17 warm / ~19+ cold | 17–19 (voucher cache miss now 2 queries instead of 21) |
| Chart.js on admin pages | sync CDN download on **every** page (+ duplicate in reports) | `defer`, loaded **once** |
| Lucide (358 KB) | sync in `<head>` on every page | end-of-body in footer override |
| Summernote JS | every admin page | only `pages`/`widgets` routes |
| Invoices list | all rows + duplicate jQuery/DataTables CDN | server-side pagination (50/page), no DataTables |

Local page timings (warm, this phone) are dominated by the single-threaded
dev server / no OPcache; production numbers will differ. The structural
wins above (bounded router stalls, indexed queries, no full-table loads)
are independent of hardware.

## Area 1 — RouterOS polling (`Mikrotik.php`, devices, `cron.php`)

- `system/autoload/Mikrotik.php`: `getClient(..., $timeout = null)` forwards
  a timeout to `PEAR2\Net\RouterOS\Client` (was: PHP `default_socket_timeout`,
  60 s). New `onlineCacheGet/Set` (file cache under `system/cache/router_online/`,
  positive TTL `$config['router_status_ttl']` default 45 s clamped 5–300,
  negative TTL 15 s) and `get/writeRouterSnapshot` helpers.
- `system/devices/MikrotikHotspot.php`, `MikrotikPppoe.php`, `MikrotikVpn.php`:
  `online_customer()` now checks the cache first and connects with a **3 s**
  timeout; failures are cached briefly but still thrown to the first caller
  (repeat polls within 15 s get a cached "offline" instead of hammering the
  router). Write operations (add/remove/sync customers) pass no timeout →
  unchanged legacy behaviour.
- `system/cron.php`: router check now also writes a per-router snapshot
  (`system/cache/router_snapshot_<md5>.json`: online, CPU load, uptime,
  hotspot/PPPoE active counts) via a 3 s-timeout API call, so dashboards/logs
  can use `Mikrotik::getRouterSnapshot()` instead of live polling. Expiry
  loop no longer refetches the recharge row and memoises customer/plan
  lookups (cloned before device hooks can mutate them).

## Area 2 — Database / IdiORM

- `install/perf_indexes.sql` (new, idempotent): 29 indexes (see file header /
  §Rollback) + `tbl_voucher.batch_name` column + missing `tbl_invoices` table.
  `install/phpnuxbill.sql` gets the same indexes/column/table for fresh installs.
- N+1 eliminated by batch `where_in` preloads:
  `controllers/plan.php` sync + remove-voucher (chunked method set),
  `controllers/customers.php` sync/delete/edit-post,
  `controllers/home.php` sync + send=plan,
  `widgets/voucher_stocks.php` (GROUP BY).
- `controllers/reports.php`:
  - all date filters now carry a sargable `recharged_on` range underneath the
    exact timestamp predicate (identical results, index-bounded scans);
  - `type`/`plan`/`router` AJAX counts are single `GROUP BY` queries
    (`method` kept as a loop: its `LIKE 'x - %'` semantics don't map to a
    plain GROUP BY);
  - `line` chart aggregates in one pass (was rescanning rows per
    date×category);
  - `period-view` is server-paginated (100/page, `_req` so paginator links
    keep filters) and the daily-report total is summed **before** the
    paginator mutates the query (previously only the current page was summed);
  - removed ambiguous duplicate `ORDER BY id` in period-view.
- `controllers/customers.php` list search: OR group parenthesised (status
  filter previously bound only to the email term).
- `Invoice::getAll($limit = null)` gains an optional limit;
  `controllers/invoices.php` + `ui/ui/admin/invoices/list.tpl` now paginate
  server-side and no longer load DataTables/jQuery duplicates.
- `ui/ui/admin/reports/period-view.tpl`: pagination include added.

## Area 3 — PHP / Smarty / sessions

- `system/boot.php`: `setCompileCheck($stage !== 'Live')`, `force_compile = false`.
  Production (`Live`) reuses compiled templates with no per-request mtime
  checks; dev keeps mtime checks (clear `ui/compiled/` to force rebuilds).
- `session_write_close()` right after auth in read-only polling endpoints:
  `controllers/autoload.php`, `autoload_user.php`, `search_user.php`.
- `system/autoload/Lang.php`: missing translation keys no longer rewrite the
  whole language JSON per key mid-request; one write at shutdown instead.
- `docs/php-opcache-production.ini` (new): recommended OPcache settings
  (128 MB / 20k files / `validate_timestamps=0` + restart-on-deploy, JIT off).
  ⚠️ Not for Android/Termux (OPcache `fcntl` lock fails there — keep
  `-d opcache.enable=0` locally).
- `Dockerfile`: `php:7.4-apache` → `php:8.2-apache` (project requires 8.2+),
  installs OPcache and copies the ini above.

## Area 4 — Frontend assets

- `ui/ui_custom/admin/header.tpl`: Chart.js `defer` (all chart consumers run
  inside `DOMContentLoaded`, which deferred scripts precede); Lucide removed
  from `<head>`.
- `ui/ui_custom/admin/footer.tpl` (new override): Lucide sync at end of body;
  select2 + pace `defer` (consumers run in `$(document).ready`); Summernote
  sync only on `pages`/`widgets` routes (its initialisers run during parsing).
- `ui/ui_custom/customer/footer.tpl` (new override): select2 `defer`.
- `ui/ui_custom/admin/reports/list.tpl`: duplicate Chart.js `<script>` removed
  (header now provides it, deferred); autocolors deferred.
- `ui/ui_custom/admin/dashboard.tpl`: upstream version check cached in
  `localStorage` for 24 h (was two cache-busted external requests per load).
- `.gitignore` note: `ui/ui_custom/**` and `docs/**` (except `*.md`/`*.html`)
  are ignored upstream-style — **force-add the new files when committing**:
  `git add -f ui/ui_custom/admin/footer.tpl ui/ui_custom/customer/footer.tpl docs/php-opcache-production.ini`

## New config

- `$config['router_status_ttl']` (seconds, default 45) in `config.sample.php`.

## Rollback

**Code (per area, independent):**

```bash
# Area 1: RouterOS cache/timeouts + cron snapshot
git checkout -- system/autoload/Mikrotik.php system/devices/MikrotikHotspot.php \
  system/devices/MikrotikPppoe.php system/devices/MikrotikVpn.php
git checkout -- system/cron.php
# Area 2: N+1 / reports / invoices
git checkout -- system/controllers/plan.php system/controllers/customers.php \
  system/controllers/home.php system/controllers/reports.php \
  system/controllers/invoices.php system/autoload/Invoice.php \
  system/widgets/voucher_stocks.php \
  ui/ui/admin/invoices/list.tpl ui/ui/admin/reports/period-view.tpl \
  install/phpnuxbill.sql config.sample.php
# Area 3: boot / session / lang / docker
git checkout -- system/boot.php system/autoload/Lang.php Dockerfile \
  system/controllers/autoload.php system/controllers/autoload_user.php \
  system/controllers/search_user.php
# Area 4: assets (restore headers, delete overrides)
git checkout -- ui/ui_custom/admin/header.tpl ui/ui_custom/admin/dashboard.tpl \
  ui/ui_custom/admin/reports/list.tpl
rm ui/ui_custom/admin/footer.tpl ui/ui_custom/customer/footer.tpl \
   install/perf_indexes.sql docs/php-opcache-production.ini
rm -rf system/cache/router_online system/cache/router_snapshot_*.json
```

**Database indexes** (only if you want them gone; dropping is safe, just slower):

```sql
ALTER TABLE tbl_customers DROP INDEX idx_customers_username, DROP INDEX idx_customers_status, DROP INDEX idx_customers_pppoe_username;
ALTER TABLE tbl_user_recharges DROP INDEX idx_tur_customer_status, DROP INDEX idx_tur_username_status, DROP INDEX idx_tur_status_expiration, DROP INDEX idx_tur_plan_id, DROP INDEX idx_tur_routers_type;
ALTER TABLE tbl_transactions DROP INDEX idx_tx_username_recharged, DROP INDEX idx_tx_user_recharged, DROP INDEX idx_tx_invoice, DROP INDEX idx_tx_recharged_on_time, DROP INDEX idx_tx_type_recharged, DROP INDEX idx_tx_plan_name, DROP INDEX idx_tx_routers;
ALTER TABLE tbl_voucher DROP INDEX idx_voucher_code, DROP INDEX idx_voucher_plan_status, DROP INDEX idx_voucher_status_created, DROP INDEX idx_voucher_user, DROP INDEX idx_voucher_batch_created;
ALTER TABLE tbl_plans DROP INDEX idx_plans_type_enabled, DROP INDEX idx_plans_routers_type, DROP INDEX idx_plans_id_bw;
ALTER TABLE tbl_routers DROP INDEX idx_routers_name;
ALTER TABLE tbl_customers_inbox DROP INDEX idx_inbox_customer_read;
ALTER TABLE tbl_payment_gateway DROP INDEX idx_pg_user_status, DROP INDEX idx_pg_username;
-- optional: DROP TABLE tbl_invoices; ALTER TABLE tbl_voucher DROP COLUMN batch_name;
```

**Deploy reminder:** production runs should use `$_app_stage = 'Live'`
(compile checks off), OPcache per `docs/php-opcache-production.ini`, and a
PHP-FPM reload after deploys when `validate_timestamps=0`.

## Loading states (progress bar, skeletons, button locks, slow retry)

Self-contained in the ui_custom layer; no new libraries, no Smarty/Bootstrap
markup changes beyond placeholder spans. Motion is transform/opacity only
and fully disabled under `prefers-reduced-motion: reduce`.

- `ui/ui_custom/styles/theme.css`: `#nux-progress` (2px bar), `.nux-skel*`
  shimmer skeletons (1.4s, token-based, dark-mode aware), `.nux-btn-spin`
  14px spinner, `.nux-slow` note, reduced-motion fallbacks.
- `ui/ui_custom/styles/ui.js`: `NuxProgress` (120ms delayed show, trickle to
  90%, complete/fade on done, hide on error, 30s failsafe; XHR+fetch counted;
  internal links/forms hooked), button locking (width-locked submit buttons,
  disconnect/reconnect links, restore on AJAX-complete/pageshow/30s),
  3s slow-request note ("Still syncing router data..." + Retry) for
  `[api-get-text]` targets and the header search box.
- Headers (`admin/header.tpl`, `customer/header.tpl`,
  `customer/header-public.tpl`): progress div added; Pace CSS/JS removed
  (replaced by NuxProgress); public header now loads `ui.js` too.
- Server-side skeleton placeholders: `ui_custom/admin/customers/list.tpl`,
  `ui_custom/admin/customers/view.tpl`, `ui/ui/admin/plan/active.tpl`,
  `ui/ui/admin/plan/recharge-confirm.tpl`,
  `ui_custom/customer/header.tpl` (language/inbox/unread badge).
- Footers (`ui_custom/admin/footer.tpl`, `ui_custom/customer/footer.tpl`):
  old inline submit-spinner handlers removed (centralised in ui.js);
  `ask()` and api-get-text sequential loading unchanged.
- Asset versions bumped: `theme.css?v=2026.12.12c`, `ui.js?v=2026.12.12`
  in all five templates that reference them.

### Rollback (loading states)

```bash
git checkout -- ui/ui_custom/styles/theme.css ui/ui_custom/styles/ui.js \
  ui/ui_custom/admin/header.tpl ui/ui_custom/customer/header.tpl \
  ui/ui_custom/customer/header-public.tpl ui/ui_custom/admin/customers/list.tpl \
  ui/ui_custom/admin/customers/view.tpl ui/ui/admin/plan/active.tpl \
  ui/ui/admin/plan/recharge-confirm.tpl ui/ui_custom/admin/admin/login.tpl \
  ui/ui_custom/admin/error.tpl
# footers were created in the perf pass as ui_custom overrides; restoring the
# old inline submit handlers means checking out the ui/ui defaults instead:
rm ui/ui_custom/admin/footer.tpl ui/ui_custom/customer/footer.tpl
# (ui/ui/admin/footer.tpl and ui/ui/customer/footer.tpl are untouched originals)
rm -rf ui/compiled/*
```

## Skeleton-screen Customers list (`list-json` + skeleton.js/css)

Split render for the admin Customers page (pattern reusable for
Dashboard/Recharge lists via the same assets):

- **Initial HTML**: `default:` case in `system/controllers/customers.php`
  no longer runs the list query or `Paginator`. It validates
  `order`/`orderby`/`filter`, keeps the CSV-export branch server-side
  (query built only for export), and assigns skeleton assets via
  `xheader`/`xfooter`. Measured on the test instance: 5 queries total
  on first paint, no `tbl_customers` SELECT/COUNT.
- **JSON endpoint** `?_route=customers/list-json` (new `case` in the same
  controller): admin-only, session lock released, validates/clamps
  `page`/`per_page` (whitelist)/`filter` (enum)/`order`/`orderby`,
  `search` trimmed to 100 chars, column-limited SELECT, one batched
  recharge+plan lookup for the page, online dots read **only** from
  `Mikrotik::onlineCacheGet()` (miss = `online: null`, no sockets).
  Responds `Content-Type: application/json`, `Cache-Control: no-store`.
- **Assets** (new, pages opt in): `ui/ui_custom/styles/skeleton.css`
  (`.sk-bar`/`.sk-pill`/`.sk-circle`/`.sk-row` shimmer, light/dark via
  theme tokens, reduced-motion static) and `skeleton.js`
  (`fetch` + `AbortController`, 250 ms debounced search, 8 s timeout
  with inline Retry, rows/pagination built with `textContent` only).
- **Template**: `ui/ui_custom/admin/customers/list.tpl` paints 10
  skeleton rows + pagination frame; `<noscript>` note included.

### Rollback (skeleton Customers list)

```bash
git checkout -- system/controllers/customers.php \
  ui/ui_custom/admin/customers/list.tpl
rm ui/ui_custom/styles/skeleton.css ui/ui_custom/styles/skeleton.js
rm -rf ui/compiled/*
```

No database changes. The default (non-custom) customers template is
untouched but no longer receives server rows — it relies on the
`ui_custom` override, which is the fork's active theme.

## Atomic skeleton swap + Services lists

- `skeleton.js` now commits atomically: each load awaits
  `Promise.all([...])` for the view's data, builds all rows/pagination
  into off-screen `DocumentFragment`s, then a single
  `requestAnimationFrame` does `replaceChildren(fragment)` on every
  container and adds `.fade-in-batch` (150 ms ease-out opacity/transform
  cross-fade, disabled under reduced motion). Shared helper:
  `window.NuxSkeleton.commitAtomically(pairs)` — reuse for
  Dashboard/Recharge list views (their inline-chart scripts are why the
  chart dashboard itself stays server-rendered; this pattern targets
  table/list views).
- `skeleton.css` adds `.fade-in-batch` + `nux-fade-in-batch` keyframes.
- Services: new `?_route=services/list-json` (validated `type` =
  Hotspot/PPPOE/VPN/Balance, filters, pagination; column-limited join,
  `ORDER BY tbl_plans.id`). `hotspot`/`pppoe`/`vpn` initial renders skip
  the paginated plan query (filter metadata only) and paint skeleton
  shells from new overrides `ui/ui_custom/admin/{hotspot,pppoe,vpn}/list.tpl`;
  rows are built by the Services module in `skeleton.js`
  (`#nux-service-rows`, per-type column layouts, `textContent` only).
  Balance list stays server-rendered (endpoint already accepts
  `type=Balance` if you want to extend it).

### Rollback (atomic + Services)

```bash
git checkout -- system/controllers/services.php ui/ui_custom/styles/skeleton.js \
  ui/ui_custom/styles/skeleton.css system/controllers/customers.php \
  ui/ui_custom/admin/customers/list.tpl
rm ui/ui_custom/admin/hotspot/list.tpl ui/ui_custom/admin/pppoe/list.tpl \
   ui/ui_custom/admin/vpn/list.tpl
rm -rf ui/compiled/*
```

## Atomic-swap audit (no progressive plan-row paint)

Root causes addressed in this pass:

1. **Stale JS**: skeleton assets were served as `?v=2026.12.12` both before
   and after the atomic refactor, so browsers kept the pre-atomic
   row-appending JS. Bumped to `?v=2026.12.13` (customers + services).
2. **Stale Smarty compiles in Live**: `compile_check=false` keeps serving
   old compiled templates until `ui/compiled/` is cleared. Added
   `$ui->compile_id = 'skel-shell-20261212'` in `system/boot.php` to bust
   compiled filenames once; on future deploys still clear `ui/compiled/`.
3. **Skeleton insertion** now also goes through a `DocumentFragment` +
   single `replaceChildren` (both modules); the only remaining live
   `tbody.appendChild` calls are the single-node retry row and the
   no-`replaceChildren` fallback.
4. `.fade-in-batch` is now **opacity-only** (no transform), applied to the
   parent `<tbody>`/pager containers — never per row.

Verification checklist (test instance):

- [x] Raw HTML (`curl` page source) for `/customers` and
      `/services/hotspot`: 0 plan names, 0 usernames, 10 skeleton rows.
- [x] One batch JSON payload per view load:
      `customers/list-json` / `services/list-json` (single
      `json_encode`, no `flush()`/`ob_flush()` in either controller).
- [x] No `animation-delay`, `transition-delay`, or `content-visibility`
      rules in any loaded CSS (theme/custom/skeleton/AdminLTE/Bootstrap/
      plugins scanned) → computed `animation-delay: 0s`,
      `content-visibility: visible` on rows/cards.
- [x] Rows built off-screen in a `DocumentFragment`, committed via one
      `replaceChildren()` per container inside a single
      `requestAnimationFrame` (`NuxSkeleton.commitAtomically`), after
      `Promise.all` resolves the view's data.
- [x] DOM harnesses pass for both modules (atomic commit, escaping,
      abort-stale, retry-on-failure).

Deploy note: after pulling, clear `ui/compiled/` once and hard-refresh
admin pages (new `?v=` asset versions do this automatically for JS/CSS).
