// CookiePal WHMCS end-to-end harness: runs the cases against the local WHMCS and CookiePal staging.
//
//   ./run.sh            dry run: everything that does not call CookiePal
//   ./run.sh --live     the full set against dev-agency-api.cookiepal.io
//
// Settings come from the environment (run.sh loads .env): WHMCS_URL, MAILPIT_URL, WHMCS_COMPOSE_DIR,
// WHMCS_ADMIN_USER, COOKIEPAL_STG_API_KEY, E2E_EMAIL_TEMPLATE and E2E_CHROMIUM. See README.md.
//
// WHMCS is driven through driver.php inside the container (localAPI). CookiePal is only read here (GET), the
// banner handler is fetched with no cache, Mailpit is read through its API, and the client area and single
// sign-on run in headless Playwright. Results go to results-<run>.md next to this file; no key, password,
// sign-in link or code is ever written there or printed.

import { execFileSync } from 'node:child_process';
import { writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));
const DOCKER_DIR = resolve(HERE, process.env.WHMCS_COMPOSE_DIR || '../local-whmcs');
const STAGING_HOST = 'dev-agency-api.cookiepal.io';
const WHMCS = (process.env.WHMCS_URL || 'http://localhost:8080').replace(/\/+$/, '');
const MAILPIT = (process.env.MAILPIT_URL || 'http://localhost:8025').replace(/\/+$/, '');
const EXPIRED_TEXT = 'This sign-in link has expired or was already used';

const LIVE = process.argv.includes('--live');
const KEY = process.env.COOKIEPAL_STG_API_KEY ?? '';
const now = new Date();
const RUN = now.toISOString().replace(/[-:]/g, '').replace('T', 't').slice(0, 15); // 20261127t183005
const RESULTS = join(HERE, `results-${RUN}.md`);
// Live runs make CookiePal send real invite emails, so --live needs a mailbox you own (run.sh checks).
const EMAIL_TEMPLATE = process.env.E2E_EMAIL_TEMPLATE || 'whmcs-e2e-{run}-{n}@example.com';

// ---------- results ----------

const cases = [];
let current = null;

