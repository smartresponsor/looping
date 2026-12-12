import assert from 'node:assert/strict';
import { execFile } from 'node:child_process';
import { createHash } from 'node:crypto';
import { once } from 'node:events';
import { mkdir, mkdtemp, readdir, rm } from 'node:fs/promises';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';
import { claimVikunjaOccurrence } from './m8-vikunja-occurrence-claim.mjs';
import { readVikunjaSchedule } from './m8-vikunja-schedule-read.mjs';
import { executeVikunjaWriteback } from './m8-vikunja-writeback-executor.mjs';

const task={id:42,done:false,due_date:'2020-01-01T00:00:00Z',repeat_after:86400,repeat_mode:0};
const metadata={workspace:'fixture',component:'looping',promptRef:'fixture',timeZone:'UTC',outputPolicy:'receipt_only'};
const before={targetId:'a'.repeat(32),leaseFingerprint:'b'.repeat(64),url:'https://chatgpt.com/',
  chatId:null,authenticated:true,composerLength:0,visibleMessageCount:0,knownChatIds:[]};
const chatId='6afa61bc-fad0-83ea-8cb9-cdba1ac0a043';
const prompt='Synthetic Looping smoke. Reply with FIXTURE_OK.';
const digest=text=>createHash('sha256').update(text).digest('hex');
const token='fixture-only';
const taskPath='/api/v1/tasks/42', commentPath=taskPath+'/comments';
const exec=promisify(execFile);

async function fixtureChild(origin, ledger, stage) {
  // Child mode is fixture-only. The harness always binds an ephemeral loopback
  // server and subprocesses never talk to a real browser or Vikunja instance.
  assert.match(origin,/^http:\/\/127\.0\.0\.1:[0-9]+$/);
  const config={apiBase:origin+'/api/v1',taskId:42,projectId:11,metadata};
  const request=(path,init)=>fetch(origin+path,{...init,redirect:'error',signal:AbortSignal.timeout(3000)});
  const get=async path=>{
    const res=await request(path);
    assert.equal(res.status,200);
    return res.json();
  };
  const plan=await readVikunjaSchedule(config,token);
  assert.equal(plan.status,'VIKUNJA_OCCURRENCE_PLAN_ONLY');
  const occurrence={task:{...task,due_date:plan.scheduledAt},metadata,now:new Date().toISOString()};
  const attempt={occurrenceId:plan.occurrenceId,targetId:before.targetId,leaseFingerprint:before.leaseFingerprint,
    promptSha256:digest(prompt),recorded:true};
  if(stage==='measure') {
    const claim=await claimVikunjaOccurrence(occurrence,ledger);
    assert.equal(claim.claimed,true);
    assert.equal(claim.occurrenceId,plan.occurrenceId);
    assert.deepEqual(await get('/fixture/before'),before);
    const submit=await request('/fixture/submit',{method:'POST',body:prompt});
    assert.equal(submit.status,204);
  } else {
    assert.equal(stage,'restart');
    const claim=await claimVikunjaOccurrence(occurrence,ledger);
    assert.equal(claim.status,'VIKUNJA_OCCURRENCE_ALREADY_CLAIMED');
  }
  const {after,answer}=await get('/fixture/after');
  assert(answer===null || answer==='FIXTURE_OK');
  const preview={occurrence,runnerOccurrenceId:plan.occurrenceId,binding:{before,after,attempt},
    runner:{taskMode:'scheduled_task',maxIterations:1,status:'TASK_BANK_LOOP_COMPLETED',finalStatus:answer?'ANSWER_CAPTURED':'SUBMISSION_OBSERVED',
      submittedCount:1,assistantCapturedCount:answer?1:0,completionVerified:false,chatId,targetId:before.targetId}};
  return executeVikunjaWriteback({preview,authorId:12,ledgerDir:ledger,writeEnabled:true,
    listPages:()=>get(commentPath),
    postComment:async data=>{
      assert.equal(data.taskId,42);
      await request(commentPath,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(data)});
    }});
}

