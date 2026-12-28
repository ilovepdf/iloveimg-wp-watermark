# Token Tracker: bulk-skip-processed

> Best-effort record of token usage for this SDD run. Missing data renders as
> `[unavailable]` and NEVER blocks the flow. Sub-agent tokens come from each Task
> completion notification's `usage` block; the orchestrator total is parsed post-hoc from
> the local session transcript JSONL (`[unavailable]` on failure).

**Status**: partial (through verify)
**Generated**: 2026-12-21

## Per-agent / per-phase

| Phase | Agent | Model / Tier | Tokens | Tool uses | Duration | Tasks covered |
|-------|-------|--------------|--------|-----------|----------|---------------|
| explore | explore-server | [unavailable] | 147,702 | 31 | 216s | — |
| explore | explore-client | [unavailable] | 84,666 | 30 | 77s | — |
| design | architect | [unavailable] | 75,370 | 25 | 180s | — |
| apply | worker-server | [unavailable] | 112,499 | 19 | 167s | 1.1,1.2,3.1,3.2 |
| apply | worker-client | [unavailable] | 31,617 | 7 | 39s | 2.1,2.2,2.3,4.1 |
| apply | worker-gates | [unavailable] | 22,902 | 10 | 65s | 3.3 |
| verify | reviewer | [unavailable] | 39,018 | 5 | 36s | — |
| verify | security | [unavailable] | 29,247 | 7 | 19s | — |
| verify | worker-gates | [unavailable] | 19,382 | 4 | 25s | — |

## Orchestrator

| Scope | Model / Tier | Tokens (in / out) | Notes |
|-------|---------------|--------------------|-------|
| whole feature | [unavailable] | [unavailable] | Not yet captured (captured at sdd-archive finalize) |

## Aggregate

| Phase | Tokens |
|-------|--------|
| explore | 232,368 |
| design | 75,370 |
| apply | 167,018 |
| verify | 87,647 |
| **Sub-agent total** | 562,403 |
| **Orchestrator total** | [unavailable] |
| **Grand total** | 562,403 (sub-agents only; orchestrator [unavailable]) |
