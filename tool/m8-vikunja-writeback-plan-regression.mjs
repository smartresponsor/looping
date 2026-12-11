import assert from 'node:assert/strict';
import {planVikunjaWriteback} from './m8-vikunja-writeback-plan.mjs';

const occurrenceId='vikunja:42:2026-11-01T06:30:00.000Z';
const occurrence={
 task:{id:42,done:false,due_date:'2026-11-01T06:30:00Z',repeat_after:86400,repeat_mode:0},
 metadata:{workspace:'fixture',component:'looping',promptRef:'review-digest',
   timeZone:'America/Chicago',outputPolicy:'receipt_only'},now:'2026-11-01T08:30:00Z'
};
const targetId='a'.repeat(32),leaseFingerprint='b'.repeat(64),promptSha256='c'.repeat(64);
const chatId='6afa61bc-fad0-83ea-8cb9-cdba1ac0a043',url=`https://chatgpt.com/c/${chatId}`;
const binding={
 before:{targetId,leaseFingerprint,url:'https://chatgpt.com/',chatId:null,authenticated:true,
   composerLength:0,visibleMessageCount:0,knownChatIds:[]},
 attempt:{occurrenceId,targetId,leaseFingerprint,promptSha256,recorded:true},
 after:{targetId,leaseFingerprint,url,chatId,authenticated:true,firstUserPromptSha256:promptSha256}
};
const preview={occurrence,runnerOccurrenceId:occurrenceId,binding,
 runner:{taskMode:'scheduled_task',maxIterations:1,status:'TASK_BANK_LOOP_COMPLETED',
 completionVerified:false,finalStatus:'TASK_BANK_INTERACTION_BUDGET_EXHAUSTED',
 submittedCount:1,assistantCapturedCount:1,chatId,targetId}};
const page=(items=[],total=items.length,total_pages=1,index=1)=>({page:index,items,total,total_pages});
const base={taskId:42,authorId:12,pages:[page()]};
function expect(overrides,status){
 const actual=planVikunjaWriteback({preview,observation:{...base,...overrides}});
 assert.equal(actual.status,status);
 assert.equal(actual.dispatched,false);
 assert.equal(actual.writePerformed,false);
 assert.equal(actual.retryPostAllowed,false);
 if(status!=='VIKUNJA_WRITEBACK_PREVIEW_ONLY')assert(!Object.hasOwn(actual,'postPlan'));
 return actual;
}
const {initialJournal}=expect({},'VIKUNJA_WRITEBACK_JOURNAL_REQUIRED');
const first=expect({attempt:initialJournal},'VIKUNJA_WRITEBACK_PREVIEW_ONLY');
assert.equal(first.postPlan.taskId,42);
assert.equal(first.recordBeforePost.phase,'attempt_recorded');
assert.deepEqual(expect({attempt:initialJournal},'VIKUNJA_WRITEBACK_PREVIEW_ONLY'),first);
const attempt=first.recordBeforePost;
expect({attempt},'VIKUNJA_WRITEBACK_RECONCILIATION_REQUIRED');
const own={id:23,author:{id:12},comment:first.postPlan.comment};
const other={...own,id:24,author:{id:77}};
assert.equal(expect({attempt,pages:[page([other],2,2),page([own],2,2,2)]},
 'VIKUNJA_WRITEBACK_ALREADY_OBSERVED').commentId,23);
// Fixture reproduces the Markdown conversion observed on a dedicated Vikunja test task.
const roundTrip=own.comment.replace('interaction_budget_exhausted','interaction\\_budget\\_exhausted')
 .replace('Chat: '+url,`Chat: [${url}](${url})`);
assert.equal(expect({attempt,pages:[page([{...own,comment:roundTrip}])]},
 'VIKUNJA_WRITEBACK_ALREADY_OBSERVED').commentId,23);
const wrongLink=roundTrip.replace(`](${url})`,'](https://example.org/)');
expect({attempt,pages:[page([{...own,comment:wrongLink}])]},'VIKUNJA_WRITEBACK_CONFLICT');
expect({attempt,pages:[page([other])]},'VIKUNJA_WRITEBACK_RECONCILIATION_REQUIRED');
expect({attempt,pages:[page([own],2,2)]},'VIKUNJA_WRITEBACK_READBACK_INCOMPLETE');
expect({attempt,pages:[page([own],2,2),page([own],2,2,2)]},'VIKUNJA_WRITEBACK_READBACK_INCOMPLETE');
expect({attempt,pages:[page([own,{...own,id:25}])]},'VIKUNJA_WRITEBACK_CONFLICT');
expect({attempt,pages:[page([{...own,comment:own.comment+' tampered'}])]},'VIKUNJA_WRITEBACK_CONFLICT');
expect({taskId:43,attempt},'VIKUNJA_WRITEBACK_SCOPE_MISMATCH');
expect({attempt:{...attempt,receiptKey:'wrong'}},'VIKUNJA_WRITEBACK_JOURNAL_UNBOUND');
console.log('M8_VIKUNJA_WRITEBACK_PLAN_PASS');
