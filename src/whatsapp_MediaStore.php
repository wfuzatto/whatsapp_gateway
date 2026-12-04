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
            $s=$pdo->prepare('SELECT id,tenant_id,account_id,wa_id,whatsapp_id,media_id,attempts
                FROM whatsapp_media_assets WHERE '.$where.' ORDER BY id LIMIT 1 FOR UPDATE');
            $s->execute($assetId===null?[]:[$assetId]);
            $asset=$s->fetch();
            if(!$asset){$pdo->commit();return null;}
            $pdo->prepare("UPDATE whatsapp_media_assets SET status='processing',attempts=attempts+1,locked_at=UTC_TIMESTAMP()
                WHERE id=?")->execute([$asset['id']]);
            $pdo->commit();
            $asset['attempts']=(int)$asset['attempts']+1;
            return $asset;
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }

    /** Run one webhook-created download after the webhook acknowledgement. */
    public static function processPendingById(int $assetId): void {
        if($assetId<1)return;
        $asset=self::claimOne($assetId);
        if($asset)self::process($asset);
    }

    public static function process(array $asset): void {
        $download=null;
        try {
            $s=db()->prepare('SELECT a.* FROM whatsapp_accounts a JOIN whatsapp_tenants t ON t.id=a.tenant_id
                WHERE a.tenant_id=? AND a.id=? AND t.status="active" LIMIT 1');
            $s->execute([$asset['tenant_id'],$asset['account_id']]);
            $account=$s->fetch();
            if(!$account)throw new HttpError('Conta Meta não disponível para baixar a mídia.',404);
            try{$download=Graph::downloadMedia($account,(string)$asset['media_id'],self::MAX_MEDIA_BYTES);}
            catch(MetaFailure $e){
                // A URL assinada pode ter expirado durante a transferência; obtenha outra da Meta uma vez.
                if($e->upstreamStatus!==404)throw $e;
                $download=Graph::downloadMedia($account,(string)$asset['media_id'],self::MAX_MEDIA_BYTES);
            }
            $stored=self::writeFile((int)$asset['tenant_id'],(int)$asset['account_id'],(string)$asset['media_id'],$download);
            $s=db()->prepare("UPDATE whatsapp_media_assets SET status='ready',storage_key=?,mime_type=?,file_size=?,sha256=?,
                locked_at=NULL,last_error=NULL,next_attempt_at=UTC_TIMESTAMP() WHERE id=? AND tenant_id=? AND account_id=?");
            $s->execute([$stored['storage_key'],$stored['mime_type'],$stored['file_size'],$stored['sha256'],
                $asset['id'],$asset['tenant_id'],$asset['account_id']]);
        }catch(Throwable $e){self::recordFailure($asset,$e);}
        finally{if(is_array($download)&&is_resource($download['stream']??null))fclose($download['stream']);}
    }

    private static function recordFailure(array $asset,Throwable $error): void {
        $expired=$error instanceof MetaFailure&&$error->upstreamStatus===404;
        $tooLarge=$error instanceof HttpError&&$error->httpStatus===413;
        $attempts=(int)($asset['attempts']??1);
        $permanent=$expired||$tooLarge||($error instanceof HttpError&&in_array($error->httpStatus,[400,422],true));
        $failed=$permanent||$attempts>=6;
        $code=$expired?'media_expired':($tooLarge?'media_too_large':($failed?'media_download_failed':'media_download_retry'));
        $delay=min(3600,(int)(pow(2,min($attempts,8))*15)+random_int(0,10));
        $s=db()->prepare("UPDATE whatsapp_media_assets SET status=?,last_error=?,locked_at=NULL,
            next_attempt_at=IF(?='retry',DATE_ADD(UTC_TIMESTAMP(),INTERVAL ? SECOND),UTC_TIMESTAMP())
            WHERE id=? AND tenant_id=? AND account_id=?");
        $status=$failed?'failed':'retry';
        $s->execute([$status,$code,$status,$delay,$asset['id'],$asset['tenant_id'],$asset['account_id']]);
        error_log('WhatsApp media cache: '.$code);
    }

    private static function privateRoot(): string {
        $root=config('WHATSAPP_MEDIA_STORAGE_DIR');
        if($root==='')$root=dirname(__DIR__,2).DIRECTORY_SEPARATOR.'whatsapp_media_store';
        if(is_link($root))throw new RuntimeException('Mídias privadas não podem usar um link simbólico.');
        if(!is_dir($root)&&!@mkdir($root,0700,true)&&!is_dir($root))
            throw new RuntimeException('Não foi possível criar o armazenamento privado de mídia.');
        @chmod($root,0700);
        $real=realpath($root);$public=realpath(dirname(__DIR__));
        if($real===false)throw new RuntimeException('Armazenamento privado de mídia indisponível.');
        if($public!==false){
            $prefix=rtrim($public,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
            $compareReal=strtolower($real);$comparePublic=strtolower(rtrim($public,DIRECTORY_SEPARATOR));
            if($compareReal===$comparePublic||str_starts_with($compareReal,strtolower($prefix)))
                throw new RuntimeException('O armazenamento de mídia precisa ficar fora da pasta pública.');
        }
        return $real;
    }

    private static function mediaPath(int $tenantId,int $accountId,string $storageKey): string {
        if($tenantId<1||$accountId<1||!preg_match('/^[a-f0-9]{64}$/D',$storageKey))
            throw new RuntimeException('Referência de mídia inválida.');
        $root=self::privateRoot();
        $directory=$root.DIRECTORY_SEPARATOR.$tenantId.DIRECTORY_SEPARATOR.$accountId;
        if(is_link($directory))throw new RuntimeException('Diretório de mídia inválido.');
        if(!is_dir($directory)&&!@mkdir($directory,0700,true)&&!is_dir($directory))
            throw new RuntimeException('Não foi possível criar a pasta privada de mídia.');
        @chmod($directory,0700);
        $real=realpath($directory);
        if($real===false||!str_starts_with(strtolower($real),strtolower(rtrim($root,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)))
            throw new RuntimeException('Caminho de mídia fora do armazenamento privado.');
        return $real.DIRECTORY_SEPARATOR.$storageKey.'.bin';
    }

    private static function writeFile(int $tenantId,int $accountId,string $mediaId,array $download): array {
        $stream=$download['stream']??null;
        if(!is_resource($stream))throw new RuntimeException('Download da Meta sem conteúdo binário.');
        $directory=self::privateRoot().DIRECTORY_SEPARATOR.$tenantId.DIRECTORY_SEPARATOR.$accountId;
        if(is_link($directory))throw new RuntimeException('Diretório privado de mídia inválido.');
        if(!is_dir($directory)&&!@mkdir($directory,0700,true)&&!is_dir($directory))
            throw new RuntimeException('Não foi possível preparar o armazenamento da mídia.');
        @chmod($directory,0700);
        $key=hash('sha256',$mediaId);$target=self::mediaPath($tenantId,$accountId,$key);
        $temporary=dirname($target).DIRECTORY_SEPARATOR.'.'.$key.'.'.bin2hex(random_bytes(10)).'.tmp';
        $out=@fopen($temporary,'xb');
        if($out===false)throw new RuntimeException('Não foi possível criar o arquivo temporário da mídia.');
        try{
            rewind($stream);
            $bytes=stream_copy_to_stream($stream,$out);
            if(!is_int($bytes)||$bytes<1||$bytes>self::MAX_MEDIA_BYTES)
                throw new HttpError('A mídia excede o tamanho máximo permitido.',413);
            if(!fflush($out))throw new RuntimeException('Não foi possível concluir a gravação da mídia.');
        }catch(Throwable $e){fclose($out);@unlink($temporary);throw $e;}
        fclose($out);
        @chmod($temporary,0600);
        if(!@rename($temporary,$target)){@unlink($temporary);throw new RuntimeException('Não foi possível salvar a mídia em armazenamento privado.');}
        @chmod($target,0600);
        $sha=hash_file('sha256',$target);
        if(!is_string($sha))throw new RuntimeException('Não foi possível validar a mídia salva.');
        $mime=strtolower(trim(explode(';',(string)($download['mime_type']??'application/octet-stream'))[0]));
        if(!preg_match('~^[a-z0-9.+-]+/[a-z0-9.+-]+$~iD',$mime))$mime='application/octet-stream';
        return ['storage_key'=>$key,'mime_type'=>$mime,'file_size'=>$bytes,'sha256'=>$sha];
    }

    private static function asset(int $tenantId,int $accountId,string $mediaId): ?array {
        $s=db()->prepare('SELECT * FROM whatsapp_media_assets WHERE tenant_id=? AND account_id=? AND media_id=? LIMIT 1');
        $s->execute([$tenantId,$accountId,$mediaId]);$row=$s->fetch();return $row?:null;
    }

    /** Return a cached file, or download it while the webhook media ID is still available. */
    public static function ensureAvailable(array $account,int $tenantId,string $waId,string $mediaId,?string $whatsappId): array {
        self::ensureSchema();
        if(!self::validMediaId($mediaId)||!validPhone($waId))throw new HttpError('Mídia inválida.',422);
        $accountId=(int)$account['id'];$asset=self::asset($tenantId,$accountId,$mediaId);
        if(!$asset){
            self::enqueue(db(),$tenantId,$accountId,$waId,$whatsappId,$mediaId);
            $asset=self::asset($tenantId,$accountId,$mediaId);
        }
        if(!$asset)throw new RuntimeException('Não foi possível preparar a mídia.');
        if($asset['status']==='ready'&&is_string($asset['storage_key']??null)){
            try{$path=self::mediaPath($tenantId,$accountId,$asset['storage_key']);}
            catch(Throwable $e){$path='';}
            if($path!==''&&!is_link($path)&&is_file($path))return $asset+['path'=>$path];
            db()->prepare("UPDATE whatsapp_media_assets SET status='retry',next_attempt_at=UTC_TIMESTAMP(),last_error='cached_file_missing'
                WHERE id=? AND tenant_id=? AND account_id=?")->execute([$asset['id'],$tenantId,$accountId]);
            $asset['status']='retry';$asset['last_error']='cached_file_missing';
        }
        if($asset['status']==='failed'&&($asset['last_error']??'')==='media_expired')
            throw new HttpError('A Meta não disponibiliza mais esta mídia antiga. As próximas mídias serão guardadas no servidor.',410);
        if($asset['status']==='failed'){
            db()->prepare("UPDATE whatsapp_media_assets SET status='retry',attempts=0,next_attempt_at=UTC_TIMESTAMP(),last_error=NULL
                WHERE id=? AND tenant_id=? AND account_id=?")->execute([$asset['id'],$tenantId,$accountId]);
        }
        self::processPendingById((int)$asset['id']);
        $asset=self::asset($tenantId,$accountId,$mediaId);
        if($asset&&$asset['status']==='ready'&&is_string($asset['storage_key']??null)){
            try{$path=self::mediaPath($tenantId,$accountId,$asset['storage_key']);}
            catch(Throwable $e){$path='';}
            if($path!==''&&!is_link($path)&&is_file($path))return $asset+['path'=>$path];
        }
        if($asset&&($asset['last_error']??'')==='media_expired')
            throw new HttpError('A Meta não disponibiliza mais esta mídia antiga. As próximas mídias serão guardadas no servidor.',410);
        throw new HttpError('A mídia ainda não pôde ser baixada. Tente novamente em instantes.',503);
    }
}
