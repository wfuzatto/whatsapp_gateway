<?php
declare(strict_types=1);
require_once __DIR__ . '/whatsapp_bootstrap.php';
require_once __DIR__ . '/whatsapp_Fcm.php';
require_once __DIR__ . '/whatsapp_Rules.php';
require_once __DIR__ . '/whatsapp_TenantMetaApp.php';
require_once __DIR__ . '/whatsapp_MediaStore.php';

final class Webhook {
    public static function verifySubscription(array $query): string {
        $mode = $query['hub_mode'] ?? $query['hub.mode'] ?? '';
        $token = $query['hub_verify_token'] ?? $query['hub.verify_token'] ?? '';
        $challenge = $query['hub_challenge'] ?? $query['hub.challenge'] ?? '';
        if ($mode !== 'subscribe' || !is_string($token) ||
            !WhatsAppTenantMetaApp::verifyTokenMatches($token) || !is_string($challenge))
            throw new HttpError('Webhook verification failed', 403);
        return $challenge;
    }
    public static function validSignature(string $raw, string $signature,array $wabaIds=[]): bool {
        if(!preg_match('/^sha256=[0-9a-f]{64}$/D',$signature))return false;
        // Mantém a assinatura do helper legado usada por verificações internas;
        // eventos recebidos sempre precisam trazer WABA IDs (ver receive()).
        $config=$wabaIds?WhatsAppTenantMetaApp::forWebhookWabas($wabaIds):null;
        $secret=$config?(string)($config['app_secret']??''):config('META_APP_SECRET');
        if($secret==='')return false;
        return hash_equals('sha256='.hash_hmac('sha256',$raw,$secret),$signature);
    }
    public static function receive(string $raw, string $signature): array {
        try { $body = json_decode($raw, true, 64, JSON_THROW_ON_ERROR); }
        catch (JsonException $e) { throw new HttpError('Invalid webhook JSON'); }
        if (!is_array($body) || ($body['object'] ?? '') !== 'whatsapp_business_account' ||
            !isset($body['entry']) || !is_array($body['entry'])) throw new HttpError('Unexpected webhook object');
        $wabaIds=[];
        foreach($body['entry'] as $entry)if(is_array($entry)){
            $entryId=$entry['id']??null;
            if(is_string($entryId)||is_int($entryId))$wabaIds[]=(string)$entryId;
        }
        if(!$wabaIds||!self::validSignature($raw,$signature,$wabaIds))
            throw new HttpError('Invalid webhook signature',403);
        $pdo = db();
        $saved = 0;
        $pushJobIds=[];
        $mediaAssetIds=[];
        WhatsAppMediaStore::ensureSchema();
        WhatsAppFcm::ensureSchema();
        Rules::ensureStatusEventSchema($pdo);
        $pdo->beginTransaction();
        try {
            foreach ($body['entry'] as $entry) {
                if (!is_array($entry)) continue;
                $entryId = (string)($entry['id'] ?? '');
                foreach (($entry['changes'] ?? []) as $change) {
                    if (!is_array($change)) continue;
                    $value = $change['value'] ?? [];
                    if (!is_array($value)) $value = [];
                    $phoneId = (string)($value['metadata']['phone_number_id'] ?? '');
                    $account = $phoneId !== '' ? accountByPhone($phoneId) : accountByWaba($entryId);
                    // Evento sem vinculacao verificavel a tenant nunca entra no banco.
                    if (!$account || ($entryId!=='' && $account['waba_id']!==$entryId)) continue;
                    $tenantId = (int)$account['tenant_id'];
                    $accountId = (int)$account['id'];
                    $eventKey = hash('sha256', $entryId . "\n" . jsonString($change));
                    $field = substr((string)($change['field'] ?? 'unknown'), 0, 80);
                    $stmt = $pdo->prepare('INSERT IGNORE INTO whatsapp_webhook_events(tenant_id,account_id,event_key,event_type,payload) VALUES (?,?,?,?,?)');
                    $stmt->execute([$tenantId, $accountId, $eventKey, $field, jsonString(['entry_id'=>$entryId,'change'=>$change])]);
                    $isNewEvent=$stmt->rowCount()===1;
                    if($isNewEvent)$saved++;
                    if ($accountId !== null) {
           