function scrub(text) {
  let s = String(text);
  if (KEY) s = s.split(KEY).join('[key]');
  return s
    .replace(/cpk_[A-Za-z0-9_-]+/g, 'cpk_[…]')
    .replace(/(access_token|token|code|key)=[^\s&#"'<>)]+/gi, '$1=[…]')
    .replace(/#code=[^\s"'<>)]+/gi, '#code=[…]')
    .replace(/(https?:\/\/[^\s"'<>)]+?)[?#][^\s"'<>)]*/g, '$1?[…]');
}

function startCase(id, title) {
  current = { id, title, steps: [], status: 'PASS', fault: '' };
  cases.push(current);
  console.log(`\n== ${id} ${title}`);
}

function note(line) {
  const s = scrub(line);
  current.steps.push(s);
  console.log(`   ${s}`);
}

function check(ok, what, fault = '') {
  note(`${ok ? 'ok  ' : 'FAIL'} ${what}`);
  if (!ok && current.status !== 'FAIL') {
    current.status = 'FAIL';
    current.fault = fault;
  }
  return ok;
}

function setStatus(status, why) {
  current.status = status;
  note(`${status}: ${why}`);
}

function writeResults(meta) {
  const lines = [
    `# WHMCS end-to-end run ${RUN} (${LIVE ? 'live, staging' : 'dry run, no CookiePal calls'})`,
    '',
    `- Started: ${now.toISOString()}`,
    `- WHMCS: ${meta.version ?? '?'}; CookiePal server host: ${meta.host ?? '?'}`,
    `- Domains: whmcs-e2e-${RUN}-<n>.example.com`,
    '- No key, password, sign-in link or code is recorded here.',
    '',
    '| Case | Result | At fault |',
    '|---|---|---|',
    ...cases.map((c) => `| ${c.id} ${c.title} | ${c.status} | ${c.fault || ''} |`),
    '',
  ];
  for (const c of cases) {
    lines.push(`## ${c.id} ${c.title}: ${c.status}`, '');
    if (c.fault) lines.push(`At fault: ${c.fault}`, '');
    for (const s of c.steps) lines.push(`- ${s}`);
    lines.push('');
  }
  writeFileSync(RESULTS, scrub(lines.join('\n')));
}

// ---------- WHMCS (driver.php in the container) ----------

function compose(args, opts = {}) {
  return execFileSync('docker', ['compose', ...args], { cwd: DOCKER_DIR, encoding: 'utf8', ...opts });
}

function installDriver() {
  compose(['exec', '-T', 'whmcs', 'mkdir', '-p', '/tmp/cp-e2e']);
  compose(['cp', join(HERE, 'driver.php'), 'whmcs:/tmp/cp-e2e/driver.php'], { stdio: 'ignore' });
}

function driver(cmd) {
  const env = { ...process.env, E2E_LIVE: LIVE ? '1' : '0' };
  const out = compose(
    ['exec', '-T', '-u', 'www-data', '-e', 'E2E_LIVE', '-e', 'WHMCS_ADMIN_USER', '-e', 'COOKIEPAL_STG_API_KEY',
      'whmcs', 'php', '/tmp/cp-e2e/driver.php'],
    { input: JSON.stringify(cmd), env },
  );
  const last = out.trim().split('\n').pop();
  try {
    return JSON.parse(last);
  } catch {
    return { ok: false, error: `driver printed no JSON: ${out.slice(0, 300)}` };
  }
}

function must(r, what) {
  if (!r.ok) throw new Error(`${what}: ${r.error ?? r.message ?? 'failed'}`);
  return r;
}

// ---------- CookiePal (read-only) ----------

async function cookiepal(path) {
  if (!LIVE) throw new Error('CookiePal is called only with --live');
  const res = await fetch(`https://${STAGING_HOST}${path}`, {
    headers: { 'x-api-key': KEY, accept: 'application/json' },
    redirect: 'manual',
  });
  const text = await res.text();
  let body = null;
  try { body = JSON.parse(text); } catch { body = text; }
  return { status: res.status, body };
}

async function customerDomain(customerId, domainId) {
  const r = await cookiepal(`/external/customers/${encodeURIComponent(customerId)}`);
  const d = (r.body?.domains ?? []).find((x) => String(x.domainId).toLowerCase() === domainId.toLowerCase());
  return { status: r.status, customer: r.body, domain: d ?? null };
}

function domainFacts(d) {
  if (!d) return 'not on the customer';
  return `plan ${d.plan}, suspended ${d.suspended === true}, status ${d.status ?? 'active'}, `
    + `scheduledDeletion ${d.scheduledDeletion ?? 'none'}, verification ${d.verification ?? 'not_verified'}`;
}

/** Fetches the banner script with no cache until `want(status, text)` holds, for up to 5 minutes. */
async function pollHandler(handler, want, label) {
  const url = new URL(handler);
  if (url.protocol !== 'https:' || !url.hostname.endsWith('.cookiepal.io')) {
    return { ok: false, last: `refused to fetch ${url.hostname}` };
  }
  const deadline = Date.now() + 5 * 60 * 1000;
  let last = '';
  for (;;) {
    url.searchParams.set('e2e', String(Date.now()));
    const res = await fetch(url, { headers: { 'cache-control': 'no-cache', pragma: 'no-cache' } });
    const text = await res.text();
    last = `${res.status} ${text.includes('Banner disabled') ? '(Banner disabled)' : ''}`.trim();
    if (want(res.status, text)) return { ok: true, last, host: url.hostname };
    if (Date.now() > deadline) return { ok: false, last, host: url.hostname };
    console.log(`   … ${label}: ${last}, retrying in 15 s`);
    await new Promise((r) => setTimeout(r, 15000));
  }
}

// ---------- Mailpit ----------

async function mailpit(query) {
  const res = await fetch(query
    ? `${MAILPIT}/api/v1/search?query=${encodeURIComponent(query)}`
    : `${MAILPIT}/api/v1/messages?limit=1`);
  if (!res.ok) return { ok: false, status: res.status, messages: [] };
  const body = await res.json();
  return { ok: true, status: res.status, messages: body.messages ?? [] };
}

// ---------- Playwright (headless, from this folder's node_modules) ----------

let browser = null;
async function getBrowser() {
  if (!browser) {
    const { chromium } = await import('playwright');
    // Playwright's own Chromium (npx playwright install chromium), unless E2E_CHROMIUM names a binary.
    const options = { headless: true };
    if (process.env.E2E_CHROMIUM) options.executablePath = process.env.E2E_CHROMIUM;
    browser = await chromium.launch(options);
  }
  return browser;
}

/** A fresh browser context signed in to the WHMCS client area as the client, on the given page. */
async function clientArea(clientid, serviceid) {
  const sso = must(driver({ cmd: 'sso-token', clientid, serviceid }), 'CreateSsoToken');
  // WHMCS answers a relative URL while its System URL is unset.
  const url = new URL(sso.url, `${WHMCS}/`);
  if (url.origin !== WHMCS) throw new Error(`CreateSsoToken pointed at ${url.origin}, not ${WHMCS}`);
  const context = await (await getBrowser()).newContext();
  const page = await context.newPage();
  let res;
  try {
    res = await page.goto(url.href, { waitUntil: 'domcontentloaded' });
  } catch (e) {
    await context.close();
    throw new Error(`opening the client-area sign-in failed: ${e.message.split('\n')[0].replace(url.href, '[sign-in URL]')}`);
  }
  return { context, page, status: res?.status() ?? 0 };
}

async function pageProblems(page) {
  const text = await page.locator('body').innerText();
  const php = /(Fatal error|Warning:|Notice:|Deprecated:|Oops! Something went wrong)/.exec(text);
  return { text, php: php ? php[1] : null };
}

/** Asks WHMCS for the module's single sign-on redirect without following it; returns the link (kept in memory). */
async function ssoLink(context, serviceid) {
  const res = await context.request.get(
    `${WHMCS}/clientarea.php?action=productdetails&id=${serviceid}&dosinglesignon=1`,
    { maxRedirects: 0 },
  );
  const location = res.headers().location ?? '';
  return { status: res.status(), link: /^https:\/\//.test(location) ? location : null, other: location };
}

async function openSsoLink(link) {
  const context = await (await getBrowser()).newContext();
  const page = await context.newPage();
  await page.goto(link, { waitUntil: 'domcontentloaded' });
  const deadline = Date.now() + 20000;
  let text = '';
  while (Date.now() < deadline) {
    await page.waitForTimeout(1000);
    text = await page.locator('body').innerText().catch(() => '');
    if (text.includes(EXPIRED_TEXT) || !new URL(page.url()).pathname.includes('/sso')) break;
  }
  const result = { host: new URL(page.url()).hostname, path: new URL(page.url()).pathname, text };
  await context.close();
  return result;
}

// ---------- the run ----------

const created = { clients: [], services: [] };
const meta = {};

async function dryRun(info, products) {
  startCase('D1', 'WHMCS client through localAPI');
  const email = EMAIL_TEMPLATE.replace('{run}', RUN).replace('{n}', '1');
  const client = driver({ cmd: 'add-client', firstname: 'E2E', lastname: `Run ${RUN}`, companyname: `WHMCS E2E ${RUN}`, email, noemail: true });
  if (check(client.ok, `AddClient: ${client.ok ? `client #${client.clientid}` : client.error}`, 'driver.php add-client')) {
    created.clients.push(client.clientid);
  }

  startCase('D2', 'Order for a CookiePal product, left unprovisioned');
  let serviceid = null;
  if (info.paymentMethods.length === 0) {
    setStatus('WAITS', 'no active payment gateway, so AddOrder is not attempted (see README: gateway options)');
  } else if (client.ok) {
    const order = driver({ cmd: 'add-order', clientid: client.clientid, pid: products.growth, domain: `whmcs-e2e-${RUN}-1.example.com`, paymentmethod: info.paymentMethods[0] });
    if (check(order.ok, `AddOrder: ${order.ok ? `order #${order.orderid}, services ${order.serviceids}` : order.error}`, 'driver.php add-order')) {
      serviceid = order.serviceids[0];
      const accepted = driver({ cmd: 'accept-order', orderid: order.orderid, autosetup: false });
      check(accepted.ok, `AcceptOrder without autosetup: ${accepted.message ?? 'success'}`);
      const s = driver({ cmd: 'service', serviceid }).service;
      check(s.status === 'Active' || s.status === 'Pending', `service #${serviceid} status ${s.status}, module row ${s.module ? 'present' : 'none'}`);
      check(s.module === null, 'no CookiePal record (nothing was provisioned)');
    }
  }

  startCase('D3', 'Module commands are refused without --live');
  const refused = driver({ cmd: 'module', action: 'create', serviceid: serviceid ?? 0 });
  check(!refused.ok && /only with --live/.test(refused.error ?? ''), `ModuleCreate refused: ${refused.error}`, 'driver.php requireLive');
  const tc = driver({ cmd: 'test-connection', key: 'wrong' });
  check(!tc.ok && /only with --live/.test(tc.error ?? ''), `TestConnection refused: ${tc.error}`, 'driver.php requireLive');
  const ao = driver({ cmd: 'accept-order', orderid: 0, autosetup: true });
  check(!ao.ok && /only with --live/.test(ao.error ?? ''), `AcceptOrder with autosetup refused: ${ao.error}`, 'driver.php requireLive');

  startCase('D4', 'Headless client area (Playwright)');
  if (client.ok) {
    const { context, page, status } = await clientArea(client.clientid, serviceid);
    const { text, php } = await pageProblems(page);
    check(status === 200, `client area answered ${status} at ${new URL(page.url()).pathname}`);
    const logout = await page.locator('a[href$="logout.php"]').count();
    const whole = (await page.locator('body').textContent()) ?? '';
    check(logout > 0 && new RegExp(`Logged in as:\\s*[^<]{0,60}${RUN}`).test(whole),
      `signed in as the run's client through CreateSsoToken, no password (logout links ${logout}, "${(whole.match(/Logged in as:\s*[^\n]{0,30}/)?.[0] ?? 'no "Logged in as"').replace(/\s+/g, ' ')}")`);
    check(php === null, php ? `page shows "${php}"` : 'no PHP error on the page');
    if (serviceid) {
      check(text.includes('Your CookiePal banner is being set up'), 'product page shows the module\'s pending text', 'templates/clientarea.tpl');
    } else {
      note('no service, so the product page was not opened (services list only)');
    }
    await context.close();
  }

  startCase('D5', 'Mailpit API');
  const m = await mailpit('');
  check(m.ok, `Mailpit API answered ${m.status}`);
  const probe = await mailpit(`to:"${email}"`);
  check(probe.ok, `Mailpit search for the run's client email: ${probe.messages.length} message(s)`);
  if (info.mailType !== 'smtp' || info.smtpHost !== 'mail') {
    note(`WHMCS mail is "${info.mailType}" with SMTP host "${info.smtpHost}", so WHMCS emails can't reach Mailpit until mail is SMTP mail:1025 (qa/local-whmcs/README.md, step 7)`);
  }
}

async function liveRun(info, products) {
  must(driver({ cmd: 'set-server-key' }), 'set-server-key');
  const logStart = driver({ cmd: 'module-log', sinceId: 0 }).maxId ?? 0;
  const email = (n) => EMAIL_TEMPLATE.replace('{run}', RUN).replace('{n}', String(n));
  const domain = (n) => `whmcs-e2e-${RUN}-${n}.example.com`;
  const pay = info.paymentMethods[0];
  if (!pay) throw new Error('No active payment gateway: AddOrder cannot run (see README: gateway options).');

  async function order(clientid, plan, n) {
    const o = must(driver({ cmd: 'add-order', clientid, pid: products[plan], domain: domain(n), paymentmethod: pay }), 'AddOrder');
    const serviceid = o.serviceids[0];
    created.services.push(serviceid);
    const a = driver({ cmd: 'accept-order', orderid: o.orderid, autosetup: true, sendemail: true });
    const s = driver({ cmd: 'service', serviceid }).service;
    note(`order #${o.orderid} → service #${serviceid} (${domain(n)}, ${plan}): AcceptOrder ${a.ok ? 'success' : a.message}, status ${s.status}`);
    return { serviceid, accept: a, service: s };
  }

  // 1. Test connection
  startCase('1', 'Test connection');
  const good = driver({ cmd: 'test-connection', key: 'server' });
  check(good.success === true, `with the staging key: ${good.success ? 'success' : good.error}`, 'lib/ApiClient.php or the CookiePal API key check');
  const bad = driver({ cmd: 'test-connection', key: 'wrong' });
  check(bad.success === false && /refused the API key/.test(bad.error), `with a wrong key: ${bad.error}`, 'lib/Module.php testConnection');
  note('a revoked key failing within a minute: manual (needs a key revoked in the admin tool)');

  // 2. Create
  startCase('2', 'Create');
  const a = must(driver({ cmd: 'add-client', firstname: 'E2E', lastname: `A ${RUN}`, companyname: `WHMCS E2E A ${RUN}`, email: email(1), noemail: false }), 'AddClient A');
  created.clients.push(a.clientid);
  const s1 = await order(a.clientid, 'growth', 1);
  const rec1 = s1.service.module;
  if (check(s1.service.status === 'Active' && rec1, 'service Active with a CookiePal record', 'lib/Module.php createAccount')) {
    const cp = await customerDomain(rec1.customer_id, domain(1));
    check(cp.status === 200 && cp.domain?.plan === 'growth', `CookiePal: ${cp.status}, ${domainFacts(cp.domain)}`, 'CookiePal API POST /external/customer');
    meta.customerA = rec1.customer_id;
    meta.handler1 = cp.domain?.handler ?? '';
    const mails = await mailpit(`to:"${email(1)}"`);
    note(`Mailpit: ${mails.messages.length} WHMCS email(s) to client A${info.mailType === 'smtp' ? '' : ' (WHMCS mail is not SMTP mail:1025)'}`);
    note('CookiePal invite email and the agency dashboard listing: check the inbox and dashboard by hand');
    const { context, page } = await clientArea(a.clientid, s1.serviceid);
    const { text, php } = await pageProblems(page);
    check(php === null, php ? `client area shows "${php}"` : 'client area: no PHP error');
    const snippet = await page.locator('#cookiepal-snippet').inputValue().catch(() => '');
    check(meta.handler1 !== '' && snippet.includes(meta.handler1), 'client area snippet uses the handler CookiePal returns', 'templates/clientarea.tpl or lib/Snippet.php');
    check(text.includes('Growth'), 'client area shows the plan Growth');
    meta.ctxA = context;
  }

  // 3. Second service, same client
  startCase('3', 'Create, second service, same client');
  const s2 = await order(a.clientid, 'starter', 2);
  check(s2.service.module?.customer_id === meta.customerA, `same CookiePal customer: ${s2.service.module?.customer_id === meta.customerA}`, 'lib/Module.php createAccount (findLiveForClient)');
  if (meta.customerA) {
    const cp = await customerDomain(meta.customerA, domain(2));
    check(cp.domain?.plan === 'starter', `CookiePal: ${domainFacts(cp.domain)}`, 'CookiePal API POST /external/domain');
  }

  // 4. Domain already on CookiePal
  startCase('4', 'Create, domain already on CookiePal');
  const before = await cookiepal('/external/customers');
  const b = must(driver({ cmd: 'add-client', firstname: 'E2E', lastname: `B ${RUN}`, companyname: `WHMCS E2E B ${RUN}`, email: email(2), noemail: true }), 'AddClient B');
  created.clients.push(b.clientid);
  const s3 = await order(b.clientid, 'starter', 1);
  check(s3.service.status !== 'Active' && !s3.service.module, `Create refused, no record: status ${s3.service.status}`, 'lib/Module.php createAccount');
  const retry = driver({ cmd: 'module', action: 'create', serviceid: s3.serviceid });
  check(!retry.ok && retry.message, `ModuleCreate message: ${retry.message}`, 'lib/Module.php error text');
  const after = await cookiepal('/external/customers');
  check((before.body?.accounts ?? []).length === (after.body?.accounts ?? []).length, `CookiePal customers before ${(before.body?.accounts ?? []).length}, after ${(after.body?.accounts ?? []).length}`, 'CookiePal API POST /external/customer (half-made customer)');

  // 5. Admin retry
  startCase('5', 'Create, retried by the admin');
  const r5 = driver({ cmd: 'module', action: 'create', serviceid: s1.serviceid });
  check(r5.ok, `ModuleCreate again: ${r5.ok ? 'success' : r5.message}`, 'lib/Module.php createAccount');
  check(r5.service?.module?.domain_id === rec1?.domain_id, 'record unchanged');
  if (meta.customerA) {
    const cp = await cookiepal(`/external/customers/${encodeURIComponent(meta.customerA)}`);
    check((cp.body?.domains ?? []).length === 2, `customer A has ${(cp.body?.domains ?? []).length} domains (expected 2)`, 'CookiePal API POST /external/domain idempotency');
  }

  // 6. Suspend
  startCase('6', 'Suspend');
  const r6 = driver({ cmd: 'module', action: 'suspend', serviceid: s1.serviceid });
  check(r6.ok && r6.service.status === 'Suspended', `ModuleSuspend: ${r6.ok ? 'success' : r6.message}, status ${r6.service?.status}`, 'lib/Module.php suspendAccount');
  if (meta.customerA) {
    const cp = await customerDomain(meta.customerA, domain(1));
    check(cp.domain?.suspended === true, `CookiePal: ${domainFacts(cp.domain)}`, 'CookiePal API PUT …/suspension');
  }
  if (meta.handler1) {
    const p = await pollHandler(meta.handler1, (st, t) => st === 403 && t.includes('Banner disabled'), 'suspended script');
    check(p.ok, `script on ${p.host}: ${p.last}`, 'CookiePal banner script edge');
  }
  if (meta.ctxA) {
    const page = await meta.ctxA.newPage();
    await page.goto(`${WHMCS}/clientarea.php?action=productdetails&id=${s1.serviceid}`);
    check((await page.locator('body').innerText()).includes('This service is suspended'), 'client area shows the suspended notice', 'templates/clientarea.tpl');
    await page.close();
  }
  note('agency earnings no longer counting it: check the agency dashboard by hand');

  // 7. Unsuspend
  startCase('7', 'Unsuspend');
  const r7 = driver({ cmd: 'module', action: 'unsuspend', serviceid: s1.serviceid });
  check(r7.ok && r7.service.status === 'Active', `ModuleUnsuspend: ${r7.ok ? 'success' : r7.message}`, 'lib/Module.php unsuspendAccount');
  if (meta.handler1) {
    const p = await pollHandler(meta.handler1, (st) => st === 200, 'unsuspended script');
    check(p.ok, `script: ${p.last}`, 'CookiePal banner script edge');
  }

  // 8. Upgrade and downgrade
  startCase('8', 'Upgrade and downgrade');
  for (const plan of ['business', 'starter']) {
    must(driver({ cmd: 'change-product', serviceid: s1.serviceid, pid: products[plan] }), 'UpdateClientProduct');
    const r = driver({ cmd: 'module', action: 'changepackage', serviceid: s1.serviceid });
    const cp = meta.customerA ? await customerDomain(meta.customerA, domain(1)) : {};
    check(r.ok && cp.domain?.plan === plan, `to ${plan}: ${r.ok ? 'success' : r.message}; CookiePal ${domainFacts(cp.domain)}`, 'lib/Module.php changePackage or CookiePal API PUT …/plan');
  }
  note('down to Free over the limit: manual (needs a website over the free page-view limit)');

  // 10. Single sign-on
  startCase('10', 'Single sign-on, customer who never accepted the invite');
  if (meta.ctxA) {
    const first = await ssoLink(meta.ctxA, s1.serviceid);
    if (check(first.link !== null, `WHMCS answered ${first.status} with ${first.link ? 'a sign-in link' : `no link (${first.other || 'none'})`}`, 'lib/Module.php serviceSingleSignOn or CookiePal API POST …/sso')) {
      const open1 = await openSsoLink(first.link);
      check(!open1.text.includes(EXPIRED_TEXT) && open1.text.includes(domain(1)), `first use landed on ${open1.host}${open1.path}, domain shown: ${open1.text.includes(domain(1))}`, 'CookiePal dashboard /sso or the API SSO redeem');
      const open2 = await openSsoLink(first.link);
      check(open2.text.includes(EXPIRED_TEXT), `second use shows the expired page: ${open2.text.includes(EXPIRED_TEXT)}`, 'CookiePal API SSO redeem (single use)');
    }
    const late = await ssoLink(meta.ctxA, s1.serviceid);
    if (late.link) {
      note('waiting 61 s before opening a fresh link');
      await new Promise((r) => setTimeout(r, 61000));
      const open3 = await openSsoLink(late.link);
      check(open3.text.includes(EXPIRED_TEXT), `link older than 60 s shows the expired page: ${open3.text.includes(EXPIRED_TEXT)}`, 'CookiePal API SSO link expiry');
    }
  }
  note('expired invite (older than 7 days): manual');

  // 12. Admin buttons
  startCase('12', 'Admin buttons');
  const scan = driver({ cmd: 'module', action: 'custom', func: 'StartScan', serviceid: s1.serviceid });
  check(!scan.ok && scan.message, `Start scan on an unverified domain: ${scan.ok ? 'success (unexpected)' : scan.message}`, 'lib/Module.php startScan');
  const refresh = driver({ cmd: 'module', action: 'custom', func: 'RefreshStatus', serviceid: s1.serviceid });
  check(refresh.ok, `Refresh status: ${refresh.ok ? 'success' : refresh.message}`, 'lib/Module.php refreshStatus');
  note('Start scan on a verified domain: manual (needs the banner installed on a real site)');

  // 11. Terminate (also the cleanup of these services)
  startCase('11', 'Terminate');
  const t2 = driver({ cmd: 'module', action: 'terminate', serviceid: s2.serviceid });
  check(t2.ok && t2.service.status === 'Terminated', `service #${s2.serviceid}: ${t2.ok ? 'success' : t2.message}`, 'lib/Module.php terminateAccount');
  if (meta.customerA) {
    const d2 = await customerDomain(meta.customerA, domain(2));
    const d1 = await customerDomain(meta.customerA, domain(1));
    check(!d2.domain || d2.domain.scheduledDeletion, `domain 2: ${domainFacts(d2.domain)}`, 'CookiePal API DELETE /external/domain');
    check(d1.domain && !d1.domain.scheduledDeletion, `domain 1 untouched: ${domainFacts(d1.domain)}`, 'CookiePal API DELETE /external/domain');
  }
  const t1 = driver({ cmd: 'module', action: 'terminate', serviceid: s1.serviceid });
  check(t1.ok && t1.service.status === 'Terminated', `last service #${s1.serviceid}: ${t1.ok ? 'success' : t1.message}`, 'lib/Module.php terminateAccount');
  if (meta.customerA) {
    const cp = await cookiepal(`/external/customers/${encodeURIComponent(meta.customerA)}`);
    const all = (cp.body?.domains ?? []).every((d) => d.scheduledDeletion);
    check(cp.status !== 500 && (cp.status === 404 || all), `customer A: ${cp.status}, every domain scheduled for deletion: ${all}`, 'CookiePal API DELETE /external/customer');
  }
  note('customer with a website the host does not manage (CUSTOMER_HAS_OTHER_WEBSITES): manual until the module change is in');

  // 14. Module log
  startCase('14', 'Module log');
  const log = driver({ cmd: 'module-log', sinceId: logStart });
  if (!info.moduleLog) {
    setStatus('WAITS', 'the Module Log is off in WHMCS (Utilities > Logs > Module Log)');
  } else {
    check(log.count > 0, `${log.count} CookiePal entries: ${JSON.stringify(log.actions)}`);
    check(log.keyChecked && log.rowsWithKey === 0, `entries containing the API key: ${log.rowsWithKey}`, 'lib/Logger.php');
  }

  startCase('M', 'Manual cases (not automated)');
  setStatus('MANUAL', '1 revoked key; 9 plan changed in the agency dashboard; 13 key rotation; CookiePal-side checks (agency notifications, audit logs, status refresh past the hour)');
}

async function cleanup() {
  startCase('C', 'Cleanup');
  for (const clientid of created.clients) {
    const list = driver({ cmd: 'client-services', clientid });
    let provisioned = false;
    for (const s of list.services ?? []) {
      if (s.module && !s.module.terminated_at && ['Active', 'Suspended'].includes(s.status)) {
        provisioned = true;
        if (!LIVE) {
          check(false, `service #${s.id} has a CookiePal record but this is a dry run; terminate it with --live`);
          continue;
        }
        const t = driver({ cmd: 'module', action: 'terminate', serviceid: s.id });
        check(t.ok, `terminated service #${s.id} (${s.domain}): ${t.ok ? 'success' : t.message}`);
      } else if (s.module) {
        provisioned = true;
      }
    }
    if (!provisioned) {
      const c = driver({ cmd: 'cleanup-unprovisioned', clientid });
      check(c.ok, `client #${clientid} and ${c.ordersDeleted ?? 0} order(s) removed from WHMCS: ${c.ok ? 'done' : c.error ?? c.message}`);
    } else {
      note(`client #${clientid} kept in WHMCS (its services reached CookiePal)`);
    }
  }
  if (created.clients.length === 0) note('nothing to clean up');
}

async function main() {
  console.log(`WHMCS e2e run ${RUN} (${LIVE ? 'LIVE against staging' : 'dry run'})`);
  if (LIVE && !KEY) throw new Error('--live needs COOKIEPAL_STG_API_KEY (environment or .env)');
  if (LIVE && !process.env.E2E_EMAIL_TEMPLATE) throw new Error('--live needs E2E_EMAIL_TEMPLATE, a mailbox you own');
  installDriver();

  startCase('P', 'Preflight');
  const info = must(driver({ cmd: 'info' }), 'info');
  meta.version = info.version;
  meta.host = info.server.hostname;
  check(info.version?.startsWith('9.'), `WHMCS ${info.version}`);
  check(info.server.isStaging, `CookiePal server "${info.server.name}" points at ${info.server.hostname}`, 'WHMCS server record');
  check(info.live === LIVE, `driver sees live=${info.live}`);
  note(`payment methods: ${info.paymentMethods.join(', ') || 'none'}; mail: ${info.mailType}${info.smtpHost ? ` via ${info.smtpHost}:${info.smtpPort}` : ''}; module log: ${info.moduleLog ? 'on' : 'off'}`);
  const products = must(driver({ cmd: 'ensure-products' }), 'ensure-products');
  note(`products: ${Object.entries(products.products).map(([p, id]) => `${p} #${id}`).join(', ')}${products.created.length ? ` (created ${products.created.join(', ')})` : ''}`);
  if (current.status === 'FAIL') throw new Error('preflight failed');

  if (LIVE) await liveRun(info, products.products);
  else await dryRun(info, products.products);
}

let exitCode = 0;
try {
  await main();
} catch (e) {
  exitCode = 1;
  if (!current) startCase('P', 'Preflight');
  check(false, `stopped: ${e.message}`);
} finally {
  try { await meta.ctxA?.close(); } catch { /* closed */ }
  try { await cleanup(); } catch (e) { exitCode = 1; check(false, `cleanup stopped: ${e.message}`); }
  try { await browser?.close(); } catch { /* closed */ }
  writeResults(meta);
  const failed = cases.filter((c) => c.status === 'FAIL').length;
  console.log(`\n${failed ? `${failed} case(s) failed` : 'no failures'}; results: ${RESULTS}`);
  process.exit(failed ? 1 : exitCode);
}
