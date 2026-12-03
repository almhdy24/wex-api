# Network state V3 (server side)

Short spec of the evidence rules the clients (app and web) use. The server supplies two things: the
`/health` probe and the tunable `network` object in `GET /api/v1/app-config`.

## Evidence rules

1. Independent probes judge the USER'S INTERNET. The client requests the URLs in `network.probes`
   (third-party, https, no wex dependency). If any probe answers within `probe_timeout_ms`, the user is online.
   If all fail (after `probe_retry_gap_ms` retries), the device is offline.
2. Only `GET /api/v1/health` judges OUR SERVER. It returns 204, empty body, `Cache-Control: no-store`,
   needs no auth and touches no database. Reachable internet plus a failing `/health` means "server unavailable".
3. Every other API call reports API errors only (4xx/5xx with the error contract). A timeout or failure of an
   ordinary call never flips the network state by itself; it only triggers the probes above.
4. The operating-system "offline" signal is debounced by `device_offline_debounce_ms` before it is trusted.

## `network` object (all keys always present)

| key | default ms | range | meaning |
|---|---|---|---|
| slow_after_ms | 12000 | 3000-60000 | a pending call this old is "slow" |
| probe_slow_ms | 2500 | 500-10000 | probe slower than this = slow connection |
| probe_fast_ms | 1500 | 300-10000 | probe faster than this = fast connection |
| health_slow_ms | 3000 | 500-15000 | /health slower than this = slow server |
| probe_timeout_ms | 4000 | 1000-20000 | give up on one probe |
| health_timeout_ms | 5000 | 1000-30000 | give up on /health |
| grace_first_ms | 3000 | 0-15000 | wait before the first banner |
| min_display_ms | 4000 | 0-30000 | minimum time a banner stays |
| back_online_min_visible_ms | 10000 | 0-60000 | offline for this long before "back online" shows |
| back_online_show_ms | 2000 | 500-15000 | how long "back online" shows |
| retry_interval_ms | 30000 | 5000-300000 | background re-check while down |
| fail_retry_gap_ms | 4000 | 500-60000 | gap between failed re-checks |
| probe_retry_gap_ms | 2000 | 500-60000 | gap between probe rounds |
| device_offline_debounce_ms | 2000 | 0-15000 | debounce of the OS offline signal |
| probes | 2 URLs | 1-4 https | `https://connectivitycheck.gstatic.com/generate_204`, `https://www.cloudflare.com/cdn-cgi/trace` |

## Admin

`PATCH /api/v1/admin/settings` with `network_config` (JSON object, any subset of the keys above; empty value
resets to defaults). Invalid input answers 422 with `error.fields.network_config`. Stored data that is no longer
valid falls back to the default per key. Contract: `docs/contracts/app-config-network.json`.
