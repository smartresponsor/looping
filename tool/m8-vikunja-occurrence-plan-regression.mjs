import assert from 'node:assert/strict';
import {spawnSync} from 'node:child_process';
import {mkdtemp,rm,writeFile} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {fileURLToPath} from 'node:url';

const root=await mkdtemp(join(tmpdir(),'m8-vikunja-plan-'));
const file=join(root,'snapshot.json');
const cli=fileURLToPath(new URL('./m5-scheduled-cli.mjs',import.meta.url));
const task={id:42,done:false,due_date:'2026-11-01T06:30:00Z',repeat_after:86400,repeat_mode:0};
const metadata={workspace:'fixture',component:'looping',promptRef:'review-digest',
  timeZone:'America/Chicago',outputPolicy:'receipt_only'};
const now='2026-11-01T06:30:00Z';
async function check(input,status,code=0,args=['--vikunja-plan',file]){
  await writeFile(file,JSON.stringify(input));
  const result=spawnSync(process.execPath,[cli,...args],{encoding:'utf8',timeout:10000});
  assert.equal(result.status,code,result.error?.message??result.stderr??result.stdout);
  const data=JSON.parse(result.stdout||result.stderr);
  assert.equal(data.status,status);
  assert.equal(data.dispatched,false);
  return data;
}
try {
  const snapshot={task,metadata,now};
  const first=await check(snapshot,'VIKUNJA_OCCURRENCE_PLAN_ONLY');
  assert.equal(first.occurrenceId,'vikunja:42:2026-11-01T06:30:00.000Z');
  assert.equal(first.budget,1);
  assert.equal(first.recurrence.repeatAfterSeconds,86400);
  const refreshed=await check({...snapshot,now:'2026-11-01T08:30:00Z',
    task:{...task,due_date:'2026-11-01T06:30:00.000Z'}},'VIKUNJA_OCCURRENCE_PLAN_ONLY');
  assert.equal(refreshed.occurrenceId,first.occurrenceId);
  const fallback=await check({...snapshot,now:'2026-11-01T08:30:00Z',
    task:{...task,due_date:'2026-11-01T07:30:00Z'}},'VIKUNJA_OCCURRENCE_PLAN_ONLY');
  assert.notEqual(fallback.occurrenceId,first.occurrenceId);
  await check({...snapshot,now:'2026-11-01T06:29:59Z'},'VIKUNJA_OCCURRENCE_NOT_DUE');
  await check({...snapshot,task:{...task,done:true}},'VIKUNJA_TASK_DONE');
  await check({...snapshot,task:{...task,due_date:'0001-01-01T00:00:00Z'}},'VIKUNJA_TASK_UNSCHEDULED');
  await check({...snapshot,task:{...task,due_date:'2026-02-30T00:00:00Z'}},'VIKUNJA_DUE_DATE_INVALID',2);
  await check({...snapshot,task:{...task,id:'42'}},'VIKUNJA_TASK_INVALID',2);
  await check({...snapshot,task:{...task,repeat_mode:99}},'VIKUNJA_RECURRENCE_INVALID',2);
  await check({...snapshot,now:'local time'},'VIKUNJA_CLOCK_INVALID',2);
  for(const bad of [{command:'node anything'},{workspace:'../other'},{budget:2},{timeZone:'Unknown/Zone'},
    {promptRef:'https://example.com/prompt'},{outputPolicy:'other'}]){
    await check({...snapshot,metadata:{...metadata,...bad}},'VIKUNJA_METADATA_INVALID',2);
  }
  await check(snapshot,'M5_LIVE_CLI_NOT_ADMITTED',2,['--vikunja-plan',file,'--live']);
  await check(snapshot,'M5_CLI_ARGUMENTS_INVALID',2,['--vikunja-plan',file,'--unknown']);
  await check(null,'VIKUNJA_SNAPSHOT_INVALID',2);
  await check({...snapshot,command:'node anything'},'VIKUNJA_SNAPSHOT_INVALID',2);
  const missing=spawnSync(process.execPath,[cli,'--vikunja-plan',join(root,'missing.json')],{encoding:'utf8'});
  assert.equal(missing.status,2);
  assert.equal(JSON.parse(missing.stdout).status,'VIKUNJA_SNAPSHOT_INVALID');
  console.log('M8_VIKUNJA_OCCURRENCE_PLAN_PASS');
} finally {await rm(root,{recursive:true,force:true});}
