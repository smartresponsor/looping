import assert from 'node:assert/strict';
import {mkdtemp,readFile,readdir,rm,symlink,writeFile} from 'node:fs/promises';
import {createHash} from 'node:crypto';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {executeVikunjaWriteback} from './m8-vikunja-writeback-executor.mjs';
import {claimVikunjaOccurrence} from './m8-vikunja-occurrence-claim.mjs';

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
const makeInput=(ledgerDir,options={})=>{
 const rows=[];
 let calls=0,reads=0;
 return {count:()=>calls,reads:()=>reads,input:{preview,authorId:12,ledgerDir,writeEnabled:true,
   listPages:async task=>{++reads;assert.equal(task,42);return [page([...rows])];},
   postComment:async p=>{
      ++calls;
      assert.equal(p.taskId,42);
      const [name]=(await readdir(ledgerDir)).filter(name=>name.endsWith('.vikunja-post'));
      const record=JSON.parse(await readFile(join(ledgerDir,name),'utf8'));
      assert.equal(record.phase,'attempt_recorded');
      assert.equal(record.occurrenceId,occurrenceId);
      if(!options.noCommit)rows.push({id:23,author:{id:12},comment:p.comment});
      throw Error('synthetic connection loss');
   }
 }};
};
if(process.platform==='linux'){
 const good=await mkdtemp(join(tmpdir(),'m8-post-good-'));
 const missed=await mkdtemp(join(tmpdir(),'m8-post-missed-'));
 const partial=await mkdtemp(join(tmpdir(),'m8-post-partial-'));
 const unclaimed=await mkdtemp(join(tmpdir(),'m8-post-unclaimed-'));
 try {
   const denied=makeInput(unclaimed);
   const claimName=createHash('sha256').update(occurrenceId).digest('hex')+'.claim';
   const claimPath=join(unclaimed,claimName);
   const verifyDenied=async()=>{
     const result=await executeVikunjaWriteback(denied.input);
     assert.equal(result.status,'VIKUNJA_WRITEBACK_COMPLETE_CLAIM_REQUIRED');
     assert.equal(denied.count(),0);
     assert.equal(denied.reads(),0);
     assert(!(await readdir(unclaimed)).some(name=>name.endsWith('.vikunja-post')));
   };
   await verifyDenied();
   await writeFile(claimPath,'',{mode:0o600});
   await verifyDenied();
   await writeFile(claimPath,JSON.stringify({schemaVersion:1,occurrenceId:occurrenceId.replace('42','43')})+'\n');
   await verifyDenied();
   await rm(claimPath);
   for(const path of [good,missed,partial])
     assert.equal((await claimVikunjaOccurrence(occurrence,path)).claimed,true);
   await symlink(join(good,claimName),claimPath);
   await verifyDenied();
   assert.equal((await executeVikunjaWriteback({...denied.input,ledgerDir:join(unclaimed,'absent')})).status,
     'VIKUNJA_WRITEBACK_CLAIM_UNAVAILABLE');
   assert.equal(denied.reads(),0);
   const live=makeInput(good);
   assert.equal((await executeVikunjaWriteback({...live.input,writeEnabled:false})).status,'VIKUNJA_WRITEBACK_DISABLED');
   assert.equal(live.count(),0);
   const results=await Promise.all(Array.from({length:8},()=>executeVikunjaWriteback(live.input)));
   assert.equal(live.count(),1);
   assert.equal(results.filter(x=>x.postAttempted).length,1);
   assert.equal(results.find(x=>x.postAttempted).deliveryConfirmed,true);
   assert(results.every(x=>!x.retryPostAllowed && !x.dispatched));
   const check=await executeVikunjaWriteback(live.input);
   assert.equal(check.commentId,23);
   assert.equal(check.postAttempted,false);
   const lost=makeInput(missed,{noCommit:true});
   const uncertain=await executeVikunjaWriteback(lost.input);
   assert.equal(uncertain.status,'VIKUNJA_WRITEBACK_RECONCILIATION_REQUIRED');
   assert.equal(lost.count(),1);
   const restart=makeInput(missed);
   assert.equal((await executeVikunjaWriteback(restart.input)).status,'VIKUNJA_WRITEBACK_RECONCILIATION_REQUIRED');
   assert.equal(restart.count(),0);
   const key=createHash('sha256').update(occurrenceId).digest('hex');
   await writeFile(join(partial,key+'.vikunja-post'),'');
   const interrupted=makeInput(partial);
   assert.equal((await executeVikunjaWriteback(interrupted.input)).status,'VIKUNJA_WRITEBACK_RECONCILIATION_REQUIRED');
   assert.equal(interrupted.count(),0);
   console.log('M8_VIKUNJA_WRITEBACK_EXECUTOR_PASS');
 } finally {await Promise.all([good,missed,partial,unclaimed].map(path=>rm(path,{recursive:true,force:true})));}
} else {
 assert.equal((await executeVikunjaWriteback({writeEnabled:true})).status,'VIKUNJA_WRITEBACK_PLATFORM_UNSUPPORTED');
 console.log('M8_VIKUNJA_WRITEBACK_EXECUTOR_PLATFORM_DENIAL_PASS');
}
