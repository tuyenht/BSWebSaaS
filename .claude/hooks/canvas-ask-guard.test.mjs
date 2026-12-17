import { test } from 'node:test';
import assert from 'node:assert/strict';
import { shouldBlock, lastTurnText } from './canvas-ask-guard.mjs';

const block = [
  'Còn chờ anh: có vẽ 3 lớp nhắc bật bảo mật trên canvas không?',
  'Màn này chưa có bảng thiết kế. Anh có muốn vẽ thêm trạng thái lỗi không?',
  'Anh vẽ giúp em màn Đơn hàng nhé.',
  'Màn này chưa có thiết kế, anh vẽ giúp em trạng thái rỗng nhé.',
  'Please add the empty state on the canvas.',
  'Opened canvas-request #9. Anh có muốn vẽ thêm board 04 không?',
  'Owner cần vẽ thêm trạng thái lỗi cho bảng 04.',
  'Anh sửa giúp board 21 trên canvas nhé.',
  'Could you design a new screen for Orders?',
  'Màn Kho chưa có bảng, backend đã xong — anh vẽ giúp em nhé.',
  'Anh vẽ giúp em màn Kho nhé, em đã làm xong backend.',
  'Phần review xong rồi; anh vẽ giúp em trạng thái rỗng màn Kho nhé.',
  'Anh vẽ giúp màn Kho để em merge nốt nhé.',
];
const pass = [
  'Đã mở issue canvas-request #1700, chờ phía Artifact vẽ.',
  'CI xanh, PR #1651 đã merge.',
  'Port 1:1 theo bảng canvas bản 1797479382-18c7 xong, axe 0 lỗi.',
  'Anh có muốn deploy prod không?',
  'Đã port 1:1 board 01 từ canvas. Anh có muốn deploy lên prod không?',
  'Fixed the drawer component. Should I merge PR #12?',
  'Done. See https://x/y?a=1 — canvas mirror synced.',
  'Withdraw flow fixed. Ready?',
  'Màn Đơn hàng: ⏸ chờ owner thiết kế. Anh có muốn em làm backend trước không?',
  'Anh có muốn em thêm cột sort_order vào bảng menus không?',
  'Anh có cần em sửa trạng thái đơn hàng sang "đã giao" không?',
  'Do you want me to add the state machine to the workflow engine?',
  'Em đã sửa bản dịch tiếng Anh trên màn đăng nhập nhé.',
  'Em đã thêm migration cho bảng orders, anh xem giúp PR #41 nhé.',
  'Anh duyệt giúp em PR #40 (sửa màn Đơn hàng theo board 05) nhé.',
  'Đã thêm test cho màn hình Sản phẩm; anh merge giúp nhé.',
  'Anh muốn em sửa lỗi N+1 trên màn Danh sách đơn không?',
  'Màn này port đúng theo thiết kế của anh, anh xem giúp nhé?',
  'Phía Artifact đã vẽ xong bảng 21, anh xem giúp nhé.',
  'Anh có muốn em thiết kế lại schema bảng orders không?',
  'Anh có cần em thiết kế thêm index cho bảng entries không?',
  'Do you want me to design the API for webhooks first?',
  'Would you like me to draw a sequence diagram of the tenancy flow?',
  'Should I update the board count in roadmap.md, or do you want to?',
  'Anh cần em thêm board 07 vào danh sách port trong roadmap không?',
  'Đã mở canvas-request #12. Khi anh vẽ lại board 03 trên canvas em sẽ port theo nhé.',
  'Đã mở canvas-request #12. Anh vẽ lại board 03 trên canvas em sẽ port theo nhé.',
  'Nếu anh vẽ lại màn Kho, em cần biết trước để port nhé.',
  'UI marked ⏸ awaiting the owner\'s design — can you confirm the screen list?',
];
for (const s of block) test(`block: ${s}`, () => assert.equal(shouldBlock(s), true));
for (const s of pass) test(`pass: ${s}`, () => assert.equal(shouldBlock(s), false));

test('reads only the current turn', () => {
  const j = (o) => JSON.stringify(o);
  const old = j({ type: 'assistant', message: { content: [{ type: 'text', text: 'Anh vẽ giúp em màn này nhé.' }] } });
  const prompt = j({ type: 'user', message: { content: 'tiếp đi' } });
  const tool = j({ type: 'assistant', message: { content: [{ type: 'tool_use', name: 'Bash' }] } });
  const result = j({ type: 'user', message: { content: [{ type: 'tool_result', content: 'ok' }] } });
  assert.equal(lastTurnText([old, prompt, tool, result].join('\n')), '');
  const now = j({ type: 'assistant', message: { content: [{ type: 'text', text: 'Xong.' }] } });
  assert.equal(lastTurnText([old, prompt, tool, result, now].join('\n')), 'Xong.');
});
