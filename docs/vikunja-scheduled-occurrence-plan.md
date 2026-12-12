# Vikunja scheduled occurrence dry run

For Looping issue #3, the existing offline CLI can validate a local snapshot without
connecting to Vikunja, resolving a prompt, claiming an occurrence, or launching a runner:

```sh
node tool/m5-scheduled-cli.mjs --vikunja-plan snapshot.json
```

Use this shape for a dry-run snapshot. IDs and names below are fixtures.

```json
{
  "task": {
    "id": 42,
    "done": false,
    "due_date": "2026-11-01T06:30:00Z",
    "repeat_after": 86400,
    "repeat_mode": 0
  },
  "metadata": {
    "workspace": "fixture",
    "component": "looping",
    "promptRef": "review-digest",
    "timeZone": "America/Chicago",
    "outputPolicy": "receipt_only"
  },
  "now": "2026-11-01T06:30:00Z"
}
```

Vikunja owns the due timestamp and recurrence. The plan identifies an occurrence
by numeric task ID and canonical UTC due timestamp; the observation time and daylight
saving label are not part of the key. The CLI does not calculate or advance the next
due date and does not mark any task done. Missing due dates on active tasks are
rejected, except Vikunja's zero timestamp, which means unscheduled. Done, unscheduled
and not-yet-due tasks produce distinct no-dispatch results.

Metadata accepts names, not paths, commands, inline prompts or URLs. Budget defaults
to one and this slice accepts only one; the only output policy is receipt-only.
A syntactically valid name is not authorization; a future integration must resolve
names against trusted configuration. The snapshot clock is only for dry runs. Live
invocation, atomic claim integration, approved GUI smoke and receipt writeback remain
separate acceptance work. Every response from the plan reports `dispatched: false`.

Run `node tool/m8-vikunja-occurrence-plan-regression.mjs` to exercise the offline CLI.

## Local claim primitive

The separate `claimVikunjaOccurrence` helper exercises exclusive claims on a
pre-provisioned private Linux ledger. Use one stable directory on a local
filesystem with a trusted parent, owned by the process user and mode 0700; do
not move or replace the directory during use. A claim is synced along with its
directory before success. An existing marker, including an incomplete one, never
grants another claim. A claim is not a dispatch receipt. Do not garbage-collect
markers to retry an ambiguous action or share ledgers across unrelated Vikunja
instances.

Run `node tool/m8-vikunja-occurrence-claim-regression.mjs` for the offline
qualification. The dry-run CLI does not call this helper. No timer, live poller,
runner, or writeback is connected. Multi-host claims and Windows storage are
not qualified.

## Writeback preview

`node tool/m5-scheduled-cli.mjs --vikunja-receipt-plan result.json` takes an
object with `occurrence` (the original planning snapshot),
`runnerOccurrenceId` (the occurrence bound by the observing scheduler), and
`runner` (a one-iteration scheduled task-bank result). This only produces a
proposed comment. It neither calls Vikunja nor changes the task's done flag.

Runner acceptance, submission, answer capture and budget exhaustion do not
prove independently verified completion. The preview deliberately rejects a
claimed verification from the runner; verifier integration is separate. Raw
prompts, answers, error text, and local file paths are not copied. A link is
constructed only from a validated conversation ID when submission was observed.
Caller-supplied fixtures are not authenticated evidence. Before enabling
writeback, a live integration must authenticate the receipt, bind the observed
run and task, and handle uncertain comment delivery without rerunning the task.

The existing scheduled wrapper requires an adopted chat and target. The fresh
conversation path requested in #3 still needs separate qualification; this
preview does not modify the wrapper or native GUI checks.

## Fresh conversation correlation (offline)

The existing scheduled wrapper requires an adopted chat and a pinned target,
and the task-bank scheduled branch explicitly rejects live atomic transport.
Omitting the adopted ID or routing through the legacy combined dispatch would
not safely implement the fresh-chat requirement.

`node tool/m8-fresh-chat-binding-regression.mjs` checks the consumer's offline
correlation step. It requires an authenticated empty composer on a leased
target, evidence of a recorded attempt bound to that target and lease, and a
canonical new conversation with the matching first submitted prompt on the
same target. A previously observed chat, provisional ID, changed tab/lease or
unmatched first prompt does not establish a binding and never permits retry.
This is correlation of fixtures; it does not validate a native lease or prove
either submit or completed work. The native producer still has to prove the
empty target and provide independently observed before/after evidence from
one separately authorized run. No runner or service invokes this module.

## Bound receipt dry run

Use `node tool/m5-scheduled-cli.mjs --vikunja-bound-receipt-plan result.json`
to require fresh-chat binding evidence in addition to the runner result.
Include `binding.before`, `binding.attempt` and `binding.after` observations:
the recorded attempt's occurrence must match the due task and the runner must
report the exact observed chat and target. A mismatch produces no comment
preview. The less strict receipt preview remains a diagnostic for unbound
runner observations, not a writeback interface.

Run `node tool/m8-vikunja-bound-receipt-regression.mjs` for an integrated fixture
from occurrence claim through binding to receipt. It uses no browser or
Vikunja connection. This does not authenticate caller-supplied evidence or
enable a scheduler; native observation and controlled writeback remain open.

## Comment delivery reconciliation

`planVikunjaWriteback` consumes the bound receipt preview input and an
`observation` containing the trusted task ID, expected comment-author ID,
unfiltered Vikunja comment pages, and writeback journal entry. Pages use the
Vikunja `page`, `total`, `total_pages`, and `items` shape, with
`id`, `author.id`, and Markdown `comment` for each item. Duplicate
IDs, incomplete page scans, and missing counts fail closed.

