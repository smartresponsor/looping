// Explicit read-only entry point. No scheduler or runner invokes it.
import { readFile } from 'node:fs/promises';
import { pathToFileURL } from 'node:url';
import { planVikunjaOccurrence, validVikunjaMetadata } from './m8-vikunja-occurrence-plan.mjs';
import { inspectVikunjaClaims } from './m8-vikunja-occurrence-claim.mjs';

const maxResponseBytes = 1024 * 1024;
const timeoutMs = 5000;
const maxBatchTasks = 16;
const parallelReads = 4;
const taskFields = ['id', 'done', 'due_date', 'repeat_after', 'repeat_mode'];
const id = value => Number.isSafeInteger(value) && value > 0;
const fail = status => ({ok:false, status, dispatched:false});
const onlyKeys = (value, keys) => value !== null && typeof value === 'object' &&
  !Array.isArray(value) && Object.keys(value).every(key => keys.includes(key));
const validToken = token => typeof token === 'string' && /^[A-Za-z0-9._~+\/=-]{1,8192}$/.test(token);

function taskUrl(config) {
  if (!id(config?.taskId) || !id(config.projectId) || typeof config.apiBase !== 'string') return null;
  try {
    const url = new URL(config.apiBase);
    const local = ['127.0.0.1', '[::1]'].includes(url.hostname);
    if (!(url.protocol === 'https:' || (local && url.protocol === 'http:')) ||
        url.username || url.password || url.search || url.hash ||
        !/\/api\/v1\/?$/.test(url.pathname)) return null;
    url.pathname = url.pathname.replace(/\/$/, '') + '/tasks/' + config.taskId;
    return url;
  } catch {
    return null;
  }
}

async function readJson(res) {
  if (!res.body || !/^application\/json(?:\s*;|$)/i.test(res.headers.get('content-type') ?? '') ||
      Number(res.headers.get('content-length')) > maxResponseBytes) {
    await res.body?.cancel();
    return null;
  }
  const reader = res.body.getReader();
  const chunks = [];
  let size = 0;
  try {
    for (;;) {
      const {done, value} = await reader.read();
      if (done) break;
      size += value.length;
      if (size > maxResponseBytes) {
        await reader.cancel();
        return null;
      }
      chunks.push(value);
    }
    try {
      return JSON.parse(new TextDecoder('utf-8', {fatal:true}).decode(Buffer.concat(chunks)));
    } catch {
      return null;
    }
  } finally {
    reader.releaseLock();
  }
}

export async function readVikunjaSchedule(config, token) {
  const url = taskUrl(config);
  if (!url) return fail('VIKUNJA_READ_CONFIG_INVALID');
  if (!validToken(token)) return fail('VIKUNJA_READ_TOKEN_INVALID');
  return readScheduleAt(url, config, token, new Date().toISOString());
}

async function readScheduleAt(url, config, token, now) {
  const signal = AbortSignal.timeout(timeoutMs);
  try {
    const res = await fetch(url, {
      method:'GET', redirect:'error', signal,
      headers:{Accept:'application/json', Authorization:'Bearer ' + token},
    });
    if (res.status !== 200) {
      await res.body?.cancel();
      return {...fail('VIKUNJA_READ_HTTP_ERROR'), httpStatus:res.status};
    }
    const task = await readJson(res);
    if (!task || Array.isArray(task) || typeof task !== 'object') return fail('VIKUNJA_READ_RESPONSE_INVALID');
    if (task.id !== config.taskId || task.project_id !== config.projectId) {
      return fail('VIKUNJA_READ_TASK_SCOPE_MISMATCH');
    }
    return planVikunjaOccurrence({
      task: Object.fromEntries(taskFields.map(key => [key, task[key]])),
      metadata: config.metadata,
      now,
    });
  } catch {
    return fail(signal.aborted ? 'VIKUNJA_READ_TIMEOUT' : 'VIKUNJA_READ_TRANSPORT_FAILED');
  }
}

