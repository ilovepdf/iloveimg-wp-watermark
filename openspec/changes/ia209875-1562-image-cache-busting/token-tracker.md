# Token Tracker: ia209875-1562-image-cache-busting

> Best-effort record of token usage for this SDD run. Missing data renders as
> `[unavailable]` and NEVER blocks the flow. Sub-agent tokens come from each Task
> completion notification's `usage` block; the orchestrator total is parsed post-hoc from
> the local session transcript JSONL (`[unavailable]` on failure).

**Status**: partial (through apply)
**Generated**: 2026-12-16

## Per-agent / per-phase

| Phase | Agent | Model / Tier | Tokens | Tool uses | Duration | Tasks covered |
|-------|-------|--------------|--------|-----------|----------|---------------|
| apply | php-worker | [unavailable] | 62,114 | 20 | 171s | 1.1,1.2,1.3,1.4,2.1,2.2,2.3 |
| apply | js-worker | [unavailable] | 22,946 | 7 | 33s | 3.1,3.2 |
| apply | changelog-worker | [unavailable] | 16,961 | 4 | 13s | 5.1 |
| apply | probe-worker | [unavailable] | 41,056 | 4 | 63s | 4.1 |
| apply | gates-worker | [unavailable] | 20,884 | 2 | 35s | 4.2 |
| apply | version-fix-worker | [unavailable] | [unavailable] | [unavailable] | [unavailable] | 6.1 |
| verify | reviewer | [unavailable] | [unavailable] | [unavailable] | [unavailable] | — |
| verify | security | [unavailable] | 57,608 | 10 | 37s | — |
| verify | verify-worker | [unavailable] | 21,988 | 3 | 31s | — |
| apply | review-fix-worker | [unavailable] | 44,388 | 8 | 76s | 7.1,7.2,7.3 |

## Orchestrator

| Scope | Model / Tier | Tokens (in / out) | Notes |
|-------|---------------|--------------------|-------|
| whole feature | [unavailable] | [unavailable] | Not yet captured (captured at sdd-archive finalize) |

## Aggregate

| Phase | Tokens |
|-------|--------|
| apply | 208,349 (partial) |
| verify | 79,596 (partial) |
| **Sub-agent total** | 287,945 (partial) |
| **Orchestrator total** | [unavailable] |
| **Grand total** | 287,945 (sub-agents only; orchestrator [unavailable]) |
