<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/whatsapp_bootstrap.php';
require dirname(__DIR__) . '/src/whatsapp_Rules.php';

function check(bool $condition, string $label): void {
    if (!$condition) { fwrite(STDERR, "FAIL: $label\n"); exit(1); }
    echo "OK: $label\n";
}
check(validPhone('5511999998888'), 'E.164 numeric WhatsApp ID');
check(!validPhone('+55 11 9999'), 'reject invalid phone');
check(validId('123456789012'), 'Graph numeric ID');
check(!validId('..'), 'reject path traversal');
$payload = Rules::normaliseMessage(['to'=>'5511999998888','type'=>'template','template'=>['name'=>'hello_world','language'=>['code'=>'en_US']]]);
check($payload['messaging_product'] === 'whatsapp', 'Meta product');
check($payload['recipient_type'] === 'individual', 'Meta recipient type');
try { Rules::normaliseMessage(['to'=>'5511999998888','type'=>'text','from'=>'wrong']); check(false,'blocked from'); }
catch (HttpError $e) { check(true,'blocked from'); }
$key = base64_encode(random_bytes(32));
putenv('MASTER_KEY_BASE64=' . $key);
$secret = 'sample-secret-' . bin2hex(random_bytes(8));
check(unseal(seal($secret)) === $secret, 'sodium encrypted secrets roundtrip');
check(hash_equals(hash_hmac('sha256', 'payload', 'abc'), hash_hmac('sha256','payload','abc')), 'HMAC primitive');
require dirname(__DIR__) . '/src/whatsapp_Webhook.php';
putenv('META_APP_SECRET=unit-webhook-secret');
putenv('META_VERIFY_TOKEN=unit-verify-token');
$raw = '{"object":"whatsapp_business_account","entry":[]}';
$signature = 'sha256=' . hash_hmac('sha256',$raw,'unit-webhook-secret');
check(Webhook::validSignature($raw,$signature), 'valid Meta webhook signature');
check(!Webhook::validSignature($raw.'x',$signature), 'reject tampered webhook');
$pdo=db();
$hasTable=static function(PDO $pdo,string $name): bool {
    $s=$pdo->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? LIMIT 1');
    $s->execute([$name]);
    return (bool)$s->fetchColumn();
};
$hadTenants=$hasTable($pdo,'whatsapp_tenants');
$hadMetaApps=$hasTable($pdo,'whatsapp_tenant_meta_apps');
if(!$hadTenants)$pdo->exec('CREATE TABLE whatsapp_tenants (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY) ENGINE=InnoDB');
try {
    check(Webhook::verifySubscription(['hub_mode'=>'subscribe','hub_verify_token'=>'unit-verify-token','hub_challenge'=>'2468'])==='2468', 'Meta verification challenge');
} finally {
    if(!$hadMetaApps)$pdo->exec('DROP TABLE IF EXISTS whatsapp_tenant_meta_apps');
    if(!$hadTenants)$pdo->exec('DROP TABLE IF EXISTS whatsapp_tenants');
}
echo "All tests passed\n";
