import {legacyRunnerAdmitted,retirementStatus} from "./legacy-orchestration-admission.mjs";
import {createHash} from 'node:crypto';
import {constants} from 'node:fs';
import {lstat,open} from 'node:fs/promises';
import {isAbsolute,join} from 'node:path';
import {planVikunjaOccurrence} from './m8-vikunja-occurrence-plan.mjs';

const markerName=occurrenceId=>createHash('sha256').update(occurrenceId).digest('hex')+'.claim';
const markerContent=occurrenceId=>JSON.stringify({schemaVersion:1,occurrenceId})+'\n';

async function openPrivateLedger(ledgerDir) {
  if(typeof ledgerDir!=='string' || !isAbsolute(ledgerDir))
    throw Error('VIKUNJA_CLAIM_LEDGER_INVALID');
  const dir=await open(ledgerDir,constants.O_RDONLY|constants.O_DIRECTORY|constants.O_NOFOLLOW);
  try {
    const stat=await dir.stat();
    if(stat.uid!==process.geteuid() || (stat.mode&0o777)!==0o700)
      throw Error('VIKUNJA_CLAIM_LEDGER_INVALID');
    return dir;
  } catch(error) {
    await dir.close();
    throw error;
  }
}

// Observe only whether a marker exists. Even an empty marker or symlink blocks.
// The path must remain stable in its trusted parent, as for the actual claim.
// An absent marker is not a reservation or evidence that a later claim can win.
export async function inspectVikunjaClaims(occurrenceIds, ledgerDir) {
  if(process.platform!=='linux')throw Error('VIKUNJA_CLAIM_PLATFORM_UNSUPPORTED');
  const dir=await openPrivateLedger(ledgerDir);
  try {
    const original=await dir.stat();
    const present=new Set();
    for(const occurrenceId of occurrenceIds) {
      try {
        await lstat(join(ledgerDir,markerName(occurrenceId)));
        present.add(occurrenceId);
      } catch(error) {
        if(error?.code!=='ENOENT')throw error;
      }
    }
    const final=await lstat(ledgerDir);
    if(!final.isDirectory() || final.dev!==original.dev || final.ino!==original.ino ||
        final.uid!==original.uid || (final.mode&0o777)!==0o700)
      throw Error('VIKUNJA_CLAIM_LEDGER_INVALID');
    return present;
  } finally {await dir.close();}
}

// A reservation marker alone does not authenticate an actual browser run.
// Unlike the duplicate gate, writeback requires complete, exact marker bytes.
export async function hasCompleteVikunjaClaim(occurrenceId, ledgerDir) {
  if(process.platform!=='linux')return false;
  const dir=await openPrivateLedger(ledgerDir);
  try {
    let file;
    try {
      file=await open(join(ledgerDir,markerName(occurrenceId)),
        constants.O_RDONLY|constants.O_NOFOLLOW|constants.O_NONBLOCK);
    } catch(error) {
      if(error?.code==='ENOENT' || error?.code==='ELOOP')return false;
      throw error;
    }
    try {
      const expected=Buffer.from(markerContent(occurrenceId));
      const stat=await file.stat();
      if(!stat.isFile() || stat.uid!==process.geteuid() || (stat.mode&0o7777)!==0o600 ||
          stat.nlink!==1 || stat.size!==expected.length)return false;
      const observed=Buffer.alloc(expected.length+1);
      let length=0;
      while(length<observed.length) {
        const {bytesRead}=await file.read(observed,length,observed.length-length,length);
        if(bytesRead===0)break;
        length+=bytesRead;
      }
      return observed.subarray(0,length).equals(expected);
    } finally {await file.close();}
  } finally {await dir.close();}
}

// Offline local claim primitive only. The caller must provision a stable,
// private ledger on one local Linux filesystem before use. No live adapter.
export async function claimVikunjaOccurrence(snapshot, ledgerDir) {
  if(!legacyRunnerAdmitted())return {ok:false,status:retirementStatus,claimed:false,dispatched:false};
  const plan=planVikunjaOccurrence(snapshot);
  if(plan.status!=='VIKUNJA_OCCURRENCE_PLAN_ONLY')return {...plan,claimed:false};
  const base={occurrenceId:plan.occurrenceId,dispatched:false};
  if(process.platform!=='linux')return {...base,ok:false,claimed:false,status:'VIKUNJA_CLAIM_PLATFORM_UNSUPPORTED'};
  const dir=await openPrivateLedger(ledgerDir);
  try {
    const name=markerName(plan.occurrenceId);
    let claim;
    try {claim=await open(join(ledgerDir,name),'wx',0o600);}
    catch(error){
      if(error?.code==='EEXIST')
        return {...base,ok:true,claimed:false,status:'VIKUNJA_OCCURRENCE_ALREADY_CLAIMED'};
      throw error;
    }
    // Existence blocks another claim even if the writer exits before the
    // record is complete. Never remove or reissue an ambiguous claim here.
    try {
      await claim.writeFile(markerContent(plan.occurrenceId));
      await claim.sync();
    } finally {await claim.close();}
    await dir.sync();
    return {...base,ok:true,claimed:true,status:'VIKUNJA_OCCURRENCE_CLAIMED'};
  } finally {await dir.close();}
}