// One explicit snapshot of a local allowlist. No partial due list is emitted.
export async function readVikunjaScheduleBatch(config, token) {
  const invalid = () => fail('VIKUNJA_BATCH_CONFIG_INVALID');
  if (!onlyKeys(config, ['apiBase', 'tasks']) || !Array.isArray(config.tasks) ||
      !config.tasks.length || config.tasks.length > maxBatchTasks) return invalid();

  const seen = new Set();
  const targets = [];
  for (const task of config.tasks) {
    if (!onlyKeys(task, ['taskId', 'projectId', 'metadata']) || seen.has(task.taskId) ||
        !validVikunjaMetadata(task.metadata)) return invalid();
    const scoped = {apiBase:config.apiBase, ...task};
    const url = taskUrl(scoped);
    if (!url) return invalid();
    seen.add(task.taskId);
    targets.push({url, scoped});
  }
  if (!validToken(token)) return fail('VIKUNJA_READ_TOKEN_INVALID');

  const checkedAt = new Date().toISOString();
  const results = [];
  for (let offset = 0; offset < targets.length; offset += parallelReads) {
    results.push(...await Promise.all(targets.slice(offset, offset + parallelReads)
      .map(({url, scoped}) => readScheduleAt(url, scoped, token, checkedAt))));
  }
  const tasks = results.map((result, index) => ({
    taskId: targets[index].scoped.taskId, status: result.status,
    ...(result.httpStatus === undefined ? {} : {httpStatus:result.httpStatus}),
  }));
  if (results.some(result => !result.ok)) {
    return {...fail('VIKUNJA_BATCH_READ_INCOMPLETE'), checkedAt, tasks};
  }
  const due = results.filter(result => result.status === 'VIKUNJA_OCCURRENCE_PLAN_ONLY')
    .sort((a, b) => a.scheduledAt.localeCompare(b.scheduledAt) || a.taskId - b.taskId);
  return {ok:true, status:'VIKUNJA_BATCH_PLAN_ONLY', dispatched:false, checkedAt, tasks, due};
}

// This is a view of the local ledger, not a claim, dispatch permit or replay decision.
export async function readVikunjaScheduleWithLedger(config, token, ledgerDir) {
  const result = await readVikunjaScheduleBatch(config, token);
  if (!result.ok) return result;
  const {due, tasks, checkedAt} = result;
  try {
    const present = await inspectVikunjaClaims(due.map(row => row.occurrenceId), ledgerDir);
    const dueByTaskId = new Map(due.map(row => [row.taskId, row.occurrenceId]));
    return {ok:true, status:'VIKUNJA_BATCH_LEDGER_OBSERVED', dispatched:false, checkedAt,
      tasks:tasks.map(row => dueByTaskId.has(row.taskId) ? {...row,
        claimMarker:present.has(dueByTaskId.get(row.taskId)) ? 'present' : 'not_observed',
      } : row),
      due:due.filter(row => !present.has(row.occurrenceId)),
    };
  } catch {
    return {...fail('VIKUNJA_BATCH_LEDGER_UNAVAILABLE'), checkedAt, tasks};
  }
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  let result = fail('VIKUNJA_READ_CONFIG_INVALID');
  try {
    const args = process.argv.slice(2);
    const batch = args[0] === '--batch';
    const inspect = batch && args.length === 4 && args[2] === '--ledger';
    const filename = (inspect || (batch && args.length === 2)) ? args[1] :
      !batch && args.length === 1 ? args[0] : null;
    if (filename) {
      const config = JSON.parse(await readFile(filename, 'utf8'));
      const read = inspect ? readVikunjaScheduleWithLedger :
        batch ? readVikunjaScheduleBatch : readVikunjaSchedule;
      result = await read(config, process.env.VIKUNJA_READ_TOKEN, inspect ? args[3] : undefined);
    }
  } catch {
    // Never print credentials, raw task data, or local filesystem paths.
  }
  console.log(JSON.stringify(result));
  if (!result.ok) process.exitCode = 1;
}
