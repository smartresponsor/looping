import assert from 'node:assert/strict';
import {correlateFreshM8Chat} from './m8-fresh-chat-binding.mjs';

const targetId='a'.repeat(32);
const leaseFingerprint='b'.repeat(64);
const chatId='6afa61bc-fad0-83ea-8cb9-cdba1ac0a043';
const url=`https://chatgpt.com/c/${chatId}`;
const promptSha256='c'.repeat(64);
const before={targetId,leaseFingerprint,url:'https://chatgpt.com/',chatId:null,
  authenticated:true,composerLength:0,visibleMessageCount:0,
  knownChatIds:['6afa61bc-fad0-83ea-8cb9-cdba1ac0a044']};
const attempt={recorded:true,targetId,leaseFingerprint,promptSha256};
const after={targetId,leaseFingerprint,authenticated:true,chatId,url,firstUserPromptSha256:promptSha256};
const fixture={before,attempt,after};
function check(group,changes,status){
  const actual=correlateFreshM8Chat({...fixture,[group]:{...fixture[group],...changes}});
  assert.equal(actual.status,status);
  assert.equal(actual.dispatched,false);
  assert.equal(actual.submitRetryAllowed,false);
  if(status!=='M8_FRESH_BINDING_OBSERVED')assert.equal(actual.ok,false);
  return actual;
}
assert.equal(correlateFreshM8Chat(null).status,'M8_FRESH_BASELINE_REJECTED');
const matched=check('after',{targetId:targetId.toUpperCase()},'M8_FRESH_BINDING_OBSERVED');
assert.equal(matched.chatUrl,url);
assert.equal(matched.verifiedCompleted,false);
for(const changes of [{chatId,url},{composerLength:2},{authenticated:'true'},{visibleMessageCount:1},{knownChatIds:[7]}])
  check('before',changes,'M8_FRESH_BASELINE_REJECTED');
check('before',{knownChatIds:[chatId.toUpperCase()]},'M8_FRESH_CHAT_UNPROVEN');
check('attempt',{recorded:false},'M8_FRESH_ATTEMPT_UNBOUND');
check('attempt',{targetId:'f'.repeat(32)},'M8_FRESH_ATTEMPT_UNBOUND');
for(const changes of [{targetId:'f'.repeat(32)},{leaseFingerprint:'e'.repeat(64)},{authenticated:false}])
  check('after',changes,'M8_FRESH_TARGET_CHANGED');
for(const changes of [{chatId:'WEB:pending'},{chatId:null},{url:`https://example.org/c/${chatId}`},{url:url+'?wrong=1'}])
  check('after',changes,'M8_FRESH_CHAT_UNPROVEN');
check('after',{firstUserPromptSha256:'d'.repeat(64)},'M8_FRESH_PROMPT_UNPROVEN');
console.log('M8_FRESH_CHAT_BINDING_PASS');
