import {legacyRunnerAdmitted,retirementStatus} from "./legacy-orchestration-admission.mjs";
import {createHash} from 'node:crypto';
import {constants} from 'node:fs';
import {open} from 'node:fs/promises';
import {isAbsolute,join} from 'node:path';
import {planBoundVikunjaReceipt} from './m8-vikunja-receipt-plan.mjs';
import {planVikunjaWriteback} from './m8-vikunja-writeback-plan.mjs';
import {hasCompleteVikunjaClaim} from './m8-vikunja-occurrence-claim.mjs';

async function reservePost(ledgerDir,attempt) {
  if(typeof ledgerDir!=='string' || !isAbsolute(ledgerDir))throw Error('VIKUNJA_WRITEBACK_LEDGER_INVALID');
  const dir=await open(ledgerDir,constants.O_RDONLY|constants.O_DIRECTORY|constants.O_NOFOLLOW);
  try {
    const stat=await dir.stat();
    if(stat.uid!==process.geteuid() || (stat.mode&0o777)!==0o700)throw Error('VIKUNJA_WRITEBACK_LEDGER_INVALID');
    const key=createHash('sha256').update(attempt.occurrenceId,'utf8').digest('hex');
    let file;
    try {file=await open(join(ledgerDir,key+'.vikunja-post'),'wx',0o600);}
    catch(error){if(error?.code==='EEXIST')return false;throw error;}
    // Keep even incomplete journal records: they must never enable another POST.
    try {await file.writeFile(JSON.stringify(attempt)+'\n');await file.sync();}
    finally {await file.close();}
    await dir.sync();
    return true;
  } finally {await dir.close();}
}

// Unwired adapter boundary. Its caller must authenticate both callbacks,
// authorize the task audience and supply one stable private ledger per instance.
export async function executeVikunjaWriteback({
  preview,authorId,ledgerDir,listPages,postComment,writeEnabled=false
}={}) {
  let postAttempted=false;
  const finish=(status,details={})=>({
    status,postAttempted,deliveryConfirmed:false,retryPostAllowed:false,dispatched:false,...details
  });
  if(!legacyRunnerAdmitted())return finish(retirementStatus);
  if(writeEnabled!==true)return finish('VIKUNJA_WRITEBACK_DISABLED');
  if(process.platform!=='linux')return finish('VIKUNJA_WRITEBACK_PLATFORM_UNSUPPORTED');
  if(!Number.isSafeInteger(authorId) || authorId<=0 ||
    typeof listPages!=='function' || typeof postComment!=='function')
    return finish('VIKUNJA_WRITEBACK_ADAPTER_INVALID');
  const bound=planBoundVikunjaReceipt(preview);
  if(!bound.ok)return finish(bound.status);
  const {taskId,occurrenceId}=bound.receipt;
  try {
    if(!await hasCompleteVikunjaClaim(occurrenceId,ledgerDir))
      return finish('VIKUNJA_WRITEBACK_COMPLETE_CLAIM_REQUIRED');
  } catch {return finish('VIKUNJA_WRITEBACK_CLAIM_UNAVAILABLE');}
  const inspect=async attempt=>{
    const pages=await listPages(taskId);
    return planVikunjaWriteback({preview,observation:{taskId,authorId,pages,attempt}});
  };
  const observed=plan=>finish(plan.status,{deliveryConfirmed:true,commentId:plan.commentId});
  let initialPages;
  try {initialPages=await listPages(taskId);}
  catch {return finish('VIKUNJA_WRITEBACK_READBACK_UNAVAILABLE');}
  const first=planVikunjaWriteback({preview,observation:{taskId,authorId,pages:initialPages}});
  if(first.status==='VIKUNJA_WRITEBACK_ALREADY_OBSERVED')return observed(first);
  if(first.status!=='VIKUNJA_WRITEBACK_JOURNAL_REQUIRED')return finish(first.status);

  // Reuse the first snapshot semantics without introducing another read/plan race.
  const attempt={...first.initialJournal,phase:'attempt_recorded'};
  const recover=async()=>{
    try {
      const readback=await inspect(attempt);
      if(readback.status==='VIKUNJA_WRITEBACK_ALREADY_OBSERVED')return observed(readback);
      if(readback.status==='VIKUNJA_WRITEBACK_CONFLICT')return finish(readback.status);
    } catch { /* An unavailable readback does not reopen the POST. */ }
    return finish('VIKUNJA_WRITEBACK_RECONCILIATION_REQUIRED');
  };
  const plan=planVikunjaWriteback({
    preview,observation:{taskId,authorId,pages:initialPages,attempt:first.initialJournal}
  });
  if(plan.status!=='VIKUNJA_WRITEBACK_PREVIEW_ONLY')return finish(plan.status);
  let reserved;
  try {reserved=await reservePost(ledgerDir,plan.recordBeforePost);}
  catch{return finish('VIKUNJA_WRITEBACK_JOURNAL_UNAVAILABLE');}
  if(!reserved)return recover();
  postAttempted=true;
  try {await postComment(plan.postPlan);}
  catch { /* Lost response is reconciled by readback, never by another POST. */ }
  return recover();
}
