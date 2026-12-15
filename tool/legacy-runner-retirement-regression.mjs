import assert from "node:assert/strict";
import {mkdtemp,writeFile,readdir,rm} from "node:fs/promises";
import {spawnSync} from "node:child_process";
import path from "node:path";
import os from "node:os";
import {fileURLToPath} from "node:url";
import {legacyRunnerAdmitted,retirementStatus} from "./legacy-orchestration-admission.mjs";
import {runScheduledM5} from "./m5-scheduled-coordinator.mjs";
import {claimVikunjaOccurrence} from "./m8-vikunja-occurrence-claim.mjs";
import {executeVikunjaWriteback} from "./m8-vikunja-writeback-executor.mjs";
assert.equal(legacyRunnerAdmitted(),false);
assert.equal(legacyRunnerAdmitted("legacy-console-engine"),true);
for(const v of ["loop-mcp","invalid","", "LOOP-MCP"])assert.equal(legacyRunnerAdmitted(v),false);
let invoked=0;
const invoke=async()=>{invoked++;throw Error("MUST_NOT_DISPATCH")};
const dir=await mkdtemp(path.join(os.tmpdir(),"loop-retirement-"));
try {
  assert.equal((await runScheduledM5({stateDir:dir,identity:{},prompt:"fixture",invoke,cutoverEnabled:true,leaseVerified:true})).status,retirementStatus);
  assert.equal((await claimVikunjaOccurrence({},dir)).status,retirementStatus);
  assert.equal((await executeVikunjaWriteback({ledgerDir:dir,writeEnabled:true,listPages:invoke,postComment:invoke})).status,retirementStatus);
  assert.deepEqual(await readdir(dir),[]);assert.equal(invoked,0);
  const bridge=fileURLToPath(new URL("./runner-console-mcp-bridge.mjs",import.meta.url));
  const payload=path.join(dir,"payload.json"),result=path.join(dir,"result.json");
  for(const tool of ["write.browser.session.cmcp.go","write.browser.chatgpt.chat.adopt_go","read_.browser.chatgpt.run.loop.step","write.engine.cycle.rounds.start","write.browser.session.run.loop.daemon.start","write.browser.session.input.draft","write.browser.session.submit"]){
    await writeFile(payload,JSON.stringify({runnerExecutionPlan:{tool,authorityMode:"m5_opt_in",arguments:{}}}));
    const r=spawnSync(process.execPath,[bridge,"--payload",payload,"--result",result],{encoding:"utf8",env:{...process.env,CONSOLE_MCP_BEARER_TOKEN:"",CHATGPT_LOOP_M5_ATOMIC_TRANSPORT_ENABLED:"1"},timeout:10000});
    assert.equal(r.status,1,r.stderr);assert.match(r.stderr,new RegExp(retirementStatus));
  }
  assert.deepEqual(await readdir(dir),["payload.json"]);assert.equal(invoked,0);
  console.log("LOOPING_RETIRED_NODE_ENTRYPOINTS_PASS");
}finally{await rm(dir,{recursive:true,force:true})}
