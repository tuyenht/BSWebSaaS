---
description: Chốt theo khuyến nghị Council + thực thi đạt Diamond++, tự chứng minh xanh
argument-hint: [tùy chọn — để trống nếu tiếp nối council ở trên]
---
Chốt theo khuyến nghị Council ở trên — nếu CHƯA có council ở trên: phân loại §10.1 trước, ACT thì thực thi thẳng, COUNCIL-class mới tự chạy Council (§10.2) chốt phương án. Thực thi đạt Diamond++ (CLAUDE.md §10.3):

- Tuân thủ §2 (bảo mật), §3 (D1–D15), §5 (coding standards).
- Tự chạy guardrail §6: `composer qa` (Pint `--test` · Larastan max · `lang:check` · Pest Unit/Feature/Arch/Concurrency).
  Chạm admin UI → build + render + `axe.mjs` + `contrast-check.mjs`.
  Chạm storefront → số Lighthouse/axe từ job `cwv` sau push.
  Chạm Tenancy/Octane → `.claude/rules/tenancy-octane.md`.
  Chạm class baseline mutation → `pest --mutate`.
  Rector chỉ chạy khi được yêu cầu.
- Sau push: chờ CI của PR xanh (`gh pr checks <n> --watch`) rồi mới merge.
- Nếu đỏ → tự sửa và chạy lại đến khi TẤT CẢ xanh. Xét PR theo lần chạy `pull_request` trên head hiện tại và liệt kê MỌI job đỏ (kể cả frontend và budget).
- DÁN output cuối cùng làm bằng chứng. Chưa xanh = chưa được báo done (§10.4).

$ARGUMENTS
