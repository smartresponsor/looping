import assert from 'node:assert/strict';
import {spawnSync} from 'node:child_process';
import {mkdir,mkdtemp,readFile,rm,writeFile} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {createHash} from 'node:crypto';
import {runScheduledM5,inspectScheduledM5} from './m5-scheduled-coordinator.mjs';
import {buildScheduledM5Identity,plannedM5Actions,applyM5Observation} from './m5-scheduled-state-machine.mjs';
const prompt='M5 isolated smoke';
const identity={occurrenceId:'m5:fixture:001',chatId:'6afa61bc-fad0-83ea-8cb9-cdba1ac0a043',
 targetId:'F60B5DBF7304A27AD7D4DDC05FDE5E03',ports:[9224]};
const hash=createHash('sha256').update(prompt).digest('hex');
const root=await mkdtemp(join(tmpdir(),'m5-coordinator-'));
function adapter({ambiguous=false,wrongTarget=false,noCapture=false,badPreflight=false,badCapture=false,badSettle=false}={}) {
 const calls=[];
 const invoke=async(name,args)=>{
  calls.push(name);
  if(name==='read_.browser.chatgpt.composer.preflight')return {ok:true,
   selected:{id:badPreflight?42:wrongTarget?'F'.repeat(32):identity.targetId,chat_id:identity.chatId},
   auth_state:{authenticated:true},composer:{textLength:0}};
  if(name==='write.browser.session.input.draft')return {ok:true,draft_hash:hash,draft_length:prompt.length};
  if(name==='write.browser.session.submit')return ambiguous?
   {ok:false,status:'SESSION_SUBMIT_NOT_CONFIRMED'}:{ok:true,submitted:true};
  if(name==='read_.browser.chatgpt.message.capture')return noCapture?{ok:true,status:'MESSAGES_CAPTURED',messages:[]}:
   {ok:true,status:'MESSAGES_CAPTURED',selected:{id:identity.targetId,chat_id:identity.chatId},
    binding:{chatId:badCapture?42:identity.chatId},messages:[
      {role:'user',text:prompt},{role:'assistant',text:'M5_SMOKE_OK',responseComplete:true}]};
  if(name==='read_.browser.chatgpt.answer.settle')return {ok:true,status:'ANSWER_STABLE',
   settled:true,ready_for_gate:true,
   selected:{id:identity.targetId,chat_id:identity.chatId},
   binding:{chatId:badSettle?42:identity.chatId},
   messages:[{role:'user',text:prompt},{role:'assistant',text:'M5_SMOKE_OK'}],
   latest_assistant:{role:'assistant',text:'M5_SMOKE_OK'}};
  throw Error('Unexpected tool '+name);
 };
 return {calls,invoke};
}
try{
 const denied=adapter();
 const closed=await runScheduledM5({stateDir:join(root,'closed'),identity,prompt,invoke:denied.invoke});
 assert.equal(closed.status,'M5_SCHEDULED_CUTOVER_OR_LEASE_REQUIRED');
 assert.deepEqual(denied.calls,[]);
 const wrong=adapter({wrongTarget:true});
 const rejected=await runScheduledM5({stateDir:join(root,'wrong'),identity,prompt,invoke:wrong.invoke,cutoverEnabled:true,leaseVerified:true});
 assert.equal(rejected.status,'M5_SCHEDULED_PREFLIGHT_REJECTED');
 assert.equal(wrong.calls.includes('write.browser.session.submit'),false);
 const malformedPreflight=adapter({badPreflight:true});
 const malformed=await runScheduledM5({stateDir:join(root,'malformed-preflight'),identity,prompt,
  invoke:malformedPreflight.invoke,cutoverEnabled:true,leaseVerified:true});
 assert.equal(malformed.status,'M5_SCHEDULED_PREFLIGHT_REJECTED');
 assert.deepEqual(malformedPreflight.calls,['read_.browser.chatgpt.composer.preflight']);
 for (const option of ['badCapture','badSettle']) {
  const bad=adapter({ambiguous:true,[option]:true});
  const stateDir=join(root,option);
  const result=await runScheduledM5({stateDir,identity,prompt,invoke:bad.invoke,cutoverEnabled:true,leaseVerified:true});
  assert.equal(result.status,'M5_RECONCILIATION_REQUIRED');
  assert.equal((await inspectScheduledM5(result.path)).state.stage,'NEEDS_RECONCILIATION');
  assert.equal((await runScheduledM5({stateDir,identity,prompt,invoke:bad.invoke,
   cutoverEnabled:true,leaseVerified:true})).status,'M5_SCHEDULED_OCCURRENCE_ALREADY_CLAIMED');
  assert.equal(bad.calls.filter(n=>n==='write.browser.session.submit').length,1);
 }
 // A previous process can leave its temp file behind and the OS can reuse its PID.
 const staleDir=join(root,'stale-temp');
 await mkdir(staleDir);
 const statePath=join(staleDir,createHash('sha256').update(identity.occurrenceId).digest('hex')+'.json');
 const stalePath=statePath+'.'+process.pid+'.tmp';
 await writeFile(stalePath,'interrupted state update');
 const contenders=Array.from({length:8},()=>adapter());
 const outcomes=await Promise.all(contenders.map(({invoke})=>runScheduledM5({
  stateDir:staleDir,identity,prompt,invoke,cutoverEnabled:true,leaseVerified:true
 })));
 assert.equal(outcomes.filter(r=>r.status==='M5_SCHEDULED_OCCURRENCE_ALREADY_CLAIMED').length,7);
 assert.equal(outcomes.filter(r=>r.status==='M5_CAPTURE_READY_FOR_INDEPENDENT_VERIFIER').length,1);
 assert.equal(contenders.flatMap(a=>a.calls).filter(n=>n==='write.browser.session.submit').length,1);
 assert.equal((await inspectScheduledM5(statePath)).state.stage,'CAPTURED');
 assert.equal(await readFile(stalePath,'utf8'),'interrupted state update');
 // Simulate losing the process at the external submit boundary; a new process must not retry.
 const crashDir=join(root,'submit-crash');
 const child=spawnSync(process.execPath,['--input-type=module','-e',`
  import {runScheduledM5} from ${JSON.stringify(new URL('./m5-scheduled-coordinator.mjs',import.meta.url).href)};
  const input=${JSON.stringify({stateDir:crashDir,identity,prompt,cutoverEnabled:true,leaseVerified:true})};
  await runScheduledM5({...input,invoke:async name=>{
   if(name==='read_.browser.chatgpt.composer.preflight')return {ok:true,
    selected:{id:input.identity.targetId,chat_id:input.identity.chatId},
    auth_state:{authenticated:true},composer:{textLength:0}};
   if(name==='write.browser.session.input.draft')return {ok:true,
    draft_hash:${JSON.stringify(hash)},draft_length:input.prompt.length};
   if(name==='write.browser.session.submit')process.exit(73);
   throw Error('Unexpected tool '+name);
  }});
 `],{encoding:'utf8',timeout:10000});
 assert.equal(child.status,73,child.error?.message??child.stderr);
 const restarted=adapter();
 const afterCrash=await runScheduledM5({stateDir:crashDir,identity,prompt,invoke:restarted.invoke,
  cutoverEnabled:true,leaseVerified:true});
 assert.equal(afterCrash.status,'M5_SCHEDULED_OCCURRENCE_ALREADY_CLAIMED');
 assert.deepEqual(restarted.calls,[]);
 const crashReceipt=await inspectScheduledM5(join(crashDir,createHash('sha256').update(identity.occurrenceId).digest('hex')+'.json'));
 assert.equal(crashReceipt.state.stage,'SUBMIT_OUTCOME_UNKNOWN');
 assert.equal(crashReceipt.state.submitAttemptRecorded,true);
 assert.equal(crashReceipt.policy.retrySubmitAllowed,false);
 const ok=adapter({ambiguous:true});
 const successful=await runScheduledM5({stateDir:join(root,'ok'),identity,prompt,invoke:ok.invoke,cutoverEnabled:true,leaseVerified:true});
 assert.equal(successful.status,'M5_CAPTURE_READY_FOR_INDEPENDENT_VERIFIER');
 assert.equal(successful.verifiedCompleted,false);
 assert.equal(ok.calls.filter(n=>n==='write.browser.session.submit').length,1);
 const stored=await inspectScheduledM5(successful.path);
 assert.equal(stored.state.stage,'CAPTURED');
 assert.equal(stored.policy.retrySubmitAllowed,false);
 assert.equal(stored.policy.verifiedCompleted,false);
 const replay=await runScheduledM5({stateDir:join(root,'ok'),identity,prompt,invoke:ok.invoke,cutoverEnabled:true,leaseVerified:true});
 assert.equal(replay.status,'M5_SCHEDULED_OCCURRENCE_ALREADY_CLAIMED');
 assert.equal(ok.calls.filter(n=>n==='write.browser.session.submit').length,1);
 const uncertain=adapter({ambiguous:true,noCapture:true});
 const unknown=await runScheduledM5({stateDir:join(root,'unknown'),identity,prompt,invoke:uncertain.invoke,cutoverEnabled:true,leaseVerified:true});
 assert.equal(unknown.status,'M5_RECONCILIATION_REQUIRED');
 assert.equal(unknown.submitRetryAllowed,false);
 assert.deepEqual((await inspectScheduledM5(unknown.path)).policy.allowedTools,['read_.browser.chatgpt.message.capture','read_.browser.chatgpt.answer.settle']);
 const state={schemaVersion:1,identity:buildScheduledM5Identity({...identity,prompt}),
   stage:'SUBMIT_OUTCOME_UNKNOWN',sequence:2,submitAttemptRecorded:true};
 assert.throws(()=>applyM5Observation(state,{type:'submit_dispatched',...identity}),/M5_DUPLICATE_SUBMISSION_FORBIDDEN/);
 for(const bad of [{targetId:0},{chatId:{}},{chatId:null}])
  assert.throws(()=>applyM5Observation(state,{...identity,...bad,type:'reconciliation_inconclusive'}),/M5_SCHEDULED_IDENTITY_CHANGED/);
 for(const bad of [
 {...identity,ports:[9223]}, {...identity,targetId:'invalid'},
 {...identity,chatId:'invalid'}])assert.throws(()=>buildScheduledM5Identity({...bad,prompt}),/M5_SCHEDULED_IDENTITY_REJECTED/);
 assert.equal((await readFile(successful.path,'utf8')).includes('M5_SMOKE_OK'),false);
 console.log('M5_SCHEDULED_COORDINATOR_RECONCILIATION_PASS');
}finally{await rm(root,{recursive:true,force:true});}
