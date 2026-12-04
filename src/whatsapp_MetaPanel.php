<?php
declare(strict_types=1);
require_once __DIR__.'/whatsapp_Portal.php';
require_once __DIR__.'/whatsapp_Graph.php';
require_once __DIR__.'/whatsapp_TenantMetaApp.php';

/**
 * Integracao Meta para usuario proprietario de um tenant ativo.
 * Credenciais Meta NUNCA sao retornadas ao navegador depois de gravadas.
 */
final class WhatsAppMetaPanel {
    private const SETTINGS_SECTIONS = [
        'conectar'=>'conectar',
        'conexoes'=>'conexoes',
        'templates'=>'templates',
        'aprovacoes'=>'aprovacoes',
        'webhooks'=>'webhooks',
        'api'=>'api',
        'mcp_hook'=>'mcp_hook'
    ];

    private static function sectionForAction(string $action): string {
        return match($action){
            'connect'=>'conectar',
            'delete_account','check'=>'conexoes',
            'check_subscription'=>'webhooks',
            'save_tenant_meta_app'=>'webhooks',
            'submit'=>'templates',
            'subscribe'=>'webhooks',
            'key_create','key_revoke'=>'api',
            default=>'conectar'
        };
    }

    private static function safeAccountId(mixed $value): int {
        if(is_int($value))return $value>0?$value:0;
        return is_string($value)&&ctype_digit($value)?(int)$value:0;
    }

