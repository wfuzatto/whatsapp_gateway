<?php
declare(strict_types=1);
require_once __DIR__.'/whatsapp_bootstrap.php';

/** Credenciais de webhook do aplicativo Meta configurado por tenant. */
final class WhatsAppTenantMetaApp {
    private static bool $ready=false;

    public static function ensureSchema(): void {
        if(self::$ready)return;
        db()->exec("CREATE TABLE IF NOT EXISTS whatsapp_tenant_meta_apps (
            tenant_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            app_id VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            app_secret_box TEXT DEFAULT NULL,
            verify_token_box TEXT DEFAULT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            FOREIGN KEY (tenant_id) REFERENCES whatsapp_tenants(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        self::$ready=true;
    }

    public static function forTenant(int $tenantId): array {
        self::ensureSchema();
        $s=db()->prepare('SELECT app_id,app_secret_box,verify_token_box,updated_at
            FROM whatsapp_tenant_meta_apps WHERE tenant_id=? LIMIT 1');
        $s->execute([$tenantId]);
        $row=$s->fetch();
        if(!$row)return ['configured'=>false,'app_id'=>'','has_secret'=>false,'verify_token'=>''];
        $verify='';
        if(is_string($row['verify_token_box']??null)&&$row['verify_token_box']!=='')
            $verify=unseal($row['verify_token_box']);
        return ['configured'=>true,'app_id'=>(string)$row['app_id'],
            'has_secret'=>is_string($row['app_secret_box']??null)&&$row['app_secret_box']!=='',
            'verify_token'=>$verify];
    }

    public static function save(int $tenantId,string $appId,string $appSecret,string $verifyToken): void {
        self::ensureSchema();
        if(!preg_match('/^[0-9]{1,40}$/D',$appId))throw new HttpError('Informe um Meta App ID válido.',422);
        if(strlen($appSecret)>256||($appSecret!==''&&!preg_match('/^[A-Za-z0-9_-]{8,256}$/D',$appSecret)))
            throw new HttpError('O App Secret informado é inválido.',422);
        if($verifyToken!==''&&(strlen($verifyToken)<8||strlen($verifyToken)>128||
            !preg_match('/^[A-Za-z0-9._*~-]+$/D',$verifyToken)))
            throw new HttpError('O token de verificação deve ter de 8 a 128 caracteres válidos.',422);

        $current=db()->prepare('SELECT app_secret_box,verify_token_box FROM whatsapp_tenant_meta_apps WHERE tenant_id=? LIMIT 1');
        $current->execute([$tenantId]);$existing=$current->fetch()?:[];
        $secretBox=$appSecret!==''?seal($appSecret):($existing['app_secret_box']??null);
        $verifyBox=$verifyToken!==''?seal($verifyToken):($existing['verify_token_box']??null);
        $s=db()->prepare('INSERT INTO whatsapp_tenant_meta_apps(tenant_id,app_id,app_secret_box,verify_token_box)
            VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE app_id=VALUES(app_id),
            app_secret_box=VALUES(app_secret_box),verify_token_box=VALUES(verify_token_box)');
        $s->execute([$tenantId,$appId,$secretBox,$verifyBox]);
    }

    /** Retorna a configuração de aplicativo do único tenant presente no payload. */
    public static function forWebhookWabas(array $wabaIds): ?array {
        self::ensureSchema();
        $ids=array_values(array_unique(array_filter($wabaIds,static fn($id)=>
            is_string($id)&&preg_match('/^[0-9]{1,40}$/D',$id))));
        if(!$ids)return null;
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $s=db()->prepare("SELECT w.tenant_id,w.waba_id,c.app_id,c.app_secret_box,c.verify_token_box
            FROM whatsapp_wabas w LEFT JOIN whatsapp_tenant_meta_apps c ON c.tenant_id=w.tenant_id
            WHERE w.waba_id IN ($marks)");
        $s->execute($ids);$rows=$s->fetchAll();
        if(count($rows)!==count($ids))return null;
        $tenants=[];
        foreach($rows as $row)$tenants[(int)$row['tenant_id']]=$row;
        if(count($tenants)!==1)return null;
        $config=array_values($tenants)[0];
        if($config['app_id']===null)return ['tenant_id'=>(int)$config['tenant_id'],
            'app_id'=>config('META_APP_ID'),'app_secret'=>config('META_APP_SECRET'),
            'verify_token'=>config('META_VERIFY_TOKEN'),'tenant_specific'=>false];
        $secret='';$verify='';
        if(is_string($config['app_secret_box'])&&$config['app_secret_box']!=='')
            $secret=unseal($config['app_secret_box']);
        if(is_string($config['verify_token_box'])&&$config['verify_token_box']!=='')
            $verify=unseal($config['verify_token_box']);
        return ['tenant_id'=>(int)$config['tenant_id'],'app_id'=>(string)$config['app_id'],
            'app_secret'=>$secret,'verify_token'=>$verify,'tenant_specific'=>true];
    }

    public static function verifyTokenMatches(string $token): bool {
        if($token==='')return false;
        self::ensureSchema();
        $s=db()->query('SELECT verify_token_box FROM whatsapp_tenant_meta_apps WHERE verify_token_box IS NOT NULL');
        while($row=$s->fetch()){
            try{$expected=unseal((string)$row['verify_token_box']);}
            catch(Throwable $e){continue;}
            if($expected!==''&&hash_equals($expected,$token))return true;
        }
        $fallback=config('META_VERIFY_TOKEN');
        return $fallback!==''&&hash_equals($fallback,$token);
    }
}

