import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { createHash } from 'node:crypto';
import { once } from 'node:events';
import { chmod, mkdir, mkdtemp, readdir, readFile, rm, symlink, writeFile } from 'node:fs/promises';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { claimVikunjaOccurrence } from './m8-vikunja-occurrence-claim.mjs';

const cli = fileURLToPath(new URL('./m8-vikunja-schedule-read.mjs', import.meta.url));
const dir = await mkdtemp(join(tmpdir(),'looping-schedule-ledger-'));
const roster = join(dir,'roster.json');
const ledger = join(dir,'ledger');
const metadata = {workspace:'fixture',component:'looping',promptRef:'review',timeZone:'UTC',outputPolicy:'receipt_only'};
const task = {id:1,done:false,due_date:'2020-01-01T00:00:00Z',repeat_after:0,repeat_mode:0};
const ids = [1,2,3,4,5];
let calls = [];
let failed = false;
const server = createServer((req,res) => {
  calls.push([req.method,req.url,req.headers.authorization]);
  const id = Number(req.url.split('/').at(-1));
  if(failed && id===4) return res.writeHead(403).end();
  res.writeHead(200,{'Content-Type':'application/json'}).end(JSON.stringify({
    ...task,id,project_id:11,...(id===5 ? {done:true} : {}),
  }));
});
server.listen(0,'127.0.0.1');
await once(server,'listening');
const config = {apiBase:'http://127.0.0.1:'+server.address().port+'/api/v1',
  tasks:ids.map(taskId=>({taskId,projectId:11,metadata})),
};

async function run(path,code) {
  calls=[];
  const child=spawn(process.execPath,[cli,'--batch',roster,'--ledger',path],
    {env:{...process.env,VIKUNJA_READ_TOKEN:'fixture-only'}});
  child.stdout.setEncoding('utf8');
  child.stderr.setEncoding('utf8');
  let stdout='',stderr='';
  child.stdout.on('data',v=>stdout+=v);
  child.stderr.on('data',v=>stderr+=v);
  assert.equal((await once(child,'close'))[0],code,stdout+stderr);
  assert.equal(stderr,'');
  assert(!stdout.includes(dir));
  assert.deepEqual(calls.sort(),ids.map(id=>['GET','/api/v1/tasks/'+id,'Bearer fixture-only']).sort());
  const result=JSON.parse(stdout);
  assert.equal(result.dispatched,false);
  return result;
}

try {
  await writeFile(roster,JSON.stringify(config),{mode:0o600});
  await mkdir(ledger,{mode:0o700});
  const name=id=>createHash('sha256').update('vikunja:'+id+':2020-01-01T00:00:00.000Z').digest('hex')+'.claim';
  const first=await claimVikunjaOccurrence({task,metadata,now:'2021-01-01T00:00:00Z'},ledger);
  assert.equal(first.claimed,true);
  await writeFile(join(ledger,name(2)),'',{mode:0o600});
  await symlink('missing',join(ledger,name(3)));
  const snapshot=(await readdir(ledger)).sort();
  const durable=await readFile(join(ledger,name(1)),'utf8');
  const result=await run(ledger,0);
  assert.equal(result.status,'VIKUNJA_BATCH_LEDGER_OBSERVED');
  assert.deepEqual(result.due.map(x=>x.taskId),[4]);
  assert.deepEqual(result.tasks.map(x=>x.claimMarker),['present','present','present','not_observed',undefined]);
  assert.deepEqual((await readdir(ledger)).sort(),snapshot);
  assert.equal(await readFile(join(ledger,name(1)),'utf8'),durable);
  assert.equal(await readFile(join(ledger,name(2)),'utf8'),'');

  const linked=join(dir,'linked');
  await symlink(ledger,linked);
  for(const unsafe of [join(dir,'absent'),linked,'relative-ledger']) {
    const unavailable=await run(unsafe,1);
    assert.equal(unavailable.status,'VIKUNJA_BATCH_LEDGER_UNAVAILABLE');
    assert(!Object.hasOwn(unavailable,'due'));
  }
  await chmod(ledger,0o755);
  const publicLedger=await run(ledger,1);
  assert.equal(publicLedger.status,'VIKUNJA_BATCH_LEDGER_UNAVAILABLE');
  assert(!Object.hasOwn(publicLedger,'due'));
  failed=true;
  const partial=await run(ledger,1);
  assert.equal(partial.status,'VIKUNJA_BATCH_READ_INCOMPLETE');
  assert(!Object.hasOwn(partial,'due'));
  console.log('Vikunja read-only schedule ledger: 6 cases passed');
} finally {
  server.closeAllConnections();
  await new Promise(resolve=>server.close(resolve));
  await rm(dir,{recursive:true,force:true});
}
