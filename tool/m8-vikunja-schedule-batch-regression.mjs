import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { mkdtemp, rm, writeFile } from 'node:fs/promises';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const cli = fileURLToPath(new URL('./m8-vikunja-schedule-read.mjs', import.meta.url));
const dir = await mkdtemp(join(tmpdir(), 'looping-vikunja-batch-'));
const file = join(dir, 'roster.json');
const token = 'fixture-read-token';
let calls = [];
let active = 0;
let peak = 0;
let mode = 'ok';
const due = '2020-01-01T00:00:00Z';
const server = createServer((req, res) => {
  const id = Number(req.url.split('/').at(-1));
  calls.push([req.method, req.url, req.headers.authorization]);
  peak = Math.max(peak, ++active);
  res.once('finish', () => active--);
  // Complete the first wave out of roster order.
  setTimeout(() => {
    if (id === 4 && mode === 'unavailable') return res.writeHead(503).end('secret-error-body');
    res.writeHead(200, {'Content-Type':'application/json'}).end(JSON.stringify({
      id, project_id:id === 4 && mode === 'moved' ? 12 : 11,
      done:id === 3, repeat_after:86400, repeat_mode:0,
      due_date:id === 4 ? '2099-01-01T00:00:00Z' :
        id === 5 ? '0001-01-01T00:00:00Z' :
        id === 2 ? '2021-01-01T00:00:00Z' : due,
      description:'secret-task-text',
    }));
  }, id === 2 ? 80 : 40);
});
server.listen(0, '127.0.0.1');
await once(server, 'listening');
const apiBase = 'http://127.0.0.1:' + server.address().port + '/api/v1';
const task = taskId => ({
  taskId, projectId:11,
  metadata:{workspace:'fixture',component:'looping',promptRef:'review',timeZone:'UTC',outputPolicy:'receipt_only'},
});
const tasks = [2,6,1,4,3,5].map(task);
const config = {apiBase,tasks};

async function run(data, code, requestIds, credential=token) {
  calls = [];
  peak = 0;
  await writeFile(file, JSON.stringify(data));
  const child = spawn(process.execPath, [cli,'--batch',file], {env:{...process.env,VIKUNJA_READ_TOKEN:credential}});
  child.stdout.setEncoding('utf8');
  child.stderr.setEncoding('utf8');
  let stdout='', stderr='';
  child.stdout.on('data', chunk => stdout += chunk);
  child.stderr.on('data', chunk => stderr += chunk);
  const [exitCode] = await once(child,'close');
  assert.equal(exitCode,code,stdout+stderr);
  assert.equal(stderr,'');
  for (const secret of [token,'secret-error-body','secret-task-text']) assert(!stdout.includes(secret));
  const result = JSON.parse(stdout);
  assert.equal(result.dispatched,false);
  assert.deepEqual(calls.sort(),requestIds.map(id => ['GET','/api/v1/tasks/'+id,'Bearer '+token]).sort());
  assert(peak <= 4);
  return result;
}

try {
  const ids = tasks.map(task => task.taskId);
  let result = await run(config,0,ids);
  assert.equal(result.status,'VIKUNJA_BATCH_PLAN_ONLY');
  assert.deepEqual(result.tasks.map(row => row.taskId),ids);
  assert.deepEqual(result.due.map(row => row.taskId),[1,6,2]);
  assert.deepEqual(result.due.map(row => row.occurrenceId),[
    'vikunja:1:2020-01-01T00:00:00.000Z',
    'vikunja:6:2020-01-01T00:00:00.000Z',
    'vikunja:2:2021-01-01T00:00:00.000Z',
  ]);
  assert.deepEqual(result.tasks.slice(3).map(row => row.status),[
    'VIKUNJA_OCCURRENCE_NOT_DUE','VIKUNJA_TASK_DONE','VIKUNJA_TASK_UNSCHEDULED',
  ]);
  assert(peak > 1);
  assert(!Number.isNaN(Date.parse(result.checkedAt)));

  result = await run({...config,tasks:[task(3),task(4),task(5)]},0,[3,4,5]);
  assert.deepEqual(result.due,[]);
  for (mode of ['unavailable','moved']) {
    result = await run(config,1,ids);
    assert.equal(result.status,'VIKUNJA_BATCH_READ_INCOMPLETE');
    assert(!Object.hasOwn(result,'due'));
    assert(!JSON.stringify(result).includes('occurrenceId'));
    assert.deepEqual(result.tasks.find(row => row.taskId === 4), mode === 'unavailable' ?
      {taskId:4,status:'VIKUNJA_READ_HTTP_ERROR',httpStatus:503} :
      {taskId:4,status:'VIKUNJA_READ_TASK_SCOPE_MISMATCH'});
  }

  for (const invalid of [
    {...config,tasks:[]},
    {...config,tasks:Array.from({length:17},(_, i) => task(i+1))},
    {...config,tasks:[task(1),{...task(1),projectId:12}]},
    {...config,tasks:[task(1),{...task(2),apiBase:'https://wrong.invalid/api/v1'}]},
    {...config,tasks:[task(1),{...task(2),metadata:{...task(2).metadata,budget:2}}]},
    {...config,now:'2020-01-01T00:00:00Z'},
    {...config,apiBase:'http://external.invalid/api/v1'},
  ]) {
    assert.equal((await run(invalid,1,[])).status,'VIKUNJA_BATCH_CONFIG_INVALID');
  }
  assert.equal((await run(config,1,[],'')).status,'VIKUNJA_READ_TOKEN_INVALID');
  console.log('Vikunja read-only batch CLI: 12 cases passed');
} finally {
  server.closeAllConnections();
  await new Promise(resolve => server.close(resolve));
  await rm(dir,{recursive:true,force:true});
}