    private static function currentUser(): array {
        WhatsAppPortal::csrf();
        WhatsAppPortal::ensureNumberLimitSchema();
        $userId=(int)($_SESSION['whatsapp_user_id']??0);
        if($userId<1) throw new HttpError('Faça login para acessar as integrações.',401);
        $s=db()->prepare("SELECT u.id,u.name,u.tenant_id,t.name AS company,t.status AS tenant_status,
            s.status AS subscription_status,
            COALESCE(s.max_numbers_override,p.max_numbers) AS max_numbers
            FROM whatsapp_users u JOIN whatsapp_tenants t ON t.id=u.tenant_id
            LEFT JOIN whatsapp_subscriptions s ON s.tenant_id=t.id
            LEFT JOIN whatsapp_plans p ON p.id=s.plan_id
            WHERE u.id=? AND u.status='active' AND t.status='active' LIMIT 1");
        $s->execute([$userId]);$user=$s->fetch();
        if(!$user)throw new HttpError('Sessão inválida ou cliente suspenso.',403);
        return $user;
    }
    private static function active(array $user): void {
        if(($user['subscription_status']??'')!=='active')
            throw new HttpError('A assinatura precisa estar ativa para conectar a Meta.',403);
    }
    private static function csrf(array $data): void {
        if(!is_string($data['csrf']??null) ||
            !hash_equals(WhatsAppPortal::csrf(),$data['csrf']))
            throw new HttpError('Sessão expirada. Atualize a página.',419);
    }
    private static function field(array $post,string $name,int $max=1024): string {
        if(!is_string($post[$name]??''))throw new HttpError('Campo inválido: '.$name,422);
        $value=trim($post[$name]);
        if(strlen($value)>$max)throw new HttpError('Texto muito grande: '.$name,422);
        return $value;
    }
    private static function account(int $tenantId,int $id): array {
        if($id<=0)throw new HttpError('Selecione um número conectado.',422);
        $s=db()->prepare("SELECT id,tenant_id,name,waba_id,phone_number_id,status,token_box,
                    created_at FROM whatsapp_accounts WHERE tenant_id=? AND id=? LIMIT 1");
        $s->execute([$tenantId,$id]);$a=$s->fetch();
        if(!$a)throw new HttpError('Esta conexão não pertence à sua empresa.',404);
        return $a;
    }
    private static function listAccounts(int $tenantId): array {
        $s=db()->prepare('SELECT id,name,waba_id,phone_number_id,status,created_at
                     FROM whatsapp_accounts WHERE tenant_id=? ORDER BY id DESC');
        $s->execute([$tenantId]);return $s->fetchAll();
    }
    private static function accountId(array $post): int {
        $raw=$post['account_id']??'';
        if(!is_string($raw)||!ctype_digit($raw))throw new HttpError('Número inválido.',422);
        return (int)$raw;
    }
    private static function flash(string $msg,string $type='success'): never {
        $_SESSION['whatsapp_meta_flash']=['message'=>$msg,'type'=>$type];
        $action=(string)($_POST['action']??'');
        $section=self::sectionForAction($action);
        $query=['secao'=>$section];
        if($action!=='delete_account'){
            $accountId=self::safeAccountId($_POST['account_id']??null);
            if($accountId>0)$query['conta']=(string)$accountId;
        }
        header('Location: /painel/meta?'.http_build_query($query).'#'.$section,true,303);exit;
    }
    /**
     * A Meta frequentemente retorna apenas "Invalid parameter" em error.message.
     * Os detalhes reais geralmente estao em error_user_msg ou error_data.details.
     * Nunca incluir o corpo de requisicao nem o Access Token no diagnostico.
     */
    public static function formatMetaError(MetaFailure $e): string {
        $error=$e->metaBody['error']??[];
        if(!is_array($error)) $error=[];
        $code=(int)($error['code']??0);
        $subcode=(int)($error['error_subcode']??0);
        $prefix='Meta HTTP '.$e->upstreamStatus;
        if($code)$prefix.=' (código '.$code.($subcode?'/'.$subcode:'').')';
        $pieces=[];
        $details=$error['error_data']??[];
        $candidates=[
            $error['error_user_title']??null,
            $error['error_user_msg']??null,
            is_array($details)?($details['details']??null):null,
            $error['message']??null
        ];
        foreach($candidates as $part){
            if(!is_string($part)||trim($part)==='')continue;
            $part=self::safeMetaText($part);
            if($part===''||in_array(strtolower($part),['invalid parameter','solicitação rejeitada'],true)
                && count($pieces)>0)continue;
            if(!in_array($part,$pieces,true))$pieces[]=$part;
            if(count($pieces)>=3)break;
        }
        if(!$pieces)$pieces[]='Requisição rejeitada pela Meta';
        if($code===100 && count($pieces)===1 &&
            strtolower($pieces[0])==='invalid parameter')
            $pieces[]='A Meta não informou o campo inválido. Confira componentes, exemplos e permissões do WABA.';
        $fieldPaths=$details['blame_field_specs']??null;
        if(is_array($fieldPaths)){
            $fields=[];
            foreach($fieldPaths as $fieldPath){
                if(!is_array($fieldPath))continue;
                $segments=array_filter($fieldPath,static fn($x)=>is_string($x)||
                    is_int($x));
                $path=implode('.',array_map('strval',$segments));
                if(preg_match('/^[a-zA-Z0-9_.]{1,100}$/D',$path))$fields[]=$path;
            }
            if($fields)$pieces[]='Campo(s): '.implode(', ',array_slice($fields,0,3));
        }
        $trace=$error['fbtrace_id']??null;
        if(is_string($trace)&&preg_match('/^[A-Za-z0-9_-]{6,128}$/D',$trace))
            $pieces[]='Meta trace: '.$trace;
        return substr($prefix.': '.implode(' | ',$pieces),0,1050);
    }
    private static function safeMetaText(string $part): string {
        $part=trim(preg_replace('/[\\x00-\\x1f\\x7f]+/u',' ', $part)??'');
        // Informacoes arbitrarias de terceiros nao devem reexibir segredos.
        $part=preg_replace('/\\bBearer\\s+\\S+/i','Bearer [oculto]',$part)??$part;
        $part=preg_replace('/\\b(EAA[A-Za-z0-9_-]{18,})\\b/','[token oculto]',$part)??$part;
        $part=preg_replace('/(access_token[=:]\\s*)[^,\\s]+/i','$1[oculto]',$part)??$part;
        return substr($part,0,240);
    }
    private static function metaError(MetaFailure $e): HttpError {
        return new HttpError(self::formatMetaError($e),422);
    }
    private static function verifyPhone(array $credential,string $waba,string $phone): void {
        $cursor=null;$visited=[];$matched=false;
        for($page=0;$page<8;$page++){
            $query=['fields'=>'id,display_phone_number,verified_name','limit'=>100];
            if($cursor!==null)$query['after']=$cursor;
            $r=Graph::call($credential,'GET',$waba.'/phone_numbers',null,$query);
            foreach(($r['data']??[]) as $item)if((string)($item['id']??'')===$phone)$matched=true;
            if($matched)return;
            $next=$r['paging']['cursors']['after']??null;
            if(!is_string($next)||$next===''||isset($visited[$next]))break;
            $visited[$next]=true;$cursor=$next;
        }
        throw new HttpError('O Phone Number ID não foi encontrado no WABA informado (ou faltam permissões).',422);
    }
    private static function connect(array $user,array $post): never {
        self::active($user);
        $name=self::field($post,'name',120);
        $waba=self::field($post,'waba_id',40);
        $phone=self::field($post,'phone_number_id',40);
        $token=self::field($post,'access_token',4096);
        if(strlen($name)<2 || !validId($waba) || !validId($phone) ||
            strlen($token)<30 || !preg_match('/^[A-Za-z0-9._|:-]+$/D',$token))
            throw new HttpError('Confira nome, WABA ID, Phone Number ID e token de acesso.',422);
        $cred=['token_box'=>seal($token)];
        // Teste real de permissões ANTES de persistir o token.
        self::verifyPhone($cred,$waba,$phone);
        Graph::call($cred,'GET',$waba.'/message_templates',null,['limit'=>1]);
        $pdo=db();$pdo->beginTransaction();
        try{
            $tenant=(int)$user['tenant_id'];
            $s=$pdo->prepare('SELECT id FROM whatsapp_tenants WHERE id=? FOR UPDATE');
            $s->execute([$tenant]);
            $s=$pdo->prepare("SELECT s.status,COALESCE(s.max_numbers_override,p.max_numbers) AS max_numbers FROM whatsapp_subscriptions s
                   JOIN whatsapp_plans p ON p.id=s.plan_id WHERE s.tenant_id=?");
            $s->execute([$tenant]);$sub=$s->fetch();
            if(!$sub||$sub['status']!=='active')
                throw new HttpError('Sua assinatura não está ativa.',403);
            $s=$pdo->prepare('SELECT tenant_id FROM whatsapp_wabas WHERE waba_id=? FOR UPDATE');
            $s->execute([$waba]);$wabaOwner=$s->fetch();
            if($wabaOwner && (int)$wabaOwner['tenant_id']!==$tenant)
                throw new HttpError('Este WABA já está vinculado a outro cliente.',409);
            $s=$pdo->prepare('SELECT id,tenant_id FROM whatsapp_accounts WHERE phone_number_id=? FOR UPDATE');
            $s->execute([$phone]);$existing=$s->fetch();
            if($existing && (int)$existing['tenant_id']!==$tenant)
                throw new HttpError('Este número já está vinculado a outro cliente.',409);
            if(!$existing){
                $s=$pdo->prepare('SELECT COUNT(*) FROM whatsapp_accounts WHERE tenant_id=?');
                $s->execute([$tenant]);
                if((int)$s->fetchColumn()>=(int)$sub['max_numbers'])
                    throw new HttpError('Seu plano já atingiu o limite de números.',422);
            }
            if(!$wabaOwner){
                $s=$pdo->prepare('INSERT INTO whatsapp_wabas(tenant_id,waba_id) VALUES (?,?)');
                $s->execute([$tenant,$waba]);
            }
            if($existing){
                $s=$pdo->prepare('UPDATE whatsapp_accounts
                    SET name=?,waba_id=?,token_box=?,status="active" WHERE id=? AND tenant_id=?');
                $s->execute([$name,$waba,$cred['token_box'],$existing['id'],$tenant]);
                $id=(int)$existing['id'];
            }else{
                $s=$pdo->prepare('INSERT INTO whatsapp_accounts
                   (tenant_id,name,waba_id,phone_number_id,token_box)
                   VALUES (?,?,?,?,?)');
                $s->execute([$tenant,$name,$waba,$phone,$cred['token_box']]);
                $id=(int)$pdo->lastInsertId();
            }
            $pdo->commit();
        }catch(Throwable $e){
            if($pdo->inTransaction())$pdo->rollBack();
            if($e instanceof PDOException && $e->getCode()==='23000')
                throw new HttpError('WABA ou número já associado a outra conta.',409);
            throw $e;
        }
        audit($id,'meta.account.connected',['waba_id'=>$waba,'phone_number_id'=>$phone]);
        self::flash('Conexão validada com a Meta e token armazenado criptografado.');
    }
    private static function deleteAccount(array $user,array $post): never {
        $tenantId=(int)$user['tenant_id'];
        $accountId=self::accountId($post);
        if(($post['confirm_delete']??null)!=='1')
            throw new HttpError('Confirme a remoção do número e dos dados associados.',422);

        // Prepare as tabelas auxiliares antes da transação (DDL pode efetuar commit implícito no MySQL).
        require_once __DIR__.'/whatsapp_Campaigns.php';
        require_once __DIR__.'/whatsapp_Fcm.php';
        require_once __DIR__.'/whatsapp_Rules.php';
        WhatsAppApiSecurity::ensureSchema();
        WhatsAppCampaigns::ensureSchema();
        WhatsAppFcm::ensureSchema();
        WhatsAppFcm::ensureReadCursorSchema();
        Rules::ensureStatusEventSchema();

        $pdo=db();
        $pdo->beginTransaction();
        try {
            $st=$pdo->prepare('SELECT id,name,waba_id,phone_number_id FROM whatsapp_accounts
                WHERE tenant_id=? AND id=? FOR UPDATE');
            $st->execute([$tenantId,$accountId]);
            $account=$st->fetch();
            if(!$account)throw new HttpError('Este número não pertence à sua empresa ou já foi removido.',404);

            $st=$pdo->prepare("SELECT id FROM whatsapp_campaigns
                WHERE tenant_id=? AND account_id=? AND status='sending' FOR UPDATE");
            $st->execute([$tenantId,$accountId]);
            if($st->fetch())throw new HttpError('Há uma campanha enviando neste número. Aguarde o término e tente novamente.',409);

            $st=$pdo->prepare("SELECT id,status FROM whatsapp_jobs WHERE tenant_id=? AND account_id=?
                AND status IN ('queued','processing','retry') FOR UPDATE");
            $st->execute([$tenantId,$accountId]);
            $jobs=$st->fetchAll();
            foreach($jobs as $job)if($job['status']==='processing')
                throw new HttpError('Há uma mensagem sendo processada neste número. Aguarde e tente novamente.',409);

            $st=$pdo->prepare("SELECT id,status FROM whatsapp_mobile_push_jobs WHERE tenant_id=? AND account_id=?
                AND status IN ('queued','processing','retry') FOR UPDATE");
            $st->execute([$tenantId,$accountId]);
            $pushJobs=$st->fetchAll();
            foreach($pushJobs as $job)if($job['status']==='processing')
                throw new HttpError('Há uma notificação sendo processada neste número. Aguarde e tente novamente.',409);

            $pdo->prepare("DELETE FROM whatsapp_api_rate_limits WHERE
                (credential_type='legacy' AND credential_id IN
                    (SELECT id FROM whatsapp_api_keys WHERE tenant_id=? AND account_id=?)) OR
                (credential_type='token' AND credential_id IN
                    (SELECT id FROM whatsapp_api_tokens WHERE tenant_id=? AND account_id=?))")
                ->execute([$tenantId,$accountId,$tenantId,$accountId]);
            $pdo->prepare('DELETE FROM whatsapp_auto_api_token_delivery WHERE tenant_id=? AND token_id IN
                (SELECT id FROM whatsapp_api_tokens WHERE tenant_id=? AND account_id=?)')
                ->execute([$tenantId,$tenantId,$accountId]);
            $pdo->prepare('DELETE FROM whatsapp_api_tokens WHERE tenant_id=? AND account_id=?')->execute([$tenantId,$accountId]);
            $pdo->prepare('DELETE FROM whatsapp_api_keys WHERE tenant_id=? AND account_id=?')->execute([$tenantId,$accountId]);

            // Pendências ainda não iniciadas deixam de ser válidas ao apagar a conexão.
            $pdo->prepare("DELETE FROM whatsapp_jobs WHERE tenant_id=? AND account_id=? AND status IN ('queued','retry')")
                ->execute([$tenantId,$accountId]);
            $pdo->prepare("DELETE FROM whatsapp_mobile_push_jobs WHERE tenant_id=? AND account_id=? AND status IN ('queued','retry')")
                ->execute([$tenantId,$accountId]);

            $pdo->prepare('DELETE FROM whatsapp_campaign_recipients WHERE tenant_id=? AND account_id=?')
                ->execute([$tenantId,$accountId]);
            $pdo->prepare('DELETE FROM whatsapp_campaigns WHERE tenant_id=? AND account_id=?')
                ->execute([$tenantId,$accountId]);
            $pdo->prepare('DELETE FROM whatsapp_message_status_events WHERE tenant_id=? AND account_id=?')
                ->execute([$tenantId,$accountId]);
            $pdo->prepare('DELETE FROM whatsapp_webhook_events WHERE tenant_id=? AND account_id=?')
                ->execute([$tenantId,$accountId]);
            $pdo->prepare('DELETE FROM whatsapp_conversation_read_cursors WHERE tenant_id=? AND account_id=?')
                ->execute([$tenantId,$accountId]);
            $pdo->prepare('DELETE FROM whatsapp_conversations WHERE tenant_id=? AND account_id=?')
                ->execute([$tenantId,$accountId]);
            $pdo->prepare('DELETE FROM whatsapp_jobs WHERE tenant_id=? AND account_id=?')
                ->execute([$tenantId,$accountId]);
            $pdo->prepare('DELETE FROM whatsapp_mobile_push_jobs WHERE tenant_id=? AND account_id=?')
                ->execute([$tenantId,$accountId]);
            $pdo->prepare('DELETE FROM whatsapp_messages WHERE tenant_id=? AND account_id=?')
                ->execute([$tenantId,$accountId]);
            $pdo->prepare('DELETE FROM whatsapp_contacts WHERE tenant_id=? AND account_id=?')
                ->execute([$tenantId,$accountId]);
            $pdo->prepare('DELETE FROM whatsapp_audit_logs WHERE tenant_id=? AND account_id=?')
                ->execute([$tenantId,$accountId]);
            $pdo->prepare('DELETE FROM whatsapp_accounts WHERE tenant_id=? AND id=?')->execute([$tenantId,$accountId]);

            $pdo->prepare('DELETE FROM whatsapp_wabas WHERE tenant_id=? AND waba_id=?
                AND NOT EXISTS (SELECT 1 FROM whatsapp_accounts WHERE tenant_id=? AND waba_id=?)')
                ->execute([$tenantId,$account['waba_id'],$tenantId,$account['waba_id']]);
            $details=json_encode([
                'account_id'=>$accountId,'name'=>$account['name'],
                'waba_id'=>$account['waba_id'],'phone_number_id'=>$account['phone_number_id']
            ],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
            $pdo->prepare('INSERT INTO whatsapp_audit_logs(tenant_id,account_id,action,details)
                VALUES (?,NULL,"meta.account.deleted",?)')->execute([$tenantId,$details]);
            $pdo->commit();
        }catch(Throwable $e){
            if($pdo->inTransaction())$pdo->rollBack();
            throw $e;
        }
        self::flash('Número removido da ZapApi. O histórico e as credenciais associados também foram apagados.');
    }
    public static function templatePayload(array $post): array {
        $mode=self::field($post,'template_mode',16);
        if($mode==='advanced'){
            $raw=self::field($post,'advanced_json',18000);
            try{$value=json_decode($raw,true,32,JSON_THROW_ON_ERROR);}
            catch(JsonException $e){throw new HttpError('JSON avançado inválido.',422);}
            if(!is_array($value)||array_is_list($value))
                throw new HttpError('O template deve ser um objeto JSON.',422);
            $unknown=array_diff(array_keys($value),
                ['name','language','category','components','parameter_format','allow_category_change']);
            if($unknown)throw new HttpError('O JSON contém campos desconhecidos.',422);
        }else{
            $name=self::field($post,'template_name',128);
            $language=self::field($post,'template_language',20);
            $category=self::field($post,'template_category',30);
            $header=self::field($post,'template_header',60);
            $body=self::field($post,'template_body',1024);
            $footer=self::field($post,'template_footer',60);
            $components=[];
            if($header!==''){
                $h=['type'=>'HEADER','format'=>'TEXT','text'=>$header];
                $sample=self::samples($header,self::field($post,'header_examples',220));
                if($sample)$h['example']=['header_text'=>$sample];
                $components[]=$h;
            }
            $b=['type'=>'BODY','text'=>$body];
            $samples=self::samples($body,self::field($post,'body_examples',1500));
            if($samples)$b['example']=['body_text'=>[$samples]];
            $components[]=$b;
            if($footer!=='')$components[]=['type'=>'FOOTER','text'=>$footer];
            $value=['name'=>$name,'language'=>$language,'category'=>$category,'components'=>$components];
        }
        if(!is_string($value['name']??null) ||
            !preg_match('/^[a-z][a-z0-9_]{2,127}$/D',$value['name']))
            throw new HttpError('Nome do template: 3 a 128 caracteres minúsculos, números ou _.',422);
        if(!is_string($value['language']??null) ||
            !preg_match('/^[a-z]{2,3}_[A-Z]{2}$/D',$value['language']))
            throw new HttpError('Idioma inválido (ex.: pt_BR).',422);
        if(!in_array($value['category']??'', ['UTILITY','MARKETING','AUTHENTICATION'],true))
            throw new HttpError('Categoria inválida.',422);
        if(!isset($value['components'])||!is_array($value['components'])||
            count($value['components'])<1||count($value['components'])>12)
            throw new HttpError('Componentes ausentes ou inválidos.',422);
        foreach($value['components'] as $component){
            if(!is_array($component)||!in_array($component['type']??'',
                ['HEADER','BODY','FOOTER','BUTTONS'],true))
                throw new HttpError('Tipo de componente de template inválido.',422);
        }
        if($mode!=='advanced'&&$value['category']==='AUTHENTICATION')
            throw new HttpError('Templates de autenticação OTP exigem o editor JSON avançado.',422);
        return $value;
    }
    private static function samples(string $text,string $raw): array {
        preg_match_all('/\{\{([0-9]+)\}\}/',$text,$matches);
        $ids=array_unique(array_map('intval',$matches[1]));
        sort($ids);
        if(!$ids){
            if($raw!=='')throw new HttpError('Remova exemplos sem variáveis no texto.',422);
            return [];
        }
        if($ids!==range(1,count($ids))||count($ids)>20)
            throw new HttpError('Use variáveis sequenciais: {{1}}, {{2}}, etc.',422);
        $examples=array_map('trim',preg_split('/\r?\n/',$raw));
        if(count($examples)!==count($ids))
            throw new HttpError('Informe um exemplo por variável, um em cada linha.',422);
        foreach($examples as $example)if($example===''||strlen($example)>120)
            throw new HttpError('Cada exemplo deve ter de 1 a 120 caracteres.',422);
        return $examples;
    }
    private static function submitTemplate(array $user,array $post): never {
        self::active($user);
        $a=self::account((int)$user['tenant_id'],self::accountId($post));
        if($a['status']!=='active')throw new HttpError('Conexão suspensa.',403);
        $payload=self::templatePayload($post);
        $r=Graph::call($a,'POST',$a['waba_id'].'/message_templates',$payload);
        audit((int)$a['id'],'meta.template.submitted',[
            'name'=>$payload['name'],'language'=>$payload['language'],
            'category'=>$payload['category'],'meta_id'=>$r['id']??null,
            'status'=>$r['status']??'PENDING'
        ]);
        self::flash('Template '.$payload['name'].' enviado à Meta. Status: '.
            (string)($r['status']??'aguardando análise').'. Atualize a lista para consultar a aprovação.');
    }
    private static function templateList(array $account,string $after=''): array {
        $q=['fields'=>'id,name,language,category,status,rejected_reason,components,quality_score',
            'limit'=>50];
        if($after!=='')$q['after']=$after;
        return Graph::call($account,'GET',$account['waba_id'].'/message_templates',null,$q);
    }
    private static function statusCheck(array $user,array $post): never {
        $a=self::account((int)$user['tenant_id'],self::accountId($post));
        self::verifyPhone($a,$a['waba_id'],$a['phone_number_id']);
        Graph::call($a,'GET',$a['waba_id'].'/message_templates',null,['limit'=>1]);
        self::flash('Conexão com a Meta validada. WABA, número e acesso aos templates estão autorizados.');
    }
    private static function subscribe(array $user,array $post): never {
        self::active($user);
        $a=self::account((int)$user['tenant_id'],self::accountId($post));
        // Inscreve o aplicativo associado ao token no WABA quando permitido pela Meta.
        $r=Graph::call($a,'POST',$a['waba_id'].'/subscribed_apps');
        audit((int)$a['id'],'meta.webhook.subscribe',['waba_id'=>$a['waba_id']]);
        self::flash('Solicitação de inscrição no webhook enviada à Meta. Confira no painel da Meta.');
    }
    private static function checkSubscription(array $user,array $post): never {
        self::active($user);
        $a=self::account((int)$user['tenant_id'],self::accountId($post));
        $result=Graph::call($a,'GET',$a['waba_id'].'/subscribed_apps');
        $tenantApp=WhatsAppTenantMetaApp::forTenant((int)$user['tenant_id']);
        $expected=$tenantApp['configured']?$tenantApp['app_id']:config('META_APP_ID');
        $appIds=[];
        foreach(($result['data']??[]) as $item) {
            if(!is_array($item))continue;
            $app=$item['whatsapp_business_api_data']??[];
            $appId=is_array($app)?($app['id']??null):null;
            if(!is_string($appId)&&!is_int($appId))$appId=$item['id']??null;
            if((is_string($appId)||is_int($appId))&&preg_match('/^[0-9]{1,40}$/D',(string)$appId))
                $appIds[]=(string)$appId;
        }
        $appIds=array_values(array_unique($appIds));
        if($expected!==''&&in_array($expected,$appIds,true))
            self::flash('Confirmado: esta WABA está inscrita no App ID deste tenant ('.$expected.').');
        elseif($appIds)
            self::flash('A WABA está inscrita em outro App ID ('.implode(', ',$appIds).'), diferente do app configurado para este tenant ('.($expected!==''?$expected:'não configurado').'). Confira o token Meta da conexão e solicite a inscrição novamente.','error');
        else
            self::flash('A Meta não retornou um App ID inscrito para esta WABA. Inscreva o app da plataforma e tente novamente.','error');
    }
    private static function saveTenantMetaApp(array $user,array $post): never {
        self::active($user);
        $tenantId=(int)$user['tenant_id'];
        $appId=self::field($post,'tenant_app_id',40);
        $secret=self::field($post,'tenant_app_secret',256);
        $verify=self::field($post,'tenant_verify_token',128);
        $hadSecret=WhatsAppTenantMetaApp::forTenant($tenantId)['has_secret'];
        WhatsAppTenantMetaApp::save($tenantId,$appId,$secret,$verify);
        $details=jsonString(['app_id'=>$appId,'app_secret_updated'=>$secret!=='',
            'app_secret_previously_configured'=>$hadSecret,'verify_token_updated'=>$verify!=='']);
        db()->prepare('INSERT INTO whatsapp_audit_logs(tenant_id,account_id,action,details)
            VALUES (?,NULL,"meta.tenant_app.updated",?)')->execute([$tenantId,$details]);
        self::flash($secret!==''?'Aplicativo Meta deste tenant salvo; o App Secret foi armazenado criptografado.':
            'App ID deste tenant salvo. O App Secret existente foi mantido.');
    }

    private static function createKey(array $user,array $post): never {
        self::active($user);
        $name=self::field($post,'key_name',100);
        $id=self::accountId($post);
        if(strlen($name)<3)throw new HttpError('Informe um nome para a chave (mínimo 3 caracteres).',422);
        self::account((int)$user['tenant_id'],$id);
        $scopes=$post['key_scopes']??[];
        if(!is_array($scopes))throw new HttpError('Permissões inválidas.',422);
        $scopes=array_values(array_unique(array_filter($scopes,'is_string')));
        $days=(int)($post['key_expires_days']??90);
        $created=WhatsAppApiSecurity::createToken((int)$user['tenant_id'],$id,$name,$scopes,$days);
        audit($id,'api.token.created',['name'=>$name,'token_id'=>$created['id'],'scopes'=>$created['scopes'],'expires_at'=>$created['expires_at']]);
        $_SESSION['whatsapp_meta_one_time_key']=$created['token'];
        self::flash('Token criado. Copie-o agora; será mostrado somente uma vez e expirará em '.$days.' dias.');
    }
    private static function revokeKey(array $user,array $post): never {
        $key=self::field($post,'key_id',20);
        if(!ctype_digit($key))throw new HttpError('Chave inválida.',422);
        $type=self::field($post,'credential_type',16);
        if($type==='' )$type='legacy';
        if(!WhatsAppApiSecurity::revoke((int)$user['tenant_id'],(int)$key,$type))
            throw new HttpError('Chave não encontrada.',404);
        self::flash($type==='token'?'Token de integração revogado.':'Chave legada revogada.');
    }
    private static function draftFromPost(): array {
        if(($_POST['action']??'')!=='submit')return [];
        $limits=['account_id'=>20,'template_mode'=>16,'template_name'=>128,
            'template_language'=>20,'template_category'=>30,'template_header'=>60,
            'header_examples'=>220,'template_body'=>1024,'body_examples'=>1500,
            'template_footer'=>60,'advanced_json'=>18000];
        $draft=[];
        foreach($limits as $key=>$max){
            if(isset($_POST[$key])&&is_string($_POST[$key]))
                $draft[$key]=substr($_POST[$key],0,$max);
        }
        return $draft;
    }
    private static function render(array $user,array $vars=[]): void {
        WhatsAppApiSecurity::ensureSchema();
        $tenantId=(int)$user['tenant_id'];
        WhatsAppApiSecurity::provisionDefaultToken($tenantId);
        $initialApiToken=WhatsAppApiSecurity::readDefaultToken($tenantId);
        $accounts=self::listAccounts($tenantId);
        $sectionCandidate=$vars['section']??($_GET['secao']??'conectar');
        $activeSection=is_string($sectionCandidate)&&isset(self::SETTINGS_SECTIONS[$sectionCandidate])
            ?$sectionCandidate:'conectar';
        $selectedId=self::safeAccountId($vars['draft']['account_id']??null);
        if(!$selectedId)$selectedId=self::safeAccountId($vars['account_id']??($_GET['conta']??null));
        if(!$selectedId && $accounts)$selectedId=(int)$accounts[0]['id'];
        $current=null;
        foreach($accounts as $a)if((int)$a['id']===$selectedId)$current=$a;
        $templateData=['data'=>[]];
        $listError=null;
        if($current&&in_array($activeSection,['templates','aprovacoes'],true)){
            try{
                $after=(string)($_GET['after']??'');
                if(strlen($after)>600)$after='';
                $s=self::account($tenantId,(int)$current['id']);
                $templateData=self::templateList($s,$after);
            }catch(MetaFailure $e){$listError=self::metaError($e)->getMessage();}
            catch(Throwable $e){$listError='Não foi possível consultar a Meta. Confira token e permissões.';}
        }
        $legacySt=db()->prepare('SELECT k.id,k.name,k.active,k.created_at,NULL AS expires_at,NULL AS scopes_json,
                "legacy" AS credential_type,a.name AS account_name
            FROM whatsapp_api_keys k LEFT JOIN whatsapp_accounts a
            ON a.id=k.account_id AND a.tenant_id=k.tenant_id
            WHERE k.tenant_id=? ORDER BY k.id DESC LIMIT 50');
        $legacySt->execute([$tenantId]);$keys=$legacySt->fetchAll();
        $tokensSt=db()->prepare('SELECT k.id,k.name,k.active,k.created_at,k.expires_at,k.scopes_json,
                "token" AS credential_type,a.name AS account_name
            FROM whatsapp_api_tokens k LEFT JOIN whatsapp_accounts a ON a.id=k.account_id AND a.tenant_id=k.tenant_id
            WHERE k.tenant_id=? ORDER BY k.id DESC LIMIT 50');
        $tokensSt->execute([$tenantId]);$keys=array_merge($keys,$tokensSt->fetchAll());
        usort($keys,static fn($a,$b)=>strcmp((string)$b['created_at'],(string)$a['created_at']));
        $auditRows=[];
        $auditBefore=self::safeAccountId($_GET['audit_before_id']??null);
        $auditAccountId=self::safeAccountId($_GET['audit_account_id']??null);
        if($auditAccountId&&!in_array($auditAccountId,array_map(static fn($a)=>(int)$a['id'],$accounts),true))$auditAccountId=null;
        $auditSearch=isset($_GET['audit_q'])&&is_string($_GET['audit_q'])?substr(trim($_GET['audit_q']),0,100):'';
        if($activeSection==='mcp_hook'){
            WhatsAppIntegrationAudit::ensureSchema();
            $where=['tenant_id=?'];$params=[$tenantId];
            if($auditAccountId){$where[]='account_id=?';$params[]=$auditAccountId;}
            if($auditBefore){$where[]='id<?';$params[]=$auditBefore;}
            if($auditSearch!==''){
                $where[]='(request_id LIKE ? OR credential_name LIKE ? OR endpoint LIKE ? OR operation LIKE ?)';
                $like='%'.$auditSearch.'%';array_push($params,$like,$like,$like,$like);
            }
            $stmt=db()->prepare('SELECT id,request_id,account_id,credential_type,credential_name,protocol,http_method,
                endpoint,operation,http_status,duration_ms,source_ip,user_agent,idempotency_key,request_body_bytes,
                request_payload,response_payload,created_at FROM whatsapp_integration_requests WHERE '.implode(' AND ',$where).' ORDER BY id DESC LIMIT 50');
            $stmt->execute($params);$auditRows=$stmt->fetchAll();
        }
        $flash=$_SESSION['whatsapp_meta_flash']??null;
        unset($_SESSION['whatsapp_meta_flash']);
        $oneTimeKey=$_SESSION['whatsapp_meta_one_time_key']??null;
        unset($_SESSION['whatsapp_meta_one_time_key']);
        $csrf=WhatsAppPortal::csrf();
        $tenantMetaSettings=WhatsAppTenantMetaApp::forTenant($tenantId);
        $sidebarMetaSection=$activeSection;
        if(!defined('WHATSAPP_META_PANEL_VIEW'))define('WHATSAPP_META_PANEL_VIEW',true);
        require dirname(__DIR__).'/public/whatsapp_meta_panel.php';
    }
    public static function route(string $path,string $method): bool {
        if($path!=='/painel/meta')return false;
        try{
            $user=self::currentUser();
            if($method==='POST'){
                self::csrf($_POST);
                $action=self::field($_POST,'action',30);
                switch($action){
                    case 'connect':self::connect($user,$_POST);
                    case 'delete_account':self::deleteAccount($user,$_POST);
                    case 'submit':self::submitTemplate($user,$_POST);
                    case 'check':self::statusCheck($user,$_POST);
                    case 'subscribe':self::subscribe($user,$_POST);
                    case 'check_subscription':self::checkSubscription($user,$_POST);
                    case 'save_tenant_meta_app':self::saveTenantMetaApp($user,$_POST);
                    case 'key_create':self::createKey($user,$_POST);
                    case 'key_revoke':self::revokeKey($user,$_POST);
                    default:throw new HttpError('Ação desconhecida.',422);
                }
            }
            if($method!=='GET')throw new HttpError('Método não permitido.',405);
            self::render($user);return true;
        }catch(HttpError $e){
            http_response_code($e->httpStatus);
            if($e->httpStatus===401){header('Location: /entrar?destino=token',true,303);exit;}
            if($e->httpStatus===403 && empty($_SESSION['whatsapp_user_id'])){
                header('Location: /entrar?destino=token',true,303);exit;
            }
            try{
                $user=self::currentUser();
                self::render($user,[
                    'error'=>$e->getMessage(),
                    'draft'=>self::draftFromPost(),
                    'section'=>self::sectionForAction((string)($_POST['action']??'')),
                    'account_id'=>$_POST['account_id']??null
                ]);
            }catch(Throwable $ignored){response($e->httpStatus,['error'=>$e->getMessage()]);}
            return true;
        }catch(MetaFailure $e){
            http_response_code(422);
            $user=self::currentUser();
            self::render($user,[
                'error'=>self::metaError($e)->getMessage(),
                'draft'=>self::draftFromPost(),
                'section'=>self::sectionForAction((string)($_POST['action']??'')),
                'account_id'=>$_POST['account_id']??null
            ]);
            return true;
        }catch(Throwable $e){
            error_log('Meta panel failure: '.get_class($e));
            http_response_code(503);
            try{$user=self::currentUser();self::render($user,
                [
                    'error'=>'Não foi possível concluir a operação. Verifique a conexão e tente novamente.',
                    'draft'=>self::draftFromPost(),
                    'section'=>self::sectionForAction((string)($_POST['action']??'')),
                    'account_id'=>$_POST['account_id']??null
                ]);}
            catch(Throwable $ignored){response(503,['error'=>'Erro interno']);}
            return true;
        }
    }
}
