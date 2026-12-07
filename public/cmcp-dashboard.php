<?php
declare(strict_types=1);

// Local-only preview controller; no browser runtime is started here.
$remote = $_SERVER['REMOTE_ADDR'] ?? '';
if (!in_array($remote, ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    exit('Loopback only');
}
session_start();
$_SESSION['csrf'] ??= bin2hex(random_bytes(24));
$root = dirname(__DIR__);
$cache = getenv('CMCP_HISTORY_CACHE') ?: $root . '/var/conversation-history.json';
$queue = getenv('CMCP_QUEUE_STATE') ?: $root . '/var/chat-queue.json';
if (!is_dir(dirname($queue))) {
    mkdir(dirname($queue), 0700, true);
}
function writeHistorySyncLog(string $root, string $event, array $data = []): void
{
    $directory = $root . '/var';
    if (!is_dir($directory)) {
        @mkdir($directory, 0700, true);
    }
    $record = ['at' => gmdate('c'), 'event' => $event] + $data;
    @file_put_contents($directory . '/conversation-history-sync.jsonl', json_encode($record, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL, FILE_APPEND | LOCK_EX);
}

function invokeHistorySync(string $root, string $cache): array
{
    $diagnosticId = bin2hex(random_bytes(6));
    $startedAt = microtime(true);
    writeHistorySyncLog($root, 'sync_started', ['diagnostic_id' => $diagnosticId, 'tool' => 'read_.browser.chatgpt.conversation.history', 'ports' => [9223], 'max_conversations' => 20, 'page_size' => 20]);
    $payloadPath = tempnam(sys_get_temp_dir(), 'cmcp-history-payload-');
    $resultPath = tempnam(sys_get_temp_dir(), 'cmcp-history-result-');
    if ($payloadPath === false || $resultPath === false) {
        throw new RuntimeException('Cannot allocate history sync files');
    }
    try {
        $payload = ['runnerExecutionPlan' => [
            'tool' => 'read_.browser.chatgpt.conversation.history',
            'arguments' => ['ports' => [9223], 'maxConversations' => 20, 'pageSize' => 20, 'timeoutMs' => 30000],
        ]];
        file_put_contents($payloadPath, json_encode($payload, JSON_THROW_ON_ERROR));
        $command = ['pwsh', '-NoProfile', '-File', $root . '/tool/runner-console-mcp-bridge.ps1', $payloadPath, $resultPath];
        $proc = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            throw new RuntimeException('History bridge failed to start');
        }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($proc) !== 0 || !is_file($resultPath)) {
            throw new RuntimeException(trim((string) $stderr) ?: trim((string) $stdout) ?: 'History bridge failed');
        }
        $receipt = json_decode((string) file_get_contents($resultPath), true, 512, JSON_THROW_ON_ERROR);
        writeHistorySyncLog($root, 'history_tool_result', ['diagnostic_id' => $diagnosticId, 'ok' => ($receipt['ok'] ?? false) === true, 'status' => $receipt['status'] ?? null, 'http_status' => $receipt['http_status'] ?? null, 'auth_session_http_status' => $receipt['auth_session_http_status'] ?? null, 'conversation_count' => $receipt['conversation_count'] ?? null, 'returned_count' => count($receipt['conversations'] ?? []), 'truncated' => $receipt['truncated'] ?? null]);
        if (($receipt['ok'] ?? false) !== true) {
            $sourceStatus = (string) ($receipt['status'] ?? 'ChatGPT history request failed');
            $httpStatus = (int) ($receipt['http_status'] ?? 0);
            if ($httpStatus === 429) {
                throw new RuntimeException('ChatGPT History API rate-limited this request (HTTP 429). The existing Recent 20 cache was preserved; wait before trying again.');
            }
            throw new RuntimeException($sourceStatus . ($httpStatus > 0 ? ' (HTTP ' . $httpStatus . ')' : ''));
        }
        $receipt['_recent_window_requested'] = true;
        $normalizer = proc_open([PHP_BINARY, $root . '/tool/conversation-history-normalize.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $normalizerPipes);
        if (!is_resource($normalizer)) {
            throw new RuntimeException('History normalizer failed to start');
        }
        fwrite($normalizerPipes[0], json_encode($receipt, JSON_THROW_ON_ERROR));
        fclose($normalizerPipes[0]);
        $normalized = stream_get_contents($normalizerPipes[1]);
        $normalizerError = stream_get_contents($normalizerPipes[2]);
        fclose($normalizerPipes[1]);
        fclose($normalizerPipes[2]);
        if (proc_close($normalizer) !== 0) {
            throw new RuntimeException(trim((string) $normalizerError) ?: 'History normalization failed');
        }
        $snapshot = json_decode((string) $normalized, true, 512, JSON_THROW_ON_ERROR);
        $count = count($snapshot['conversations'] ?? []);
        if (($snapshot['recent_window'] ?? false) !== true || $count < 1 || $count > 20) {
            throw new RuntimeException('Recent 20 response was not a valid bounded snapshot');
        }
        $snapshot['synced_at'] = gmdate('c');
        $directory = dirname($cache);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create history cache directory');
        }
        $temporary = $cache . '.' . bin2hex(random_bytes(8)) . '.tmp';
        if (file_put_contents($temporary, json_encode($snapshot, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)) === false || !rename($temporary, $cache)) {
            @unlink($temporary);
            throw new RuntimeException('Cannot atomically update history cache');
        }
        writeHistorySyncLog($root, 'cache_updated', ['diagnostic_id' => $diagnosticId, 'count' => $count, 'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000)]);
        return ['count' => $count, 'synced_at' => $snapshot['synced_at'], 'status' => 'Recent 20 synchronized', 'diagnostic_id' => $diagnosticId];
    } catch (Throwable $error) {
        writeHistorySyncLog($root, 'sync_failed', ['diagnostic_id' => $diagnosticId, 'error' => $error->getMessage(), 'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000)]);
        throw new RuntimeException($error->getMessage() . ' [sync ' . $diagnosticId . ']', 0, $error);
    } finally {
        @unlink($payloadPath);
        @unlink($resultPath);
    }
}

function invokeWorkerOnce(string $root, string $queue, ?string $jobId = null): array
{
    $arguments = ['pwsh', '-NoProfile', '-File', $root . '/bin/cmcp.ps1', 'worker-once', $queue, 'dashboard-worker'];
    if ($jobId !== null) {
        if (!preg_match('/^[a-f0-9]{32}$/i', $jobId)) { throw new InvalidArgumentException('Invalid queue job ID'); }
        $arguments[] = $jobId;
    }
    $command = $arguments;
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Adoption worker could not start');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    $output = json_decode(trim((string) $stdout), true);
    if (!is_array($output)) {
        throw new RuntimeException(trim((string) $stderr) ?: 'Adoption worker returned no structured receipt');
    }
    $output['worker_exit_code'] = $exitCode;
    return $output;
}

function invokeQueue(string $state, array $arguments): array
{
    $command = array_merge([PHP_BINARY, dirname(__DIR__) . '/tool/chat-queue.php', $state], $arguments);
    $proc = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        throw new RuntimeException('Queue command failed to start');
    }
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($proc) !== 0) {
        throw new RuntimeException(trim((string) $error) ?: 'Queue command failed');
    }
    return json_decode((string) $output, true, 512, JSON_THROW_ON_ERROR);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    try {
        if (!hash_equals($_SESSION['csrf'], (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
            throw new RuntimeException('Invalid CSRF token');
        }
        $request = json_decode((string) file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($request)) {
            throw new InvalidArgumentException('Invalid request');
        }
        $action = $request['action'] ?? '';
        if ($action === 'sync') {
            $result = invokeHistorySync($root, $cache);
        } elseif ($action === 'worker-once') {
            $result = invokeWorkerOnce($root, $queue);
        } elseif ($action === 'go') {
            $result = invokeQueue($queue, ['go', (string) ($request['id'] ?? ''), (string) ($request['iterations'] ?? ''), (string) ($request['key'] ?? ''), (string) ($request['component'] ?? '')]);
            $job = $result['job'] ?? null;
            if (is_array($job) && ($job['status'] ?? null) === 'pending' && is_string($job['id'] ?? null)) {
                $result['execution'] = invokeWorkerOnce($root, $queue, $job['id']);
            } elseif (is_array($job)) {
                $result['execution'] = ['status' => strtoupper((string) ($job['status'] ?? 'unknown')), 'already_submitted' => true];
            }
        } elseif ($action === 'go-all') {
            $rows = $request['rows'] ?? null;
            if (!is_array($rows)) {
                throw new InvalidArgumentException('Invalid selected rows');
            }
            $temp = tempnam(sys_get_temp_dir(), 'cmcp-selected-');
            if ($temp === false) {
                throw new RuntimeException('Cannot create selection file');
            }
            try {
                file_put_contents($temp, json_encode($rows, JSON_THROW_ON_ERROR));
                $result = invokeQueue($queue, ['go-all', $temp, (string) ($request['key'] ?? '')]);
            } finally {
                unlink($temp);
            }
        } elseif ($action === 'cancel') {
            $result = invokeQueue($queue, ['cancel', (string) ($request['job'] ?? '')]);
        } else {
            throw new InvalidArgumentException('Unknown operation');
        }
        echo json_encode(['ok' => true, 'result' => $result], JSON_THROW_ON_ERROR);
    } catch (Throwable $error) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => $error->getMessage()]);
    }
    exit;
}
$history = is_file($cache) ? json_decode((string) file_get_contents($cache), true) : null;
$statusFile = $root . '/var/conversation-history-status.json';
$discovery = is_file($statusFile) ? json_decode((string) file_get_contents($statusFile), true) : null;
$items = is_array($history['conversations'] ?? null) ? $history['conversations'] : [];
$jobs = invokeQueue($queue, ['list'])['jobs'] ?? [];
$titlesById = [];
foreach ($items as $item) { $titlesById[(string) ($item['id'] ?? '')] = (string) ($item['title'] ?? ''); }
header('Content-Type: text/html; charset=utf-8');
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>CMCP Chat Queue</title>
<style>
body{font:15px system-ui;background:#101827;color:#e8eef8;margin:0 auto;max-width:1100px;padding:24px}
h1{font-size:24px}a{color:#91bdff}table{width:100%;border-collapse:collapse}th,td{padding:11px;border-bottom:1px solid #344055;text-align:left}
button{background:#2674d9;color:white;border:0;border-radius:6px;padding:8px 13px;cursor:pointer}
button:disabled{opacity:.4}input[type=number]{width:65px;background:#17243a;color:white;border:1px solid #56647d;padding:7px}
.notice{padding:12px;background:#25334a;border-radius:6px;margin:15px 0}.error{color:#ff9999}small{color:#afbed1}
*{box-sizing:border-box}
.toolbar,.pager,.stepper{display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin:12px 0}
.toolbar input[type=search]{flex:1 1 220px;min-width:0}
.toolbar select,.toolbar input{background:#17243a;color:#e8eef8;border:1px solid #56647d;border-radius:6px;padding:9px}
.stepper{flex-wrap:nowrap;gap:3px;margin:0}
.stepper button{min-width:32px;padding:7px}
.stepper input{width:43px;min-width:43px;text-align:center;padding:6px 1px;appearance:textfield;-moz-appearance:textfield}
.stepper input::-webkit-inner-spin-button,.stepper input::-webkit-outer-spin-button{-webkit-appearance:none;margin:0}
#conversation-table tr[hidden]{display:none!important}
@media(max-width:650px){
body{padding:12px}
#conversation-table,#conversation-table tbody{display:block;width:100%}
#conversation-table thead{display:none}
#conversation-table tr[data-id]{display:grid;grid-template-columns:28px minmax(0,1fr) auto;gap:8px;align-items:center;padding:12px 0;border-bottom:1px solid #344055}
#conversation-table td{padding:0;border:0}
#conversation-table td:nth-child(1){grid-column:1;grid-row:1}
#conversation-table td:nth-child(2){grid-column:2/4;grid-row:1;min-width:0;overflow-wrap:anywhere}
#conversation-table td:nth-child(3){grid-column:2;grid-row:2}
#conversation-table td:nth-child(4){grid-column:3;grid-row:2}
#conversation-table td:nth-child(5){grid-column:2/4;grid-row:3;color:#afbed1;font-size:12px}
}
@media(max-width:650px){
#conversation-table tr[data-id]{display:flex;flex-wrap:nowrap;align-items:center;gap:5px;padding:9px 0;min-width:0}
#conversation-table tr[data-id] td{display:block;grid-column:auto;grid-row:auto;min-width:0}
#conversation-table tr[data-id] td:nth-child(1){flex:0 0 22px}
#conversation-table tr[data-id] td:nth-child(2){flex:1 1 auto;min-width:0;overflow:hidden}
#conversation-table tr[data-id] td:nth-child(2) a{display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;overflow-wrap:normal}
#conversation-table tr[data-id] td:nth-child(3){flex:0 0 auto}
#conversation-table tr[data-id] td:nth-child(4){flex:0 0 auto}
#conversation-table tr[data-id] td:nth-child(5){display:none}
#conversation-table .stepper{gap:1px}
#conversation-table .stepper button{min-width:26px;min-height:34px;padding:4px}
#conversation-table .stepper input{width:29px;min-width:29px;padding:4px 0;font-size:13px}
#conversation-table .go{padding:6px 8px;min-height:34px}
#conversation-table input.selected{margin:0}
}
</style></head><body>
<h1>CMCP · Conversations</h1>
<p><small>Local preview · queued jobs do not execute until a worker is connected.</small></p>
<div class="notice">History: <?= htmlspecialchars(($history['complete'] ?? false) ? 'complete cached snapshot' : (($history['recent_window'] ?? false) ? 'Recent 20 snapshot' : (count($items) > 20 ? 'legacy cached snapshot' : 'unavailable / incomplete'))) ?> · <?= count($items) ?> conversations<?php if (!empty($history['synced_at'])): ?> · Last synced: <?= htmlspecialchars((string) $history['synced_at']) ?><?php endif; ?>
<?php if (($discovery['status'] ?? '') !== '' && ($discovery['status'] ?? '') !== 'ready'): ?>
<p><strong>Discovery: <?= htmlspecialchars((string) $discovery['status']) ?></strong> · <?= htmlspecialchars((string) ($discovery['detail'] ?? '')) ?></p>
<small>Last check: <?= htmlspecialchars((string) ($discovery['checked_at'] ?? 'unknown')) ?> · Existing cached conversations remain unchanged.</small>
<?php endif; ?>
<p><button id="sync-recent" type="button">Sync Recent 20</button> <button type="button" onclick="location.reload()">Reload cached snapshot</button></p>
<small>Go starts the selected conversation's bounded adoption and Decision Layer loop. Opening the Dashboard never starts an adoption.</small>
<small>Recent 20 is a discovery window, not the full chat registry. Chats outside this window are not deleted; queue jobs and budget history remain keyed by conversation ID.</small>
</div>
<div class="toolbar"><input id="search" type="search" placeholder="Search conversations"><select id="sort"><option value="activity">Newest activity</option><option value="recent">Import order</option><option value="asc">Title A-Z</option><option value="desc">Title Z-A</option></select><select id="page-size"><option value="10">10 / page</option><option value="20" selected>20 / page</option><option value="50">50 / page</option><option value="100">100 / page</option></select></div>
<div class="toolbar"><label for="component">Target component</label> <input id="component" type="text" value="<?= htmlspecialchars(basename($root), ENT_QUOTES) ?>" placeholder="Repository folder" pattern="[A-Za-z0-9][A-Za-z0-9_.-]{0,119}" maxlength="120" required> <button id="all">Go All selected</button> <span id="message" role="status"></span></div>
<table id="conversation-table"><thead><tr><th>Selected</th><th>Conversation</th><th>Budget</th><th>Action</th><th>Queued</th></tr></thead><tbody>
<?php foreach ($items as $item):
$id = (string) ($item['id'] ?? '');
if (!preg_match('/^[a-f0-9-]{36}$/i', $id)) continue;
$pending = array_values(array_filter($jobs, static fn($job) => ($job['chat'] ?? '') === $id && in_array(($job['status'] ?? ''), ['pending','running','needs_review','blocked'], true)));
?>
<tr data-id="<?= htmlspecialchars($id) ?>" data-update-time="<?= htmlspecialchars((string) ($item['update_time'] ?? '')) ?>"><td><input class="selected" type="checkbox"></td>
<td><a href="<?= htmlspecialchars('https://chatgpt.com/c/' . $id) ?>" target="_blank" rel="noopener noreferrer"><?= htmlspecialchars((string) ($item['title'] ?: $id)) ?></a></td>
<td><div class="stepper"><button class="minus" type="button">−</button><input class="iterations" type="number" min="0" max="100" value="0" aria-label="Iteration budget"><button class="plus" type="button">+</button></div></td>
<td><button class="go" type="button">Go</button></td>
<td><?= count($pending) ?></td></tr>
<?php endforeach; ?></tbody></table>
<div class="pager"><button id="previous" type="button">Previous</button> <span id="page-label"></span> <button id="next" type="button">Next</button> <span id="count"></span></div>
<h2>Queue</h2>
<p><small>Queue table scrolls horizontally on narrow screens.</small></p>
<table><thead><tr><th>Conversation</th><th>Component</th><th>Budget</th><th>Status</th><th>Action</th></tr></thead><tbody>
<?php foreach ($jobs as $job): ?>
<tr><td><?= htmlspecialchars($titlesById[(string) $job['chat']] ?? (string) $job['chat']) ?><br><small><?= htmlspecialchars((string) $job['chat']) ?></small></td><td><?= htmlspecialchars((string) ($job['component'] ?? '—')) ?></td><td><?= (int) $job['iterations'] ?></td>
<td><?= htmlspecialchars((string) $job['status']) ?></td><td>
<?php if ($job['status'] === 'pending'): ?><button class="cancel" data-job="<?= htmlspecialchars((string) $job['id']) ?>">Cancel</button><?php endif; ?>
</td></tr>
<?php endforeach; ?></tbody></table>
<script>
const token = <?= json_encode($_SESSION['csrf']) ?>;
const message = document.getElementById('message');
const componentBox = document.getElementById('component');
componentBox.addEventListener('input',()=>{message.textContent='';message.className='';});
function selectedComponent(){const value=componentBox.value.trim();if(!/^[A-Za-z0-9][A-Za-z0-9_.-]{0,119}$/.test(value))throw new Error('Enter a valid repository component');return value;}
const rows = [...document.querySelectorAll('tr[data-id]')];
const key = () => crypto.randomUUID();
const searchBox=document.getElementById('search');
const sortBox=document.getElementById('sort');
const sizeBox=document.getElementById('page-size');
const previous=document.getElementById('previous');
const next=document.getElementById('next');
const pageLabel=document.getElementById('page-label');
const countLabel=document.getElementById('count');
let currentPage=0;
function renderPage(){
 const query=searchBox.value.trim().toLocaleLowerCase();
 const matches=rows.filter(row=>row.querySelector('td:nth-child(2)').textContent.toLocaleLowerCase().includes(query));
 if(sortBox.value==='activity'){
  const activityValue=value=>{const numeric=Number(value);if(Number.isFinite(numeric)&&numeric>0)return numeric<100000000000?numeric*1000:numeric;const parsed=Date.parse(value||'');return Number.isFinite(parsed)?parsed:0;};
  matches.sort((a,b)=>activityValue(b.dataset.updateTime)-activityValue(a.dataset.updateTime));
 } else if(sortBox.value==='asc'||sortBox.value==='desc'){
  const direction=sortBox.value==='asc'?1:-1;
  matches.sort((a,b)=>direction*a.querySelector('td:nth-child(2)').textContent.localeCompare(b.querySelector('td:nth-child(2)').textContent,undefined,{sensitivity:'base'}));
 }
 const size=Number(sizeBox.value);
 const totalPages=Math.max(1,Math.ceil(matches.length/size));
 currentPage=Math.min(currentPage,totalPages-1);
 const visible=new Set(matches.slice(currentPage*size,(currentPage+1)*size));
 rows.forEach(row=>{row.hidden=!visible.has(row);});
 const body=document.querySelector('#conversation-table tbody');
 matches.forEach(row=>body.appendChild(row));
 pageLabel.textContent='Page '+(currentPage+1)+' / '+totalPages;
 countLabel.textContent=matches.length+' matches · '+rows.filter(row=>row.querySelector('.selected').checked).length+' selected';
 previous.disabled=currentPage===0;
 next.disabled=currentPage>=totalPages-1;
}
for(const input of [searchBox,sortBox,sizeBox])input.addEventListener('input',()=>{currentPage=0;renderPage();});
previous.onclick=()=>{currentPage--;renderPage();};
next.onclick=()=>{currentPage++;renderPage();};
rows.forEach(row=>row.querySelector('.selected').addEventListener('change',renderPage));
renderPage();

async function send(data) {
  const response = await fetch(location.pathname, {method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':token},body:JSON.stringify(data)});
  const payload = await response.json();
  if (!response.ok || !payload.ok) throw new Error(payload.error || 'Queue request failed');
  return payload.result;
}
document.getElementById('sync-recent').onclick=async()=>{
  const button=document.getElementById('sync-recent');button.disabled=true;message.textContent='Synchronizing latest 20 conversations…';message.className='';
  try{const result=await send({action:'sync'});message.textContent=(result.count||0)+' conversations synchronized';location.reload();}
  catch(error){handle(error);button.disabled=false;}
};
function reset(row){row.querySelector('.iterations').value=0;row.querySelector('.selected').checked=false;}
function handle(error){message.textContent=error.message;message.className='error';}
for (const row of rows) {
  row.querySelector('.minus').onclick=()=>{const input=row.querySelector('.iterations');input.value=Math.max(0,Number(input.value)-1);};
  row.querySelector('.plus').onclick=()=>{const input=row.querySelector('.iterations');input.value=Math.min(100,Number(input.value)+1);};
  row.querySelector('.go').onclick=async()=>{
    const iterations=Number(row.querySelector('.iterations').value);
    if (!Number.isInteger(iterations)||iterations<1||iterations>100){handle(new Error('Choose 1–100 iterations'));return;}
    const button=row.querySelector('.go');button.disabled=true;
    try{const component=selectedComponent();message.textContent='Starting adoption and Decision Layer…';message.className='';const result=await send({action:'go',id:row.dataset.id,iterations,key:key(),component});const execution=result.execution||{};if(execution.status==='SUCCEEDED'){reset(row);message.textContent='Adoption completed and verified';message.className='';location.reload();}else if(execution.status==='BLOCKED_AT_COMPOSER_PREFLIGHT'){let receipt={};try{receipt=JSON.parse(execution.receipt||'{}');}catch{}const cycle=receipt.engine?.cycles;const stage=cycle?.outcome?.stage||cycle?.rounds?.[0]?.timeline?.[0]?.stage||'composer_preflight';message.textContent='Adoption bound to chat but not submitted: '+stage+'. Engine task '+(receipt.task_id||cycle?.task_id||'created')+'.';message.className='error';}else if(execution.status==='EXECUTION_UNKNOWN'){message.textContent='Execution state is unknown; inspect the worker receipt before retrying.';message.className='error';}else if(execution.status==='FAILED_BEFORE_EXECUTION'){let receipt={};try{receipt=JSON.parse(execution.receipt||'{}');}catch{}message.textContent='Not started: '+(receipt.status||receipt.reason||'preflight blocked')+(receipt.correlationId?' · '+receipt.correlationId:'');message.className='error';}else{message.textContent='Adoption status: '+(execution.status||'not confirmed');message.className='error';}}
    catch(error){handle(error);}finally{button.disabled=false;}
  };
}
document.getElementById('all').onclick=async()=>{
  const selected=rows.filter(row=>row.querySelector('.selected').checked);
  const batch=selected.map(row=>({id:row.dataset.id,iterations:Number(row.querySelector('.iterations').value),selected:true}));
  if (!batch.length||batch.some(row=>!Number.isInteger(row.iterations)||row.iterations<1||row.iterations>100)){handle(new Error('Select chats with 1–100 iterations'));return;}
  const button=document.getElementById('all');button.disabled=true;
  try{const component=selectedComponent();batch.forEach(row=>row.component=component);const result=await send({action:'go-all',rows:batch,key:key()});selected.forEach(reset);const created=(result.jobs||[]).filter(entry=>entry.created).length;if(created){const count=document.getElementById('ready-count');count.textContent=Number(count.textContent)+created;document.getElementById('worker-once').disabled=false;}message.textContent=created+' new jobs queued';message.className='';}
  catch(error){handle(error);}finally{button.disabled=false;}
};
for(const button of document.querySelectorAll('.cancel')){
  button.onclick=async()=>{button.disabled=true;try{await send({action:'cancel',job:button.dataset.job});location.reload();}catch(error){handle(error);button.disabled=false;}};
}
</script></body></html>
