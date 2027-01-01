const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const { test } = require('node:test');

const script = fs.readFileSync('bin/test-release-artifact.sh', 'utf8');
const gate = script.match(/^  check_package\(\) \{\n[\s\S]*?^  \}/m);
assert.ok(gate, 'release fixture must include its Plugin Check gate');
function run(output, status = 0) {
    const fixture = fs.mkdtempSync(path.join(os.tmpdir(), 'tagbridge-check-'));
    try {
        const result = spawnSync('bash', ['-c', [
            'set -euo pipefail',
            'fixture="$CHECK_FIXTURE"',
            'wp() { printf "%s\\n" "$CHECK_OUTPUT"; return "$CHECK_EXIT"; }',
            gate[0],
            'check_package'
        ].join('\n')], {
            encoding: 'utf8',
            env: { ...process.env, CHECK_FIXTURE: fixture, CHECK_OUTPUT: output, CHECK_EXIT: String(status) }
        });
        assert.ifError(result.error);
        return result.status;
    } finally {
        fs.rmSync(fixture, { recursive: true, force: true });
    }
}
test('release gate accepts a completed clean Plugin Check', () => {
    assert.equal(run('Success: Checks complete. No errors found.'), 0);
});
test('release gate rejects warnings even with zero CLI exit status', () => {
    assert.notEqual(run('LINE  COLUMN  TYPE     CODE\n12    4       WARNING  example'), 0);
});
test('release gate rejects errors even with zero CLI exit status', () => {
    assert.notEqual(run('LINE  COLUMN  TYPE   CODE\n12    4       ERROR  example'), 0);
});
test('release gate rejects unrecognised or incomplete output', () => {
    assert.notEqual(run('Starting Plugin Check...'), 0);
});
test('release gate rejects a failed CLI command', () => {
    assert.notEqual(run('Success: Checks complete. No errors found.', 1), 0);
});
