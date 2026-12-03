<?php
declare(strict_types=1);
require_once __DIR__.'/whatsapp_bootstrap.php';
require_once __DIR__.'/whatsapp_Graph.php';

/** Private, tenant-scoped cache for media received through WhatsApp webhooks. */
final class WhatsAppMediaStore {
    private const MAX_MEDIA_BYTES=104857600;
    private static bool $schemaReady=false;

    public static function ensureSchema(): void {
        if(self::$schemaReady)return;
        db()->exec("CREATE TABLE IF NOT EXISTS whatsapp_media_assets (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            tenant_id BIGINT UNSIGNED NOT NULL,
            account_id BIGINT UNSIGNED NOT NULL,
            wa_id VARCHAR(32) NOT NULL,
            whatsapp_id VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
            media_id VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            status ENUM('pending','processing','retry','ready','failed') NOT NULL DEFAULT 'pending',
            storage_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
            mime_type VARCHAR(120) DEFAULT NULL,
            file_size BIGINT UNSIGNED DEFAULT NULL,
            sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
            attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            next_attempt_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            locked_at DATETIME DEFAULT NULL,
            last_error VARCHAR(1000) DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_media_asset (account_id,media_id),
            INDEX idx_media_asset_claim (status,next_attempt_at,id),
            INDEX idx_media_asset_conversation (tenant_id,account_id,wa_id,created_at),
            FOREIGN KEY (tenant_id,account_id) REFERENCES whatsapp_accounts(tenant_id,id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        self::$schemaReady=true;
    }

    public static function validMediaId(string $mediaId): bool {
        return preg_match('/^[A-Za-z0-9_-]{1,255}$/D',$mediaId)===1;
    }

    /** Called inside the webhook transaction so media work survives webhook retries. */
    public static function enqueueFromWebhook(PDO $pdo,int $tenantId,int $accountId,string $waId,array $message): ?int {
        $type=(string)($message['type']??'');
        if(!in_array($type,['image','video','audio','document','sticker'],true))return null;
        $payload=$message[$type]??null;
        $mediaId=is_array($payload)?($payload['id']??null):null;
        $whatsappId=$message['id']??null;
        if(!is_string($mediaId)||!self::validMediaId($mediaId)||!is_string($whatsappId)||$whatsappId===''||
            !validPhone($waId))return null;
        return self::enqueue($pdo,$tenantId,$accountId,$waId,$whatsappId,$mediaId);
    }

    private static function enqueue(PDO $pdo,int $tenantId,int $accountId,string $waId,?string $whatsappId,string $mediaId): int {
        $s=$pdo->prepare('INSERT IGNORE INTO whatsapp_media_assets(tenant_id,account_id,wa_id,whatsapp_id,media_id)
            VALUES (?,?,?,?,?)');
        $s->execute([$tenantId,$accountId,$waId,$whatsappId,$mediaId]);
        $s=$pdo->prepare('SELECT id FROM whatsapp_media_assets WHERE tenant_id=? AND account_id=? AND media_id=? LIMIT 1');
        $s->execute([$tenantId,$accountId,$mediaId]);
        return (int)($s->fetchColumn()?:0);
    }

    public static function claim(): ?array { return self::claimOne(null); }

    private static function claimOne(?int $assetId): ?array {
        self::ensureSchema();
        $pdo=db();
        $pdo->exec("UPDATE whatsapp_media_assets SET status='retry',locked_at=NULL,next_attempt_at=UTC_TIMESTAMP()
            WHERE status='processing' AND locked_at<UTC_TIMESTAMP()-INTERVAL 10 MINUTE");
        $pdo->beginTransaction();
        try {
            $where="status IN ('pending','retry') AND next_attempt_at<=UTC_TIMESTAMP()";
            if($assetId!==null)$where.=' AND id=?';
            $s=$pdo->prepare("SELECT id