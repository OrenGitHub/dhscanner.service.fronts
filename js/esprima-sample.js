// ES2017 sample : esprima parses it at startup to learn its key order per
// node type ( see main.js ). Never executed.
import d, { a as b } from 'm'; import * as ns from 'm';
export default 1; export const e = 1; export { e as f }; export * from 'm';
label: for (let i = 0, j; i < 1; i++) { if (i) continue label; else break; }
for (const k in o) {} for (const v of o) {} while (0) {} do {} while (0);
switch (x) { case 1: break; default: }
try { throw new Error('x') } catch (err) {} finally {}
function* g(p = 1, ...rest) { yield p; } async function h() { await h(); return; }
class C extends D { constructor() { super(); } static s() {} get v() { return this.v; } set v(w) {} }
const { p, q: [r, ...t] = [] } = {}; const [s1, , s2 = 1] = [];
const o2 = { a, b: 1, [c]: 2, m() {}, get z() { return 1; }, set z(v) {} };
const fn = async (a1, { b1 }) => a1 ? b1 : -a1 || !b1 && typeof a1; (a1, b1);
o.x = o['y'] += new C(...args); o.f(a, ...b); x++; --x; delete o.x; void 0;
const tpl = tag`a${b}c`; const tq = `x${y}`; const re = /a/g; const n = null; const bo = true;
debugger; if (a instanceof C && 'k' in o) {}
const fe = function named() { return arguments; }; const ce = class {};
