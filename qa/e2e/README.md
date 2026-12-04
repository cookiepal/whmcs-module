# WHMCS end-to-end harness

Runs the CookiePal module inside a real WHMCS, against CookiePal's staging agency API, in one command:

```sh
cd qa/e2e
npm install && npx playwright install chromium   # once
cp .env.example .env                              # then fill it in
./run.sh            # dry run: everything that does not call CookiePal
./run.sh --live     # the full set against dev-agency-api.cookiepal.io
```

It needs the local WHMCS from [`../local-whmcs/`](../local-whmcs/README.md) running, with a CookiePal server
record whose hostname is `dev-agency-api.cookiepal.io` and the offline **Mail In Payment** gateway active.

Each run writes `results-<run>.md` here (ignored by git), with these columns:

- case
- steps
- what WHMCS returned
- what CookiePal shows
- PASS, FAIL, WAITS or MANUAL
- for a failure, the module file or CookiePal API route at fault

No key, password, sign-in link or code goes into the results file or the console: every line is scrubbed.

## Settings

`run.sh` reads them from the environment, or from `.env` next to it (copy `.env.example`). None is printed.

| Variable | Needed for | What |
|---|---|---|
| `COOKIEPAL_STG_API_KEY` | `--live` | A staging agency API key (`cpk_…`) that CookiePal issued for a **test** agency on `dev-agency-api.cookiepal.io`. The harness writes it into the WHMCS server's Password field (WHMCS stores it encrypted) and never prints it. |
| `WHMCS_ADMIN_USER` | both | The WHMCS admin username the driver runs `localAPI` as. Default `admin`. No admin password is needed: the driver runs inside the WHMCS container, and the client area is entered through `CreateSsoToken`. |
| `WHMCS_URL` | both | Where the local WHMCS answers. Default `http://localhost:8080`. |
| `MAILPIT_URL` | both | Where Mailpit answers. Default `http://localhost:8025`. |
| `WHMCS_COMPOSE_DIR` | both | The folder with the local WHMCS's `docker-compose.yml`. Default `../local-whmcs`. |
| `E2E_EMAIL_TEMPLATE` | `--live` | The client email for each run, with `{run}` and `{n}` filled in. It must be a mailbox you own: CookiePal emails the dashboard invites to it. Dry runs default to `whmcs-e2e-{run}-{n}@example.com`. |
| `E2E_CHROMIUM` | optional | A Chromium binary for Playwright, instead of the one `npx playwright install chromium` fetched. |

Every run uses new domains, `whmcs-e2e-<run>-<n>.example.com`.

## Files

| File | What |
|---|---|
| `run.sh` | Loads `.env`, checks the settings and that the WHMCS container is up, then starts `run.mjs`. |
| `run.mjs` | Runs the cases: WHMCS through the driver, CookiePal read-only (`GET /external/customers[/{id}]`), the banner script fetched with no cache (polls up to 5 minutes), Mailpit's API, and headless Playwright for the client area and single sign-on. Cleans up with Terminate at the end, even after a failure. |
| `driver.php` | Copied into the WHMCS container at `/tmp/cp-e2e/` on each run. It drives WHMCS through `localAPI`, with no browser and no WHMCS API credentials. It makes four `E2E CookiePal <Plan>` products once (hidden, free, never auto-setup) and reuses them. |
| `package.json` | Playwright, the only dependency. Node 20 or later. |

## Safety

- **Live commands are locked to `--live`.** These run only with `--live`, which sets `E2E_LIVE=1` for the driver:
  - module commands
  - AcceptOrder with autosetup
  - Test Connection
  - writing the key into the WHMCS server
- **Staging host only.** Each of those first checks that the CookiePal server's hostname is exactly
  `dev-agency-api.cookiepal.io`. An empty hostname would mean production to the module, so it is refused.
- **Dry-run cleanup** removes only clients whose services never reached CookiePal, and makes no module call.
- **Where a live run writes:**
  - the local WHMCS
  - the staging test agency's customers, through the module
  - the staging key, into the WHMCS server's password (stored encrypted by WHMCS)

## The dry run

Everything that does not call CookiePal:

| | Checks |
|---|---|
| Preflight | WHMCS 9.x; the server points at staging; the driver sees live off; the four E2E products exist, or are created. |
| D1 WHMCS client through localAPI | AddClient. |
| D2 Order left unprovisioned | AddOrder with the first active gateway (Mail In Payment), then AcceptOrder with autosetup off. The service is Active with no CookiePal record, so no module call was made. WAITS when no gateway is active. |
| D3 Live-only guard | ModuleCreate, TestConnection and AcceptOrder with autosetup are all refused without `--live`. |
| D4 Headless client area | CreateSsoToken signs the client in with no password. The product page loads with no PHP error and shows the module's text "Your CookiePal banner is being set up". |
| D5 Mailpit API | It answers and search works. WHMCS's own emails reach it only once WHMCS mail is SMTP `mail:1025` (local WHMCS README, step 7). |
| Cleanup | The dry-run service is marked Cancelled, the order is set back to Pending, cancelled and deleted, then the client is deleted. No module call is made. |

## The `--live` run

Against `dev-agency-api.cookiepal.io`, with the staging key. The numbers are the module's QA case numbers; 9 and
13 have no automated part.

| # | Case |
|---|---|
| 1 | Test connection, good and wrong key |
| 2 | Create, with the client area snippet checked against the banner script URL CookiePal returns |
| 3 | Second service for the same client: same CookiePal customer |
| 4 | Domain already on CookiePal: refused, nothing half-made |
| 5 | Admin retry: Create again succeeds and changes nothing |
| 6, 7 | Suspend and unsuspend: API, script 403 "Banner disabled", then 200; client area notice |
| 8 | Upgrade and downgrade |
| 10 | Single sign-on: first use, second use expired, link older than 60 s expired |
| 11 | Terminate one of two domains, then the last |
| 12 | Start scan (unverified) and Refresh status |
| 14 | Module Log: entries, and the key never appears (WAITS while the Module Log is off) |

### Left manual

These are listed in the results as MANUAL:

- 1: a revoked key failing within a minute
- 8: down to Free over the free plan's page-view limit
- 9: plan changed in the CookiePal dashboard
- 13: key rotation
- 11: a customer with a website the host does not manage (`CUSTOMER_HAS_OTHER_WEBSITES`)
- Start scan on a verified site (needs the banner installed on a real site)
- the invite email arriving and the agency dashboard listing the customer
- the expired invite (older than 7 days)
- CookiePal-side checks (agency notifications, audit logs)

## AddOrder and the payment gateway

WHMCS's API lists `paymentmethod` as **required** for AddOrder, in system format (for example `mailin`), and
`noinvoice` only stops the invoice. So the local WHMCS needs an active gateway. The offline **Mail In Payment**
gateway is enough: one gateway row, new clients default to it, and with `noinvoice` and free products no invoices
are made. Nothing is sent anywhere. Turn it on under Apps & Integrations > Payments, or with WHMCS's
`ActivateModule` API.

The harness uses the first active gateway it finds. If none is active, the dry run reports WAITS for D2 and
`--live` stops before ordering.

## Two WHMCS settings that complete the checks

- **Mail.** Set it to SMTP, host `mail`, port `1025`, no SSL (General Settings > Mail). Until then WHMCS's own
  emails, such as the welcome and order emails, fail with `sendmail: not found` and never reach Mailpit.
  CookiePal's invite emails go to the real inbox either way.
- **Module Log on** (Utilities > Logs > Module Log). Case 14 needs it, to show every call is logged and the key
  never appears. Without it, case 14 reports WAITS.
