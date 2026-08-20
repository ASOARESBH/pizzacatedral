<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/src/bootstrap.php';

$url = trim((string)env_value('SITE_WEBHOOK_URL', ''));
$maxAttempts = 5;
$rows = db()->query("SELECT * FROM webhooks WHERE direction='outbound' AND status IN ('pending','retry') AND retry_count < $maxAttempts ORDER BY id ASC LIMIT 25")->fetchAll();
if (!$rows) { echo "Nenhum webhook pendente.\n"; exit; }
foreach ($rows as $row) {
    $payload = (string)$row['payload'];
    $attempt = (int)$row['retry_count'] + 1;
    if ($url === '') {
        db()->prepare('UPDATE webhooks SET status=?,last_error=?,retry_count=?,updated_at=? WHERE id=?')->execute(['skipped','SITE_WEBHOOK_URL não configurada',$attempt,now_utc(),$row['id']]);
        log_debug('webhook-worker','Webhook ignorado por falta de endpoint',['webhook_id'=>$row['id'],'event'=>$row['event']]);
        continue;
    }
    $signature = hash_hmac('sha256', $payload, (string)env_value('ERP_WEBHOOK_SECRET', ''));
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>$payload, CURLOPT_HTTPHEADER=>['Content-Type: application/json','X-Webhook-Event: '.$row['event'],'X-Webhook-Signature: '.$signature], CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=> (int)env_value('SITE_WEBHOOK_TIMEOUT','8')]);
    $body = curl_exec($ch); $error = curl_error($ch); $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $success = !$error && $status >= 200 && $status < 300;
    $pdo = db();
    $pdo->prepare('INSERT INTO integration_logs(direction,endpoint,method,request_payload,response_payload,status,external_id,error,retry_count,created_at) VALUES(?,?,?,?,?,?,?,?,?,?)')->execute(['outbound',$url,'POST',json_encode(redact(json_decode($payload,true)?:[]),JSON_UNESCAPED_UNICODE),json_encode(redact(json_decode((string)$body,true)?:['raw'=>(string)$body]),JSON_UNESCAPED_UNICODE),$status,null,$error?:($success?null:'HTTP '.$status),$attempt,now_utc()]);
    if ($success) {
        $pdo->prepare('UPDATE webhooks SET status=?,signature=?,processed_at=?,retry_count=?,updated_at=? WHERE id=?')->execute(['delivered',$signature,now_utc(),$attempt,now_utc(),$row['id']]);
        log_debug('webhook-worker','Webhook entregue',['webhook_id'=>$row['id'],'event'=>$row['event'],'status'=>$status]);
    } else {
        $nextStatus = $attempt >= $maxAttempts ? 'failed' : 'retry';
        $message = $error ?: 'HTTP '.$status;
        $pdo->prepare('UPDATE webhooks SET status=?,signature=?,last_error=?,retry_count=?,updated_at=? WHERE id=?')->execute([$nextStatus,$signature,$message,$attempt,now_utc(),$row['id']]);
        log_debug('webhook-worker','Falha na entrega; retry controlado',['webhook_id'=>$row['id'],'attempt'=>$attempt,'next_status'=>$nextStatus,'error'=>$message,'backoff_seconds'=>2 ** $attempt]);
    }
}
