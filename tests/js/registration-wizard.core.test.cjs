'use strict';
// Plain-Node checks for the pure functions of public/js/registration-wizard.js (no framework, no DOM).
// Run by tests/Feature/Registration/RegistrationWizardCoreTest.php, or directly: node tests/js/registration-wizard.core.test.cjs
const assert = require('assert');
const path = require('path');
// package.json is "type": "module", so the browser script is evaluated in a sandbox (it publishes RegistrationWizardCore on its global).
const vm = require('vm');
const fs = require('fs');
const sandbox = vm.createContext({});
vm.runInContext(fs.readFileSync(path.join(__dirname, '..', '..', 'public', 'js', 'registration-wizard.js'), 'utf8'), sandbox);
const core = sandbox.RegistrationWizardCore;
assert.ok(core && typeof core.maxUnlocked === 'function', 'RegistrationWizardCore must be published');
assert.strictEqual(typeof sandbox.registrationWizardMixin, 'function', 'registrationWizardMixin must be published');

const f = (key, step, required, extra) => Object.assign({ key, label: key, step, required, rules: {} }, extra || {});
const requirements = {
    fields: [
        f('first_name', 1, true), f('mother_name', 1, true),
        f('national_id', 1, true, { rules: { digits: 12 } }), f('birth_date', 1, true),
        f('phone', 2, true), f('department_id', 2, true),
        f('health_status', 4, true), f('address', 2, false),
    ],
    documents: [{ type: 'BIRTH_CERT', label: 'birth', required: true }, { type: 'OTHER', label: 'other', required: false }],
};
const full = () => ({
    first_name: 'محمد', mother_name: 'فاطمة محمد علي', national_id: '119950000000', birth_date: '2009-01-01',
    phone: '0910000000', department_id: 3, health_status: 'سليم',
});

// 1. Nothing is unlocked until the requirements are loaded (fail closed).
assert.strictEqual(core.maxUnlocked(full(), null, []), 1);
assert.strictEqual(core.stepComplete(full(), null, 1, []), false);

// 2. A blank form: only step 1 is open, and birth_date has NO default.
assert.strictEqual(core.maxUnlocked({}, requirements, []), 1);
assert.strictEqual(core.stepComplete({ birth_date: '' }, requirements, 1, []), false);

// 3. Step by step unlocking.
assert.strictEqual(core.maxUnlocked(full(), requirements, []), 5);              // 1-4 complete, documents missing
assert.strictEqual(core.allComplete(full(), requirements, []), false);
assert.strictEqual(core.allComplete(full(), requirements, ['BIRTH_CERT']), true);

// 4. Clearing a step-1 field re-locks everything after it (spec scenario 5).
const cleared = Object.assign(full(), { first_name: '   ' });
assert.strictEqual(core.maxUnlocked(cleared, requirements, ['BIRTH_CERT']), 1);
assert.strictEqual(core.allComplete(cleared, requirements, ['BIRTH_CERT']), false);

// 5. Inline rules: national id exactly 12 digits (spaces ignored). R-2 (client decision): the mother's name stays
// mandatory but has NO word-count rule any more, so one word is accepted and an empty value is still refused.
assert.strictEqual(core.fieldIssue({ mother_name: 'فاطمة' }, requirements.fields[1]), '');
assert.strictEqual(core.fieldIssue({ mother_name: 'فاطمة  محمد   علي' }, requirements.fields[1]), '');
assert.ok(core.fieldIssue({ mother_name: '' }, requirements.fields[1]), 'R-2: the mother name is still mandatory');
assert.ok(core.fieldIssue({ national_id: '12345' }, requirements.fields[2]));
assert.strictEqual(core.fieldIssue({ national_id: '1199 5000 0000' }, requirements.fields[2]), '');

// 6. Optional fields never block.
assert.strictEqual(core.fieldIssue({ address: '' }, requirements.fields[7]), '');

// 7. The summary tells the user what is missing and where.
const summary = core.missingSummary({ first_name: 'x' }, requirements, []);
assert.ok(summary.some((s) => s.step === 1) && summary.some((s) => s.step === 2) && summary.some((s) => s.step === 5));

// 8. The requirement context follows the form (a disability type only counts while the switch is on).
assert.strictEqual(core.context({ has_disability: false, disability_type: 'بصرية' }).disability_type, '');
assert.notStrictEqual(core.contextKey({ nationality_category: 'OTHER' }), core.contextKey({ nationality_category: 'LIBYAN' }));

console.log('registration-wizard core: OK');
