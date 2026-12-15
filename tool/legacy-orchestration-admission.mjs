// Same process-start retirement contract as Console #667. Not a distributed lease.
// No environment mutation, marker deletion, automatic resume or authority grant.
const configuredOwner=process.env.CONSOLE_MCP_ORCHESTRATION_OWNER;
export function legacyRunnerAdmitted(owner=configuredOwner){
  return owner===undefined||owner==="legacy-console-engine";
}
export const retirementStatus="LEGACY_ORCHESTRATION_RETIRED_OR_INVALID";
export function assertLegacyRunnerAdmission(){
  if(!legacyRunnerAdmitted())throw Error(retirementStatus);
}
