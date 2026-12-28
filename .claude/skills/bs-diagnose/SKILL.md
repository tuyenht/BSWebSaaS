---
name: bs-diagnose
description: Find the cause of a hard bug, a performance regression or a fault that came back, before any fix or fix brief. Use when a cause is not yet proven, a first fix failed, or a number (timing, size, count) must be explained.
---

<!-- Adapted from mattpocock/skills `diagnosing-bugs` (MIT, (c) 2026 Matt Pocock), studied 18/12/2026: plans/reports/261218-2314-mattpocock-skills-eval-report.md -->

A cause is proven only by a loop that goes **red** on the user's exact symptom. Work the phases in order; a skipped phase is named with its reason in the report. Secrets stay out of every command and output you show: build loops on env vars, quote only the lines that carry the signal.

## 1. Build a tight loop

Name **one command** you have already run, with its output pasted, that:
- drives the real code path and asserts the exact symptom (not "no error");
- gives the same verdict every run (for a flaky fault: a pinned, high reproduction rate: loop it 100×, add load);
- finishes in seconds and runs without a human.

Ways, cheapest first: a Pest test at the seam that reaches the fault (`docker compose run --rm --no-deps app vendor/bin/pest --filter=…`) · `curl` against the dev stack through Caddy · an artisan command with a fixture · a headless browser script · replay of a saved request or log · `git bisect run` between a good and a bad commit · the same input through old and new code, diffed.

No loop possible → stop, list what you tried, and say what access or artifact would make one. Reading code to build a theory before this command exists is the failure this skill prevents.

## 2. Reproduce and shrink

Confirm the loop shows the symptom that was reported, not a neighbour. Then cut inputs, data, config and steps one at a time, re-running after each cut, until every remaining piece is needed for red.

## 3. Hypotheses

Write 3–5 ranked hypotheses before testing any. Each states its prediction: "If X is the cause, changing Y makes the fault disappear." A hypothesis without a prediction is dropped. Put the list in the issue or report; continue with your ranking.

## 4. Probe

One variable per probe, each tied to one prediction. Tag every temporary log `[DEBUG-<4 hex>]` so one grep removes them. Performance: measure a baseline first (query count, `EXPLAIN (ANALYZE, BUFFERS)`, Lighthouse with saved artifacts), then change one thing and measure again.

## 5. Fix with a regression test

Turn the shrunk repro into a failing Pest test at the seam where the fault really occurs, watch it fail, fix, watch it pass, re-run the original loop. No seam that reproduces the real pattern → say so; that is a finding for the report.

When a helper writes the fix, the brief carries the loop command and its red output; the helper has no Skill tool.

## 6. Done when

- the original loop is green, the regression test passes (or the missing seam is recorded);
- `grep -rn "DEBUG-" app resources tests` returns nothing you added;
- the commit or PR body names the hypothesis that proved true.
