<?php
declare(strict_types=1);
// Production pilot. Private configuration, explicit allowlist, off by default.
if (($_SERVER['HTTP_HOST'] ?? '') !== 'aldiabilletera.com') { http_response_code(404); exit; }
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
session_start();
require_once __DIR__.'/config.php';
require_once __DIR__.'/gmail-alert-parser.php';
$uid=(int)($_SESSION['user_id']??0);
const GMAIL_SCOPE='https://www.googleapis.com/auth/gmail.readonly';
const GMAIL_CALLBACK='https://aldiabilletera.com/api/gmail-import.php?callback=1';

function respond(array $result, int $status=200): never {
    http_response_code($status); header('Content-Type: application/json; charset=utf-8');
    echo json_encode($result, JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE); exit;
}
function failGmail(int $status,string $message): never { respond(['success'=>false,'message'=>$message],$status); }
function b64url(string $raw): string { return rtrim(strtr(base64_encode($raw),'+/','-_'),'='); }
function decode64url(string $raw): string {
    $decoded=base64_decode(strtr($raw,'-_','+/'),true); if($decoded===false) throw new RuntimeException('decode'); return $decoded;
}
function googleRequest(string $url, ?array $form=null, ?string $access=null, bool $allowEmpty=false): array {
    $ch=curl_init($url);
    $headers=['Accept: application/json'];
    if($access!==null) $headers[]='Authorization: Bearer '.$access;
    if($form!==null) { $headers[]='Content-Type: application/x-www-form-urlencoded'; curl_setopt($ch,CURLOPT_POST,true); curl_setopt($ch,CURLOPT_POSTFIELDS,http_build_query($form)); }
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>$headers,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>7,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true]);
    $raw=curl_exec($ch); $status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    if(!is_string($raw)||$status<200||$status>=300) throw new RuntimeException('google_http');
    if($allowEmpty && trim($raw)==='') return [];
    $json=json_decode($raw,true); if(!is_array($json)) throw new RuntimeException('google_json'); return $json;
}
function encryptRefresh(string $token,string $key,int $uid): string {
    $iv=random_bytes(12); $tag='';
    $enc=openssl_encrypt($token,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag,'aldia-gmail:'.$uid);
    if($enc===false) throw new RuntimeException('encrypt'); return base64_encode($iv.$tag.$enc);
}
function decryptRefresh(string $value,string $key,int $uid): string {
    $raw=base64_decode($value,true); if($raw===false||strlen($raw)<29) throw new RuntimeException('decrypt');
    $dec=openssl_decrypt(substr($raw,28),'aes-256-gcm',$key,OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16),'aldia-gmail:'.$uid);
    if($dec===false) throw new RuntimeException('decrypt'); return $dec;
}
function gmailHeader(array $payload,string $name): string {
    foreach($payload['headers']??[] as $h) if(strcasecmp((string)($h['name']??''),$name)===0) return (string)($h['value']??'');
    return '';
}
function gmailSender(string $header): string {
    if(preg_match('/<([^<>]+)>\s*$/D',$header,$m)) $header=$m[1];
    $header=strtolower(trim($header)); return filter_var($header,FILTER_VALIDATE_EMAIL)?$header:'';
}
function gmailText(array $part): string {
    if(($part['filename']??'')!=='' || isset($part['body']['attachmentId'])) return '';
    if(($part['mimeType']??'')==='text/plain' && is_string($part['body']['data']??null)) return decode64url($part['body']['data']);
    foreach($part['parts']??[] as $p) { $s=gmailText($p); if($s!=='') return $s; }
    return ''; // HTML-only attachments and emails are deliberately not parsed.
}
function callbackRedirect(string $status): never { header('Location: /?gmail='.$status, true,303); exit; }

