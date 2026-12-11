import assert from 'node:assert/strict';
import {spawnSync} from 'node:child_process';
import {mkdtemp,rm,writeFile} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {fileURLToPath} from 'node:url';

const root=await mkdtemp(join(tmpdir(),'m8-receipt-'));
const file=join(root,'runner.json');
const cli=fileURLToPath(new URL('./m5-scheduled-cli.mjs',import.meta.url));
const runnerOccurrenceId='vikunja:42:2026-11-01T06:30:00.000Z';
const occurrence={
  task:{id:42,done:false,due_date:'2026-11-01T06:30:00Z',repeat_after:86400,repeat_mode:0},
  metadata:{workspace:'fixture',component:'looping',promptRef:'review-digest',
    timeZone:'America/Chicago',outputPolicy:'receipt_only'},
  now:'2026-11-01T08:30:00Z'
};
const runner={taskMode:'scheduled_task',maxIterations:1,status:'TASK_BANK_LOOP_COMPLETED',
  completionVerified:false,finalStatus:'M3_ACCEPTANCE_PASS',submittedCount:1,assistantCapturedCount:1,
  chatId:'6AFA61BC-FAD0-83EA-8CB9-CDba1ac0a043',initialPrompt:'UNSHARED_PROMPT',
  acceptanceArtifactPath:'/private/run.json',lastAssistantText:'UNSHARED_ANSWER'};
const input={occurrence,runnerOccurrenceId,runner};
async function check(snapshot,status,code=0,extra=[]){
  await writeFile(file,JSON.stringify(snapshot));
  const r=spawnSync(process.execPath,[cli,'--vikunja-receipt-plan',file,...extra],{encoding:'utf8',timeout:10000});
  assert.equal(r.status,code,r.error?.message??r.stderr??r.stdout);
  const text=r.stdout||r.stderr;
  const data=JSON.parse(text);
  assert.equal(data.status,status);
  assert.equal(data.dispatched,false);
  assert(!/UNSHARED_|\/private\/run|review-digest/.test(text));
  return data;
}
try {
  const status='VIKUNJA_RECEIPT_PLAN_ONLY';
  const capture=await check(input,status);
  assert.equal(capture.receipt.outcome,'captured_unverified');
  assert.equal(capture.receipt.verifiedCompleted,false);
  assert.equal(capture.writePerformed,false);
  assert.equal(capture.commentPlan.taskId,42);
  assert.equal(capture.receipt.chatUrl,'https://chatgpt.com/c/6afa61bc-fad0-83ea-8cb9-cdba1ac0a043');
  assert(!Object.hasOwn(capture.commentPlan,'done'));
  assert.deepEqual(await check(input,status),capture);
  const withRunner=changes=>({...input,runner:{...runner,...changes}});
  const submit=await check(withRunner({assistantCapturedCount:0}),status);
  assert.equal(submit.receipt.outcome,'submitted_only');
  const budget=await check(withRunner({executionStopReason:'TASK_BANK_INTERACTION_BUDGET_EXHAUSTED'}),status);
  assert.equal(budget.receipt.outcome,'interaction_budget_exhausted');
  assert.equal(budget.receipt.answerCaptured,true);
  assert.equal(budget.receipt.verifiedCompleted,false);
  const failed=await check(withRunner({status:'TASK_BANK_LOOP_FAILED',finalStatus:'UNSHARED_SECRET',
    assistantCapturedCount:0,submittedCount:0}),status);
  assert.equal(failed.receipt.errorCode,'RUNNER_FAILED_UNVERIFIED');
  assert.equal(failed.receipt.chatUrl,null);
  const timeout=await check(withRunner({status:'TASK_BANK_LOOP_FAILED',finalStatus:'ANSWER_CAPTURE_OBSERVATION_WINDOW_EXPIRED',
    assistantCapturedCount:0}),status);
  assert.equal(timeout.receipt.errorCode,'ANSWER_CAPTURE_OBSERVATION_WINDOW_EXPIRED');
  for(const changes of [{completionVerified:true},{chatId:'https://example.com/'},{submittedCount:0},
    {maxIterations:2},{taskMode:'smoke'},{chatId:null}]){
    await check(withRunner(changes),'VIKUNJA_RECEIPT_RUNNER_INVALID',2);
  }
  await check({...input,runnerOccurrenceId:'vikunja:43:2026-11-01T06:30:00.000Z'},'VIKUNJA_RECEIPT_OCCURRENCE_MISMATCH',2);
  await check(input,'M5_LIVE_CLI_NOT_ADMITTED',2,['--live']);
  console.log('M8_VIKUNJA_RECEIPT_PLAN_PASS');
} finally {await rm(root,{recursive:true,force:true});}
