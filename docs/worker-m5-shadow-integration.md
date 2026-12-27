# Worker M5 Looping shadow integration

Status: offline/shadow only. No production activation, no automatic dispatch,
no provider API tokens, and no new transport, provider parser or execution
runtime.

Approved architecture:

```text
Looping -> Worker MCP -> Worker Facade -> Console MCP -> provider sessions
```

Console MCP owns execution authority and provider observation capabilities.
Worker Facade projects capabilities. Worker MCP consumes them and maintains
orchestration state. Looping retains exclusive engineering task completion
authority; Loop MCP's decision seed likewise treats DONE as a candidate
subject to independent completion verification.

`App\Looping\Service\ChatGptLoopWorkerShadowProjector` accepts an
already-obtained Worker MCP public session view as a plain array (fixture or
future read-only handoff) plus the Looping task identity it must correlate
with:

- task: `task_ref`, expected `binding_id`, `session_ref`, `turn_ref`;
- worker view: `bindingId`, `sessionRef`, `streamGeneration`, `disposition`,
  `reason`, `cursor`, `process`, `session`, `turn`, `turnRef`,
  `rebindRequired`, and bounded `evidence` references;
- budget: `max_polls` (1..8), `page_limit` (1..64), `polls_used`.

It returns a non-authoritative shadow projection (`authoritative: false`,
`productionActivation: false`, `automaticDispatch: false`) with correlated
task/session/turn identity, an explicit shadow state, a bounded poll plan and
a deterministic recovery action:

- `waiting_input`, `waiting_approval`, `rate_limited`: wait, poll only within
  the remaining budget;
- `interrupted`: reconcile the turn, never redispatch automatically;
- `unavailable` / `fail_closed` (including `gap` and `reset`): refresh, then
  poll from the beginning of the available window in the same generation,
  per the corrected Worker MCP cursor/evidence contract;
- `bounded_poll_budget`: wait for the next poll cycle; budget exhaustion is
  not completion;
- `settled_candidate`: provider turn settlement with `turn.settled`
  evidence is only a candidate. `taskCompletion` stays
  `not_decided_by_worker_observation` until Looping's own completion
  verification decides;
- `identity_mismatch`, `contract_violation` (including stale evidence beside
  a cleared cursor, or provider payload/secret keys), `invalid_budget` and
  `production_not_authorized` fail closed in shadow.

## Shadow handoff delivery

Delivery is a bounded JSON envelope on stdin, following the existing
`chatgpt-loop:atomic-preview` precedent: no daemon, broker, socket or token.
A producer that already holds a Worker MCP public session view writes one
envelope (directly, or to a file that is redirected in):

```bash
php bin/console chatgpt-loop:worker-shadow < worker-shadow-handoff.json
```

```json
{
  "schema": "cmcp.worker-shadow-handoff/v1",
  "task": {"task_ref": "task-546", "binding_id": "<uuid>", "session_ref": "<uuid>", "turn_ref": "<uuid>"},
  "worker": {"bindingId": "<uuid>", "sessionRef": "<uuid>", "streamGeneration": "<uuid>",
             "disposition": "observed", "reason": null, "cursor": "<opaque>",
             "process": "alive", "session": "bound", "turn": "running",
             "turnRef": "<uuid>", "rebindRequired": false, "evidence": []},
  "budget": {"max_polls": 4, "page_limit": 32, "polls_used": 1}
}
```

Input is capped at 1 MiB; a malformed envelope, unknown schema or missing
task/worker section returns `WORKER_SHADOW_HANDOFF_INVALID` with exit code 1.
A well-formed handoff always exits 0 with the shadow projection, including
fail-closed states, because those are valid shadow outcomes with a
deterministic recovery action, not CLI failures. The command opens no
transport and dispatches nothing.

Run the offline regressions with:

```bash
php -d zend.assertions=1 -d assert.exception=1 tool/worker-shadow-integration-regression.php
php -d zend.assertions=1 -d assert.exception=1 tool/worker-shadow-cli-regression.php
```

No live Worker MCP, facade, Console MCP or provider is contacted.
