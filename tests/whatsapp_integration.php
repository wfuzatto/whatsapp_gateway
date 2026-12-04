<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || getenv('APP_ENV')!=='test') exit("Integration test requires APP_ENV=test\n");
require dirname(__DIR__).'/src/whatsapp_bootstrap.php';
require dirname(__DIR__).'/src/whatsapp_Webhook.php';
require dirname(__DIR__).'/src/whatsapp_Jobs.php';
require dirname(__DIR__).'/src/whatsapp_IntegrationAudit.php';
putenv('MASTER_KEY_BASE64='.base64_encode(str_repeat('K',32)));
putenv('META_APP_SECRET=integration-test-secret');
function ok(bool $v,string $name): void {
    if(!$v)throw new RuntimeException('Failed: '.$name);
    echo "OK: $name\n";
}
function denied(callable $fn,string $name): void {
    try{$fn();}catch(HttpError $e){ok($e->httpStatus>=400,$name);return;}
    throw new RuntimeException('Expected deny: '.$name);
}
$pdo=db();
$schema=file_get_contents(dirname(__DIR__).'/database/whatsapp_schema.sql');
preg_match_all('/CREATE TABLE whatsapp_[a-z_]+.*?ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;/s',$schema,$matches);
ok(count($matches[0])===22,'all 22 tables named whatsapp_*');
foreach($matches[0] as $sql)$pdo->exec($sql);
$seedAt=strpos($schema,'INSERT INTO whatsapp_plans(');
if($seedAt===false) throw new RuntimeException('Missing plan seed data');
$pdo->exec(substr($schema,$seedAt));
ok((int)$pdo->query("SELECT COUNT(*) FROM whatsapp_plans")->fetchColumn()===3,'three plans seeded');
$pdo->exec("INSERT INTO whatsapp_tenants(slug,name) VALUES ('cliente-a','Cliente A'),('cliente-b','Cliente B')");
$a=(int)tenantBySlug('cliente-a')['id'];$b=(int)tenantBySlug('cliente-b')['id'];
$pdo->prepare('INSERT INTO whatsapp_wabas(tenant_id,waba_id) VALUES (?,?)')->execute([$a,'111111111']);
$pdo->prepare('INSERT INTO whatsapp_wabas(tenant_id,waba_id) VALUES (?,?)')->execute([$b,'222222222']);
$ins=$pdo->prepare('INSERT INTO whatsapp_accounts(tenant_id,name,waba_id,phone_number_id,token_box) VALUES (?,?,?,?,?)');
$ins->execute([$a,'A1','111111111','100000001',seal('token-test-long-a')]);$a1=(int)$pdo->lastInsertId();
$ins->execute([$a,'A2','111111111','100000002',seal('token-test-long-a')]);$a2=(int)$pdo->lastInsertId();
$ins->execute([$b,'B1','222222222','200000001',seal('token-test-long-b')]);$b1=(int)$pdo->lastInsertId();
try{$pdo->prepare('INSERT INTO whatsapp_wabas(tenant_id,waba_id) VALUES (?,?)')->execute([$b,'111111111']);
    throw new RuntimeException('Duplicate WABA allowed');}
