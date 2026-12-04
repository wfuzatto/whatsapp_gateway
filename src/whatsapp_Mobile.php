<?php
declare(strict_types=1);
require_once __DIR__.'/whatsapp_bootstrap.php';
require_once __DIR__.'/whatsapp_Graph.php';
require_once __DIR__.'/whatsapp_Rules.php';
require_once __DIR__.'/whatsapp_Fcm.php';
require_once __DIR__.'/whatsapp_MediaStore.php';

final class WhatsAppMobile {
    private const PREFIX='/mobile-api/v1';
    private const TOKEN_LIFETIME=604800; // sete dias; logout revoga
    private static function tables(): void {
        static $ready=false;
        if($ready)return;
        // O controlador móvel cria apenas suas próprias tabelas; não lê migrações da aplicação web.
        db()->exec("CREATE TABLE IF NOT EXISTS whatsapp_mobile_sessions (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            tenant_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
            expires_at DATETIME NOT NULL,
            revoked_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_mobile_session_user (tenant_id,user_id,expires_at),
            FOREIGN KEY (tenant_id) REFERENCES whatsapp_tenants(id),
            FOREIGN KEY (user_id) REFERENCES whatsapp_users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        db()->exec("CREATE TABLE IF NOT EXISTS whatsapp_mobile_devices (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            tenant_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            session_id BIGINT UNSIGNED NOT NULL,
            token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
            token_box TEXT NOT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_mobile_devices_tenant (tenant_id,user_id),
            FOREIGN KEY (tenant_id) REFERENCES whatsapp_tenants(id),
            FOREIGN KEY (user_id) REFERENCES whatsapp_users(id),
            FOREIGN KEY (session_id) REFERENCES whatsapp_mobile_sessions(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        db()->exec("CREATE TABLE IF NOT EXISTS whatsapp_mobile_login_attempts (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            key_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            action VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            created_at DATETIME NOT NULL,
            INDEX idx_mobile_login_attempt_key (key_hash,action,created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        db()->exec("CREATE TABLE IF NOT EXISTS whatsapp_mobile_media_requests (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            tenant_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            account_id BIGINT UNSIGNED NOT NULL,
            wa_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            key_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            request_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            status ENUM('processing','uncertain','accepted','failed') NOT NULL DEFAULT 'processing',
            stage ENUM('uploading','sending','complete') NOT NULL DEFAULT 'uploading',
            response JSON DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_mobile_media_idempotency (tenant_id,user_id,account_id,wa_id,key_hash),
            INDEX idx_mobile_media_status (tenant_id,account_id,status,updated_at),
            FOREIGN KEY (tenant_id,account_id) REFERENCES whatsapp_accounts(tenant_id,id),
            FOREIGN KEY (user_id) REFERENCES whatsapp_users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $ready=true;
    }
    private static function reserveMediaRequest(array $ctx,int $accountId,string $phone,
            string $idempotencyKey,string $requestHash): int {
        $keyHash=hash('sha256',$idempotencyKey);
        $insert=db()->prepare("INSERT IGNORE INTO whatsapp_mobile_media_requests
            (tenant_id,user_id,account_id,wa_id,key_hash,request_hash,status,stage)
            VALUES (?,?,?,?,?,?,'processing','uploading')");
        $insert->execute([$ctx['tenant_id'],$ctx['user_id'],$accountId,$phone,$keyHash,$requestHash]);
        if($insert->rowCount()===1)return (int)db()->lastInsertId();

        $s=db()->prepare('SELECT id,request_hash,status,response FROM whatsapp_mobile_media_requests
            WHERE tenant_id=? AND user_id=? AND account_id=? AND wa_id=? AND key_hash=? LIMIT 1');
        $s->execute([$ctx['tenant_id'],$ctx['user_id'],$accountId,$phone,$keyHash]);$prior=$s->fetch();
        if(!$prior)throw new HttpError('Não foi possível reservar a chave de idempotência.',409);
        if(!hash_equals((string)$prior['request_hash'],$requestHash))
            throw new HttpError('Esta Idempotency-Key já foi usada com outro arquivo ou legenda.',409);
        if($prior['status']==='accepted'){
            $saved=json_decode((string)$prior['response'],true);
            if(!is_array($saved))throw new HttpError('A resposta da tentativa anterior está indisponível.',409);
            response(200,$saved);
        }
        if($prior['status']==='uncertain')
            throw new HttpError('O envio anterior pode ter sido aceito. Consulte a conversa antes de tentar novamente.',409);
        if($prior['status']==='processing')
            throw new HttpError('Esta tentativa ainda está em processamento. Aguarde e consulte a conversa.',409);
        throw new HttpError('A tentativa anterior falhou. Consulte a conversa e use uma nova Idempotency-Key para tentar novamente.',409);
    }
    private static function updateMediaRequest(int $requestId,string $status,string $stage,
            ?array $response=null): void {
        $s=db()->prepare('UPDATE whatsapp_mobile_media_requests SET status=?,stage=?,response=? WHERE id=?');
        $s->execute([$status,$stage,$response===null?null:jsonString($response),$requestId]);
    }
    private static function bodyString(array $data,string $field,int $max=300): string {
        $value=$data[$field]??null;
        if(!is_string($value)||strlen($value)>$max)throw new HttpError('Campo inválido: '.$field,422);
        return trim($value);
    }
    private static function ensureConversationStateSchema(): void {
        static $ready=false;
        if($ready)return;
        // Mantém a migração dentro da API móvel; não executa migrações das telas web.
        db()->exec("CREATE TABLE IF NOT EXISTS whatsapp_conversations (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            tenant_id BIGINT UNSIGNED NOT NULL,
            account_id BIGINT UNSIGNED NOT NULL,
            wa_id VARCHAR(32) NOT NULL,
            status ENUM('open','closed') NOT NULL DEFAULT 'open',
            closed_at DATETIME DEFAULT NULL,
            archived_at DATETIME DEFAULT NULL,
            pinned_at DATETIME(6) DEFAULT NULL,
            manual_unread TINYINT(1) NOT NULL DEFAULT 0,
            last_read_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_conversation (account_id,wa_id),
            UNIQUE KEY uq_tenant_conversation (tenant_id,id),
            INDEX idx_conversation_tenant_status (tenant_id,status,updated_at),
            INDEX idx_conversation_tenant_flags (tenant_id,account_id,archived_at,pinned_at),
            FOREIGN KEY (tenant_id,account_id) REFERENCES whatsapp_accounts(tenant_id,id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $columns=db()->query('SHOW COLUMNS FROM whatsapp_conversations')->fetchAll(PDO::FETCH_COLUMN,0);
        foreach([
            'status'=>"ENUM('open','closed') NOT NULL DEFAULT 'open'",
            'closed_at'=>'DATETIME DEFAULT NULL',
            'archived_at'=>'DATETIME DEFAULT NULL',
            'pinned_at'=>'DATETIME(6) DEFAULT NULL',
            'manual_unread'=>'TINYINT(1) NOT NULL DEFAULT 0',
            'last_read_at'=>'DATETIME DEFAULT NULL',
            'created_at'=>'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
            'updated_at'=>'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
        ] as $name=>$definition) {
            if(in_array($name,$columns,true))continue;
            try {db()->exec('ALTER TABLE whatsapp_conversations ADD COLUMN '.$name.' '.$definition);}
            catch(PDOException $e) {if((int)($e->errorInfo[1]??0)!==1060)throw $e;}
        }
        $indexes=db()->query('SHOW INDEX FROM whatsapp_conversations')->fetchAll(PDO::FETCH_COLUMN,2);
        if(!in_array('idx_conversation_tenant_flags',$indexes,true)) {
            try {db()->exec('CREATE INDEX idx_conversation_tenant_flags ON whatsapp_conversations(tenant_id,account_id,archived_at,pinned_at)');}
            catch(PDOException $e) {if((int)($e->errorInfo[1]??0)!==1061)throw $e;}
        }
        $ready=true;
    }

    private static function rateLimitLogin(string $email): void {
        // A tabela é criada pela inicialização móvel acima.
        $ip=(string)($_SERVER['REMOTE_ADDR']??'unknown');
        $hash=hash('sha256',"mobile-login|".$ip."|".$email);
        $s=db()->prepare("INSERT INTO whatsapp_mobile_login_attempts(key_hash,action,created_at)
            VALUES (?,'login',UTC_TIMESTAMP())");
        $s->execute([$hash]);
        $s=db()->prepare("SELECT COUNT(*) FROM whatsapp_mobile_login_attempts WHERE key_hash=?
             AND action='login' AND created_at>UTC_TIMESTAMP()-INTERVAL 1 HOUR");
        $s->execute([$hash]);
        if((int)$s->fetchColumn()>12)throw new HttpError('Muitas tentativas. Tente novamente mais tarde.',429);
    }
    private static function login(): never {
        $data=requestJson();
        $email=strtolower(self::bodyString($data,'email',190));
        $password=self::bodyString($data,'password',128);
        if(!filter_var($email,FILTER_VALIDATE_EMAIL)||$password==='')throw new HttpError('Credenciais inválidas',401);
        self::rateLimitLogin($email);
        $s=db()->prepare("SELECT u.id,u.tenant_id,u.name,u.email,u.password_hash,t.slug,
            t.name AS company,s.status AS subscription_status
            FROM whatsapp_users u JOIN whatsapp_tenants t ON t.id=u.tenant_id
            LEFT JOIN whatsapp_subscriptions s ON s.tenant_id=t.id
            WHERE u.email=? AND u.status='active' AND t.status='active' LIMIT 1");
        $s->execute([$email]);$user=$s->fetch();
        if(!$user||!password_verify($password,(string)$user['password_hash'])){
            usleep(140000);
            throw new HttpError('E-mail ou senha inválidos',401);
        }
        if(($user['subscription_status']??'')!=='active')
            throw new HttpError('A assinatura do cliente ainda não está ativa.',403);
        $token='za_'.bin2hex(random_bytes(32));
        $s=db()->prepare("INSERT INTO whatsapp_mobile_sessions(tenant_id,user_id,token_hash,expires_at)
            VALUES (?,?,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 7 DAY))");
        $s->execute([$user['tenant_id'],$user['id'],hash('sha256',$token)]);
        db()->prepare("UPDATE whatsapp_users SET last_login_at=UTC_TIMESTAMP() WHERE id=?")
          ->execute([$user['id']]);
        response(200,['access_token'=>$token,'token_type'=>'Bearer',
            'expires_in'=>self::TOKEN_LIFETIME,
            'user'=>['id'=>(int)$user['id'],'name'=>$user['name'],
                     'company'=>$user['company'],'tenant_slug'=>$user['slug']]]);
    }
    private static function identity(): array {
        $header=(string)($_SERVER['HTTP_AUTHORIZATION']??$_SERVER['REDIRECT_HTTP_AUTHORIZATION']??'');
        if(!preg_match('/^Bearer\s+(za_[a-f0-9]{64})$/D',$header,$match))
            throw new HttpError('Sessão expirada. Faça login novamente.',401);
        $s=db()->prepare("SELECT ms.id AS session_id,ms.tenant_id,ms.user_id,
             u.name AS user_name,t.name AS tenant_name,t.slug AS tenant_slug
             FROM whatsapp_mobile_sessions ms
             JOIN whatsapp_users u ON u.id=ms.user_id AND u.tenant_id=ms.tenant_id AND u.status='active'
             JOIN whatsapp_tenants t ON t.id=ms.tenant_id AND t.status='active'
             JOIN whatsapp_subscriptions sub ON sub.tenant_id=t.id AND sub.status='active'
             WHERE ms.token_hash=? AND ms.revoked_at IS NULL
               AND ms.expires_at>UTC_TIMESTAMP() LIMIT 1");
        $s->execute([hash('sha256',$match[1])]);
        $ctx=$s->fetch();
        if(!$ctx)throw new HttpError('Sessão expirada ou cliente desativado.',401);
        return $ctx;
    }
    private static function account(array $ctx,?int $explicit=null): array {
        $tenant=(int)$ctx['tenant_id'];
        if($explicit!==null) {
            $s=db()->prepare("SELECT * FROM whatsapp_accounts
                WHERE tenant_id=? AND id=? AND status='active' LIMIT 1");
            $s->execute([$tenant,$explicit]);
            $item=$s->fetch();
            if(!$item)throw new HttpError('Número não encontrado neste cliente.',404);
            return $item;
        }
        $s=db()->prepare("SELECT * FROM whatsapp_accounts
            WHERE tenant_id=? AND status='active' ORDER BY id LIMIT 2");
        $s->execute([$tenant]);
        $items=$s->fetchAll();
        if(count($items)===0)throw new HttpError('Nenhum número WhatsApp cadastrado.',404);
        if(count($items)>1)throw new HttpError('Selecione um número WhatsApp.',422);
        return $items[0];
    }
    private static function conversation(array $ctx,string $raw): array {
        if(!preg_match('/^([1-9][0-9]*)-([0-9]{7,20})$/D',$raw,$match))
            throw new HttpError('Conversa inválida.',404);
        $account=self::account($ctx,(int)$match[1]);
        return [$account,$match[2]];
    }
    private static function uploadFile(array $ctx,string $conversationId): never {
        [$account,$phone]=self::conversation($ctx,$conversationId);
        $tenantId=(int)$ctx['tenant_id'];$accountId=(int)$account['id'];
        $idempotencyKey=trim((string)($_SERVER['HTTP_IDEMPOTENCY_KEY']??''));
        if(!preg_match('/^[A-Za-z0-9._:-]{8,128}$/D',$idempotencyKey))
            throw new HttpError('Envie uma Idempotency-Key de 8 a 128 caracteres no cabeçalho.',422);
        $contact=db()->prepare('SELECT 1 FROM whatsapp_contacts
            WHERE tenant_id=? AND account_id=? AND wa_id=? LIMIT 1');
        $contact->execute([$tenantId,$accountId,$phone]);
        if(!$contact->fetchColumn())throw new HttpError('Conversa não encontrada neste cliente.',404);
        $contentLength=(int)($_SERVER['CONTENT_LENGTH']??0);
        $postLimit=(string)ini_get('post_max_size');
        if($contentLength>0&&preg_match('/^([0-9]+)\s*([KMG]?)B?$/i',$postLimit,$postMatch)){
            $factor=match(strtoupper($postMatch[2])){'K'=>1024,'M'=>1024*1024,'G'=>1024*1024*1024,default=>1};
            $postMaxBytes=(int)$postMatch[1]*$factor;
            if($postMaxBytes>0&&$contentLength>$postMaxBytes)
                throw new HttpError('O upload excede o limite post_max_size configurado no PHP.',413);
        }

        $file=$_FILES['file']??null;
        if(!is_array($file))throw new HttpError('Envie o anexo no campo multipart "file".',422);
        $uploadError=(int)($file['error']??UPLOAD_ERR_NO_FILE);
        if($uploadError===UPLOAD_ERR_NO_FILE)throw new HttpError('Envie um anexo no campo "file".',422);
        if(in_array($uploadError,[UPLOAD_ERR_INI_SIZE,UPLOAD_ERR_FORM_SIZE],true))
            throw new HttpError('O anexo excede o limite de upload do servidor.',413);
        if($uploadError!==UPLOAD_ERR_OK||!is_uploaded_file((string)($file['tmp_name']??'')))
            throw new HttpError('Não foi possível receber o anexo.',422);

        $name=basename(str_replace('\\','/',(string)($file['name']??'')));
        $extension=strtolower(pathinfo($name,PATHINFO_EXTENSION));
        $mime=(new finfo(FILEINFO_MIME_TYPE))->file((string)$file['tmp_name']);
        if(!is_string($mime)||$mime==='')throw new HttpError('Tipo de anexo não reconhecido.',422);
        $requestedType=$_POST['type']??'';
        if(!is_string($requestedType))throw new HttpError('Tipo de mídia inválido.',422);
        $requestedType=trim($requestedType);
        $profiles=[
            'image'=>[
                'image/jpeg'=>['extensions'=>['jpg','jpeg'],'max'=>5*1024*1024],
                'image/png'=>['extensions'=>['png'],'max'=>5*1024*1024],
                'image/webp'=>['extensions'=>['webp'],'max'=>5*1024*1024],
            ],
            'audio'=>[
                'audio/aac'=>['extensions'=>['aac'],'max'=>16*1024*1024],
                'audio/amr'=>['extensions'=>['amr'],'max'=>16*1024*1024],
                'audio/mpeg'=>['extensions'=>['mp3'],'max'=>16*1024*1024],
                'audio/mp4'=>['extensions'=>['m4a'],'max'=>16*1024*1024],
                'audio/ogg'=>['extensions'=>['ogg'],'max'=>16*1024*1024,'mime_aliases'=>['application/ogg']],
                'application/ogg'=>['extensions'=>['ogg'],'max'=>16*1024*1024,'mime_aliases'=>['audio/ogg']],
            ],
            'video'=>[
                'video/mp4'=>['extensions'=>['mp4'],'max'=>16*1024*1024],
                'video/3gpp'=>['extensions'=>['3gp'],'max'=>16*1024*1024],
            ],
            'document'=>[
                'text/plain'=>['extensions'=>['txt'],'max'=>100*1024*1024],
                'application/vnd.ms-excel'=>['extensions'=>['xls'],'max'=>100*1024*1024],
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'=>[
                    'extensions'=>['xlsx'],'max'=>100*1024*1024,
                    'mime_aliases'=>['application/zip','application/x-zip'],
                ],
                'application/msword'=>['extensions'=>['doc'],'max'=>100*1024*1024],
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document'=>[
                    'extensions'=>['docx'],'max'=>100*1024*1024,
                    'mime_aliases'=>['application/zip','application/x-zip'],
                ],
                'application/vnd.ms-powerpoint'=>['extensions'=>['ppt'],'max'=>100*1024*1024],
                'application/vnd.openxmlformats-officedocument.presentationml.presentation'=>[
                    'extensions'=>['pptx'],'max'=>100*1024*1024,
                    'mime_aliases'=>['application/zip','application/x-zip'],
                ],
                'application/pdf'=>['extensions'=>['pdf'],'max'=>100*1024*1024],
            ],
            'sticker'=>[
                'image/webp'=>['extensions'=>['webp'],'max'=>500*1024],
            ],
        ];
        $type=$requestedType!==''?$requestedType:match($mime){
            'image/jpeg','image/png','image/webp'=>'image',
            'audio/aac','audio/amr','audio/mpeg','audio/mp4','audio/ogg','application/ogg'=>'audio',
            'video/mp4','video/3gpp'=>'video',
            default=>'document',
        };
        if(!isset($profiles[$type]))throw new HttpError('Tipo de mídia não suportado.',422);
        $profile=$profiles[$type][$mime]??null;
        if($profile===null) {
            foreach($profiles[$type] as $candidate){
                if(in_array($mime,$candidate['mime_aliases']??[],true)){$profile=$candidate;break;}
            }
        }
        if(!is_array($profile)||!in_array($extension,$profile['extensions'],true))
            throw new HttpError('A extensão do arquivo não corresponde a um formato permitido para essa mídia.',422);
        $size=(int)($file['size']??0);
        $globalMax=max(1,min(100*1024*1024,(int)config('MAX_UPLOAD_BYTES','104857600')));
        $max=min((int)$profile['max'],$globalMax);
        if($size<1)throw new HttpError('O anexo está vazio.',422);
        if($size>$max)throw new HttpError('O anexo excede o limite para esse tipo de arquivo.',413);

        if($type==='image'&&$mime!=='image/webp'){
            $image=@getimagesize((string)$file['tmp_name']);
            if(!is_array($image)||($image['mime']??'')!==$mime)
                throw new HttpError('O arquivo de imagem está inválido.',422);
            if((int)($image[0]??0)<1||(int)($image[1]??0)<1||
                (int)$image[0]>4096||(int)$image[1]>4096)
                throw new HttpError('As dimensões da imagem excedem o limite do WhatsApp.',422);
        }

        if($mime==='image/webp'){
            $image=@getimagesize((string)$file['tmp_name']);
            if(!is_array($image)||($image['mime']??'')!=='image/webp')
                throw new HttpError('O arquivo WebP está inválido.',422);
            $width=(int)($image[0]??0);$height=(int)($image[1]??0);
            if($width<1||$height<1||$width>4096||$height>4096)
                throw new HttpError('As dimensões da imagem excedem o limite do WhatsApp.',422);
            $animated=false;$handle=@fopen((string)$file['tmp_name'],'rb');
            if(!$handle)throw new HttpError('Não foi possível validar o arquivo WebP.',422);
            $header=fread($handle,12);
            if(!is_string($header)||strlen($header)!==12||substr($header,0,4)!=='RIFF'||substr($header,8,4)!=='WEBP'){
                fclose($handle);throw new HttpError('O arquivo WebP está inválido.',422);
            }
            $offset=12;
            while($offset+8<=$size){
                if(fseek($handle,$offset)!==0)break;
                $chunk=fread($handle,8);
                if(!is_string($chunk)||strlen($chunk)!==8)break;
                $chunkName=substr($chunk,0,4);$chunkSize=unpack('V',substr($chunk,4,4))[1]??0;
                if($chunkName==='ANIM'||$chunkName==='ANMF')$animated=true;
                if($chunkName==='VP8X'&&$chunkSize>0){
                    $flags=fread($handle,1);
                    if(is_string($flags)&&$flags!==''&&(ord($flags)&0x02)!==0)$animated=true;
                }
                $offset+=8+(int)$chunkSize+((int)$chunkSize%2);
            }
            fclose($handle);
            if($type==='image'&&$animated)
                throw new HttpError('Imagens animadas WebP não são aceitas como imagem. Envie como sticker compatível.',422);
            if($type==='sticker'){
                if($width>512||$height>512)
                    throw new HttpError('Stickers devem ter no máximo 512 × 512 pixels.',422);
                $stickerMax=$animated?500*1024:100*1024;
                if($size>$stickerMax)
                    throw new HttpError('O sticker excede o limite para a versão estática ou animada.',413);
            }
        }elseif($type==='sticker'){
            throw new HttpError('Stickers precisam estar no formato WebP.',422);
        }

        $caption=$_POST['caption']??'';
        if(!is_string($caption)||strlen($caption)>4096)
            throw new HttpError('Legenda inválida ou muito longa.',422);
        $caption=trim($caption);
        $captionChars=preg_match_all('/./us',$caption,$captionMatches);
        if($captionChars===false||$captionChars>1024)
            throw new HttpError('A legenda excede o limite de 1.024 caracteres.',422);
        if($caption!==''&&!in_array($type,['image','video','document'],true))
            throw new HttpError('Este tipo de mídia não aceita legenda.',422);
        $gifRaw=$_POST['gif_playback']??'false';
        if(!is_string($gifRaw)||!in_array(strtolower($gifRaw),['true','false','1','0'],true))
            throw new HttpError('gif_playback deve ser true ou false.',422);
        $gifPlayback=in_array(strtolower($gifRaw),['true','1'],true);
        if($gifPlayback&&($type!=='video'||$mime!=='video/mp4'))
            throw new HttpError('gif_playback só pode ser usado com vídeo MP4.',422);

        $graphMime=$mime;
        if($type==='audio'&&$extension==='ogg')$graphMime='audio/ogg';
        if($type==='document')$graphMime=match($extension){
            'txt'=>'text/plain','xls'=>'application/vnd.ms-excel',
            'xlsx'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'doc'=>'application/msword',
            'docx'=>'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'ppt'=>'application/vnd.ms-powerpoint',
            'pptx'=>'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'pdf'=>'application/pdf',default=>$mime,
        };
        $safeName=preg_replace('/[^A-Za-z0-9._-]/','_',substr($name,0,128))?:('upload.'.$extension);
        $fileHash=hash_file('sha256',(string)$file['tmp_name']);
        if(!is_string($fileHash))throw new HttpError('Não foi possível validar o conteúdo do anexo.',422);
        $requestHash=hash('sha256',jsonString(['sha256'=>$fileHash,'size'=>$size,'mime'=>$graphMime,
            'type'=>$type,'caption'=>$caption,'gif_playback'=>$gifPlayback,'filename'=>$safeName]));
        $requestId=self::reserveMediaRequest($ctx,$accountId,$phone,$idempotencyKey,$requestHash);

        // Checa a janela antes do upload para evitar deixar mídia órfã na Meta.
        try{Rules::ensureConsentAndWindow($account,['to'=>$phone,'type'=>$type]);}
        catch(HttpError $e){
            self::updateMediaRequest($requestId,'failed','uploading');
            if($e->httpStatus===422)
                throw new HttpError('A janela de atendimento de 24 horas está encerrada. Use um template aprovado.',409);
            throw $e;
        }
        $curlFile=new CURLFile((string)$file['tmp_name'],$graphMime,$safeName);
        try{$uploaded=Graph::call($account,'POST',$account['phone_number_id'].'/media',null,[],[
                'messaging_product'=>'whatsapp','type'=>$graphMime,'file'=>$curlFile,
            ]);
        }catch(MetaFailure $e){
            self::updateMediaRequest($requestId,$e->transportUncertain?'uncertain':'failed','uploading');
            throw new HttpError($e->transportUncertain?
                'O upload teve resultado incerto. Consulte a conversa antes de tentar novamente.':
                'A Meta rejeitou o upload do anexo.',502);
        }catch(Throwable $e){
            self::updateMediaRequest($requestId,'uncertain','uploading');
            throw $e;
        }
        $mediaId=$uploaded['id']??null;
        if(!is_string($mediaId)||!validId($mediaId)){
            self::updateMediaRequest($requestId,'uncertain','uploading');
            throw new HttpError('A Meta não retornou um identificador válido para o anexo.',502);
        }

        $mediaObject=['id'=>$mediaId];
        if($caption!==''&&in_array($type,['image','video','document'],true))$mediaObject['caption']=$caption;
        if($type==='document')$mediaObject['filename']=$safeName;
        if($type==='video'&&$gifPlayback)$mediaObject['gif_playback']=true;
        $payload=Rules::normaliseMessage(['to'=>$phone,'type'=>$type,$type=>$mediaObject]);
        try{Rules::ensureConsentAndWindow($account,$payload);}
        catch(HttpError $e){
            self::updateMediaRequest($requestId,'failed','sending');
            if($e->httpStatus===422)
                throw new HttpError('A janela de atendimento de 24 horas está encerrada. Use um template aprovado.',409);
            throw $e;
        }
        self::updateMediaRequest($requestId,'processing','sending');
        try{$result=Graph::call($account,'POST',$account['phone_number_id'].'/messages',$payload);}
        catch(MetaFailure $e){
            $uncertain=$e->transportUncertain||$e->upstreamStatus>=500;
            self::updateMediaRequest($requestId,$uncertain?'uncertain':'failed','sending');
            throw new HttpError($uncertain?
                'O envio pode ter sido aceito. Consulte a conversa antes de tentar novamente.':
                'A Meta rejeitou o envio do anexo.',502);
        }catch(Throwable $e){
            self::updateMediaRequest($requestId,'uncertain','sending');
            throw $e;
        }
        // Graph::call só retorna depois de um HTTP 2xx. Ainda assim, não trate
        // um corpo de erro ou uma resposta ilegível como confirmação de envio.
        if(array_key_exists('error',$result)){
            self::updateMediaRequest($requestId,'failed','sending');
            throw new HttpError('A Meta retornou um erro no envio. Revise a conversa antes de abrir uma nova tentativa.',502);
        }
        if(array_key_exists('raw',$result)){
            self::updateMediaRequest($requestId,'uncertain','sending');
            throw new HttpError('A resposta da Meta não pôde ser interpretada. O envio pode ter sido aceito; consulte a conversa antes de tentar novamente.',502);
        }
        $messages=$result['messages']??null;
        $whatsappMessageId=is_array($messages)&&isset($messages[0])&&is_array($messages[0])
            ?($messages[0]['id']??null):null;
        $hasValidWhatsAppId=is_string($whatsappMessageId)
            &&preg_match('/^[A-Za-z0-9._:-]{5,255}$/D',$whatsappMessageId)===1;

        // Um HTTP 2xx válido sem WAMID confirma a aceitação, mas não permite
        // correlacionar futuros recibos da Meta. Persistimos usando o ID local;
        // esse mesmo ID é o que o APK encontra no polling.
        try{
            $storedResult=$result;
            if(!$hasValidWhatsAppId)unset($storedResult['messages']);
            $localMessageId=Rules::storeOutgoing($account,$payload,$storedResult);
        }catch(Throwable $e){
            self::updateMediaRequest($requestId,'uncertain','sending');
            error_log('WhatsApp mobile media accepted but local persistence failed: '.get_class($e));
            throw new HttpError('A Meta pode ter aceito a mensagem, mas o registro local falhou. Consulte a conversa antes de tentar novamente.',502);
        }
        if($localMessageId<1){
            self::updateMediaRequest($requestId,'uncertain','sending');
            throw new HttpError('A Meta pode ter aceito a mensagem, mas o registro local não foi confirmado. Consulte a conversa antes de tentar novamente.',502);
        }
        $response=['id'=>(string)$localMessageId,'status'=>'accepted','type'=>$type];
        if(!$hasValidWhatsAppId)$response['confirmation_pending']=true;
        self::updateMediaRequest($requestId,'accepted','complete',$response);
        audit($accountId,'mobile.media.sent',['to'=>$phone,'type'=>$type,'user_id'=>(int)$ctx['user_id'],
            'confirmation_pending'=>!$hasValidWhatsAppId]);
        response(200,$response);
    }
    private static function preview(array $row): string {
        $raw=$row['payload']??'';
        if(is_string($raw))$raw=json_decode($raw,true);
        if(!is_array($raw))return '[Mensagem]';
        if(($row['message_type']??'')==='text')
            return substr((string)($raw['text']['body']??''),0,1200);
        if(($row['message_type']??'')==='template')
            return '[Template] '.substr((string)($raw['template']['name']??''),0,80);
        $label=(string)($row['message_type']??'mensagem');
        $caption=(string)($raw[$label]['caption']??'');
        return '['.ucfirst($label).'] '.substr($caption,0,500);
    }
    private static function accounts(array $ctx): never {
        $s=db()->prepare("SELECT id,name,waba_id,phone_number_id,status
                         FROM whatsapp_accounts WHERE tenant_id=? AND status='active' ORDER BY id");
        $s->execute([$ctx['tenant_id']]);
        response(200,['data'=>$s->fetchAll()]);
    }
    private static function updateConversation(array $ctx,string $id): never {
        [$account,$phone]=self::conversation($ctx,$id);
        $data=requestJson();
        $operation=self::bodyString($data,'operation',20);
        $operations=['archive','unarchive','rename','close','reopen','unread','pin','unpin'];
        if(!in_array($operation,$operations,true))
            throw new HttpError('Ação de conversa inválida.',422);
        $tenantId=(int)$ctx['tenant_id'];$accountId=(int)$account['id'];
        $exists=db()->prepare("SELECT
            EXISTS(SELECT 1 FROM whatsapp_contacts WHERE tenant_id=? AND account_id=? AND wa_id=?) OR
            EXISTS(SELECT 1 FROM whatsapp_messages WHERE tenant_id=? AND account_id=? AND wa_id=?)");
        $exists->execute([$tenantId,$accountId,$phone,$tenantId,$accountId,$phone]);
        if(!(bool)$exists->fetchColumn())throw new HttpError('Conversa não encontrada nesta empresa.',404);
        self::ensureConversationStateSchema();
        $pdo=db();
        if($operation==='rename') {
            $displayName=self::bodyString($data,'display_name',255);
            if($displayName==='')throw new HttpError('Informe um nome para o contato.',422);
            $pdo->prepare('INSERT INTO whatsapp_contacts(tenant_id,account_id,wa_id,display_name) VALUES (?,?,?,?)
                ON DUPLICATE KEY UPDATE display_name=VALUES(display_name)')
                ->execute([$tenantId,$accountId,$phone,$displayName]);
        } elseif($operation==='archive'||$operation==='unarchive') {
            $archived=$operation==='archive';$stamp=$archived?gmdate('Y-m-d H:i:s'):null;
            $pdo->prepare('INSERT INTO whatsapp_conversations(tenant_id,account_id,wa_id,archived_at) VALUES (?,?,?,?)
                ON DUPLICATE KEY UPDATE archived_at=VALUES(archived_at),updated_at=UTC_TIMESTAMP()')
                ->execute([$tenantId,$accountId,$phone,$stamp]);
        } elseif($operation==='close'||$operation==='reopen') {
            $closed=$operation==='close';$stamp=$closed?gmdate('Y-m-d H:i:s'):null;
            $pdo->prepare('INSERT INTO whatsapp_conversations(tenant_id,account_id,wa_id,status,closed_at) VALUES (?,?,?,?,?)
                ON DUPLICATE KEY UPDATE status=VALUES(status),closed_at=VALUES(closed_at),updated_at=UTC_TIMESTAMP()')
                ->execute([$tenantId,$accountId,$phone,$closed?'closed':'open',$stamp]);
        } elseif($operation==='unread') {
            $pdo->prepare('INSERT INTO whatsapp_conversations(tenant_id,account_id,wa_id,manual_unread) VALUES (?,?,?,1)
                ON DUPLICATE KEY UPDATE manual_unread=1,updated_at=UTC_TIMESTAMP()')
                ->execute([$tenantId,$accountId,$phone]);
        } else {
            $pinned=$operation==='pin';
            $pdo->prepare('INSERT INTO whatsapp_conversations(tenant_id,account_id,wa_id,pinned_at)
                VALUES (?,?,?,IF(?,UTC_TIMESTAMP(6),NULL))
                ON DUPLICATE KEY UPDATE pinned_at=VALUES(pinned_at),updated_at=UTC_TIMESTAMP()')
                ->execute([$tenantId,$accountId,$phone,$pinned?1:0]);
        }
        audit($accountId,'conversation.'.$operation,['wa_id'=>$phone]);
        response(200,['ok'=>true,'operation'=>$operation,'conversation_id'=>$id]);
    }
    private static function listConversations(array $ctx): never {
        self::ensureConversationStateSchema();
        $tenant=(int)$ctx['tenant_id'];
        // O tenant vem da sessão móvel, nunca de parâmetros enviados pelo aparelho.
        $s=db()->prepare("SELECT m.id,m.account_id,m.wa_id,m.direction,m.message_type,m.payload,
                m.created_at,c.display_name,c.last_inbound_at,a.name AS account_name,
                cv.status AS conversation_status,cv.closed_at,cv.archived_at,cv.manual_unread,cv.pinned_at
             FROM whatsapp_messages m
             JOIN whatsapp_accounts a ON a.id=m.account_id AND a.tenant_id=m.tenant_id AND a.status='active'
             LEFT JOIN whatsapp_contacts c ON c.account_id=m.account_id AND c.wa_id=m.wa_id
                     AND c.tenant_id=m.tenant_id
             LEFT JOIN whatsapp_conversations cv ON cv.tenant_id=m.tenant_id
                     AND cv.account_id=m.account_id AND cv.wa_id=m.wa_id
             WHERE m.tenant_id=?
               AND m.id=(SELECT MAX(x.id) FROM whatsapp_messages x
                    WHERE x.tenant_id=m.tenant_id AND x.account_id=m.account_id AND x.wa_id=m.wa_id)
             ORDER BY (cv.pinned_at IS NOT NULL) DESC,cv.pinned_at DESC,m.id DESC LIMIT 120");
        $s->execute([$tenant]);$rows=$s->fetchAll();
        $readCursors=WhatsAppFcm::readCursorsForTenant($tenant);
        // Fotos pertencem ao contato dentro do tenant. Em empresas com vários
        // números, o mesmo contato pode ter sido cadastrado em outra conta.
        $phones=array_values(array_unique(array_filter(
            array_map(static fn($row)=>(string)$row['wa_id'],$rows),'validPhone')));
        $photosByPhone=[];
        if($phones){
            $accounts=db()->prepare("SELECT id FROM whatsapp_accounts WHERE tenant_id=? AND status='active'");
            $accounts->execute([$tenant]);$accountIds=array_map('intval',$accounts->fetchAll(PDO::FETCH_COLUMN));
            if($accountIds){
                $phoneMarks=implode(',',array_fill(0,count($phones),'?'));
                $accountMarks=implode(',',array_fill(0,count($accountIds),'?'));
                $photoQuery=db()->prepare("SELECT account_id,wa_id,photo_mime,
                    COALESCE(NULLIF(photo_hash,''),SHA2(photo_data,256),'') AS photo_version
                    FROM whatsapp_contacts WHERE tenant_id=? AND account_id IN ($accountMarks)
                    AND wa_id IN ($phoneMarks) AND photo_mime IN ('image/jpeg','image/png','image/webp')
                    ORDER BY id DESC");
                $photoQuery->execute([$tenant,...$accountIds,...$phones]);
                foreach($photoQuery->fetchAll() as $photo){
                    $photosByPhone[(string)$photo['wa_id']][]=$photo;
                }
            }
        }
        $result=[];
        foreach($rows as $row){
            $photoChoices=$photosByPhone[(string)$row['wa_id']]??[];$photo=null;
            foreach($photoChoices as $candidate){
                if((int)$candidate['account_id']===(int)$row['account_id']){$photo=$candidate;break;}
            }
            if($photo===null)$photo=$photoChoices[0]??null;
            $closed=($row['conversation_status']??'open')==='closed';
            if($closed&&!empty($row['last_inbound_at'])&&!empty($row['closed_at']))
                $closed=strtotime($row['last_inbound_at'].' UTC')<=strtotime($row['closed_at'].' UTC');
            $archived=!empty($row['archived_at']);
            $manualUnread=(int)($row['manual_unread']??0)===1;
            $pinned=!empty($row['pinned_at']);
            $result[]=['id'=>$row['account_id'].'-'.$row['wa_id'],
                'name'=>$row['display_name']?:$row['wa_id'],
                'phone'=>$row['wa_id'],'account_id'=>(int)$row['account_id'],
                'account_name'=>$row['account_name'],
                'last_message'=>self::preview($row),
                'updated_at'=>$row['created_at'],
                'window_open'=>self::hasWindow($row['last_inbound_at']),
                'has_photo'=>$photo!==null,
                'photo_version'=>(string)($photo['photo_version']??''),
                'read_through_id'=>$readCursors[(int)$row['account_id'].'-'.(string)$row['wa_id']]??'0',
                'unread_count'=>0,
                'conversation_status'=>$closed?'closed':'open',
                'closed'=>$closed,
                'archived'=>$archived,
                'manual_unread'=>$manualUnread,
                'pinned'=>$pinned];
        }
        response(200,['data'=>$result]);
    }
    private static function contactPhoto(array $ctx,string $conversationId): never {
        if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET')throw new HttpError('Método não permitido.',405);
        [$account,$phone]=self::conversation($ctx,$conversationId);
        $s=db()->prepare("SELECT photo_data,photo_mime FROM whatsapp_contacts
            WHERE tenant_id=? AND account_id=? AND wa_id=?
              AND photo_mime IN ('image/jpeg','image/png','image/webp') LIMIT 1");
        $s->execute([$ctx['tenant_id'],$account['id'],$phone]);$row=$s->fetch();
        if(!$row){
            $s=db()->prepare("SELECT photo_data,photo_mime FROM whatsapp_contacts
                WHERE tenant_id=? AND wa_id=? AND photo_mime IN ('image/jpeg','image/png','image/webp')
                ORDER BY (account_id=?) DESC,id DESC LIMIT 1");
            $s->execute([$ctx['tenant_id'],$phone,$account['id']]);$row=$s->fetch();
        }
        $mime=(string)($row['photo_mime']??'');
        if(!$row||!in_array($mime,['image/jpeg','image/png','image/webp'],true))
            throw new HttpError('Foto do contato não encontrada.',404);
        $bytes=$row['photo_data']??null;
        if(is_resource($bytes))$bytes=stream_get_contents($bytes);
        if(!is_string($bytes)||$bytes===''||strlen($bytes)>2*1024*1024)
            throw new HttpError('Foto do contato indisponível.',404);
        header_remove('Content-Type');
        header('Content-Type: '.$mime);
        header('Content-Length: '.strlen($bytes));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=86400');
        header('Vary: Authorization');
        header('Content-Disposition: inline; filename="contact-photo"');
        echo $bytes;exit;
    }
    private static function hasWindow(?string $timestamp): bool {
        return $timestamp!==null && strtotime($timestamp.' UTC')!==false &&
               strtotime($timestamp.' UTC')>=time()-86400;
    }
    private static function downloadMedia(array $ctx,string $messageId): never {
        if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET')throw new HttpError('Método não permitido.',405);
        if(!validId($messageId))throw new HttpError('Mídia inválida.',422);

        // O app fornece o ID local da mensagem; o media ID da Meta vem do payload do tenant.
        $s=db()->prepare('SELECT m.message_type,m.payload,m.wa_id,m.whatsapp_id,a.*
            FROM whatsapp_messages m JOIN whatsapp_accounts a
              ON a.id=m.account_id AND a.tenant_id=m.tenant_id
            WHERE m.id=? AND m.tenant_id=? AND a.status="active" LIMIT 1');
        $s->execute([$messageId,$ctx['tenant_id']]);$row=$s->fetch();
        if(!$row)throw new HttpError('Mídia não encontrada nesta empresa.',404);

        $payload=json_decode((string)$row['payload'],true);
        if(!is_array($payload))throw new HttpError('Dados da mídia indisponíveis.',404);
        $type=strtolower((string)$row['message_type']);
        if(!in_array($type,['image','video','audio','document','sticker'],true))
            $type=strtolower((string)($payload['type']??''));
        if(!in_array($type,['image','video','audio','document','sticker'],true))
            throw new HttpError('Esta mensagem não contém mídia compatível.',404);
        $media=$payload[$type]??null;$mediaId=is_array($media)?($media['id']??null):null;
        if(!is_string($mediaId)||!validId($mediaId))throw new HttpError('Identificador da mídia indisponível.',404);

        $asset=WhatsAppMediaStore::ensureAvailable($row,(int)$ctx['tenant_id'],(string)$row['wa_id'],$mediaId,
            is_string($row['whatsapp_id']??null)?$row['whatsapp_id']:null);
        $file=(string)($asset['path']??'');$size=(int)($asset['file_size']??0);
        if($file===''||!is_file($file)||$size<1)throw new HttpError('Mídia armazenada indisponível.',410);
        $mime=(string)($asset['mime_type']??'application/octet-stream');
        if(!preg_match('~^[a-z0-9.+-]+/[a-z0-9.+-]+$~iD',$mime))$mime='application/octet-stream';
        header('Content-Type: '.$mime);header('Content-Length: '.$size);
        header('X-Content-Type-Options: nosniff');header('Cache-Control: private, max-age=2592000, immutable');
        header('Vary: Authorization');header_remove('Pragma');
        header('Content-Disposition: inline; filename="whatsapp-media"');
        readfile($file);exit;
    }
    private static function messages(array $ctx,string $id): never {
        [$account,$phone]=self::conversation($ctx,$id);
        $limitRaw=$_GET['limit']??'50';
        $limit=(is_string($limitRaw)&&ctype_digit($limitRaw))?max(1,min(100,(int)$limitRaw)):50;
        $baseWhere='tenant_id=? AND account_id=? AND wa_id=?';
        $baseParams=[$ctx['tenant_id'],$account['id'],$phone];
        $hasMore=false;
        $afterRaw=$_GET['after_id']??null;
        if(is_string($afterRaw)&&ctype_digit($afterRaw)&&strlen($afterRaw)<=18){
            // Polling requests ask for new messages and a small set of existing IDs
            // whose delivery status may have changed. This avoids downloading the
            // latest page on every one-second refresh.
            $where=$baseWhere.' AND (id>?';
            $params=[...$baseParams,(int)$afterRaw];
            $rawIds=$_GET['ids']??'';
            $ids=is_string($rawIds)?array_slice(explode(',',$rawIds),0,50):[];
            $ids=array_values(array_filter($ids,static fn($value)=>ctype_digit($value)&&strlen($value)<=18));
            if($ids){$where.=' OR id IN ('.implode(',',array_fill(0,count($ids),'?')).')';
                foreach($ids as $value)$params[]=(int)$value;}
            $where.=')';
            $s=db()->prepare("SELECT id,direction,whatsapp_id,status,message_type,payload,created_at
                FROM whatsapp_messages WHERE $where ORDER BY id ASC LIMIT 100");
            $s->execute($params);$rows=$s->fetchAll();
        }else{
            $beforeRaw=$_GET['before_id']??null;
            $where=$baseWhere;$params=$baseParams;
            if(is_string($beforeRaw)&&ctype_digit($beforeRaw)&&strlen($beforeRaw)<=18){
                $where.=' AND id<?';$params[]=(int)$beforeRaw;
            }
            $s=db()->prepare("SELECT id,direction,whatsapp_id,status,message_type,payload,created_at
                FROM whatsapp_messages WHERE $where ORDER BY id DESC LIMIT ".($limit+1));
            $s->execute($params);$rows=$s->fetchAll();
            $hasMore=count($rows)>$limit;
            if($hasMore)$rows=array_slice($rows,0,$limit);
            $rows=array_reverse($rows);
        }
        $data=[];
        foreach($rows as $row){
            $confirmationPending=$row['direction']==='outbound'&&$row['status']==='accepted'
                &&(!is_string($row['whatsapp_id']??null)||$row['whatsapp_id']==='');
            $data[]=['id'=>(string)$row['id'],'direction'=>$row['direction'],
                'text'=>self::preview($row),'created_at'=>$row['created_at'],
                'status'=>$row['status'],'message_type'=>$row['message_type'],
                'whatsapp_id'=>is_string($row['whatsapp_id']??null)&&$row['whatsapp_id']!==''
                    ?$row['whatsapp_id']:null,
                'confirmation_pending'=>$confirmationPending];
        }
        $s=db()->prepare("SELECT last_inbound_at,display_name FROM whatsapp_contacts
            WHERE tenant_id=? AND account_id=? AND wa_id=?");
        $s->execute([$ctx['tenant_id'],$account['id'],$phone]);$contact=$s->fetch()?:[];
        response(200,['data'=>$data,'has_more'=>$hasMore,
            'window_open'=>self::hasWindow($contact['last_inbound_at']??null),
            'contact'=>['name'=>$contact['display_name']??$phone,'phone'=>$phone],
            'account_id'=>(int)$account['id']]);
    }
    private static function createConversation(array $ctx): never {
        $data=requestJson();
        $phone=self::bodyString($data,'phone',20);
        if(!validPhone($phone))throw new HttpError('Informe o telefone com DDI, somente números.',422);
        $explicit=isset($data['account_id'])?filter_var($data['account_id'],FILTER_VALIDATE_INT):null;
        if(isset($data['account_id']) && ($explicit===false || (int)$explicit<=0))
            throw new HttpError('Número WhatsApp inválido.',422);
        $account=self::account($ctx,$explicit===null?null:(int)$explicit);
        // Cria contato, mas sem opt-in: isso nao libera marketing nem abre janela de servico.
        $s=db()->prepare("INSERT IGNORE INTO whatsapp_contacts(tenant_id,account_id,wa_id)
            VALUES (?,?,?)");
        $s->execute([$ctx['tenant_id'],$account['id'],$phone]);
        response(200,['id'=>$account['id'].'-'.$phone,'phone'=>$phone]);
    }
    private static function sendText(array $ctx,string $id): never {
        [$account,$phone]=self::conversation($ctx,$id);
        $data=requestJson();
        $text=self::bodyString($data,'text',4096);
        if($text==='')throw new HttpError('Digite uma mensagem.',422);
        $payload=Rules::normaliseMessage(['to'=>$phone,'type'=>'text','text'=>['body'=>$text]]);
        try {
            Rules::ensureConsentAndWindow($account,$payload);
        }catch(HttpError $e) {
            if($e->httpStatus===422)throw new HttpError('A janela de atendimento de 24 horas está encerrada. Use um template aprovado.',409);
            throw $e;
        }
        // Sincronico para refletir imediatamente no chat. Nao repete em falha incerta.
        $result=Graph::call($account,'POST',$account['phone_number_id'].'/messages',$payload);
        Rules::storeOutgoing($account,$payload,$result);
        audit((int)$account['id'],'mobile.text.sent',['to'=>$phone,'user_id'=>(int)$ctx['user_id']]);
        response(200,['id'=>(string)($result['messages'][0]['id']??''),'status'=>'accepted']);
    }
    private static function listTemplates(array $ctx,?int $accountId): never {
        $account=self::account($ctx,$accountId);
        $all=Graph::call($account,'GET',$account['waba_id'].'/message_templates',null,
                    ['fields'=>'name,language,category,status,components','limit'=>100]);
        $out=[];
        foreach(($all['data']??[]) as $item){
            if(($item['status']??'')==='APPROVED'){
                $components=$item['components']??[];
                $body='';$header='';$headerFormat='';
                foreach($components as $c){
                    if(($c['type']??'')==='BODY')$body=(string)($c['text']??'');
                    if(($c['type']??'')==='HEADER'){
                        $header=(string)($c['text']??'');
                        $headerFormat=(string)($c['format']??'');
                    }
                }
                // O app suporta header TEXT e BODY. Midias e OTP exigem interface especifica.
                if($headerFormat!=='' && $headerFormat!=='TEXT')continue;
                $out[]=['name'=>$item['name']??'','language'=>$item['language']??'',
                    'category'=>$item['category']??'','header'=>$header,'body'=>$body,
                    'header_variables'=>self::countVariables($header),
                    'variables'=>self::countVariables($body),'account_id'=>(int)$account['id']];
            }
        }
        response(200,['data'=>$out]);
    }
    public static function countVariables(string $body): int {
        preg_match_all('/\{\{([0-9]+)\}\}/',$body,$match);
        $vals=array_unique(array_map('intval',$match[1]));
        return count($vals);
    }
    private static function sendTemplate(array $ctx,string $id): never {
        [$account,$phone]=self::conversation($ctx,$id);
        $data=requestJson();
        $name=self::bodyString($data,'name',128);
        $language=self::bodyString($data,'language',20);
        if(!preg_match('/^[a-z0-9_]{3,128}$/D',$name) ||
            !preg_match('/^[a-z]{2,3}_[A-Z]{2}$/D',$language))
            throw new HttpError('Nome ou idioma do template inválido.',422);
        $values=$data['parameters']??[];
        $headerValues=$data['header_parameters']??[];
        foreach(['corpo'=>$values,'cabeçalho'=>$headerValues] as $kind=>$params){
            if(!is_array($params)||!array_is_list($params)||count($params)>20)
                throw new HttpError('Parâmetros inválidos no '.$kind.'.',422);
            foreach($params as $v)if(!is_string($v)||trim($v)===''||strlen($v)>512)
                throw new HttpError('Valor de variável inválido no '.$kind.'.',422);
        }
        $s=db()->prepare("SELECT opt_in_at FROM whatsapp_contacts
            WHERE tenant_id=? AND account_id=? AND wa_id=?");
        $s->execute([$ctx['tenant_id'],$account['id'],$phone]);$contact=$s->fetch();
        if(!$contact||!$contact['opt_in_at'])
            throw new HttpError('É necessário registrar consentimento antes de enviar um template.',422);
        $templates=Graph::call($account,'GET',$account['waba_id'].'/message_templates',null,
            ['name'=>$name,'limit'=>100,'fields'=>'name,language,status,components']);
        $selected=null;
        foreach(($templates['data']??[]) as $tpl)
            if(($tpl['name']??'')===$name && ($tpl['language']??'')===$language &&
                ($tpl['status']??'')==='APPROVED'){$selected=$tpl;break;}
        if(!$selected)throw new HttpError('Template ainda não aprovado para este idioma.',409);
        $bodyText='';$headerText='';$format='';
        foreach(($selected['components']??[]) as $c){
            if(($c['type']??'')==='BODY')$bodyText=(string)($c['text']??'');
            if(($c['type']??'')==='HEADER'){
                $headerText=(string)($c['text']??'');
                $format=(string)($c['format']??'');
            }
        }
        if($format!=='' && $format!=='TEXT')
            throw new HttpError('Esse modelo exige mídia no cabeçalho; use a integração web.',422);
        if(count($values)!==self::countVariables($bodyText) ||
            count($headerValues)!==self::countVariables($headerText))
            throw new HttpError('Confira as variáveis do cabeçalho e do corpo do template aprovado.',422);
        $template=['name'=>$name,'language'=>['code'=>$language]];
        $pieces=[];
        if($headerValues)$pieces[]=['type'=>'header','parameters'=>
            array_map(static fn($v)=>['type'=>'text','text'=>$v],$headerValues)];
        if($values)$pieces[]=['type'=>'body','parameters'=>
            array_map(static fn($v)=>['type'=>'text','text'=>$v],$values)];
        if($pieces)$template['components']=$pieces;
        $payload=Rules::normaliseMessage(['to'=>$phone,'type'=>'template','template'=>$template]);
        Rules::ensureConsentAndWindow($account,$payload);
        $result=Graph::call($account,'POST',$account['phone_number_id'].'/messages',$payload);
        Rules::storeOutgoing($account,$payload,$result);
        audit((int)$account['id'],'mobile.template.sent',['name'=>$name,'to'=>$phone]);
        response(200,['id'=>(string)($result['messages'][0]['id']??''),'status'=>'accepted']);
    }
    private static function registerDevice(array $ctx): never {
        $data=requestJson();
        if(($data['platform']??'')!=='android')throw new HttpError('Plataforma inválida.',422);
        $token=self::bodyString($data,'fcm_token',1024);
        if(strlen($token)<30||!preg_match('/^[A-Za-z0-9:_-]{30,1024}$/D',$token))
            throw new HttpError('Token de dispositivo inválido.',422);
        $box=seal($token);
        $hash=hash('sha256',$token);
        $s=db()->prepare("INSERT INTO whatsapp_mobile_devices
            (tenant_id,user_id,session_id,token_hash,token_box)
            VALUES (?,?,?,?,?)
            ON DUPLICATE KEY UPDATE tenant_id=VALUES(tenant_id),user_id=VALUES(user_id),
            session_id=VALUES(session_id),token_box=VALUES(token_box),updated_at=UTC_TIMESTAMP()");
        $s->execute([$ctx['tenant_id'],$ctx['user_id'],$ctx['session_id'],$hash,$box]);
        response(200,['ok'=>true]);
    }
    private static function logout(array $ctx): never {
        db()->prepare("UPDATE whatsapp_mobile_sessions SET revoked_at=UTC_TIMESTAMP() WHERE id=?")
            ->execute([$ctx['session_id']]);
        db()->prepare("DELETE FROM whatsapp_mobile_devices WHERE session_id=?")
            ->execute([$ctx['session_id']]);
        response(200,['ok'=>true]);
    }
    public static function route(string $path,string $method): bool {
        if($path!==self::PREFIX && !str_starts_with($path,self::PREFIX.'/'))return false;
        header('Cache-Control: no-store, private');
        header('Content-Type: application/json; charset=utf-8');
        $route=substr($path,strlen(self::PREFIX))?:'/';
        if($route==='/health' && $method==='GET')
            response(200,['ok'=>true,'service'=>'zapapi-mobile','version'=>'1.0',
                'auth'=>'Bearer','tenant_isolation'=>true]);
        if($route==='/auth/login' && $method==='GET')
            response(200,['endpoint'=>'mobile login','method'=>'POST','service'=>'zapapi-mobile']);
        if($route==='/auth/login' && $method!=='POST')
            throw new HttpError('Método não permitido.',405);
        self::tables();
        if($route==='/auth/login')self::login();
        $ctx=self::identity();
        if($route==='/auth/logout' && $method==='POST')self::logout($ctx);
        if($route==='/me' && $method==='GET')response(200,
            ['name'=>$ctx['user_name'],'company'=>$ctx['tenant_name'],'tenant_slug'=>$ctx['tenant_slug']]);
        if($route==='/accounts' && $method==='GET')self::accounts($ctx);
        if($route==='/devices' && $method==='POST')self::registerDevice($ctx);
        if($route==='/conversations'){
            if($method==='GET')self::listConversations($ctx);
            if($method==='POST')self::createConversation($ctx);
        }
        if(preg_match('~^/conversations/([0-9]+-[0-9]{7,20})/actions$~D',$route,$matches)){
            if($method==='POST')self::updateConversation($ctx,$matches[1]);
            throw new HttpError('Método não permitido.',405);
        }
        if(preg_match('~^/conversations/([0-9]+-[0-9]{7,20})/read$~D',$route,$matches)
            &&$method==='POST'){
            self::ensureConversationStateSchema();
            [$account,$phone]=self::conversation($ctx,$matches[1]);
            $through=WhatsAppFcm::markConversationRead((int)$ctx['tenant_id'],(int)$account['id'],$phone);
            db()->prepare('UPDATE whatsapp_conversations SET manual_unread=0
                WHERE tenant_id=? AND account_id=? AND wa_id=?')
                ->execute([(int)$ctx['tenant_id'],(int)$account['id'],$phone]);
            response(200,['ok'=>true,'read_through_id'=>(string)$through]);
        }
        if(preg_match('~^/contacts/([1-9][0-9]*-[0-9]{7,20})/photo$~D',$route,$matches))
            self::contactPhoto($ctx,$matches[1]);
        if($route==='/templates' && $method==='GET'){
            $raw=$_GET['account_id']??null;
            $number=($raw!==null&&is_string($raw)&&ctype_digit($raw))?(int)$raw:null;
            self::listTemplates($ctx,$number);
        }
        if($route==='/contacts' && $method==='GET'){
            $s=db()->prepare("SELECT c.wa_id AS phone,c.display_name AS name,c.account_id,c.last_inbound_at
             FROM whatsapp_contacts c JOIN whatsapp_accounts a
                 ON a.id=c.account_id AND a.tenant_id=c.tenant_id AND a.status='active'
             WHERE c.tenant_id=? ORDER BY c.id DESC LIMIT 200");
            $s->execute([$ctx['tenant_id']]);response(200,['data'=>$s->fetchAll()]);
        }
        if(preg_match('~^/conversations/([0-9]+-[0-9]{7,20})/messages$~D',$route,$matches)){
            if($method==='GET')self::messages($ctx,$matches[1]);
            if($method==='POST')self::sendText($ctx,$matches[1]);
        }
        if(preg_match('~^/conversations/([0-9]+-[0-9]{7,20})/media$~D',$route,$matches)){
            if($method==='POST')self::uploadFile($ctx,$matches[1]);
            throw new HttpError('Método não permitido.',405);
        }
        if(preg_match('~^/media/([0-9]{1,20})$~D',$route,$matches))
            self::downloadMedia($ctx,$matches[1]);
        if(preg_match('~^/conversations/([0-9]+-[0-9]{7,20})/templates$~D',$route,$matches)
            && $method==='POST')self::sendTemplate($ctx,$matches[1]);
        throw new HttpError('Endpoint móvel não encontrado.',404);
    }
}

