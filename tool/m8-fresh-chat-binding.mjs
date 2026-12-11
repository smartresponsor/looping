// Offline correlation of normalized observations. This does not obtain a
// native lease, mutate a tab, or authorize any browser call.
const hex=(value,n)=>typeof value==='string' && value.length===n && /^[a-f0-9]+$/i.test(value);
const uuid=value=>typeof value==='string' &&
  /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i.test(value);
const chatUrl=chatId=>`https://chatgpt.com/c/${chatId.toLowerCase()}`;

export function correlateFreshM8Chat(evidence) {
  const result=(status,ok=false,details={})=>({ok,status,dispatched:false,submitRetryAllowed:false,...details});
  const {before,after,attempt}=evidence??{};
  if(!before || !hex(before.targetId,32) || !hex(before.leaseFingerprint,64) ||
    before.url!=='https://chatgpt.com/' || before.chatId!==null ||
    before.authenticated!==true || before.composerLength!==0 ||
    before.visibleMessageCount!==0 || !Array.isArray(before.knownChatIds) ||
    !Array.from(before.knownChatIds).every(uuid))
    return result('M8_FRESH_BASELINE_REJECTED');
  if(attempt?.recorded!==true || !hex(attempt?.targetId,32) ||
    attempt.targetId.toUpperCase()!==before.targetId.toUpperCase() ||
    attempt.leaseFingerprint!==before.leaseFingerprint || !hex(attempt.promptSha256,64))
    return result('M8_FRESH_ATTEMPT_UNBOUND');
  if(!after || !hex(after.targetId,32) ||
    after.targetId.toUpperCase()!==before.targetId.toUpperCase() ||
    after.leaseFingerprint!==before.leaseFingerprint || after.authenticated!==true)
    return result('M8_FRESH_TARGET_CHANGED');
  if(!uuid(after.chatId) || after.url!==chatUrl(after.chatId) ||
    before.knownChatIds.some(id=>id.toLowerCase()===after.chatId.toLowerCase()))
    return result('M8_FRESH_CHAT_UNPROVEN');
  if(!hex(after.firstUserPromptSha256,64) ||
    after.firstUserPromptSha256.toLowerCase()!==attempt.promptSha256.toLowerCase())
    return result('M8_FRESH_PROMPT_UNPROVEN');
  return result('M8_FRESH_BINDING_OBSERVED',true,{
    targetId:before.targetId.toUpperCase(),chatId:after.chatId.toLowerCase(),chatUrl:after.url,
    verifiedCompleted:false
  });
}
