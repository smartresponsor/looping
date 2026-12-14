# Loop MCP — Decision Engine extraction seed

Source custody branch for [MCPEX-20 / Console #641](https://github.com/smartresponsor/console-mcp/issues/641), derived from legacy Looping commit `a8b40189dba76814d37fd1b326434c1e26dc1fb5`. The parent history remains intact, including PRs #38–43. The extraction tree is deliberately restricted to four existing pure decision services, their four existing regression scripts and the source lint helper. No behavior changes to those nine blobs. This is not a production branch and must not be merged into Looping master.

Target repository: smartresponsor/loop-mcp, workspace mcp/loop-mcp. This branch is a staging ref in the existing repository because the destination has not been provisioned. It is not a running MCP server or a complete extraction. Symfony Console 8 / PHP 8.4 manifest, App namespace; dependency lock and actual host composition to be qualified separately. Existing classifiers remain non-authoritative. No dispatcher, queue, daemon, credentials, browser mutation or task state included. No Submit changes.

Source files (exact Git blobs):

- `src/Service/ChatGptLoopActionMarkerRouter.php` — `8002e04ff610d9d59aa841f86f1e443d865b19e3`
- `src/Service/ChatGptLoopSemanticDecisionRouter.php` — `a64a1844b17f62f19f21832006b48a0c0fd7e266`
- `src/Service/ChatGptLoopReplyBackPolicy.php` — `58f36d66c197c1f8105b356e3d4946450794e11b`
- `src/Service/ChatGptLoopShadowDecisionProjector.php` — `47d1046cdebcfeadf842119891eca680347edb36`
- `tool/action-marker-router-regression.php` — `64a6887c5ff701f1e874e37cd5b5fd3971782da3`
- `tool/semantic-decision-router-regression.php` — `7a47a1dc42f90c40347c42eb4e9d92bfd0bb39e6`
- `tool/reply-back-policy-regression.php` — `724b99f62a3c75188b4c291b1069645ff8386d29`
- `tool/shadow-orchestration-regression.php` — `fa27be7fce0fabb41a1e9220b349e4031a8a2adc`
- `tool/lint-php.php` — `5e84d10a3e92b0b8a3d82e42b3b950db8de91c9e`

Run the existing regression scripts via Composer test (or PHP directly with assertions enabled). Independent execution of this extraction tree is pending; earlier full legacy test evidence applies only to matching source blobs. Remaining work: qualify target repo permissions and history custody, install dependencies and lock, integrate remaining orchestration services and request/receipt boundary, preserve active owner and durable state, verify rollback. Standalone Looping continues to own user-facing chat management and configured budgets. Console MCP owns all atomic commands; Loop Facade is a projection of those commands only. Never run this branch as a second orchestrator.
