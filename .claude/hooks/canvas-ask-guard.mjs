#!/usr/bin/env node
// Stop hook (owner 17/12/2026 11:07): a room must not end its turn asking the owner to draw or change a
// canvas board; it opens a `canvas-request` issue instead (docs/handoff/chung.md, /bs:phong step 5a).
// Reads only this session's last assistant text of the current turn; never runs anything from it.
// Fails open (any error → exit 0, no output); stop_hook_active prevents a second block in a row.
// Matching: a sentence must address the owner and be a request; one of its clauses must ask the owner
// to draw (or to change the canvas itself), not be the room's own offer, finished work or a review ask. Fixtures: canvas-ask-guard.test.mjs (`node --test .claude/hooks/canvas-ask-guard.test.mjs`).
import { readFileSync } from 'node:fs';
import { pathToFileURL } from 'node:url';

const L = '\\p{L}\\p{N}_';
const word = (w) => `(?<![${L}])(?:${w})(?![${L}])`;
const ADDRESS = new RegExp(`(?<!tiếng\\s)${word('anh|owner|you|bạn|please|could you|can you|would you')}`, 'iu');
// A drawing ask needs a drawing verb, or a generic verb aimed at the canvas itself. Plain coding verbs
// (thêm/sửa/add…) on a table, status or screen are ordinary work, and «thiết kế/design» alone is software design.
const NOUN = 'màn|màn hình|bảng|trạng thái|screen|board|state|artboard';
const VERBS = 'vẽ|vẽ lại|vẽ thêm|draw|redraw|mock up|thiết kế|design|thêm|sửa|bổ sung|add|change|update';
const DRAW = new RegExp(`${word('vẽ|vẽ lại|vẽ thêm|draw|redraw|mock up|mockup')}|${word('thiết kế|design')}\\s+(?:(?:a|an|the|new|một|giúp|cho)\\s+)*(?:${NOUN})(?![${L}])`, 'iu');
const GENERIC = new RegExp(word('thêm|sửa|bổ sung|add|change|update'), 'iu');
const CANVAS = new RegExp(`${word('canvas|board|artboard|bảng thiết kế')}|\\.dc\\.html`, 'iu');
const REQUEST = new RegExp(`\\?\\s*$|${word('nhé|giúp|giùm|nhờ|please|có muốn|có cần|cần|could you|can you|would you')}`, 'iu');
// The room itself would act («em thiết kế…», «me to draw…», «should I update…»): an offer, not a drawing ask.
const ACTOR = new RegExp(`${word('em|me to|I|I\'ll|I will|I can|let me')}\\s+(?:(?:có thể|sẽ|cũng)\\s+)?(?:${VERBS})(?![${L}])`, 'iu');
// «nếu/khi anh vẽ…», «if/when you draw…»: a condition, not an ask.
const COND = /^(?:nếu|khi|if|when)(?![\p{L}])/iu;
// Diagrams in docs are not the canvas.
const DIAGRAM = new RegExp(word('diagram|sơ đồ|mermaid|flowchart'), 'iu');
// Per clause: the repo's waiting markers, an already-opened request, finished work, review/merge requests.
const EXEMPT = new RegExp(`⏸|chờ owner thiết kế|awaiting the owner'?s design|canvas-request\\s*#\\d+|${word('đã|vừa|xong|done|PR|merge|duyệt|review')}`, 'iu');

export function shouldBlock(text) {
  if (!text) return false;
  // Once the room has opened the request, later talk about the drawing is follow-up, unless it is still a question.
  const opened = /canvas-request\s*#\d+/iu.test(text);
  const sentences = text.replace(/https?:\/\/\S+/g, ' ').split(/(?<=[.!?…])\s+|\n+/u);
  return sentences.some((s) => ADDRESS.test(s) && REQUEST.test(s.trim()) && !(opened && !/\?\s*$/u.test(s.trim()))
    && s.split(/[,;—–]|\s-\s|(?<![\p{L}])để(?![\p{L}])/u).some((c) => !EXEMPT.test(c) && !COND.test(c.trim()) && !ACTOR.test(c) && !DIAGRAM.test(c)
      && (DRAW.test(c) || (GENERIC.test(c) && CANVAS.test(c)))));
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
