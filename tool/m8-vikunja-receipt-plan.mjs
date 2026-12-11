import {correlateFreshM8Chat} from './m8-fresh-chat-binding.mjs';
import {planVikunjaOccurrence} from './m8-vikunja-occurrence-plan.mjs';

const uuid=/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i;
const object=x=>x!==null && typeof x==='object' && !Array.isArray(x);
const count=x=>Number.isInteger(x) && x>=0 && x<=1;
const runnerStatuses=new Set(['TASK_BANK_LOOP_COMPLETED','TASK_BANK_LOOP_FAILED']);
const captureErrors=new Set(['ANSWER_CAPTURE_EMPTY_TEXT','ANSWER_CAPTURE_OBSERVATION_WINDOW_EXPIRED']);

// Projects runner observations, not an independent completion decision. A
// future scheduler must supply the authenticated occurrence binding itself.
export function planVikunjaReceipt(input) {
  const reject=status=>({ok:false,status,dispatched:false,writePerformed:false});
  if(!object(input))return reject('VIKUNJA_RECEIPT_INPUT_INVALID');
  const occurrence=planVikunjaOccurrence(input.occurrence);
  if(occurrence.status!=='VIKUNJA_OCCURRENCE_PLAN_ONLY')return reject('VIKUNJA_RECEIPT_OCCURRENCE_INVALID');
  if(input.runnerOccurrenceId!==occurrence.occurrenceId)return reject('VIKUNJA_RECEIPT_OCCURRENCE_MISMATCH');
  const r=input.runner;
  if(!object(r) || r.taskMode!=='scheduled_task' || r.maxIterations!==1 ||
    !runnerStatuses.has(r.status) || typeof r.finalStatus!=='string' ||
    !count(r.submittedCount) || !count(r.assistantCapturedCount) ||
    r.assistantCapturedCount>r.submittedCount || r.completionVerified!==false ||
    (r.chatId!=null && (typeof r.chatId!=='string' || !uuid.test(r.chatId))) ||
    (r.submittedCount>0 && r.chatId==null))
    return reject('VIKUNJA_RECEIPT_RUNNER_INVALID');

  const submissionObserved=r.submittedCount===1;
  const answerCaptured=r.assistantCapturedCount===1;
  const budgetExhausted=r.finalStatus==='TASK_BANK_INTERACTION_BUDGET_EXHAUSTED' ||
    r.executionStopReason==='TASK_BANK_INTERACTION_BUDGET_EXHAUSTED';
  const errorCode=captureErrors.has(r.finalStatus)?r.finalStatus:
    (r.status==='TASK_BANK_LOOP_FAILED' && !budgetExhausted)?'RUNNER_FAILED_UNVERIFIED':null;
  // Budget and capture are independent observations. A captured answer is
  // not evidence that the requested task itself succeeded.
  const outcome=budgetExhausted?'interaction_budget_exhausted':errorCode?'runner_failed_unverified':
    answerCaptured?'captured_unverified':submissionObserved?'submitted_only':'no_submission_observed';
  const chatUrl=submissionObserved?`https://chatgpt.com/c/${r.chatId.toLowerCase()}`:null;
  const receipt={
    occurrenceId:occurrence.occurrenceId,taskId:occurrence.taskId,
    outcome,submissionObserved,answerCaptured,verifiedCompleted:false,chatUrl,errorCode
  };
  const comment=[
    `Looping run: ${receipt.occurrenceId}`,
    `Outcome: ${outcome}`,
    `Submission observed: ${submissionObserved?'yes':'no'}`,
    `Answer captured: ${answerCaptured?'yes':'no'}`,
    'Completion independently verified: no',
    ...(chatUrl?[`Chat: ${chatUrl}`]:[]),
    ...(errorCode?[`Error: ${errorCode}`]:[])
  ].join('\n');
  return {ok:true,status:'VIKUNJA_RECEIPT_PLAN_ONLY',dispatched:false,writePerformed:false,
    receipt,commentPlan:{taskId:occurrence.taskId,comment}};
}

// Require independent normalized binding evidence for a fresh-chat preview.
export function planBoundVikunjaReceipt(input) {
  const preview=planVikunjaReceipt(input);
  if(!preview.ok)return preview;
  const reject=status=>({ok:false,status,dispatched:false,writePerformed:false,submitRetryAllowed:false});
  if(input.binding?.attempt?.occurrenceId!==preview.receipt.occurrenceId)
    return reject('VIKUNJA_BOUND_ATTEMPT_MISMATCH');
  const binding=correlateFreshM8Chat(input.binding);
  if(!binding.ok)return reject(binding.status);
  if(preview.receipt.chatUrl!==binding.chatUrl ||
    typeof input.runner.targetId!=='string' || input.runner.targetId.toUpperCase()!==binding.targetId)
    return reject('VIKUNJA_BOUND_RUNNER_MISMATCH');
  return {...preview,status:'VIKUNJA_BOUND_RECEIPT_PLAN_ONLY',submitRetryAllowed:false};
}
