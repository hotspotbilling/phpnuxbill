# Konekt Portal Plugin for PHPNuxBill

Piso-WiFi style captive portal frontend backed by PHPNuxBill vouchers.
Clients enter a voucher code on the portal page; the code redeems like the
existing voucher-only RADIUS flow (`customer_id = 0`, username = code) and
the remaining time is driven by the server-side recharge expiry.

## Install

1. Copy `konekt_portal.php` to `system/plugin/`
2. Copy the `ui/konekt/` folder to `system/plugin/ui/konekt/` (templates + `styles.css` + `app.js`)
3. Requires the small core change that adds the `$public` flag to
   `register_plugin_endpoint()` (`system/autoload/Hookers.php`,
   `system/controllers/plugin.php`) so unauthenticated captive endpoints can
   be allowlisted. Included in this repo's history.
4. Create prerequisites in the admin panel: a bandwidth profile, an enabled
   router, and an enabled **Hotspot** plan, then generate vouchers
   (Services → Vouchers → Add Voucher).

## Access

- Portal page: `?_route=plugin/konekt_portal_page`
- Admin info page: **NETWORK → Konekt Portal** in the sidebar
- API (JSON, same origin):
  - `GET  ?_route=plugin/konekt_portal_status` — rates + session status
  - `POST ?_route=plugin/konekt_portal_voucher` — redeem `code`
  - `POST ?_route=plugin/konekt_portal_pause` — `action=pause|resume`

## Notes

- Serve on a trusted LAN only. The voucher code is the credential; failed
  attempts are throttled per IP (10 / 10 minutes). Never expose port 8898
  (or your web port) to the internet.
- If you host the page outside PHPNuxBill (e.g. on the MikroTik), set
  `window.KONEKT_API_BASE` to your PHPNuxBill base URL before `app.js` loads
  and make sure pre-auth clients can reach it (walled garden).
- Pause/resume shifts the recharge expiry by the paused duration; it does
  not force-disconnect the NAS session.
- Coin insertion is a hardware concern: your coin bridge should call
  `KonektPortal.onCoinInserted(pesos, seconds)` from the page context.
- MikroTik `$(...)` placeholders in the page are left verbatim for RouterOS
  templating; do not escape or reformat them.