catch(PDOException $e){ok($e->getCode()==='23000','WABA unique across tenants');}
$keyA='wg_'.str_repeat('a',64);$keyB='wg_'.str_repeat('b',64);$keyA1='wg_'.str_repeat('c',64);
$ins=$pdo->prepare('INSERT INTO whatsapp_api_keys(tenant_id,account_id,name,token_hash) VALUES (?,?,?,?)');
$ins->execute([$a,null,'tenant-A',hash('sha256',$keyA)]);
$ins->execute([$b,null,'tenant-B',hash('sha256',$keyB)]);
$ins->execute([$a,$a1,'phone-A1',hash('sha256',$keyA1)]);
$_SERVER['HTTP_AUTHORIZATION']='Bearer '.$keyA;
$ctx=bearerContext();
ok((int)$ctx['tenant_id']===$a,'tenant authentication');
denied(fn()=>selectedAccount($ctx,null),'multiple numbers require header');
ok((int)selectedAccount($ctx,'100000001')['id']===$a1,'select first own number');
ok((int)selectedAccount($ctx,'100000002')['id']===$a2,'select second own number');
denied(fn()=>selectedAccount($ctx,'200000001'),'cannot select other tenant number');
$_SERVER['HTTP_AUTHORIZATION']='Bearer '.$keyA1;
$c=bearerContext();
ok((int)selectedAccount($c,null)['id']===$a1,'account-specific key');
denied(fn()=>selectedAccount($c,'100000002'),'account-specific key cannot access sibling');
$_SERVER['HTTP_AUTHORIZATION']='Bearer '.$keyB;
$c=bearerContext();
ok((int)selectedAccount($c,null)['id']===$b1,'other tenant independent');
denied(fn()=>selectedAccount($c,'100000001'),'other tenant denied');
$pdo->prepare("UPDATE whatsapp_tenants SET status='suspended' WHERE id=?")->execute([$a]);
$_SERVER['HTTP_AUTHORIZATION']='Bearer '.$keyA;
denied(fn()=>bearerContext(),'suspended tenant denied');
$pdo->prepare("UPDATE whatsapp_tenants SET status='active' WHERE id=?")->execute([$a]);
$pdo->prepare("UPDATE whatsapp_accounts SET status='suspended' WHERE id=?")->execute([$a1]);
$_SERVER['HTTP_AUTHORIZATION']='Bearer '.$keyA1;
denied(fn()=>bearerContext(),'suspended number API key denied');
$pdo->prepare("UPDATE whatsapp_accounts SET status='active' WHERE id=?")->execute([$a1]);

$event=['object'=>'whatsapp_business_account','entry'=>[[
    'id'=>'111111111','changes'=>[[
      'field'=>'messages','value'=>[
        'metadata'=>['phone_number_id'=>'100000001'],
        'messages'=>[['id'=>'wamid.test1','from'=>'5511999999999',
           'timestamp'=>(string)time(),'type'=>'text','text'=>['body'=>'ola']]]
      ]
    ]]
]]];
$raw=jsonString($event);
$sig='sha256='.hash_hmac('sha256',$raw,'integration-test-secret');
ok(Webhook::receive($raw,$sig)['events_saved']===1,'signed webhook ingested');
ok(Webhook::receive($raw,$sig)['events_saved']===0,'duplicate webhook ignored');
$s=$pdo->prepare('SELECT tenant_id,account_id FROM whatsapp_messages WHERE whatsapp_id=?');
$s->execute(['wamid.test1']);$row=$s->fetch();
ok((int)$row['tenant_id']===$a&&(int)$row['account_id']===$a1,'inbound message tenant scoped');

$beforeWebhookAudit=(int)$pdo->query('SELECT COUNT(*) FROM whatsapp_integration_requests')->fetchColumn();
WhatsAppIntegrationAudit::begin('POST','/webhooks/meta');
WhatsAppIntegrationAudit::setContext(['tenant_id'=>$a,'account_id'=>$a1]);
WhatsAppIntegrationAudit::setResponse(200,['events_saved'=>1]);
WhatsAppIntegrationAudit::flush();
ok((int)$pdo->query('SELECT COUNT(*) FROM whatsapp_integration_requests')->fetchColumn()===$beforeWebhookAudit,
    'Meta webhook traffic is excluded from external integration audit');

