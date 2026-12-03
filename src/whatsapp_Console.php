<?php
declare(strict_types=1);
require_once __DIR__.'/whatsapp_bootstrap.php';
require_once __DIR__.'/whatsapp_Graph.php';
require_once __DIR__.'/whatsapp_Rules.php';
require_once __DIR__.'/whatsapp_Jobs.php';
require_once __DIR__.'/whatsapp_Portal.php';
require_once __DIR__.'/whatsapp_Campaigns.php';
require_once __DIR__.'/whatsapp_Fcm.php';
require_once __DIR__.'/whatsapp_MediaStore.php';

final class WhatsAppConsole {
    private static function redirect(string $path): never { header('Location: '.$path,true,303);exit; }
    private static function expectsJson(): bool {
        return str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT']??'')),'application/json');
    }
    private static function csrf(): string { return WhatsAppPortal::csrf(); }
    private static function user(): array {
        self::csrf();
        WhatsAppPortal::ensureNumberLimitSchema();
        $id=(int)($_SESSION['whatsapp_user_id']??0);
        if($id<1)self::redirect('/entrar');
        $s=db()->prepare('SELECT u.id,u.name,u.email,u.tenant_id,t.name AS company,t.slug,
            sub.status AS subscription_status,p.title AS plan_title,
            COALESCE(sub.max_numbers_override,p.max_numbers) AS max_numbers
            FROM whatsapp_users u JOIN whatsapp_tenants t ON t.id=u.tenant_id
            LEFT JOIN whatsapp_subscriptions sub ON sub.tenant_id=t.id
            LEFT JOIN whatsapp_plans p ON p.id=sub.plan_id
            WHERE u.id=? AND u.status="active" AND t.status="active" LIMIT 1');
        $s->execute([$id]);$user=$s->fetch();
        if(!$user){unset($_SESSION['whatsapp_user_id']);self::redirect('/entrar');}
        return $user;
    }
    private static function active(array $user): void {
        if(($user['subscription_status']??'')!=='active')
            throw new HttpError('A assinatura ainda não está ativa. Fale com o administrador da ZapApi.',403);
    }
    private static function csrfCheck(array $post): void {
        $token=$post['csrf']??null;
        if(!is_string($token)||!hash_equals(self::csrf(),$token))
            throw new HttpError('Sessão expirada. Atualize a página e tente novamente.',419);
    }
    private static function field(array $data,string $name,int $max=2048): string {
        $value=$data[$name]??'';
        if(!is_string($value))throw new HttpError('Dados do formulário inválidos.',422);
        $value=trim($value);
        if(strlen($value)>$max)throw new HttpError('Um dos campos excedeu o limite permitido.',422);
        return $value;
    }
    private static function accounts(int $tenantId,bool $activeOnly=false): array {
        $sql='SELECT id,name,waba_id,phone_number_id,status FROM whatsapp_accounts WHERE tenant_id=?';
        if($activeOnly)$sql.=' AND status="active"';
        $sql.=' ORDER BY id DESC';
        $s=db()->prepare($sql);$s->execute([$tenantId]);return $s->fetchAll();
    }
    private static function account(int $tenantId,int $id): array {
        if($id<1)throw new HttpError('Selecione uma conexão Meta.',422);
        $s=db()->prepare('SELECT * FROM whatsapp_accounts WHERE tenant_id=? AND id=? LIMIT 1');
        $s->execute([$tenantId,$id]);$account=$s->fetch();
        if(!$account)throw new HttpError('Conexão não encontrada nesta empresa.',404);
        if($account['status']!=='active')throw new HttpError('Esta conexão Meta está suspensa.',403);
        return $account;
    }
    private static function metaTemplates(array $account): array {
        $query=['fields'=>'id,name,language,category,status,rejected_reason,components,quality_score','limit'=>100];
        $templates=[];$seen=[];
        for($page=0;$page<10;$page++) {
            $result=Graph::call($account,'GET',$account['waba_id'].'/message_templates',null,$query);
            $items=$result['data']??[];
            if(!is_array($items))break;
            foreach($items as $item)if(is_array($item))$templates[]=$item;
            $cursor=$result['paging']['cursors']['after']??null;
            if(!is_string($cursor)||$cursor=