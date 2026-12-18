# Token Tracker: backup-registry-race

> Best-effort record of token usage for this SDD run. Missing data renders as
> `[unavailable]` and NEVER blocks the flow. Sub-agent tokens come from each Task
> completion notification's `usage` block; the orchestrator total is parsed post-hoc from
> the local session transcript JSONL (`[unavailable]` on failure).

**Status**: complete
**Generated**: 2026-12-18

## Per-agent / per-phase

| Phase | Agent | Model / Tier | Tokens | Tool uses | Duration | Tasks covered |
|-------|-------|--------------|--------|-----------|----------|---------------|
| apply | wm-batch1 | [unavailable] | 18,213 | 3 | 16s | 1.1,1.4,2.4 |
| apply | cp-batch1 | [unavailable] | 18,553 | 3 | 15s | 1.2,1.6,3.4 |
| apply | wm-backup-class | [unavailable] | 91,402 | 14 | 243s | 1.3 |
| apply | cp-backup-class | [unavailable] | 33,966 | 3 | 22s | 1.5 |
| apply | wm-probe-refresh | [unavailable] | 33,989 | 2 | 15s | 5.2 |
| apply | wm-wiring | [unavailable] | [unavailable] | [unavailable] | [unavailable] | 2.1,2.2 |
| apply | wm-render-button | [unavailable] | 20,079 | 3 | 20s | 2.3 |
| apply | cp-wiring | [unavailable] | 46,704 | 11 | 81s | 3.1,3.2 |
| apply | wm-js | [unavailable] | 19,841 | 4 | 19s | 4.1,4.2 |
| apply | cp-probe-refresh | [unavailable] | 20,595 | 3 | 19s | 5.4 |
| apply | wm-probe-registry | [unavailable] | [unavailable] | [unavailable] | [unavailable] | 5.1 |
| apply | cp-render-button | [unavailable] | 21,000 | 2 | 18s | 3.3 |
| apply | cp-js | [unavailable] | 22,150 | 4 | 20s | 4.3,4.4 |
| apply | cp-probe-registry | [unavailable] | [unavailable] | [unavailable] | [unavailable] | 5.3 |
| apply | build | [unavailable] | [unavailable] | [unavailable] | [unavailable] | 4.5 |
| apply | static-gates | [unavailable] | 21,536 | 3 | 38s | 5.5 |
| apply | changelog | [unavailable] | [unavailable] | [unavailable] | [unavailable] | 6.1,6.2 |
| verify | crombie-reviewer-high | claude-sonnet-5-5 / sonnet | 120,381 | 24 | 198s | — |
| verify | crombie-security-high | claude-sonnet-5-5 / sonnet | 74,262 | 21 | 78s | — |
| verify | crombie-worker | claude-sonnet-5-5 / sonnet | 19,712 | 6 | 51s | — |
| apply | crombie-worker-opus | claude-opus-5-5 / opus | 38,423 | 11 | 74s | 7.1,7.2 |

## Orchestrator

| Scope | Model / Tier | Tokens (in / out) | Notes |
|-------|---------------|--------------------|-------|
| whole feature | [unavailable] | [unavailable] | Session transcript could not be located or parsed. |

## Aggregate

| Phase | Tokens |
|-------|--------|
| apply | 406,451 (partial) |
| verify | 214,355 |
| **Sub-agent total** | 620,806 (partial) |
| **Orchestrator total** | [unavailable] |
| **Grand total** | 620,806 (sub-agents only; orchestrator [unavailable]) |
