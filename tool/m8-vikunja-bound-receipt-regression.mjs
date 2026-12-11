import assert from 'node:assert/strict';
import {execFile} from 'node:child_process';
import {mkdtemp,readdir,rm,writeFile} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {fileURLToPath} from 'node:url';
import {promisify} from 'node:util';
import {claimVikunjaOccurrence} from './m8-vikunja-occurrence-claim.mjs';

const root=await mkdtemp(join(tmpdir(),'m8-vikunja-bound-'));
const file=join(root,'evidence.json');
const cli=fileURLToPath(new URL('./m5-scheduled-cli.mjs',import.meta.url));
const run=promisify(execFile);
const occurrence={
 task:{id:42,done:false,due_date:'2026-11-01T06:30:00Z',repeat_after:86400,repeat_mode:0},
 metadata:{workspace:'fixture',component:'looping',promptRef:'review-digest',
   timeZone:'America/Chicago',outputPolicy:'receipt_only'},
 now:'2026-11-01T08:30:00Z'
};
async function preview(evidence,status,exitCode=0,extra=[]) {
 await writeFile(file,JSON.stringify(evidence));
 let output;
 try {
   output=await run(process.execPath,[cli,'--vikunja-bound-receipt-plan',file,...extra],{timeout:10000});
   assert.equal(exitCode,0);
 } catch(error) {
   assert.equal(error.code,exitCode,error.stderr??error.message);
   output=error;
 }
 const result=JSON.parse(output.stdout||output.stderr);
 assert.equal(result.status,status);
 assert.equal(result.dispatched,false);
 if(exitCode)assert(!Object.hasOwn(result,'commentPlan'));
 return result;
}
try {
 const occurrenceId='vikunja:42:2026-11-01T06:30:00.000Z';
 if(process.platform==='linux') {
   const claim=await claimVikunjaOccurrence(occurrence,root);
   assert.equal(claim.claimed,true);
   assert.equal(claim.occurrenceId,occurrenceId);
   const duplicate=await claimVikunjaOccurrence(occurrence,root);
   assert.equal(duplicate.status,'VIKUNJA_OCCURRENCE_ALREADY_CLAIMED');
 }
 const targetId='a'.repeat(32),leaseFingerprint='b'.repeat(64),promptSha256='c'.repeat(64);
 const chatId='6afa61bc-fad0-83ea-8cb9-cdba1ac0a043',url=`https://chatgpt.com/c/${chatId}`;
 const binding={
   before:{targetId,leaseFingerprint,url:'https://chatgpt.com/',chatId:null,authenticated:true,
      composerLength:0,visibleMessageCount:0,knownChatIds:[]},
   attempt:{occurrenceId,targetId,leaseFingerprint,promptSha256,recorded:true},
   after:{targetId,leaseFingerprint,url,chatId,authenticated:true,firstUserPromptSha256:promptSha256}
 };
 const runner={taskMode:'scheduled_task',maxIterations:1,status:'TASK_BANK_LOOP_COMPLETED',
   completionVerified:false,finalStatus:'TASK_BANK_INTERACTION_BUDGET_EXHAUSTED',
   submittedCount:1,assistantCapturedCount:1,chatId,targetId};
 const input={occurrence,runnerOccurrenceId:occurrenceId,binding,runner};
 const result=await preview(input,'VIKUNJA_BOUND_RECEIPT_PLAN_ONLY');
 assert.equal(result.receipt.occurrenceId,occurrenceId);
 assert.equal(result.receipt.chatUrl,url);
 assert.equal(result.receipt.outcome,'interaction_budget_exhausted');
 assert.equal(result.receipt.verifiedCompleted,false);
 assert.equal(result.writePerformed,false);
 await preview({...input,binding:{...binding,attempt:{...binding.attempt,occurrenceId:'stale'}}},
   'VIKUNJA_BOUND_ATTEMPT_MISMATCH',2);
 await preview({...input,binding:{...binding,after:{...binding.after,leaseFingerprint:'d'.repeat(64)}}},
   'M8_FRESH_TARGET_CHANGED',2);
 for(const changed of [{chatId:'6afa61bc-fad0-83ea-8cb9-cdba1ac0a044'},{targetId:'d'.repeat(32)}])
   await preview({...input,runner:{...runner,...changed}},'VIKUNJA_BOUND_RUNNER_MISMATCH',2);
 await preview(input,'M5_LIVE_CLI_NOT_ADMITTED',2,['--live']);
 assert.equal((await readdir(root)).filter(name=>name.endsWith('.claim')).length,process.platform==='linux'?1:0);
 console.log('M8_VIKUNJA_BOUND_RECEIPT_PASS');
} finally {await rm(root,{recursive:true,force:true});}