Plan once for the exact occurrence and receipt key. A first POST would require
a serialized writer and a durable attempt record **before** sending.
If a POST response is lost, read all pages and match the expected author's
exact comment. If no match is visible after the attempt, reconcile manually;
do not POST again or rerun the task. Duplicate or changed receipts are
conflicts. The function does not access credentials, call Vikunja, or change
the task status. A future authenticated adapter must check the destination
and audience, preserve the journal, and qualify Markdown round-trip first.

Run `node tool/m8-vikunja-writeback-plan-regression.mjs` for fixture checks.

The optional `executeVikunjaWriteback` boundary is disabled by default and has
no live callers. It needs a trusted, private Linux ledger and injected,
authenticated, audience-checked comment adapters. It reserves one POST per
occurrence using exclusive creation and file/directory sync. Response loss is
handled by readback, not by repeating the call. The adapter must not retry the
POST itself. Do not bypass the journal with a new directory or delete incomplete
records. An operator must reconcile a possibly missing comment before making
any further change. See `tool/m8-vikunja-writeback-executor-regression.mjs` for
concurrent writers and pre-/post-commit failure fixtures.

## Read a single task from Vikunja

For an explicit, read-only check, use Node 22+ and a local operator-owned
configuration file (keep instance details and credentials out of Git):

```json
{
  "apiBase": "https://vikunja.example/api/v1",
  "projectId": 11,
  "taskId": 42,
  "metadata": {
    "workspace": "fixture",
    "component": "looping",
    "promptRef": "review-digest",
    "timeZone": "America/Chicago",
    "outputPolicy": "receipt_only"
  }
}
```

Supply a least-privilege Vikunja token (Tasks / Read One) as
`VIKUNJA_READ_TOKEN` from your secret store and run
`node tool/m8-vikunja-schedule-read.mjs local-config.json`.
See [Vikunja API authentication](https://vikunja.io/docs/api-documentation/).
Use HTTPS except for literal loopback addresses. The CLI makes one explicit
GET, follows no redirects, bounds response size and wait time, and checks
both the returned task and project IDs. It takes the clock from the host
and routing metadata only from the operator's configuration. Task text and
other metadata are ignored. It prints only the projected occurrence or a
bounded error status.

This is a read-only planning entry point, not a poller. It does not claim an
occurrence, start a runner, write comments, or change tasks. Nothing invokes
it automatically. Run `node tool/m8-vikunja-schedule-read-regression.mjs`
for the isolated loopback HTTP qualification.

### Inspect an operator allowlist in one pass

Run `node tool/m8-vikunja-schedule-read.mjs --batch roster.json` with the same
read-only token. The roster is a local operator-owned JSON object. Use one
top-level `apiBase`; put each `taskId`, `projectId`, and its `metadata` (same
shape as above) into the `tasks` array. Per-task endpoint overrides, duplicate
task IDs even across projects, and empty or oversized rosters are rejected
before any request.

One pass reads up to 16 tasks with at most four requests at a time. It uses
one host timestamp as the cutoff for every task, reports per-task statuses
in configured order, and sorts due previews by UTC time then numeric task ID.
If a task cannot be read or validated, the command exits nonzero with statuses
only: a partial due list is never emitted. No pagination or discovery is
performed and the snapshot is not an atomic view of concurrent Vikunja edits.
The pass does not claim, dispatch, retry, or write anything.

Run `node tool/m8-vikunja-schedule-batch-regression.mjs` for the local HTTP tests.

For an operator view that also consults the existing private Linux claim
ledger, run:

```sh
node tool/m8-vikunja-schedule-read.mjs --batch roster.json --ledger /absolute/private/ledger
```

This version shows due tasks with markers as `claimMarker: "present"`
(including interrupted or unreadable marker contents) and excludes those
tasks from the due preview. If the ledger cannot be checked, it returns
nonzero with no due preview. It never reads marker contents or creates
or deletes any files. `not_observed` is a point-in-time observation, not
permission to dispatch or proof that another process has not since won
the claim. Use the same stable, trusted ledger that the actual claimant
would use; a later dispatcher would still need to win the atomic claim
and satisfy the independent target/admission requirements.

The writeback executor uses the **same** stable private ledger as the
occurrence claimant. It requires the exact complete claim record for the
bound receipt before even listing comments. An empty, wrong, or symlinked
marker still prevents a second claim, but does not authorize writeback.
The gate proves only that the expected local record is present. It does not
authenticate browser evidence or replace operator consent, audience checks,
an independently observed new-chat binding, or the one-POST journal.

## Offline fresh-run acceptance fixture

On Linux, run `node tool/m8-vikunja-fresh-run-offline-regression.mjs`.
A disposable loopback fixture simulates a due Vikunja task, an empty composer
and one new chat. Separate processes verify the local occurrence claim, match
the observed target and first prompt, and reconcile a receipt whose HTTP
response was lost after it was stored. A restarted process cannot submit or
post again. A changed target produces no comment even on restart. If no
answer was captured, the receipt says submitted only, not completed.

This qualifies the component handoffs, not a native browser lease or a real
ChatGPT session. It does not enable a timer or remove
`SCHEDULED_ATOMIC_TARGET_TRANSPORT_NOT_ACTIVATED`. For native acceptance use a
dedicated, explicitly authorized test task and one isolated tab, prove its
identity before draft and after submit, and stop without retry on any
ambiguous submit. Do not use the legacy combined command as a substitute.
