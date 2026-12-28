#!/usr/bin/env node
// Runs CI's "No old token names in new lines" check before a `git push` from a Claude session,
// so an old design-token name is caught here instead of in a red frontend job.
// PreToolUse hook on Bash. Exit 2 (block) only when the check itself reports old names;
// anything else (no push, no checker in that checkout, a tool error) lets the command through.
import { execFileSync } from 'node:child_process';
import { existsSync, readFileSync } from 'node:fs';
import { isAbsolute, join, resolve } from 'node:path';
import { pathToFileURL } from 'node:url';

/** Blanks heredoc bodies and quoted text, so words inside a message never count as a command. */
function blankText(command) {
  const quoted = [];
  let s = command.replace(/<<-?\s*(['"]?)(\w+)\1[^\n]*\n[\s\S]*?\n\s*\2[ \t]*(?=\n|$)/g, '\n');
  s = s.replace(/'[^']*'|"(?:\\.|[^"\\])*"/g, (m) => { quoted.push(m.slice(1, -1)); return `\u0000${quoted.length - 1}\u0000`; });
  return { s, quoted };
}

/**
 * The top folder of the checkout a `git push` in `command` runs from, or null when the command
 * does not push, only deletes, or runs it from a folder that cannot be told for sure.
 */
export function pushDir(command, cwd, toplevel = gitTop) {
  if (typeof command !== 'string' || !/\bpush\b/.test(command)) return null;
  const { s, quoted } = blankText(command);
  // Command substitution, backticks and { ...; } groups change the folder in ways this reader does not follow.
  if (/\$\(|`|(^|[\s;&|(])\{\s/.test(s)) return null;
  const vars = {};
  const word = (w) => {
    if (w === undefined) return null;
    let v = w.replace(/\u0000(\d+)\u0000/g, (_, i) => quoted[Number(i)]);
    v = v.replace(/\$\{?(\w+)\}?/g, (_, n) => (n in vars ? vars[n] : '\u0001'));
    return v.includes('\u0001') || v.startsWith('~') || v === '' ? null : v;
  };
  const stack = [];
  let dir = cwd;
  for (let part of s.split(/&&|\|\||;|\||\n/)) {
    part = part.trim();
    while (part.startsWith('(')) { stack.push(dir); part = part.slice(1).trim(); }
    let closes = 0;
    while (part.endsWith(')')) { closes++; part = part.slice(0, -1).trim(); }
    const words = part.split(/\s+/).filter(Boolean);
    const assign = words.length === 1 && words[0].match(/^(\w+)=(.*)$/);
    if (assign) {
      vars[assign[1]] = word(assign[2]) ?? '\u0001';
    } else if (words[0] === 'cd') {
      const to = word(words[1]);
      dir = dir && to && !to.startsWith('-') ? resolve(dir, to) : null;
    } else if (words.slice(1).includes('cd')) {
      dir = null;
    } else if (words[0] === 'git') {
      let i = 1;
      let gdir = null;
      while (i < words.length && words[i].startsWith('-')) {
        if (/^(--git-dir|--work-tree|-C.)/.test(words[i])) return null;
        if (words[i] === '-C') { gdir = word(words[i + 1]); if (!gdir) return null; i += 2; }
        else if (words[i] === '-c') i += 2;
        else i += 1;
      }
      if (words[i] === 'push') {
        const args = words.slice(i + 1).map((w) => word(w) ?? '');
        if (args.some((a) => a === '--delete' || a === '-d' || a === '--dry-run' || a === '-n' || a.replace(/^\+/, '').startsWith(':'))) return null;
        const from = gdir ? (dir ? resolve(dir, gdir) : (isAbsolute(gdir) ? gdir : null)) : dir;
        return from ? toplevel(from) : null;
      }
    }
    for (; closes > 0 && stack.length; closes--) dir = stack.pop();
  }
  return null;
}

function gitTop(dir) {
  try {
    return execFileSync('git', ['-C', dir, 'rev-parse', '--show-toplevel'], { encoding: 'utf8', timeout: 5000, stdio: ['ignore', 'pipe', 'ignore'] }).trim() || null;
  } catch {
    return null;
  }
}

/** Runs the checker in `dir`; returns its report when it fails with exit 1, else null. */
export function check(dir) {
  const script = join(dir, 'scripts', 'check-legacy-tokens.mjs');
  if (!existsSync(script)) return null;
  // A checker from before the --committed mode would read the working tree: skip it.
  if (!readFileSync(script, 'utf8').includes("'--committed'")) return null;
  try {
    execFileSync('node', [script, 'origin/main', '--committed'], { cwd: dir, encoding: 'utf8', timeout: 30000, stdio: ['ignore', 'pipe', 'pipe'] });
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
