import {createHash} from 'node:crypto';
import {constants} from 'node:fs';
import {open} from 'node:fs/promises';
import {isAbsolute,join} from 'node:path';
import {planVikunjaOccurrence} from './m8-vikunja-occurrence-plan.mjs';

// Offline local claim primitive only. The caller must provision a stable,
// private ledger on one local Linux filesystem before use. No live adapter.
export async function claimVikunjaOccurrence(snapshot, ledgerDir) {
  const plan=planVikunjaOccurrence(snapshot);
  if(plan.status!=='VIKUNJA_OCCURRENCE_PLAN_ONLY')return {...plan,claimed:false};
  const base={occurrenceId:plan.occurrenceId,dispatched:false};
  if(process.platform!=='linux')return {...base,ok:false,claimed:false,status:'VIKUNJA_CLAIM_PLATFORM_UNSUPPORTED'};
  if(typeof ledgerDir!=='string' || !isAbsolute(ledgerDir))
    throw Error('VIKUNJA_CLAIM_LEDGER_INVALID');
  const dir=await open(ledgerDir,constants.O_RDONLY|constants.O_DIRECTORY|constants.O_NOFOLLOW);
  try {
    const stat=await dir.stat();
    if(stat.uid!==process.geteuid() || (stat.mode&0o777)!==0o700)
      throw Error('VIKUNJA_CLAIM_LEDGER_INVALID');
    const name=createHash('sha256').update(plan.occurrenceId).digest('hex')+'.claim';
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
      await claim.writeFile(JSON.stringify({schemaVersion:1,occurrenceId:plan.occurrenceId})+'\n');
      await claim.sync();
    } finally {await claim.close();}
    await dir.sync();
    return {...base,ok:true,claimed:true,status:'VIKUNJA_OCCURRENCE_CLAIMED'};
  } finally {await dir.close();}
}
