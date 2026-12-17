#!/usr/bin/env node
// Stop hook (owner 17/12/2026 11:07): a room must not end its turn asking the owner to draw or change a
// canvas board. It opens a `canvas-request` issue instead (docs/handoff/chung.md, /bs:phong step 5a).
// Reads only the session's own last assistant message; never runs anything from it. Fails open.
import { readFileSync } from 'node:fs';
import { pathToFileURL } from 'node:url';

const DRAW = /(canvas|bảng thiết kế|thiết kế màn|vẽ (lại|thêm|màn|bảng|trạng thái)|cần vẽ|chờ .{0,20}thiết kế|awaiting the owner'?s design|design board|draw)/i;
const ASK = /(\?|anh (có|muốn|quyết|cho|xác nhận|duyệt)|nhờ anh|chờ anh|owner (cần|quyết|vẽ)|should I|do you want)/i;

export function shouldBlock(text) {
  if (!text || /canvas-request/i.test(text)) return false;
  return DRAW.test(text) && ASK.test(text);
}

function lastAssistantText(path) {
  const lines = readFileSync(path, 'utf8').trim().split('\n');
  for (let i = lines.length - 1; i >= 0; i--) {
    let e; try { e = JSON.parse(lines[i]); } catch { continue; }
    if (e.type !== 'assistant') continue;
    const c = e.message?.content;
    const t = Array.isArray(c) ? c.filter(p => p.type === 'text').map(p => p.text).join('\n') : (typeof c === 'string' ? c : '');
    if (t.trim()) return t;
  }
  return '';
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  try {
    const input = JSON.parse(readFileSync(0, 'utf8') || '{}');
    if (input.stop_hook_active || !input.transcript_path) process.exit(0);
    if (shouldBlock(lastAssistantText(input.transcript_path))) {
      process.stdout.write(JSON.stringify({
        decision: 'block',
        reason: 'Không hỏi owner chuyện vẽ/sửa bảng canvas trong chat. Mở issue nhãn `canvas-request` + nhãn `phong:` của phòng (bảng nào, cần gì, vì sao, trạng thái nào) bằng gh api, xếp việc vào «Đang chờ: canvas-request #n», rồi làm việc khác — docs/handoff/chung.md, /bs:phong bước 5a. Nếu câu vừa rồi không phải hỏi owner vẽ thì kết thúc bình thường.',
      }));
    }
  } catch { /* fail open */ }
  process.exit(0);
}
