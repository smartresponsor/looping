import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { mkdtemp, rm, writeFile } from 'node:fs/promises';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const cli = fileURLToPath(new URL('./m8-vikunja-schedule-read.mjs', import.meta.url));
const dir = await mkdtemp(join(tmpdir(), 'looping-vikunja-read-'));
const file = join(dir, 'read.json');
const token = 'fixture-read-token';
const dueTask = {
  id:42, project_id:11, done:false, due_date:'2020-01-01T00:00:00Z',
  repeat_after:86400, repeat_mode:0,
  description:'untrusted-command', metadata:{workspace:'untrusted-workspace'},
};
const calls = [];
let reply;
const server = createServer((req, res) => {
  calls.push([req.method, req.url, req.headers.authorization]);
  if (req.url !== '/api/v1/tasks/42') return res.writeHead(500).end();
  reply(res);
});
server.listen(0, '127.0.0.1');
await once(server, 'listening');
const origin = 'http://127.0.0.1:' + server.address().port;
const config = {
  apiBase:origin+'/api/v1', taskId:42, projectId:11,
  metadata:{workspace:'fixture',component:'looping',promptRef:'review',timeZone:'UTC',outputPolicy:'receipt_only'},
};
const respond = (res, task) => res.writeHead(200, {'Content-Type':'application/json'}).end(JSON.stringify(task));

async function run(expected, {override={}, expectedCode=1, requests=1, credential=token}={}) {
  const start = calls.length;
  await writeFile(file, JSON.stringify({...config, ...override}));
  const child = spawn(process.execPath, [cli,file], {env:{...process.env,VIKUNJA_READ_TOKEN:credential}});
  child.stdout.setEncoding('utf8');
  child.stderr.setEncoding('utf8');
  let stdout='', stderr='';
  child.stdout.on('data', chunk => stdout += chunk);
  child.stderr.on('data', chunk => stderr += chunk);
  const [code] = await once(child,'close');
  assert.equal(code, expectedCode);
  assert.equal(stderr, '');
  for (const secret of [token, 'untrusted-command', 'untrusted-workspace']) assert(!stdout.includes(secret));
  const result = JSON.parse(stdout);
  assert.equal(result.dispatched,false);
  assert.equal(result.status,expected);
  assert.deepEqual(calls.slice(start), requests ? [['GET','/api/v1/tasks/42','Bearer '+token]] : []);
  return result;
}

try {
  reply = res => respond(res,dueTask);
  const plan = await run('VIKUNJA_OCCURRENCE_PLAN_ONLY',{expectedCode:0});
  assert.equal(plan.occurrenceId,'vikunja:42:2020-01-01T00:00:00.000Z');
  assert.equal(plan.workspace,'fixture');
  reply = res => respond(res,{...dueTask,due_date:'0001-01-01T00:00:00Z'});
  await run('VIKUNJA_TASK_UNSCHEDULED',{expectedCode:0});
  reply = res => respond(res,{...dueTask,done:true});
  await run('VIKUNJA_TASK_DONE',{expectedCode:0});
  reply = res => respond(res,{...dueTask,due_date:'2099-01-01T00:00:00Z'});
  await run('VIKUNJA_OCCURRENCE_NOT_DUE',{expectedCode:0});
  reply = res => respond(res,{...dueTask,project_id:12});
  await run('VIKUNJA_READ_TASK_SCOPE_MISMATCH');
  reply = res => respond(res,{...dueTask,id:43});
  await run('VIKUNJA_READ_TASK_SCOPE_MISMATCH');
  reply = res => res.writeHead(302,{Location:origin+'/redirected'}).end();
  await run('VIKUNJA_READ_TRANSPORT_FAILED');
  reply = res => res.writeHead(403).end(token);
  assert.equal((await run('VIKUNJA_READ_HTTP_ERROR')).httpStatus,403);
  reply = res => res.writeHead(200,{'Content-Type':'application/json'}).end('not JSON');
  await run('VIKUNJA_READ_RESPONSE_INVALID');
  reply = res => res.writeHead(200,{'Content-Type':'text/html'}).end(JSON.stringify(dueTask));
  await run('VIKUNJA_READ_RESPONSE_INVALID');
  reply = res => {
    res.writeHead(200,{'Content-Type':'application/json'});
    res.write(' '.repeat(1024 * 1024 + 1));
    res.end();
  };
  await run('VIKUNJA_READ_RESPONSE_INVALID');
  await run('VIKUNJA_READ_CONFIG_INVALID',{override:{apiBase:'http://example.invalid/api/v1'},requests:0});
  await run('VIKUNJA_READ_CONFIG_INVALID',{override:{taskId:'42/other'},requests:0});
  await run('VIKUNJA_READ_TOKEN_INVALID',{credential:'',requests:0});
  reply = res => {
    res.writeHead(200,{'Content-Type':'application/json'});
    res.write('{');
  };
  await run('VIKUNJA_READ_TIMEOUT');
  console.log('Vikunja single-task read-only CLI: 15 cases passed');
} finally {
  server.closeAllConnections();
  await new Promise(resolve => server.close(resolve));
  await rm(dir,{recursive:true,force:true});
}