WhatsAppIntegrationAudit::begin('POST','/v1/conversations/100000001-5511999999999/messages');
WhatsAppIntegrationAudit::setContext([
    'tenant_id'=>$a,'account_id'=>$a1,'credential_id'=>71,
    'credential_type'=>'token','credential_name'=>'integration-test'
]);
WhatsAppIntegrationAudit::captureRequestPayload([
    'text'=>'external integration message','access_token'=>'do-not-store-this',
    'nested'=>['api_key'=>'also-private']
],null,null,128);
WhatsAppIntegrationAudit::setResponse(202,['status'=>'accepted','token'=>'never-store']);
WhatsAppIntegrationAudit::flush();
WhatsAppIntegrationAudit::flush();
$s=$pdo->prepare('SELECT tenant_id,account_id,protocol,operation,http_status,request_payload,response_payload
    FROM whatsapp_integration_requests WHERE tenant_id=? AND credential_id=?');
$s->execute([$a,71]);$audit=$s->fetch();
ok($audit&&(int)$audit['tenant_id']===$a&&(int)$audit['account_id']===$a1&&
    $audit['protocol']==='rest'&&(int)$audit['http_status']===202,'external REST transaction logged under its tenant');
ok((int)$pdo->query('SELECT COUNT(*) FROM whatsapp_integration_requests WHERE credential_id=71')->fetchColumn()===1,
    'integration audit flush is idempotent');
$auditPayload=(string)$audit['request_payload'].' '.(string)$audit['response_payload'];
ok(!str_contains($auditPayload,'do-not-store-this')&&!str_contains($auditPayload,'also-private')&&
    !str_contains($auditPayload,'never-store'),'integration audit redacts credential secrets');

WhatsAppIntegrationAudit::begin('POST','/mcp');
WhatsAppIntegrationAudit::setContext([
    'tenant_id'=>$b,'account_id'=>$b1,'credential_id'=>72,
    'credential_type'=>'token','credential_name'=>'tenant-b-integration-test'
]);
WhatsAppIntegrationAudit::captureRequestPayload(['jsonrpc'=>'2.0','method'=>'tools/call'], 'tools/call','messages_list',64);
WhatsAppIntegrationAudit::setResponse(200,['result'=>['content'=>[]]]);
WhatsAppIntegrationAudit::flush();
$s=$pdo->prepare('SELECT tenant_id,protocol,operation FROM whatsapp_integration_requests WHERE tenant_id=? AND credential_id=?');
$s->execute([$b,72]);$auditB=$s->fetch();
ok($auditB&&(int)$auditB['tenant_id']===$b&&$auditB['protocol']==='mcp'&&
    $auditB['operation']==='tools/call · messages_list','MCP transaction stays isolated in its tenant');

$s=$pdo->prepare('SELECT p.tenant_id,p.account_id,p.wa_id,p.status FROM whatsapp_mobile_push_jobs p
    JOIN whatsapp_messages m ON m.id=p.message_id WHERE m.whatsapp_id=?');
$s->execute(['wamid.test1']);$push=$s->fetch();
ok($push&&(int)$push['tenant_id']===$a&&(int)$push['account_id']===$a1&&
    $push['wa_id']==='5511999999999'&&$push['status']==='queued','inbound message queued for tenant FCM devices');
$mediaMessage=['id'=>'wamid.media-test','type'=>'image','image'=>['id'=>'metaMediaTest1']];
$mediaAssetId=WhatsAppMediaStore::enqueueFromWebhook($pdo,$a,$a1,'5511999999999',$mediaMessage);
$mediaAssetDuplicate=WhatsAppMediaStore::enqueueFromWebhook($pdo,$a,$a1,'5511999999999',$mediaMessage);
ok($mediaAssetId!==null&&$mediaAssetId>0&&$mediaAssetDuplicate===$mediaAssetId,'inbound media cache enqueue is idempotent');
$s=$pdo->prepare('SELECT tenant_id,account_id,wa_id,status FROM whatsapp_media_assets WHERE id=?');
$s->execute([$mediaAssetId]);$mediaAsset=$s->fetch();
ok($mediaAsset&&(int)$mediaAsset['tenant_id']===$a&&(int)$mediaAsset['account_id']===$a1&&
    $mediaAsset['wa_id']==='5511999999999'&&$mediaAsset['status']==='pending','media cache asset is tenant scoped and queued');
$mediaForB=WhatsAppMediaStore::enqueueFromWebhook($pdo,$b,$b1,'5511999999999',$mediaMessage);
ok($mediaForB!==null&&$mediaForB!==$mediaAssetId,'same media ID stays isolated between tenants');
try{$pdo->prepare('INSERT INTO whatsapp_contacts(tenant_id,account_id,wa_id) VALUES (?,?,?)')
    ->execute([$b,$a1,'5511988877766']);throw new RuntimeException('Cross-tenant write allowed');}
catch(PDOException $e){ok($e->getCode()==='23000','cross-tenant FK rejected');}
$job=Jobs::enqueueSend(accountByPhone('100000001'),
    ['to'=>'5511999999999','type'=>'text','text'=>['body'=>'Teste']],'test-tenant-job-01');
$s=$pdo->prepare('SELECT tenant_id,account_id FROM whatsapp_jobs WHERE id=?');
$s->execute([$job['job_id']]);$row=$s->fetch();
ok((int)$row['tenant_id']===$a&&(int)$row['account_id']===$a1,'job isolated');
echo "All multi-tenant integration tests passed\n";
