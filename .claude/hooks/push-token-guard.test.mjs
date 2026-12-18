import { test } from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdtempSync, mkdirSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { pushDir, check } from './push-token-guard.mjs';

test('finds the folder a push runs from', () => {
  assert.equal(pushDir('git push -u origin x', '/a'), '/a');
  assert.equal(pushDir('git -C /opt/wt/x push -q -u origin b 2>&1 | tail -2', '/a'), '/opt/wt/x');
  assert.equal(pushDir('git -C "/opt/w t" push', '/a'), '/opt/w t');
  assert.equal(pushDir('(cd /opt/wt/y && git push origin b)', '/a'), '/opt/wt/y');
  assert.equal(pushDir('git -C wt/z push', '/a'), '/a/wt/z');
  assert.equal(pushDir('git add x && git commit -m y && git push', '/a'), '/a');
});

test('ignores commands that do not push', () => {
  for (const c of ['git status', 'git log --grep push', 'echo "git push later"x', 'git push origin --delete old', 'gh pr create --title "push guard"', 'bash plans/tools/pr-merge.sh 1 none', undefined]) {
    assert.equal(pushDir(c, '/a'), null, String(c));
  }
});

test('reports only when the checker exits 1', () => {
  const dir = mkdtempSync(join(tmpdir(), 'ptg-'));
  mkdirSync(join(dir, 'scripts'));
  const run = (body) => { writeFileSync(join(dir, 'scripts', 'check-legacy-tokens.mjs'), body); return check(dir); };
  assert.match(run("console.log('a.blade.php:1 text-accent'); process.exit(1);"), /text-accent/);
  assert.equal(run('process.exit(0);'), null);
  assert.equal(run('process.exit(3);'), null);
  assert.equal(check(join(dir, 'missing')), null);
});

test('a hook run blocks with exit 2 on old names', () => {
  const dir = mkdtempSync(join(tmpdir(), 'ptg-'));
  mkdirSync(join(dir, 'scripts'));
  writeFileSync(join(dir, 'scripts', 'check-legacy-tokens.mjs'), "console.log('x.blade.php:2 text-body-muted'); process.exit(1);");
  const hook = new URL('./push-token-guard.mjs', import.meta.url).pathname;
  const input = JSON.stringify({ tool_name: 'Bash', tool_input: { command: 'git push' }, cwd: dir });
  let status = 0, err = '';
  try { execFileSync('node', [hook], { input, encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'] }); } catch (e) { status = e.status; err = e.stderr; }
  assert.equal(status, 2);
  assert.match(err, /text-body-muted/);
  const ok = JSON.stringify({ tool_name: 'Bash', tool_input: { command: 'git status' }, cwd: dir });
  assert.equal(execFileSync('node', [hook], { input: ok, encoding: 'utf8' }), '');
});
