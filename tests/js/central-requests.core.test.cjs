// 002 US6 / T069: the printable decision escapes everything it receives, and the mixin exposes the queue API.
const assert = require('assert');
const path = require('path');

global.window = {};
global.document = { querySelector: () => null };
require(path.join(__dirname, '..', '..', 'public', 'js', 'central-requests.js'));

const mixin = window.centralRequestsMixin();
for (const name of ['centralLoad', 'centralOpen', 'centralDecide', 'centralPrint', 'centralReset', 'centralLoadTypes', 'centralTypeLabel']) {
    assert.strictEqual(typeof mixin[name], 'function', `${name} must exist`);
}
assert.deepStrictEqual(Object.keys(mixin.centralQ.filters).sort(), ['branch_id', 'from', 'q', 'status', 'to', 'type']);

const html = mixin.centralPrintHtml({
    decision: { decision_number: 'AD-2026-000001' },
    letterhead: { institute_name: 'المعهد <i>', logo_url: '/images/logo.png"onerror="x' },
    text: 'نص <script>alert(1)</script>',
    signatories: { issued_by: { slot_label: 'مُصدِر', title: '<b>مدير</b>', name: 'أحمد & "سعيد"' } },
});

assert.ok(!html.includes('<script>alert(1)</script>'), 'server text must be escaped');
assert.ok(html.includes('&lt;script&gt;alert(1)&lt;/script&gt;'));
assert.ok(!html.includes('<b>مدير</b>'), 'signatory title must be escaped');
assert.ok(html.includes('أحمد &amp; &quot;سعيد&quot;'));
assert.ok(html.includes('AD-2026-000001'));
assert.ok(html.includes('المعهد &lt;i&gt;'), 'the letterhead is printed, escaped');
assert.ok(html.includes('src="/images/logo.png&quot;onerror=&quot;x"'), 'the logo address stays inside its attribute');
console.log('central-requests core: ok');
