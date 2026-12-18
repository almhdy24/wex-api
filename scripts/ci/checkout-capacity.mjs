// Fixed, short, loopback-only workload for a disposable CI fixture.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { writeFileSync } from 'node:fs';
import { setTimeout as sleep } from 'node:timers/promises';

if (process.env.GITHUB_ACTIONS !== 'true' || process.env.WEX_CAPACITY !== 'fixture-only') {
  throw new Error('Only run inside the isolated capacity workflow');
}
const fixture = (action) => JSON.parse(execFileSync('php', ['scripts/ci/checkout-fixture.php', action]));
const initial = fixture('prepare');
assert.equal(initial.orders.length, 0);
const [last, repeat, display] = initial.products;
const items = (p) => [{ product_id: Number(p.id), quantity: 1 }];
const report = { revision: process.env.GITHUB_SHA, stages: [] };
const save = () => writeFileSync('capacity.json', JSON.stringify(report, null, 2) + '\n');

async function request(path, body, headers = {}) {
  const result = await fetch('http://127.0.0.1:8181/api/v1/' + path, {
    method: body ? 'POST' : 'GET', redirect: 'error', signal: AbortSignal.timeout(5000),
    headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...headers },
    body: body ? JSON.stringify(body) : undefined,
  });
  const json = await result.json().catch(() => null);
  return {
    status: result.status, data: json?.data, ok: json?.success === true,
    replayed: result.headers.get('Idempotent-Replayed') === 'true',
  };
}

const quote = (product) => request('cart/quote', { items: items(product), delivery_type: 'pickup' });
const catalog = () => request('products?per_page=12');
const detail = () => request('products/' + encodeURIComponent(display.slug));
const calls = {
  catalog, detail,
  search: () => request('products?q=HP&per_page=12'),
  shop: () => request('shop'),
  zones: () => request('shipping-zones'),
  quote: () => quote(display),
};
const mix = ['catalog', 'detail', 'search', 'detail', 'quote', 'catalog', 'shop', 'zones', 'detail', 'quote'];
const ms = (duration) => Math.round(duration * 100) / 100;
const percentile = (samples, pct) => {
  const sorted = samples.toSorted((a, b) => a - b);
  return sorted.length ? ms(sorted[Math.ceil(sorted.length * pct / 100) - 1]) : null;
};

async function check(name) {
  const { status, data, ok } = await calls[name]();
  if (status !== 200) return 'http-' + status;
  if (!ok || !data) return 'envelope';
  if (name === 'shop' && !Number.isInteger(data.type_counts?.laptop)) return 'counts';
  if (name === 'detail' && Number(data.id) !== Number(display.id)) return 'product';
  if (name === 'quote' && !(data.items?.[0]?.available && data.total_sdg > 0)) return 'quote';
  if (['catalog', 'zones'].includes(name) && !data.length) return 'empty';
  if (name === 'search' && !Array.isArray(data)) return 'search';
  return null;
}

async function stage(rate, seconds, batch = 1) {
  const start = performance.now();
  const active = new Set();
  const errors = {};
  const timings = [], lag = [];
  let peak = 0;
  const fail = (cause) => { errors[cause] = (errors[cause] || 0) + 1; };
  const count = rate * seconds;
  for (let i = 0; i < count; i++) {
    const due = start + (i - i % batch) * 1000 / rate;
    if (i % batch === 0) await sleep(Math.max(0, due - performance.now()));
    const name = mix[i % mix.length];
    const sent = performance.now();
    lag.push(sent - due);
    if (active.size >= 24 || sent - due > 1000) {
      fail('missed');
      continue;
    }
    const task = check(name).then((error) => {
      if (error) fail(name + '-' + error);
      else timings.push({ name, duration: performance.now() - sent });
    }).catch((err) => fail(name + '-' + err.name)).finally(() => active.delete(task));
    active.add(task);
    peak = Math.max(peak, active.size);
  }
  await Promise.all(active);
  const elapsed = Math.max(seconds, (performance.now() - start) / 1000);
  const durations = timings.map((t) => t.duration);
  const row = {
    rate, seconds, batch, scheduled: count, passed: timings.length, errors,
    throughput: ms(timings.length / elapsed), peak, launchLagP95ms: percentile(lag, 95),
    p50ms: percentile(durations, 50), p95ms: percentile(durations, 95), p99ms: percentile(durations, 99),
    routeP95ms: Object.fromEntries(Object.keys(calls).map((key) => [
      key, percentile(timings.filter((t) => t.name === key).map((t) => t.duration), 95),
    ])),
  };
  report.stages.push(row);
  save();
  console.log(JSON.stringify(row));
  assert.ok(row.passed / count > 0.995 && row.p95ms < 500, 'Capacity stage exceeded proposed test thresholds');
}

