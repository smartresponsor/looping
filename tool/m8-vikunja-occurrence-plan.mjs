// Read-only plan. No execution authority may be inferred from this result.
const token=/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/;
const snapshotKeys=new Set(['task','metadata','now']);
const taskKeys=new Set(['id','done','due_date','repeat_after','repeat_mode']);
const metadataKeys=new Set(['workspace','component','promptRef','budget','timeZone','outputPolicy']);
const record=value=>value!==null && typeof value==='object' && !Array.isArray(value);
const onlyKeys=(value,keys)=>record(value) && Object.keys(value).every(key=>keys.has(key));
const validToken=value=>typeof value==='string' && token.test(value);
const utcInstant=value=>{
  if(typeof value!=='string' || !/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{3})?Z$/.test(value))return null;
  const ms=Date.parse(value);
  const canonical=value.length===20?value.slice(0,-1)+'.000Z':value;
  return Number.isFinite(ms) && new Date(ms).toISOString()===canonical?ms:null;
};

export function validVikunjaMetadata(metadata) {
  if(!onlyKeys(metadata,metadataKeys) || !validToken(metadata.workspace) ||
      !validToken(metadata.component) || !validToken(metadata.promptRef) ||
      (Object.hasOwn(metadata,'budget') && metadata.budget!==1) ||
      metadata.outputPolicy!=='receipt_only' || typeof metadata.timeZone!=='string' ||
      !/^[A-Za-z_]+(?:\/[A-Za-z0-9_+-]+)*$/.test(metadata.timeZone)){
    return false;
  }
  try {new Intl.DateTimeFormat('en',{timeZone:metadata.timeZone});}
  catch{return false;}
  return true;
}

export function planVikunjaOccurrence(snapshot) {
  const outcome=(status,ok=false,details={})=>({ok,status,dispatched:false,...details});
  if(!onlyKeys(snapshot,snapshotKeys))return outcome('VIKUNJA_SNAPSHOT_INVALID');
  const {task,metadata,now}=snapshot;
  if(!onlyKeys(task,taskKeys) || !Number.isSafeInteger(task.id) || task.id<=0 ||
      typeof task.done!=='boolean')return outcome('VIKUNJA_TASK_INVALID');
  const clock=utcInstant(now);
  if(clock===null)return outcome('VIKUNJA_CLOCK_INVALID');
  if(task.done)return outcome('VIKUNJA_TASK_DONE',true);
  if(task.due_date==='0001-01-01T00:00:00Z')return outcome('VIKUNJA_TASK_UNSCHEDULED',true);
  const due=utcInstant(task.due_date);
  if(due===null || due<=0)return outcome('VIKUNJA_DUE_DATE_INVALID');
  if(!Number.isSafeInteger(task.repeat_after) || task.repeat_after<0 ||
      ![0,1,2].includes(task.repeat_mode))return outcome('VIKUNJA_RECURRENCE_INVALID');
  if(!validVikunjaMetadata(metadata))return outcome('VIKUNJA_METADATA_INVALID');
  if(due>clock)return outcome('VIKUNJA_OCCURRENCE_NOT_DUE',true);
  const scheduledAt=new Date(due).toISOString();
  return outcome('VIKUNJA_OCCURRENCE_PLAN_ONLY',true,{
    occurrenceId:`vikunja:${task.id}:${scheduledAt}`,scheduledAt,taskId:task.id,
    workspace:metadata.workspace,component:metadata.component,promptRef:metadata.promptRef,
    budget:1,outputPolicy:'receipt_only',timeZone:metadata.timeZone,
    recurrence:{repeatAfterSeconds:task.repeat_after,repeatMode:task.repeat_mode},
  });
}
