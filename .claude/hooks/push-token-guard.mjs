#!/usr/bin/env node
// Runs CI's "No old token names in new lines" check before a `git push` from a Claude session,
// so an old design-token name is caught here instead of in a red frontend job.
// PreToolUse hook on Bash. Exit 2 (block) only when the check itself reports old names;
// anything else (no push, no checker in that checkout, a tool error) lets the command through.
import { execFileSync } from 'node:child_process';
import { existsSync, readFileSync } from 'node:fs';
import { isAbsolute, join, resolve } from 'node:path';
import { pathToFileURL } from 'node:url';

const unquote = (s) => s.replace(/^(['"])(.*)\1$/, '$2');

/** The folder a push in `command` runs from, or null when the command does not push. */
export function pushDir(command, cwd) {
  if (typeof command !== 'string') return null;
  for (const part of command.split(/&&|\|\||;|\n|\|/)) {
    const m = part.match(/(?:^|[\s(])git((?:\s+-C\s+(?:"[^"]*"|'[^']*'|\S+))?)\s+push(\s|$)/);
    if (!m || /\s--delete(\s|$)|\s-d(\s|$)/.test(part)) continue;
    const c = m[1].match(/-C\s+("[^"]*"|'[^']*'|\S+)/);
    if (c) {
      const dir = unquote(c[1]);
      return isAbsolute(dir) ? dir : resolve(cwd, dir);
    }
    const cd = command.slice(0, command.indexOf(part)).match(/(?:^|[\s(;&])cd\s+("[^"]*"|'[^']*'|[^\s;&|)]+)[^]*$/);
    if (cd) {
      const dir = unquote(cd[1]);
      return isAbsolute(dir) ? dir : resolve(cwd, dir);
    }
    return cwd;
  }
  return null;
}

/** Runs the checker in `dir`; returns its report when it fails with exit 1, else null. */
export function check(dir) {
  const script = join(dir, 'scripts', 'check-legacy-tokens.mjs');
  if (!existsSync(script)) return null;
  try {
    execFileSync('node', [script, 'origin/main'], { cwd: dir, encoding: 'utf8', timeout: 30000, stdio: ['ignore', 'pipe', 'pipe'] });
    return null;
  } catch (e) {
    if (e.status !== 1) return null;
    return `${e.stdout ?? ''}${e.stderr ?? ''}`.trim();
  }
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  try {
    const input = JSON.parse(readFileSync(0, 'utf8') || '{}');
    if (input.tool_name !== 'Bash') process.exit(0);
    const dir = pushDir(input.tool_input?.command, input.cwd || process.cwd());
    const report = dir && check(dir);
    if (report) {
      process.stderr.write(`Push stopped: new lines use old design-token names (CI's frontend job would fail).\n${report}\nUse the names in docs/notes/design-tokens.md §7, commit, then push again.\n`);
      process.exit(2);
    }
  } catch {
    // A broken input or checker never blocks a push; CI still runs the check.
  }
  process.exit(0);
}