async function checkoutChecks() {
  const users = [];
  for (let i = 1; i <= 4; i++) {
    const login = await request('auth/testing-login', { email: 'shopper' + i + '@example.test' });
    assert.ok(login.ok && login.data?.access_token, 'Missing fixture user');
    users.push(login.data.access_token);
  }
  const create = (product, i, key) => request('orders', {
    order_type: 'pickup', contact_phone: '0912345678', items: items(product),
  }, { Authorization: 'Bearer ' + users[i], 'Idempotency-Key': 'ci-capacity-' + key });
  for (const [product, retry] of [[last, false], [repeat, true]]) {
    const quoted = await quote(product);
    assert.ok(quoted.data?.items?.[0]?.available && quoted.data.total_sdg > 0);
    const start = performance.now();
    const placed = await Promise.all(users.map((_, i) => create(product, retry ? 0 : i, retry ? 'repeat' : 'unit-' + i)));
    const elapsed = ms(performance.now() - start);
    const after = fixture('read');
    const saved = after.orders.filter((o) => o.idempotency_key.startsWith(retry ? 'ci-capacity-repeat' : 'ci-capacity-unit-'));
    const stock = Number(after.products.find((p) => p.id === product.id).stock_quantity);
    const accepted = placed.filter((r) => r.status === 201 && r.ok);
    const replays = accepted.filter((r) => r.replayed).length;
    const row = { elapsed, replays, statuses: placed.map((r) => r.status), persisted: saved.length, stock };
    report[retry ? 'identicalRetries' : 'lastUnit'] = row;
    save();
    console.log(JSON.stringify(row));
    assert.equal(saved.length, 1);
    assert.equal(Number(saved[0].total_sdg), quoted.data.total_sdg);
    assert.equal(stock, retry ? 4 : 0);
    assert.equal(accepted.length, retry ? 4 : 1);
    assert.equal(replays, retry ? 3 : 0);
    assert.equal(placed.filter((r) => r.status === 409).length, retry ? 0 : 3);
    assert.ok(accepted.every((r) => r.data?.order_number && r.data.total_sdg === quoted.data.total_sdg));
    assert.equal(new Set(accepted.map((r) => r.data.order_number)).size, 1);
  }
}

for (const name of Object.keys(calls)) {
  assert.equal(await check(name), null, 'Fixture read failed for ' + name);
}
await checkoutChecks();
// A small mixed burst on the same limited user, including authenticated staff reads.
const staff = await request('auth/testing-login', { email: 'staff@example.test' });
assert.ok(staff.data?.access_token, 'Missing staff fixture');
const mixed = await Promise.all([
  request('admin/orders', null, { Authorization: 'Bearer ' + staff.data.access_token }),
  request('products?featured=1&per_page=8', null, { 'X-Platform': 'android' }),
  request('products?deal=1&per_page=8', null, { 'X-Platform': 'android' }),
  request('products?per_page=24', null, { 'X-Platform': 'web' }),
  calls.shop(), calls.zones(), calls.quote(), calls.detail(), calls.search(), calls.catalog(),
]);
report.mixedStatuses = mixed.map((r) => r.status);
save();
assert.ok(mixed.every((r) => r.status === 200 && r.ok), 'Mixed burst failed');
assert.equal((await request('products?per_page=17')).status, 200);
for (const [rate, seconds] of [[3, 20], [15, 30]]) await stage(rate, seconds);
await sleep(12000); // Let only the idle catalog key pass its 60-second fresh window.
assert.equal(await check('catalog'), null);
report.saturation = fixture('saturate');
save();
console.log(JSON.stringify(report.saturation));
const { warm, grace, cold, quote: refusedQuote } = report.saturation;
assert.ok(warm.status === 200 && warm.items > 0 && !warm.stale);
assert.ok(grace.status === 200 && grace.items > 0 && grace.stale === '1' && grace.cache.includes('no-store'));
for (const failure of [cold, refusedQuote]) {
  assert.equal(failure.status, 503);
  assert.equal(failure.code, 'SERVICE_UNAVAILABLE');
  assert.ok(failure.cache.includes('no-store') && failure.retry === '2');
}
await sleep(2200);
assert.equal((await request('products?per_page=19')).status, 200);
assert.equal(await check('quote'), null);
await stage(50, 120);
await stage(50, 20, 10);
