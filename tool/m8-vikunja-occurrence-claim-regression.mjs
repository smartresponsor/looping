import assert from 'node:assert/strict';
import {execFile} from 'node:child_process';
import {createHash} from 'node:crypto';
import {mkdir,mkdtemp,readFile,readdir,rm,symlink,writeFile} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {promisify} from 'node:util';
import {claimVikunjaOccurrence} from './m8-vikunja-occurrence-claim.mjs';

const snapshot={
  task:{id:42,done:false,due_date:'2026-11-01T06:30:00Z',repeat_after:86400,repeat_mode:0},
  metadata:{workspace:'fixture',component:'looping',promptRef:'review-digest',
    timeZone:'America/Chicago',outputPolicy:'receipt_only'},
  now:'2026-11-01T08:30:00Z'
};
if(process.platform!=='linux'){
  const result=await claimVikunjaOccurrence(snapshot);
  assert.equal(result.status,'VIKUNJA_CLAIM_PLATFORM_UNSUPPORTED');
  assert.equal(result.claimed,false);
  console.log('M8_VIKUNJA_CLAIM_PLATFORM_DENIAL_PASS');
} else {
  const root=await mkdtemp(join(tmpdir(),'m8-vikunja-claim-'));
  const ledger=join(root,'ledger');
  const pathOf=id=>join(ledger,createHash('sha256').update(id).digest('hex')+'.claim');
  const child=promisify(execFile);
  const run=async input=>{
    const source=`import {claimVikunjaOccurrence} from ${JSON.stringify(new URL('./m8-vikunja-occurrence-claim.mjs',import.meta.url).href)};
      console.log(JSON.stringify(await claimVikunjaOccurrence(${JSON.stringify(input)},${JSON.stringify(ledger)})));`;
    const result=await child(process.execPath,['--input-type=module','-e',source],{timeout:15000});
    return JSON.parse(result.stdout);
  };
  try {
    await mkdir(ledger,{mode:0o700});
    const early=await claimVikunjaOccurrence({...snapshot,now:'2026-11-01T06:29:59Z'},ledger);
    assert.equal(early.status,'VIKUNJA_OCCURRENCE_NOT_DUE');
    assert.deepEqual(await readdir(ledger),[]);
    const outcomes=await Promise.all(Array.from({length:8},()=>run(snapshot)));
    assert.equal(outcomes.filter(r=>r.claimed).length,1);
    assert.equal(outcomes.filter(r=>r.status==='VIKUNJA_OCCURRENCE_ALREADY_CLAIMED').length,7);
    assert(outcomes.every(r=>!r.dispatched));
    const [{occurrenceId}]=outcomes;
    assert.deepEqual(JSON.parse(await readFile(pathOf(occurrenceId),'utf8')),{schemaVersion:1,occurrenceId});
    const restart=await run({...snapshot,task:{...snapshot.task,due_date:'2026-11-01T06:30:00.000Z'}});
    assert.equal(restart.claimed,false);
    assert.equal(restart.occurrenceId,occurrenceId);
    const next={...snapshot,task:{...snapshot.task,due_date:'2026-11-01T07:30:00Z'}};
    const nextClaim=await run(next);
    assert.equal(nextClaim.claimed,true);
    assert.notEqual(nextClaim.occurrenceId,occurrenceId);
    const interrupted='vikunja:43:2026-11-01T06:30:00.000Z';
    await writeFile(pathOf(interrupted),'',{flag:'wx',mode:0o600});
    const afterCrash=await run({...snapshot,task:{...snapshot.task,id:43}});
    assert.equal(afterCrash.status,'VIKUNJA_OCCURRENCE_ALREADY_CLAIMED');
    assert.equal(await readFile(pathOf(interrupted),'utf8'),'');
    const link=join(root,'link');
    await symlink(ledger,link);
    await assert.rejects(claimVikunjaOccurrence(snapshot,link));
    const publicDir=join(root,'not-private');
    await mkdir(publicDir,{mode:0o755});
    await assert.rejects(claimVikunjaOccurrence(snapshot,publicDir),/VIKUNJA_CLAIM_LEDGER_INVALID/);
    console.log('M8_VIKUNJA_OCCURRENCE_CLAIM_PASS');
  } finally {await rm(root,{recursive:true,force:true});}
}