$isCallback=isset($_GET['callback']);
if($uid<=0) { if($isCallback) callbackRedirect('error'); failGmail(401,'Sesión requerida.'); }
if(!$isCallback && ($_SERVER['HTTP_X_ALDIA_GMAIL']??'')!=='1') failGmail(403,'Solicitud no autorizada.');
if(!$isCallback && ($_SERVER['REQUEST_METHOD']??'')==='POST' && ($_SERVER['HTTP_ORIGIN']??'')!=='https://aldiabilletera.com') failGmail(403,'Origen no autorizado.');
// Use the same server-side identity check as the deployed /api/me.php.
try {
    $user=$pdo->prepare('SELECT id FROM users WHERE id=? LIMIT 1');
    $user->execute([$uid]);
    if(!$user->fetchColumn()) { if($isCallback) callbackRedirect('error'); failGmail(401,'Sesión requerida.'); }
} catch(Throwable $e) { if($isCallback) callbackRedirect('error'); failGmail(503,'No se pudo comprobar la sesión.'); }
// Set an absolute path on the server, outside public_html. No credentials in Git.
$privatePath=getenv('ALDIA_GMAIL_CONFIG') ?: dirname($_SERVER['DOCUMENT_ROOT']).'/private/aldia-gmail.php';
$docroot=realpath($_SERVER['DOCUMENT_ROOT']);
$resolved=realpath($privatePath);
$cfg=null;
if($docroot && $resolved && is_file($resolved) && !str_starts_with($resolved,$docroot.DIRECTORY_SEPARATOR)) {
    try { $cfg=require $resolved; } catch(Throwable $e) { $cfg=null; }
}
$key=is_array($cfg)?base64_decode((string)($cfg['encryption_key']??''),true):false;
if(!is_array($cfg)||($cfg['enabled']??false)!==true||!in_array($uid,$cfg['pilot_user_ids']??[],true)||!is_string($key)||strlen($key)!==32||empty($cfg['client_id'])||empty($cfg['client_secret'])||!function_exists('curl_init')||!function_exists('openssl_encrypt')) {
    if($isCallback) callbackRedirect('error');
    respond(['success'=>true,'configured'=>false,'connected'=>false,'message'=>'Gmail aún no está disponible.']);
}
try {
    $get=$pdo->prepare('SELECT token_cipher, gmail_email FROM gmail_connection WHERE user_id=?');
    $get->execute([$uid]); $connection=$get->fetch(PDO::FETCH_ASSOC);
    if($isCallback) {
        if(($_SERVER['REQUEST_METHOD']??'')!=='GET') callbackRedirect('error');
        $pending=$_SESSION['aldia_gmail_pending']??null; unset($_SESSION['aldia_gmail_pending']);
        if(!is_array($pending)||$pending['uid']!==$uid||$pending['expires']<time()||!is_string($_GET['state']??null)||!hash_equals($pending['state'],$_GET['state'])||!is_string($_GET['code']??null)||$connection) callbackRedirect('error');
        $t=googleRequest('https://oauth2.googleapis.com/token',['code'=>$_GET['code'],'client_id'=>$cfg['client_id'],'client_secret'=>$cfg['client_secret'],'redirect_uri'=>GMAIL_CALLBACK,'grant_type'=>'authorization_code','code_verifier'=>$pending['verifier']]);
        if(trim((string)($t['scope']??''))!==GMAIL_SCOPE||empty($t['refresh_token'])||empty($t['access_token'])) callbackRedirect('error');
        $p=googleRequest('https://gmail.googleapis.com/gmail/v1/users/me/profile',null,$t['access_token']);
        $email=(string)($p['emailAddress']??''); if(!filter_var($email,FILTER_VALIDATE_EMAIL)) callbackRedirect('error');
        $q=$pdo->prepare('INSERT INTO gmail_connection (user_id,token_cipher,gmail_email,created_at) VALUES (?,?,?,NOW())');
        $q->execute([$uid,encryptRefresh($t['refresh_token'],$key,$uid),$email]);
        callbackRedirect('connected');
    }
    if(($_SERVER['REQUEST_METHOD']??'')==='GET') respond(['success'=>true,'configured'=>true,'connected'=>(bool)$connection,'email'=>$connection?$connection['gmail_email']:null]);
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST') failGmail(405,'Método no permitido.');
    $input=json_decode(file_get_contents('php://input'),true); $action=$input['action']??'';
    if($action==='start') {
        if($connection) failGmail(409,'Desvincula primero la cuenta actual.');
        if(($input['consent']??false)!==true) failGmail(400,'Se requiere consentimiento.');
        $state=b64url(random_bytes(32)); $verifier=b64url(random_bytes(48));
        $_SESSION['aldia_gmail_pending']=['uid'=>$uid,'state'=>$state,'verifier'=>$verifier,'expires'=>time()+600];
        $url='https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query(['client_id'=>$cfg['client_id'],'redirect_uri'=>GMAIL_CALLBACK,'response_type'=>'code','scope'=>GMAIL_SCOPE,'access_type'=>'offline','prompt'=>'consent','state'=>$state,'code_challenge'=>b64url(hash('sha256',$verifier,true)),'code_challenge_method'=>'S256']);
        respond(['success'=>true,'url'=>$url]);
    }
    if(!$connection) failGmail(409,'Conecta Gmail primero.');
    $refresh=decryptRefresh($connection['token_cipher'],$key,$uid);
    if($action==='revoke') {
        googleRequest('https://oauth2.googleapis.com/revoke',['token'=>$refresh],null,true);
        $q=$pdo->prepare('DELETE FROM gmail_connection WHERE user_id=?'); $q->execute([$uid]);
        unset($_SESSION['aldia_gmail_pending']); respond(['success'=>true]);
    }
    if($action!=='preview') failGmail(400,'Acción inválida.');
    $now=time();
    if(($now-(int)($_SESSION['aldia_gmail_last_preview']??0))<30) failGmail(429,'Espera 30 segundos para volver a consultar.');
    $_SESSION['aldia_gmail_last_preview']=$now;
    $deadline=microtime(true)+13;
    $allowed=[];
    foreach(($cfg['senders']??[]) as $address=>$bank) if(filter_var($address,FILTER_VALIDATE_EMAIL)&&is_string($bank)) $allowed[strtolower($address)]=$bank;
    if(!$allowed) failGmail(409,'Faltan remitentes bancarios verificados.');
    $t=googleRequest('https://oauth2.googleapis.com/token',['client_id'=>$cfg['client_id'],'client_secret'=>$cfg['client_secret'],'refresh_token'=>$refresh,'grant_type'=>'refresh_token']);
    if(empty($t['access_token'])) throw new RuntimeException('access');
    $access=$t['access_token']; $base='https://gmail.googleapis.com/gmail/v1/users/me/messages';
    $query='newer_than:30d {'.implode(' ',array_map(fn($a)=>'from:'.$a,array_keys($allowed))).'}';
    $list=googleRequest($base.'?'.http_build_query(['q'=>$query,'maxResults'=>10,'includeSpamTrash'=>'false']),null,$access);
    $rows=[]; $skipped=0; $partial=false;
    foreach($list['messages']??[] as $m) {
        if(microtime(true)>$deadline) { $partial=true; break; }
        $id=(string)($m['id']??''); if(!preg_match('/^[a-zA-Z0-9_-]{1,128}$/D',$id)) continue;
        $url=$base.'/'.rawurlencode($id);
        $meta=googleRequest($url.'?format=metadata&metadataHeaders=From',null,$access);
        $sender=gmailSender(gmailHeader($meta['payload']??[],'From'));
        if(!array_key_exists($sender,$allowed)) { $skipped++; continue; }
        $full=googleRequest($url.'?format=full',null,$access); $payload=$full['payload']??[];
        if(gmailSender(gmailHeader($payload,'From'))!==$sender) { $skipped++; continue; }
        $when=(int)($full['internalDate']??0); if($when<=0) { $skipped++; continue; }
        $day=(new DateTimeImmutable('@'.intdiv($when,1000)))->setTimezone(new DateTimeZone('America/Bogota'))->format('Y-m-d');
        $row=aldiaParseBankAlert(gmailHeader($payload,'Subject'),gmailText($payload),$allowed[$sender],$day);
        if(!$row) { $skipped++; continue; }
        // ID stable per user/mailbox/message, no message body or original ID in response.
        $row['id']=hash_hmac('sha256',$uid.'|'.$connection['gmail_email'].'|'.$id,$key);
        $rows[$row['id']]=$row;
    }
    respond(['success'=>true,'rows'=>array_values($rows),'skipped'=>$skipped,'more'=>$partial||isset($list['nextPageToken'])]);
} catch(Throwable $e) {
    // Intentionally avoid logging payloads, tokens, email bodies and raw exception details.
    if($isCallback) callbackRedirect('error');
    failGmail(502,'No se pudo completar la operación de Gmail. Revisa la configuración o vuelve a intentarlo.');
}
