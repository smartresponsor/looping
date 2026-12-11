import {createHash} from 'node:crypto';
import {planBoundVikunjaReceipt} from './m8-vikunja-receipt-plan.mjs';

const id=value=>Number.isSafeInteger(value)&&value>0;
const digest=value=>createHash('sha256').update(value,'utf8').digest('hex');

// Accept a complete, unfiltered comment snapshot. Changing totals, missing
// pages, or duplicate IDs must not be treated as proof of absence.
function completeComments(pages) {
  if(!Array.isArray(pages) || !pages.length)return null;
  const first=pages[0];
  if(!first || !Number.isSafeInteger(first.total) || first.total<0 ||
    !Number.isSafeInteger(first.total_pages) || first.total_pages<0 ||
    pages.length!==Math.max(1,first.total_pages))return null;
  if(first.total_pages===0 && first.total!==0)return null;
  const rows=[],seen=new Set();
  for(let i=0;i<pages.length;i++){
    const page=pages[i];
    if(page?.page!==i+1 || page.total!==first.total || page.total_pages!==first.total_pages ||
      !Array.isArray(page.items))return null;
    for(const row of page.items){
      if(!id(row?.id) || !id(row?.author?.id) || typeof row.comment!=='string' || seen.has(row.id))return null;
      seen.add(row.id);
      rows.push(row);
    }
  }
  return rows.length===first.total?rows:null;
}

// No I/O. The caller must obtain authenticated comments and serialize and fsync
// the writeback journal before issuing any future live POST.
export function planVikunjaWriteback(input) {
  const result=(status,ok=false,extra={})=>({
    ok,status,dispatched:false,writePerformed:false,retryPostAllowed:false,...extra
  });
  const plan=planBoundVikunjaReceipt(input?.preview);
  if(!plan.ok)return result(plan.status);
  const {taskId,occurrenceId}=plan.receipt;
  const observation=input?.observation;
  if(observation?.taskId!==taskId || !id(observation?.authorId))
    return result('VIKUNJA_WRITEBACK_SCOPE_MISMATCH');
  const comments=completeComments(observation.pages);
  if(!comments)return result('VIKUNJA_WRITEBACK_READBACK_INCOMPLETE');
  const marker=`Looping receipt v1 ${digest(occurrenceId)}:`;
  const body=plan.commentPlan.comment.split('\n').join(' | ');
  const key=digest(body);
  const comment=`${marker} ${key} | ${body}`;
  const matching=comments.filter(row=>row.author.id===observation.authorId &&
    row.comment.trim().startsWith(marker));
  // Vikunja's Markdown readback escapes underscores and expands a URL
  // into a link to itself. Generate the exact alternate from trusted data;
  // do not normalize arbitrary incoming Markdown or link destinations.
  const escaped=comment.replaceAll('_','\\_');
  const url=plan.receipt.chatUrl;
  const markdownReadback=url?escaped.replace('Chat: '+url,`Chat: [${url}](${url})`):escaped;
  if(matching.length>1 || (matching.length===1 &&
    ![comment,markdownReadback].includes(matching[0].comment.trim())))
    return result('VIKUNJA_WRITEBACK_CONFLICT');
  if(matching.length===1)
    return result('VIKUNJA_WRITEBACK_ALREADY_OBSERVED',true,{commentId:matching[0].id});
  const attempt=observation.attempt;
  if(attempt==null)
    return result('VIKUNJA_WRITEBACK_JOURNAL_REQUIRED',true,{
      initialJournal:{occurrenceId,receiptKey:key,phase:'not_attempted'}
    });
  if(attempt?.occurrenceId!==occurrenceId || attempt?.receiptKey!==key ||
    !['not_attempted','attempt_recorded'].includes(attempt?.phase))
    return result('VIKUNJA_WRITEBACK_JOURNAL_UNBOUND');
  if(attempt.phase==='attempt_recorded')
    return result('VIKUNJA_WRITEBACK_RECONCILIATION_REQUIRED',true);
  return result('VIKUNJA_WRITEBACK_PREVIEW_ONLY',true,{
    postPlan:{taskId,format:'markdown',comment},
    recordBeforePost:{occurrenceId,receiptKey:key,phase:'attempt_recorded'}
  });
}
