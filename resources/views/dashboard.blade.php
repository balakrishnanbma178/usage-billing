<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Merchant Dashboard</title>
<style>
:root{--ink:#17212f;--mute:#5a6676;--line:#d8dee7;--bg:#f5f7fa;--card:#fff;--blue:#2a78d6;--red:#b3261e;color-scheme:light}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.5 system-ui,sans-serif}
header{background:#1d2939;color:#fff;padding:14px 20px;display:flex;flex-wrap:wrap;gap:12px;align-items:center;justify-content:space-between}
h1{font-size:18px;margin:0}h2{font-size:15px;margin:0 0 10px}
main{max-width:1140px;margin:0 auto;padding:20px;display:grid;gap:16px;grid-template-columns:2fr 1fr}
.stats{grid-column:1/-1;display:grid;gap:16px;grid-template-columns:repeat(3,1fr)}
.wide{grid-column:1/-1}
.card{background:var(--card);border:1px solid var(--line);border-radius:8px;padding:16px;min-width:0}
.stat b{display:block;font-size:22px;margin:2px 0}
.mute{color:var(--mute);font-size:13px}
.risk{border-color:#e3a19c}.risk h2{color:var(--red)}
form{display:flex;flex-wrap:wrap;gap:8px;align-items:end}
label{font-size:13px;display:grid;gap:2px}
input,select,button{font:inherit;padding:7px 9px;border:1px solid #aeb8c6;border-radius:6px;background:#fff;color:var(--ink);max-width:100%}
button{background:var(--blue);border-color:var(--blue);color:#fff;cursor:pointer}
button.plain{background:#fff;color:var(--ink);border-color:#aeb8c6}
:focus-visible{outline:3px solid #8fbcf0;outline-offset:1px}
.scroll{overflow-x:auto}
table{border-collapse:collapse;width:100%}th,td{text-align:left;padding:7px 10px;border-bottom:1px solid var(--line);white-space:nowrap}
th{font-size:13px;color:var(--mute);font-weight:600}.num{text-align:right;font-variant-numeric:tabular-nums}
ul{margin:0;padding-left:18px}
#error{grid-column:1/-1;color:var(--red);margin:0}#error:empty{display:none}
#chart{position:relative}#chart svg{display:block;width:100%;height:190px}
#tip{position:absolute;top:0;pointer-events:none;background:#1d2939;color:#fff;border-radius:5px;padding:3px 8px;font-size:13px;white-space:nowrap;transform:translateX(-50%)}
pre{margin:10px 0 0;padding:10px;background:var(--bg);border-radius:6px;overflow:auto;font-size:13px}pre:empty{display:none}
[hidden]{display:none!important}
@media(max-width:800px){main,.stats{grid-template-columns:minmax(0,1fr)}}
</style>
</head>
<body>
<header>
  <h1 id="title">Merchant Dashboard</h1>
  <form id="login">
    <label>Merchant ID <input name="merchant" inputmode="numeric" size="5" required></label>
    <label>API key <input name="key" type="password" autocomplete="off" required></label>
    <button>Load</button>
  </form>
</header>
<main>
  <p id="error" role="alert"></p>
  <div class="stats" data-loaded hidden>
    <div class="card stat"><span class="mute">Current cycle usage</span><b id="usage"></b><span class="mute" id="subs"></span></div>
    <div class="card stat"><span class="mute">Projected overage revenue</span><b id="projected"></b><span class="mute" id="accrued"></span></div>
    <div class="card stat"><span class="mute">Most used plan</span><b id="plan"></b><span class="mute" id="plans"></span></div>
  </div>
  <section class="card" data-loaded hidden>
    <h2>Top 5 customers by usage (this month)</h2>
    <div class="scroll"><table><thead><tr><th>Customer</th><th class="num">Units</th><th class="num">% of cycle allowance</th></tr></thead><tbody id="top"></tbody></table></div>
  </section>
  <section class="card risk" data-loaded hidden>
    <h2>⚠ Churn risk (usage down more than 50%)</h2>
    <ul id="churn"></ul><p class="mute" id="windows"></p>
  </section>
  <section class="card" data-loaded hidden>
    <h2>Daily usage (last 30 days, units)</h2>
    <div id="chart"></div>
    <details><summary class="mute">Show as table</summary><div class="scroll"><table><tbody id="days"></tbody></table></div></details>
  </section>
  <section class="card" data-loaded hidden>
    <h2>System status</h2><ul id="system"></ul>
  </section>
  <section class="card wide" data-loaded hidden>
    <h2>Customer</h2>
    <form id="customer">
      <label>Customer <select name="customer"></select></label>
      <label>Units <input name="units" type="number" min="1" value="100" style="width:110px"></label>
      <button type="button" id="send">Record usage</button>
      <button type="button" id="retry" class="plain">Retry same request</button>
      <label>Plan <select name="plan"></select></label>
      <button type="button" id="change" class="plain">Change plan today</button>
    </form>
    <pre id="response" aria-live="polite"></pre>
    <h2 style="margin-top:18px">Invoices</h2>
    <div class="scroll"><table><thead><tr><th>Period</th><th>Plan</th><th class="num">Days</th><th class="num">Base</th><th class="num">Used / allowed</th><th class="num">Overage units</th><th class="num">Overage</th><th class="num">Invoice total</th></tr></thead><tbody id="invoices"></tbody></table></div>
  </section>
</main>
<script>
const $ = id => document.getElementById(id);
const n = v => Number(v).toLocaleString('en-IN');
let auth = {}, currency = 'INR', lastEvent = null;
const money = v => new Intl.NumberFormat('en-IN', {style: 'currency', currency}).format(v);
const day = d => new Date(d + 'T00:00:00').toLocaleDateString('en-IN', {day: 'numeric', month: 'short'});

// Names come from merchants, so everything is written as text, never as HTML.
const el = (tag, text, cls) => { const e = document.createElement(tag); if (text != null) e.textContent = text; if (cls) e.className = cls; return e; };
const row = cells => { const tr = el('tr'); tr.append(...cells.map(([t, num]) => el('td', t, num ? 'num' : ''))); return tr; };
const fill = (id, nodes) => $(id).replaceChildren(...nodes);

async function api(method, path, body, headers = {}) {
  const res = await fetch(path, {method, body: body && JSON.stringify(body),
    headers: {Authorization: 'Bearer ' + auth.key, 'Content-Type': 'application/json', ...headers}});
  return {ok: res.ok, status: res.status, replayed: res.headers.get('Idempotent-Replayed'), data: await res.json()};
}

async function load() {
  const [dash, plans, customers] = await Promise.all([
    api('GET', `/merchants/${encodeURIComponent(auth.merchant)}/dashboard`), api('GET', '/plans'), api('GET', '/customers')]);
  const bad = [dash, plans, customers].find(r => !r.ok);
  $('error').textContent = bad ? (bad.data.message || 'Could not load the dashboard.') : '';
  if (bad) return document.querySelectorAll('[data-loaded]').forEach(e => e.hidden = true);
  document.querySelectorAll('[data-loaded]').forEach(e => e.hidden = false);

  const d = dash.data, c = d.current_cycle, s = d.system;
  currency = d.merchant.currency;
  $('title').textContent = 'Merchant Dashboard — ' + d.merchant.name;
  $('usage').textContent = `${n(c.units)} / ${n(c.allowance)} units`;
  $('subs').textContent = `${n(c.active_subscriptions)} active subscriptions`;
  $('projected').textContent = money(d.projected_overage_revenue.projected);
  $('accrued').textContent = money(d.projected_overage_revenue.accrued) + ' accrued so far';
  const first = d.active_plans[0];
  $('plan').textContent = first ? `${first.name} — ${first.billing_cycle}` : 'None';
  $('plans').textContent = d.active_plans.map(p => `${p.name}: ${p.subscribers}`).join(', ');
  fill('top', d.top_customers.map(t => row([[t.name], [n(t.units), 1], [t.percent_of_allowance == null ? '–' : t.percent_of_allowance + '%', 1]])));
  fill('churn', d.churn_risk.customers.length ? d.churn_risk.customers.map(t => el('li', `${t.name}: ${t.drop_percent}% drop (${n(t.previous_units)} to ${n(t.current_units)})`)) : [el('li', 'No customers at risk')]);
  const w = d.churn_risk.compared;
  $('windows').textContent = `${day(w.current.from)}–${day(w.current.to)} compared with ${day(w.previous.from)}–${day(w.previous.to)}`;
  fill('days', d.daily_usage.map(x => row([[day(x.date)], [n(x.units), 1]])));
  fill('system', [
    `Plan cache: ${s.plan_cache.store}, TTL ${s.plan_cache.ttl_seconds / 60} min`,
    `Dashboard cache: ${s.dashboard_cache_seconds} seconds`,
    `Aggregation: ${s.aggregation.queue} queue, ${n(s.aggregation.customers_per_job)} customers per job`,
    `Totals last updated: ${d.usage_aggregated_at ? new Date(d.usage_aggregated_at).toLocaleString('en-IN') : 'never'}`,
    `Usage endpoint: ${s.usage_rate_limit_per_minute} requests/min per API key`].map(t => el('li', t)));
  chart(d.daily_usage);

  const f = $('customer').elements, keep = f.customer.value;
  f.customer.replaceChildren(...customers.data.data.map(x => new Option(x.name, x.id)));
  if (keep) f.customer.value = keep;
  f.plan.replaceChildren(...plans.data.data.map(p => new Option(`${p.name} (${p.billing_cycle})`, p.id)));
  if (f.customer.value) await invoices();
}

async function invoices() {
  const r = await api('GET', `/customers/${$('customer').elements.customer.value}/invoices`);
  if (!r.ok) return;
  const rows = r.data.data.flatMap(inv => inv.lines.map((l, i) => row([
    [`${day(l.period.from)} – ${day(l.period.to)}`], [l.plan], [l.prorated_days, 1], [money(l.base), 1],
    [`${n(l.units_used)} / ${n(l.units_allowed)}`, 1], [n(l.overage_units), 1], [money(l.overage), 1],
    [i === inv.lines.length - 1 ? money(inv.total) : '', 1]])));
  fill('invoices', rows.length ? rows : [row([['No invoices yet']])]);
}

function chart(data) {
  const W = 720, H = 190, L = 56, B = 24, T = 26, max = Math.max(1, ...data.map(d => d.units));
  const step = 10 ** Math.floor(Math.log10(max)), top = Math.ceil(max / step) * step;
  const x = i => L + 8 + i * (W - L - 20) / (data.length - 1), y = v => H - B - v / top * (H - B - T);
  const ns = 'http://www.w3.org/2000/svg';
  const s = (tag, attrs, text) => { const e = document.createElementNS(ns, tag); for (const k in attrs) e.setAttribute(k, attrs[k]); if (text) e.textContent = text; return e; };
  const svg = s('svg', {viewBox: `0 0 ${W} ${H}`, role: 'img', 'aria-label': 'Line chart of units per day'});
  [0, top / 2, top].forEach(v => svg.append(
    s('line', {x1: L, x2: W, y1: y(v), y2: y(v), stroke: '#d8dee7'}),
    s('text', {x: L - 6, y: y(v) + 4, 'text-anchor': 'end', 'font-size': 12, fill: '#5a6676'}, n(v))));
  [0, 10, 20, 29].forEach(i => svg.append(s('text', {x: x(i), y: H - 6, 'text-anchor': i === 29 ? 'end' : 'middle', 'font-size': 12, fill: '#5a6676'}, day(data[i].date))));
  svg.append(s('polyline', {points: data.map((d, i) => `${x(i)},${y(d.units)}`).join(' '), fill: 'none', stroke: '#2a78d6', 'stroke-width': 2, 'stroke-linejoin': 'round'}));
  const cross = s('line', {y1: T, y2: H - B, stroke: '#5a6676', visibility: 'hidden'}), dot = s('circle', {r: 4.5, fill: '#2a78d6', stroke: '#fff', 'stroke-width': 2, visibility: 'hidden'});
  svg.append(cross, dot);
  const tip = el('div'); tip.id = 'tip'; tip.hidden = true;
  $('chart').replaceChildren(svg, tip);
  svg.onpointermove = e => {
    const p = new DOMPoint(e.clientX, e.clientY).matrixTransform(svg.getScreenCTM().inverse());
    const i = Math.max(0, Math.min(29, Math.round((p.x - L - 8) / (W - L - 20) * 29)));
    for (const [k, v] of [['x1', x(i)], ['x2', x(i)]]) cross.setAttribute(k, v);
    dot.setAttribute('cx', x(i)); dot.setAttribute('cy', y(data[i].units));
    cross.setAttribute('visibility', 'visible'); dot.setAttribute('visibility', 'visible');
    tip.hidden = false; tip.textContent = `${day(data[i].date)}: ${n(data[i].units)}`;
    const box = $('chart').getBoundingClientRect(), at = new DOMPoint(x(i), 0).matrixTransform(svg.getScreenCTM()).x - box.left;
    tip.style.left = Math.max(60, Math.min(box.width - 60, at)) + 'px';
  };
  svg.onpointerleave = () => { tip.hidden = true; [cross, dot].forEach(e => e.setAttribute('visibility', 'hidden')); };
}

const show = r => $('response').textContent = `HTTP ${r.status}${r.replayed === 'true' ? ' (replayed, not counted again)' : ''}\n${JSON.stringify(r.data, null, 2)}`;
const sendEvent = async () => show(await api('POST', '/usage', lastEvent.body, {'Idempotency-Key': lastEvent.key}));

$('login').onsubmit = e => { e.preventDefault(); auth = Object.fromEntries(new FormData(e.target)); load(); };
$('customer').elements.customer.onchange = invoices;
$('send').onclick = () => {
  const f = $('customer').elements;
  lastEvent = {key: 'ui-' + Date.now() + '-' + Math.random().toString(36).slice(2, 10),
    body: {customer_id: +f.customer.value, units: +f.units.value, occurred_at: new Date().toISOString().replace(/\.\d+Z$/, 'Z')}};
  sendEvent();
};
$('retry').onclick = () => lastEvent ? sendEvent() : $('response').textContent = 'Record an event first.';
$('change').onclick = async () => {
  const f = $('customer').elements;
  const r = await api('PUT', `/customers/${f.customer.value}/subscription`, {plan_id: +f.plan.value});
  show(r);
  if (r.ok) load();
};
</script>
</body>
</html>
