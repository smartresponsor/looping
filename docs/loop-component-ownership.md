# Looping / Loop MCP / Loop Facade separation

Owner decision 2026-12-14. Implementation track [Console #641](https://github.com/smartresponsor/console-mcp/issues/641), MCPEX-20 (Vikunja 474), parent #583. This is the source ownership map, not a runtime switch or permission to retire compatibility tools.

## Target topology

| Workspace path | Responsibility |
| --- | --- |
| `looping/` | Standalone Symfony 8 / PHP 8.4 application, CLI, local dashboard, existing chat management, configured budgets and user job intent. |
| `mcp/loop-mcp/` | Consumer/orchestrator, decision engine, execution lifecycle, bounded polls/cycles, recovery, verified completion and execution state. |
| `mcp/facade/loop/` | Projection of selected Console MCP atomic capabilities for the connector's tool visibility limit. Not a new executor, orchestrator or obligatory internal hop. |
| `mcp/console-mcp/` | Canonical atomic command registry, handlers, authorization and native executor evidence. |

Owner correction (Canon000/007/018): standalone Looping uses Composer identity `looping/loop`, PSR-4 `App\\Looping\\` mapped to `src/`, and PHP subject prefix `Loop*` with technical role folders. Loop MCP is Node.js / TypeScript, like Console MCP, and does not use PHP, Symfony, Composer or PSR-4. No Ports and Adapters or src/Domain. Use a bounded request/receipt boundary; select the actual transport after inventory rather than adding a daemon or broker by default.

## Observed source custody

- GitHub looping master: `c64939558cad0168d07cc7548f0029740a9bd7ae`; PRs #38–43 are preparatory orchestration parity work in the historical hybrid, not already relocated code.
- Gold legacy `/home/alex/smartresponse/mcp/looping`: clean tracked checkout, branch fix/mcpex-git-first-20261212, HEAD 4551bbc3df807a1a92aaad4130ec49fe30898a0b.
- Silver legacy `D:/PhpStormProjects/www/mcp/Looping`: clean tracked master, HEAD 946223deb6fb75ff0e65f537475ca9036a0e8ce7.
- Target repositories/paths are not verified ready. Prior registry/GitHub lookups did not confirm separate loop-mcp or loop-facade repositories. A facade need not have a separate Git root.
- Local heads differ. Ancestry/unique commits and ignored state must be reconciled before checkout relocation. A clean tracked checkout is not a guarantee that runtime data is empty.
- Source map uses exact GitHub file reads plus class/script enumeration at the Gold legacy head; it is a family-level inventory, not a verified exhaustive file manifest or live process inventory.

## Source allocation

| Current source | Target responsibility / migration seam |
| --- | --- |
| public/cmcp-dashboard.php, tool/chat-queue.php, conversation-history normalization and display | Looping. Retain local UI, chat IDs, configured budgets, job request identity, queue history and user controls. Separate current dashboard worker invocation from presentation. |
| bin/cmcp.ps1, src/Command/LoopingCliCommand.php, bin/console | Mixed. Keep user-facing commands in Looping; move decision/planner contracts behind Loop MCP execution boundary. Existing Symfony Console dependency is ^8.0, PHP ^8.4, legacy App PSR-4 (to migrate to App\\Looping\\); do not assume full web framework already exists. |
| src/Command/ChatGptLoopRunCommand.php, ChatGptLoopAdoptCurrentChatCommand.php, src/Lifecycle/ChatGptLifecycleRunner.php | Review orchestration/CLI split; Loop MCP owns execution, Looping may retain CLI entrypoints. |
| src/Service/ChatGptLoopActionMarkerRouter.php, SemanticDecisionRouter, ReplyBackPolicy, DecisionBuilder, AskGateway* | Loop MCP. Reuse existing Console TypeScript decision implementation; preserve PR #43 fixtures as parity evidence when migrating PHP-only semantics. No second decision engine. |
| ChatGptLoopM5AtomicDispatchPlanner, AtomicTransportPlan, BrowserObservationProjector, OrchestrationReceiptNormalizer, Shadow*Projector, ShadowParity*, CompletionVerification*, BehavioralEvidencePlanner, CutoverGate | Loop MCP. Preserve PR #38–41 and tests; existing shadow/non-authoritative states and acceptance gates remain. |
| ChatGptLoopDelegate*, Dispatch*, HostResultBridge, Runner*Contract, RunnerExecutionPlan, RoutePlanner, GateRouter, ResumeStateBuilder, ChatResponse*, ProductLoopPlanner, PromptDispatchService, ConsoleMcpCapabilityMap, related DTOs | Loop MCP candidates, confirm individual imports/callers and contract-only types before transfer. Native primitive implementations stay Console. No blanket src/Service copy. |
| tool/runner-adapter.ps1, runner-daemon.ps1, runner-transport-adapter.ps1, runner-dispatcher.ps1, runner-task-bank-loop.ps1, runner-adopt-current-chat.ps1, runner-scheduled-task.ps1, runner-console-mcp-bridge.* | Mixed legacy orchestration chain, candidate Loop MCP ownership. Preserve exact behavior and lock/receipt semantics during extraction; no concurrent runner. Trace default cmcp shim, queue adoption and scheduled paths. runner-repo-smoke.ps1 has a one-dispatch limit; not proof of active production entrypoint. |
| tool/m5-scheduled-coordinator.mjs, m5-scheduled-state-machine.mjs, m8-vikunja-* | Existing scheduled workflow and task transport integration; map consumer versus scheduling/transport ownership before moving. Do not make direct Vikunjing taskId+prompt delivery depend on Loop MCP. |
| src/State/ChatGptLoopStateReader.php, StateWriter, src/Repository/ChatGptTranscriptRepository.php, var/state, var/transcript | Execution state and evidence custody must follow the run owner; determine whether transcript/history is execution evidence or user presentation. UI can consume read-only summaries. No duplicate write owner. |
| tool/*regression*, fixtures, docs, config/orchestration-* | Move with the behavior being tested; preserve source provenance and existing assertions. Update old migration ledger terminology to this owner map before claiming cutover. |

Mixed seams are confirmed: LoopingCliCommand imports ChatGptLoopM5AtomicDispatchPlanner and runner contracts; dashboard starts bin/cmcp.ps1 worker-once, which calls legacy adoption runner; that runner emits write.browser.chatgpt.chat.adopt_go. Existing queue stores iterations, idempotency key and claimed job state. Direct file moves would break callers.

## State custody and execution

Inventory actual paths, service/launcher references, locked/in-flight run IDs, queue IDs, configured versus remaining budget, chat/target identity, receipt/journal and unresolved outcomes. Current source uses var/chat-queue.json, var/conversation-history.json, var/runner/state/latest.json, var/runner/lock/runner.lock, task-bank/bridge/parity paths and var/state / var/transcript. Environment overrides and actual runtime roots require host verification. Queue intent belongs to Looping; execution budget/cursor/decision belongs to Loop MCP. Freeze one owner when migrating durable state; don't replay pending mutations or infer completion from a submitted prompt. Avoid copying credentials, transient locks or mutable state as Git source.

Console master ff43b7cddeeeab826f7add81b1bb346a95b6f7de still contains LOOPING_OWNED_TOOL_NAMES (27 source entries) and /mcp/looping engine projection in src/engine/mcp-facades.ts. This is a legacy projection, not the approved atomic-only target. Keep canonical handlers and separate connector route/auth compatibility; verify actual published catalog before changing it. See Console docs/repo-facade-topology.md for singular mcp/facade/ packaging precedent.

## Execution order

1. Reconcile both local heads against the pinned remote history; preserve unique commits and inventory installed runtime, queue and state. Do not rename working checkout or reset history.
2. Prepare history-preserving TypeScript Loop MCP extraction in the approved destination repository, using existing TS decision logic and parity tests for PHP-only planners, then change the existing Looping caller seam. Keep current authority until migration acceptance. No dev worktrees; no ZIP.
3. Qualify each repository independently and the request/receipt seam, including exact chat/target, configured/remaining budget, stop/resume, failure/unknown outcomes and verified completion. Preserve existing Console atomics and Submit feature hold (#629). Full boundary qualification currently blocked by Git metadata failure #578.
4. Prepare Loop Facade projection from Console registry with exact schemas and visibility limit; verify live consumer inventory and compatible endpoint/auth separately.
5. Only after source and state custody, acceptance and rollback are proven, perform authorized host path relocation and runtime delivery. Retire legacy orchestration only after actual caller migration. No duplicate active owner.

Implementation destinations for #625/#626/#632/#638/#639/#640 are Loop MCP. Standalone Looping remains the application, not the owner of those workflows. #624 direct Vikunjing transport and #629 feature-only Submit remain separate.

## Stack and identity correction

The old PHP extraction seed `3ce78d33049f4bdc6bfc7d5cd865ce1022e6b55d` is historical evidence only, superseded by `extract/loop-mcp-typescript-seed` (initial commit `5f1819a2f355145b43a94bba40850f53a115e9be`). Never merge either extraction tree into Looping master. Do not blindly rename legacy orchestration PHP classes to Loop* just before their TypeScript migration. Apply Composer identity, namespace, subject prefix, matching paths and references together to retained Looping PHP code, then regenerate autoload/lock metadata and qualify callers. Actual legacy source remains unchanged by this documentation revision.
