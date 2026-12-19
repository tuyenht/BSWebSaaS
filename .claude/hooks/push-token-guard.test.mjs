import { test, after } from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdtempSync, mkdirSync, writeFileSync, rmSync, copyFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { pushDir, check } from './push-token-guard.mjs';

const temps = [];
const tmp = () => { const d = mkdtempSync(join(tmpdir(), 'ptg-')); temps.push(d); return d; };
after(() => temps.forEach((d) => rmSync(d, { recursive: true, force: true })));
const at = (c, cwd = '/a') => pushDir(c, cwd, (d) => d);

test('finds the folder a push runs from', () => {
  assert.equal(at('git push -u origin x'), '/a');
  assert.equal(at('git -C /opt/wt/x push -q -u origin b 2>&1 | tail -2'), '/opt/wt/x');
  assert.equal(at('git -C "/opt/w t" push'), '/opt/w t');
  assert.equal(at('(cd /opt/wt/y && git push origin b)'), '/opt/wt/y');
  assert.equal(at('git -C wt/z push'), '/a/wt/z');
  assert.equal(at('git add x && git commit -m y && git push'), '/a');
  assert.equal(at('cd /a1 && make && cd /b && git push'), '/b');
  assert.equal(at('cd /a1 && cd sub && git push'), '/a1/sub');
  assert.equal(at('(cd /x && ls) && git push'), '/a');
  assert.equal(at('W=/opt/wt/v; git -C $W push -q -u origin b'), '/opt/wt/v');
  assert.equal(at('git -c core.x=1 push'), '/a');
  assert.equal(at('git -C /w -c x=y push origin b'), '/w');
});

test('ignores commands that only mention a push, delete, or cannot be placed', () => {
  for (const c of [
    'git status', 'git log --grep push', 'echo "git push later"', "echo 'then git push'",
    'git commit -m "then git push it"', 'gh pr create --body "then git push the branch"',
    "git commit -F - <<'EOF'\nfix: x\n\ngit push origin x\nEOF",
    'git push origin --delete old', 'git push origin :old', 'git push --dry-run',
    'git -C $UNKNOWN push', 'cd ~/x && git push', 'out=$(cd /other && git push 2>&1)', '{ cd /other; git push; }',
    'git --git-dir=/other/.git push', 'git -C/other push', 'git push origin +:x', 'if cd /o; then git push; fi', 'bash plans/tools/pr-merge.sh 1 none', undefined,
  ]) {
    assert.equal(at(c), null, String(c));
  }
});

test('resolves a subfolder push to the checkout top', () => {
  const repo = tmp();
  execFileSync('git', ['init', '-q', repo]);
  mkdirSync(join(repo, 'resources'));
  assert.equal(pushDir('git push', join(repo, 'resources')), execFileSync('git', ['-C', repo, 'rev-parse', '--show-toplevel'], { encoding: 'utf8' }).trim());
});

test('reports only when the checker exits 1', () => {
  const dir = tmp();
  mkdirSync(join(dir, 'scripts'));
  const run = (body) => { writeFileSync(join(dir, 'scripts', 'check-legacy-tokens.mjs'), `// '--committed'\n${body}`); return check(dir); };
  assert.match(run("console.log('a.blade.php:1 text-accent'); process.exit(1);"), /text-accent/);
  assert.equal(run('process.exit(0);'), null);
  assert.equal(run('process.exit(2);'), null);
  assert.equal(check(join(dir, 'missing')), null);
  writeFileSync(join(dir, 'scripts', 'check-legacy-tokens.mjs'), "console.log('old checker'); process.exit(1);");
  assert.equal(check(dir), null, 'a checker without --committed is skipped');
});

test('the real checker in --committed mode reads commits, not the working tree', () => {
  const repo = tmp();
  const g = (...a) => execFileSync('git', ['-C', repo, ...a], { encoding: 'utf8' });
  g('init', '-q', '-b', 'main');
  g('config', 'user.email', 't@t'); g('config', 'user.name', 't');
  mkdirSync(join(repo, 'scripts')); mkdirSync(join(repo, 'resources'));
  copyFileSync(new URL('../../scripts/check-legacy-tokens.mjs', import.meta.url), join(repo, 'scripts', 'check-legacy-tokens.mjs'));
  writeFileSync(join(repo, 'resources', 'a.blade.php'), '<p class="text-text">a</p>\n');
  g('add', '.'); g('commit', '-qm', 'base'); g('update-ref', 'refs/remotes/origin/main', 'HEAD');
  writeFileSync(join(repo, 'resources', 'a.blade.php'), '<p class="text-text">a</p>\n<p class="text-accent">dirty</p>\n');
  assert.equal(check(repo), null, 'uncommitted old name does not block');
  g('commit', '-qam', 'old name');
  assert.match(check(repo), /text-accent/, 'committed old name blocks');
  writeFileSync(join(repo, 'resources', 'a.blade.php'), '<p class="text-text">a</p>\n');
  assert.match(check(repo), /text-accent/, 'a fix only in the working tree still blocks');
});

test('a hook run blocks with exit 2 and lets other commands through', () => {
  const dir = tmp();
  execFileSync('git', ['init', '-q', dir]);
  mkdirSync(join(dir, 'scripts'));
  writeFileSync(join(dir, 'scripts', 'check-legacy-tokens.mjs'), "// '--committed'\nconsole.log('x.blade.php:2 text-body-muted'); process.exit(1);");
  const hook = new URL('./push-token-guard.mjs', import.meta.url).pathname;
  const run = (command) => {
    try { execFileSync('node', [hook], { input: JSON.stringify({ tool_name: 'Bash', tool_input: { command }, cwd: dir }), encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'] }); return [0, '']; }
    catch (e) { return [e.status, e.stderr]; }
  };
  const [status, err] = run('git push');
  assert.equal(status, 2);
  assert.match(err, /text-body-muted/);
  assert.deepEqual(run('git status'), [0, '']);
  assert.deepEqual(run('git commit -m "git push later"'), [0, '']);
});
