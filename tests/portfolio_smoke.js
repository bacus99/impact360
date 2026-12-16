// Smoke test for public/js/portfolio.js against a minimal fake DOM (no browser needed).
//   node tests/portfolio_smoke.js public/js/portfolio.js
// (VS Code ships a Node: ELECTRON_RUN_AS_NODE=1 "C:\Program Files\Microsoft VS Code\Code.exe" tests/portfolio_smoke.js public/js/portfolio.js)
const fs = require('fs'), vm = require('vm');
class N {
  constructor(tag) { this.tag = tag; this.children = []; this.className = ''; this._text = ''; this.attrs = {}; this.listeners = {}; this.title = ''; }
  appendChild(c) { this.children.push(c); return c; }
  get textContent() { return this._text + this.children.map(c => c.textContent).join(''); }
  set textContent(v) { this.children = []; this._text = String(v); }
  setAttribute(k, v) { this.attrs[k] = v; }
  getAttribute(k) { return this.attrs[k]; }
  addEventListener(e, f) { (this.listeners[e] = this.listeners[e] || []).push(f); }
  fire(e) { (this.listeners[e] || []).forEach(f => f()); }
  all(pred, out = []) { if (pred(this)) out.push(this); this.children.forEach(c => c.all(pred, out)); return out; }
}
const T = { crit:'Critical', warn:'Warning', ok:'Healthy', unknown:'No data', groupBy:'Group by', groupOrder:'Group order', segmentBy:'Segment', asc:'Asc', desc:'Desc',
  env:'Env', type:'Type', entity:'Entity', none:'None', severity:'Severity', notSet:'Not set', search:'Search', noMatch:'No match', less:'less',
  degradedTip:'', degraded:'%1$d of %2$d', depOne:'1 dep', depMany:'%d deps',
  quality:'Data quality', qAll:'All', green:'Good', orange:'Fair', red:'Poor', qnone:'Not scored', qTipHint:'hint' };
const mk = (id, name, extra) => Object.assign({ id, name, level: 'ok', total: 3, degraded: 0, deps_degraded: 0, env: 'PRD', type: 'Web', entity: 'E' }, extra);
function run(quality, apps) {
  const root = new N('div'), box = new N('div');
  root.setAttribute('data-config', JSON.stringify({ apps, quality, url: '/a/__ID__', i18n: T }));
  const doc = { getElementById: id => id === 'uxc-pf-root' ? root : id === 'uxc-pf-breakdown' ? box : null, createElement: t => new N(t) };
  vm.runInNewContext(fs.readFileSync(process.argv[2], 'utf8'), { document: doc, console, JSON, Array, String, Object, Math });
  return { root, box };
}
let fails = 0; const ok = (n, c) => { if (!c) { fails++; console.log('FAIL ' + n); } };
const apps = [
  mk(1, 'Longview', { q: 23, ql: 'red', qn: 9, qt: '- RTO is set: Empty' }),
  mk(2, 'Mailer', { q: 95, ql: 'green', qn: 0, qt: '' }),
  mk(3, 'Legacy', { q: null, ql: null, qn: 0, qt: '' }),
  mk(4, 'Billing', { q: 75, ql: 'orange', qn: 3, qt: '' }),
];
// 1. quality on
let { root, box } = run(true, apps);
const tiles = root.all(n => /uxc-pf-tile\b/.test(n.className) && n.tag === 'a');
const badges = root.all(n => /uxc-pf-qb/.test(n.className));
ok('4 tiles', tiles.length === 4);
ok('3 badges (unscored has none)', badges.length === 3);
ok('badge shows the score', badges.some(b => b.textContent === '23' && /uxc-pf-q-red/.test(b.className)));
const lv = tiles.find(t => t.textContent.indexOf('Longview') >= 0);
ok('tooltip has health AND quality', /Healthy/.test(lv.title) && /Data quality: 23% \(Poor\)/.test(lv.title) && /RTO is set: Empty/.test(lv.title));
ok('unscored tooltip says Not scored', tiles.find(t => t.title.indexOf('Legacy') === 0).title.indexOf('Not scored') > 0);
ok('breakdown has quality chips: red 1, orange 1, green 1, none 1', box.textContent.indexOf('Poor 1 (25%)') >= 0 && box.textContent.indexOf('Not scored 1 (25%)') >= 0);
// 2. quality filter
const sel = root.all(n => n.tag === 'select').find(s => s.children.some(o => o.textContent === 'Poor'));
ok('quality select exists', !!sel);
sel.value = 'red'; sel.fire('change');
const after = root.all(n => /uxc-pf-tile\b/.test(n.className) && n.tag === 'a');
ok('filter keeps only the Poor appliance', after.length === 1 && after[0].textContent.indexOf('Longview') >= 0);
sel.value = 'none'; sel.fire('change');
ok('filter "Not scored" keeps Legacy', root.all(n => /uxc-pf-tile\b/.test(n.className) && n.tag === 'a').length === 1);
// 3. quality off: the board is exactly as before
({ root, box } = run(false, apps));
ok('no badges when quality is off', root.all(n => /uxc-pf-qb/.test(n.className)).length === 0);
ok('no quality chips when off', box.textContent.indexOf('Data quality') < 0);
ok('no quality select when off', !root.all(n => n.tag === 'select').some(s => s.children.some(o => o.textContent === 'Poor')));
// 4. rows without q keys at all (old server data) must not throw
({ root } = run(true, [mk(9, 'NoKeys')]));
ok('row without q/ql renders', root.all(n => /uxc-pf-tile\b/.test(n.className) && n.tag === 'a').length === 1);
console.log(fails ? 'FAILED ' + fails : 'OK  JS smoke passed');
process.exit(fails ? 1 : 0);