async function scenario(ledger, variant) {
  const moveTarget=variant==='moved', noAnswer=variant==='no-answer';
  const counters={read:0,before:0,submit:0,after:0,post:0,commentRead:0};
  const rows=[];
  let observedPrompt;
  const reply=(res, value)=>res.writeHead(200,{'Content-Type':'application/json'}).end(JSON.stringify(value));
  const server=createServer(async (req,res)=>{
    try {
      if(req.method==='GET' && req.url===taskPath && req.headers.authorization==='Bearer '+token) {
        counters.read++;
        return reply(res,{...task,project_id:11});
      }
      if(req.method==='GET' && req.url==='/fixture/before') {
        counters.before++;
        return reply(res,before);
      }
      if(req.method==='POST' && req.url==='/fixture/submit') {
        counters.submit++;
        assert.equal(counters.submit,1);
        assert((await readdir(ledger)).some(name=>name.endsWith('.claim')));
        observedPrompt='';
        for await(const chunk of req)observedPrompt+=chunk;
        assert.equal(observedPrompt,prompt);
        return res.writeHead(204).end();
      }
      if(req.method==='GET' && req.url==='/fixture/after' && observedPrompt) {
        counters.after++;
        return reply(res,{answer:noAnswer?null:'FIXTURE_OK',after:{targetId:moveTarget?'d'.repeat(32):before.targetId,leaseFingerprint:before.leaseFingerprint,
          chatId,url:'https://chatgpt.com/c/'+chatId,authenticated:true,firstUserPromptSha256:digest(observedPrompt)}});
      }
      if(req.method==='GET' && req.url===commentPath) {
        counters.commentRead++;
        return reply(res,[{page:1,total:rows.length,total_pages:1,items:rows}]);
      }
      if(req.method==='POST' && req.url===commentPath) {
        counters.post++;
        assert.equal(counters.post,1);
        assert((await readdir(ledger)).some(name=>name.endsWith('.vikunja-post')));
        let json='';
        for await(const chunk of req)json+=chunk;
        const data=JSON.parse(json);
        assert.equal(data.taskId,42);
        assert.match(data.comment,noAnswer?/Outcome: submitted_only/:/Outcome: captured_unverified/);
        assert.match(data.comment,/Completion independently verified: no/);
        rows.push({id:23,author:{id:12},comment:data.comment});
        // Lose the response after the comment is stored.
        return res.destroy();
      }
      res.writeHead(404).end();
    } catch {
      res.writeHead(500).end();
    }
  });
  server.listen(0,'127.0.0.1');
  await once(server,'listening');
  const origin='http://127.0.0.1:'+server.address().port;
  const run=async stage=>{
    const child=fileURLToPath(import.meta.url);
    const {stdout,stderr}=await exec(process.execPath,[child,'--fixture-child',origin,ledger,stage],{timeout:10000});
    assert.equal(stderr,'');
    return JSON.parse(stdout);
  };
  try {
    const first=await run('measure'), second=await run('restart');
    assert.equal(second.postAttempted,false);
    assert.equal(counters.read,2);
    assert.equal(counters.before,1);
    assert.equal(counters.submit,1);
    assert.equal(counters.after,2);
    if(moveTarget) {
      assert.equal(first.status,'M8_FRESH_TARGET_CHANGED');
      assert.equal(second.status,'M8_FRESH_TARGET_CHANGED');
      assert.equal(counters.commentRead,0);
      assert.equal(counters.post,0);
    } else {
      assert.equal(first.postAttempted,true);
      assert.equal(first.deliveryConfirmed,true);
      assert.equal(second.deliveryConfirmed,true);
      assert.equal(first.commentId,23);
      assert.equal(second.commentId,23);
      assert.equal(counters.post,1);
      assert.equal(counters.commentRead,3);
    }
  } finally {
    server.closeAllConnections();
    await new Promise(resolve=>server.close(resolve));
  }
}

if(process.argv[2]==='--fixture-child') {
  assert.equal(process.argv.length,6);
  console.log(JSON.stringify(await fixtureChild(...process.argv.slice(3))));
} else {
  assert.equal(process.argv.length,2);
  const root=await mkdtemp(join(tmpdir(),'looping-offline-fresh-run-'));
  try {
    for(const variant of ['same','moved','no-answer']) {
      const ledger=join(root,variant);
      await mkdir(ledger,{mode:0o700});
      await scenario(ledger,variant);
    }
    console.log('M8_VIKUNJA_OFFLINE_FRESH_RUN_PASS (lost acknowledgement, restart, moved target, missing answer)');
  } finally {await rm(root,{recursive:true,force:true});}
}
