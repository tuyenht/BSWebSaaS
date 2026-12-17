#!/usr/bin/env node
// Stop hook (owner 17/12/2026 11:07): a room must not end its turn asking the owner to draw or change a
// canvas board; it opens a `canvas-request` issue instead (docs/handoff/chung.md, /bs:phong step 5a).
// Reads only this session's last assistant text of the current turn; never runs anything from it.
// Fails open (any error → exit 0, no output); stop_hook_active prevents a second block in a row.
// Matching is per sentence: one sentence must address the owner, ask to draw/change, name a board/screen,
// and be a request. Fixtures: canvas-ask-guard.test.mjs (`node --test .claude/hooks/canvas-ask-guard.test.mjs`).
import { readFileSync } from 'node:fs';
import { pathToFileURL } from 'node:url';

const L = '\\p{L}\\p{N}_';
const word = (w) => `(?<![${L}])(?:${w})(?![${L}])`;
const ADDRESS = new RegExp(word('anh|owner|you|bạn|please|nhờ anh|could you|can you'), 'iu');
const VERB = new RegExp(word('vẽ|vẽ lại|draw|redraw|design|thiết kế|thêm|sửa|bổ sung|add|change|update'), 'iu');
const TARGET = new RegExp(word('bảng|board|màn|màn hình|trạng thái|state|canvas|screen|mockup'), 'iu');
const REQUEST = new RegExp(`\\?\\s*$|${word('nhé|giúp|giùm|nhờ|please|có muốn|có cần|could you|can you|would you')}`, 'iu');
const EXEMPT = /⏸|chờ owner thiết kế|awaiting the owner'?s design|canvas-request\s*#\d+/iu;

export function shouldBlock(text) {
  if (!text) return false;
  const sentences = text.replace(/https?:\/\/\S+/g, ' ').split(/(?<=[.!?…])\s+|\n+/u);
  return sentences.some((s) => !EXEMPT.test(s) && ADDRESS.test(s) && VERB.test(s) && TARGET.test(s) && REQUEST.test(s.trim()));
}

const isUserPrompt = (e) => {
  if (e.type !== 'user') return false;
  const c = e.message?.content;
  return typeof c === 'string' || (Array.isArray(c) && c.some((p) => p.type !== 'tool_result'));
};

export function lastTurnText(jsonl) {
  const lines = jsonl.trim().split('\n');
  for (let i = lines.length - 1; i >= 0; i--) {
    let e; try { e = JSON.parse(lines[i]); } catch { continue; }
    if (isUserPrompt(e)) return '';
    if (e.type !== 'assistant') continue;
    const c = e.message?.content;
    const t = Array.isArray(c) ? c.filter((p) => p.type === 'text').map((p) => p.text).join('\n') : (typeof c === 'string' ? c : '');
    if (t.trim()) return t;
  }
  return '';
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  try {
    const input = JSON.parse(readFileSync(0, 'utf8') || '{}');
    if (input.stop_hook_active) process.exit(0);
    const text = typeof input.last_assistant_message === 'string' ? input.last_assistant_message
      : (input.transcript_path ? lastTurnText(readFileSync(input.transcript_path, 'utf8')) : '');
    if (shouldBlock(text)) {
      process.stdout.write(JSON.stringify({
        decision: 'block',
        reason: 'Câu cuối đang nhờ owner vẽ/sửa bảng thiết kế. Theo docs/handoff/chung.md (/bs:phong bước 5a): không hỏi trong chat — mở issue nhãn `canvas-request` + nhãn `phong:` của phòng (bảng nào, cần gì, vì sao, trạng thái nào), xếp việc vào «Đang chờ: canvas-request #n», rồi kết thúc. Nếu câu đó không phải nhờ vẽ/sửa bảng thì kết thúc bình thường, không mở issue.',
      }));
    }
  } catch { /* fail open */ }
  process.exit(0);
}
