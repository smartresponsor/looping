// Explicit read-only entry point. No scheduler or runner invokes it.
import { readFile } from 'node:fs/promises';
import { pathToFileURL } from 'node:url';
import { planVikunjaOccurrence } from './m8-vikunja-occurrence-plan.mjs';

const maxResponseBytes = 1024 * 1024;
const timeoutMs = 5000;
const taskFields = ['id', 'done', 'due_date', 'repeat_after', 'repeat_mode'];
const id = value => Number.isSafeInteger(value) && value > 0;
const fail = status => ({ok:false, status, dispatched:false});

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
  if (typeof token !== 'string' || !/^[A-Za-z0-9._~+\/=-]{1,8192}$/.test(token)) {
    return fail('VIKUNJA_READ_TOKEN_INVALID');
  }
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
      now: new Date().toISOString(),
    });
  } catch {
    return fail(signal.aborted ? 'VIKUNJA_READ_TIMEOUT' : 'VIKUNJA_READ_TRANSPORT_FAILED');
  }
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  let result = fail('VIKUNJA_READ_CONFIG_INVALID');
  try {
    if (process.argv.length === 3) {
      const config = JSON.parse(await readFile(process.argv[2], 'utf8'));
      result = await readVikunjaSchedule(config, process.env.VIKUNJA_READ_TOKEN);
    }
  } catch {
    // Never print credentials, raw task data, or local filesystem paths.
  }
  console.log(JSON.stringify(result));
  if (!result.ok) process.exitCode = 1;
}
