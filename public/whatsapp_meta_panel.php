<?php
declare(strict_types=1);
if(!defined('WHATSAPP_META_PANEL_VIEW')){http_response_code(404);exit;}
function metaE(mixed $v): string {
    return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
}
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, private');
header("Content-Security-Policy: default-src 'none'; style-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-inline'; img-src 'self' data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
header('X-Robots-Tag: noindex,nofollow');
$active=($user['subscription_status']??'')==='active';
$selected=$current??null;
$flash=$flash??null;
$problem=$vars['error']??null;
$list=$templateData['data']??[];
$draft=$vars['draft']??[];
$next=$templateData['paging']['cursors']['after']??null;
$next=is_string($next)&&strlen($next)<600?$next:null;
$advancedExample=json_encode([
 'name'=>'codigo_de_acesso','language'=>'pt_BR','category'=>'AUTHENTICATION',
 'components'=>[['type'=>'BODY','add_security_recommendation'=>true],
 ['type'=>'FOOTER','code_expiration_minutes'=>10],
 ['type'=>'BUTTONS','buttons'=>[['type'=>'OTP','otp_type'=>'COPY_CODE','text'=>'Copiar código']]]]
],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
$apiScopeLabels=[
 'mcp:connect'=>'Conectar via MCP',
 'tenant:read'=>'Consultar empresa',
 'accounts:read'=>'Listar números conectados',
 'conversations:read'=>'Ler conversas',
 'conversations:mark_read'=>'Marcar conversa como lida e sincronizar APK',
 'messages:read'=>'Ler mensagens',
 'messages:read_receipt'=>'Enviar confirmação de leitura à Meta',
 'messages:send'=>'Enviar mensagens e templates aprovados',
 'templates:read'=>'Consultar templates',
 'templates:manage'=>'Criar, editar e remover templates',
 'contacts:read'=>'Consultar contatos',
 'contacts:consent'=>'Alterar consentimento de contatos',
 'events:read'=>'Receber eventos e mensagens novas',
 'jobs:read'=>'Consultar envios e status',
 'jobs:retry'=>'Reenfileirar envios (pode duplicar)',
 'media:upload'=>'Enviar arquivos para a Meta',
 'media:read'=>'Baixar mídias recebidas',
 'media:delete'=>'Remover mídia da Meta',
 'meta:manage'=>'Administrar telefone, perfil, webhooks e Flows'
];
?>
<!doctype html>
<html lang="pt-BR"><head><meta charset="utf-8"><link rel="icon" type="image/svg+xml" href="/whatsapp_assets/whatsapp_zapapi_favicon.svg">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Integração Meta | ZapApi</title>
<style>
:root{font-family:Inter,ui-sans-serif,-apple-system,Segoe UI,Arial,sans-serif;color:#14362e;background:#f3f8f5}
*{box-sizing:border-box}body{margin:0}h1,h2,h3,p{margin-top:0}h1,h2,h3{letter-spacing:-.036em}
p,li{line-height:1.55}a{color:inherit;text-decoration:none}
input,select,textarea,button{font:inherit}button{cursor:pointer}
header{background:#062f28;color:white}.nav{max-width:1180px;margin:auto;display:flex;justify-content:space-between;align-items:center;gap:14px;padding:20px 24px}
.logo{font-weight:800;font-size:1.08rem}.logo span{color:#59deb1}
.navlinks{display:flex;gap:19px;font-size:.84rem;font-weight:650;color:#dcf4ec;align-items:center}.navlinks a:hover{text-decoration:underline}
main{max-width:1180px;margin:0 auto;padding:39px 24px 85px}
.intro{display:flex;justify-content:space-between;gap:18px;align-items:start;margin-bottom:28px}
.kicker{font-weight:850;text-transform:uppercase;letter-spacing:.13em;color:#168966;font-size:.72rem;margin-bottom:10px}
.intro h1{font-size:clamp(1.9rem,4vw,2.7rem);margin:0 0 9px}.intro p{font-size:.95rem;color:#6e8279;margin:0}
.tag{border-radius:30px;padding:8px 12px;font-weight:750;background:#dcf5e8;color:#116e4b;font-size:.78rem;white-space:nowrap}
.tag.wait{background:#ffefd1;color:#8a601c}
.grid{display:grid;grid-template-columns:1fr 1fr;gap:20px}.span2{grid-column:span 2}
.box{background:white;border:1px solid #dbe8e1;border-radius:17px;padding:25px;box-shadow:0 14px 40px rgba(18,62,46,.035);min-width:0}
.box h2{font-size:1.23rem;margin-bottom:8px}
.box h3{font-size:1.02rem;margin-bottom:10px}.help{color:#667e73;font-size:.85rem;line-height:1.62;margin:0 0 18px}
.notice{border-radius:11px;padding:13px 16px;font-size:.85rem;line-height:1.55;margin-bottom:18px}
.notice.ok{background:#e5f9ee;border:1px solid #b9e6cc;color:#125e40}.notice.bad{background:#fff0ec;border:1px solid #ecc5b8;color:#9d382d}
.notice.warn{background:#fff7e6;border:1px solid #eedab2;color:#7b5923}
.form{display:grid;gap:14px}.form label{display:block;font-size:.82rem;color:#34584b;font-weight:700}
input,select,textarea{width:100%;border:1px solid #cfddd4;border-radius:9px;background:#fff;color:#163b30;padding:11px 13px;margin-top:6px;outline:0}
textarea{min-height:96px;resize:vertical;font-family:inherit;line-height:1.5}
textarea.code{min-height:170px;font-family:ui-monospace,Consolas,monospace;font-size:.8rem}
input:focus,select:focus,textarea:focus{border-color:#139e71;box-shadow:0 0 0 3px #14a77920}
label small{display:block;font-weight:450;color:#799086;font-size:.76rem;margin-top:5px}
.twocol{display:grid;grid-template-columns:1fr 1fr;gap:13px}
.btn{border:0;border-radius:10px;padding:12px 17px;background:#0b6f52;color:white;font-weight:800;display:inline-flex;gap:8px;justify-content:center;align-items:center;text-align:center}
.btn:hover{background:#078361}.btn.secondary{background:#e8f6ef;color:#087250}.btn.light{background:#f0f5f1;color:#315d4d}.btn.danger{background:#fff0ec;color:#9d382d;border:1px solid #ecc5b8}.btn.danger:hover{background:#ffe3dc}
.btn:disabled{background:#adbfb3;cursor:not-allowed}
.btn.tiny{padding:8px 12px;font-size:.79rem}
.buttonrow{display:flex;flex-wrap:wrap;gap:9px;align-items:center}
.summaryrow{border-top:1px solid #edf3ee;padding:12px 0;display:flex;flex-wrap:wrap;gap:15px;align-items:center;justify-content:space-between}
.summaryrow:first-of-type{border-top:0}.summaryrow strong{font-size:.91rem}
.summaryrow small{color:#74897e;font-size:.77rem;display:block;margin-top:3px}
.codeinline{font-family:ui-monospace,Consolas,monospace;background:#eff6f1;padding:4px 7px;border-radius:6px;font-size:.78rem;overflow-wrap:anywhere}
.number{color:#0c674d;font-weight:650;font-family:ui-monospace,Consolas,monospace;font-size:.8rem}
.tablewrap{overflow-x:auto}.table{width:100%;border-collapse:collapse;min-width:550px}.table th,.table td{text-align:left;border-bottom:1px solid #ebf1ed;padding:11px 9px;font-size:.81rem;vertical-align:top}.table th{color:#6b8377}
.status{font-size:.72rem;font-weight:850;border-radius:18px;padding:5px 9px;background:#fff0d6;color:#8a5c08}
.status.APPROVED,.status.active{background:#d9f5e5;color:#09734b}
.status.REJECTED,.status.PAUSED{background:#ffebeb;color:#a23c3c}
.status.PENDING,.status.IN_REVIEW{background:#fff0d6;color:#8a5c08}
.details{border:1px solid #e2ece6;border-radius:12px;padding:15px;background:#fafdfb;margin-top:16px}
.audit-record{border:1px solid #e0ebe4;border-radius:12px;padding:15px;margin-top:12px;background:#fff}
.audit-record summary{display:flex;flex-wrap:wrap;gap:9px;align-items:center}
.audit-record pre{white-space:pre-wrap;overflow-wrap:anywhere;max-height:340px;overflow:auto;background:#f3f8f5;border-radius:8px;padding:12px;font-size:.76rem}
.audit-meta{display:flex;flex-wrap:wrap;gap:8px 16px;color:#627a6e;font-size:.78rem;margin-top:10px}
.audit-filter{display:grid;grid-template-columns:minmax(180px,1fr) minmax(180px,1fr) auto;gap:12px;align-items:end;margin-bottom:15px}
summary{font-size:.9rem;font-weight:800;cursor:pointer}
details[open] summary{margin-bottom:15px}
.api-scope-grid{border:1px solid #dbe8e1;border-radius:11px;padding:13px;display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:9px 14px;margin:0}
.api-scope-grid legend{font-weight:800;color:#34584b;font-size:.82rem;padding:0 5px}
.api-scope-grid label{display:flex;align-items:flex-start;gap:7px;font-size:.78rem!important;font-weight:600!important;line-height:1.4}
.api-scope-grid input[type=checkbox]{width:16px;height:16px;flex:0 0 16px;margin:1px 0 0;accent-color:#0b6f52}
@media(max-width:700px){.api-scope-grid{grid-template-columns:1fr}}
@media(max-width:700px){.audit-filter{grid-template-columns:1fr}}
.meta-settings-grid{grid-template-columns:minmax(0,1100px);justify-content:center;gap:16px}
.meta-settings-grid>.box{grid-column:1}
.meta-settings-grid>[hidden]{display:none!important}
.steplist{margin:0;padding-left:20px;color:#4d675c;font-size:.87rem;line-height:1.85}
hr{border:0;border-top:1px solid #e5eee8;margin:19px 0}
a.link{color:#087855;text-decoration:underline}
.aside{background:#ebf7f0;border:1px solid #d4eadf;border-radius:12px;padding:16px}
.mono{font-family:ui-monospace,Consolas,monospace;font-size:.8rem;overflow-wrap:anywhere}
footer{max-width:1180px;margin:0 auto 25px;padding:0 24px;color:#72887d;font-size:.78rem}
@media(max-width:850px){.grid{grid-template-columns:1fr}.span2{grid-column:auto}}
@media(max-width:600px){main{padding:25px 15px 55px}.box{padding:19px}.intro{display:block}.tag{display:inline-block;margin-top:16px}.twocol{grid-template-columns:1fr}.nav{padding:15px}.navlinks{gap:8px}.navlinks a{font-size:.76rem}}
 .zapapi-brand{display:block;width:188px;height:auto;max-height:58px;object-fit:contain}@media(max-width:600px){.zapapi-brand{width:138px}}
</style><link rel="stylesheet" href="/whatsapp_assets/whatsapp_sidebar.css"><script defer src="/whatsapp_assets/whatsapp_sidebar.js"></script></head><body class="whatsapp-app-mode">
<div class="whatsapp-app-shell">
<?php $sidebarPage='meta';$sidebarUser=$user;$sidebarCsrf=$csrf;if(!defined('WHATSAPP_SIDEBAR_VIEW'))define('WHATSAPP_SIDEBAR_VIEW',true);require __DIR__.'/whatsapp_sidebar.php'; ?>
<div class="whatsapp-app-main"><header class="whatsapp-app-topbar"><button class="whatsapp-sidebar-toggle" type="button" data-sidebar-toggle aria-controls="whatsapp-sidebar" aria-expanded="false" aria-label="Abrir menu">☰</button><span class="topbar-label">Integração com a Meta</span><span class="topbar-tenant"><?=metaE($user['company'])?></span><a class="topbar-link" href="/painel">Visão geral</a></header>
<main class="whatsapp-app-content">
<div class="intro"><div>
<div class="kicker">Configurações do cliente · <?=metaE($user['company'])?></div>
<h1>Integração com a Meta</h1>
<p>Cadastre números oficiais, envie templates para aprovação e acompanhe o resultado.</p>
</div><span class="tag <?=$active?'':'wait'?>"><?=$active?'Assinatura ativa':'Aguardando ativação'?></span></div>
<?php if($flash): ?><div class="notice <?=($flash['type']??'')==='success'?'ok':'bad'?>"><?=metaE($flash['message']??'')?></div><?php endif; ?>
<?php if($problem): ?><div class="notice bad" role="alert"><?=metaE($problem)?></div><?php endif; ?>
<?php if(!$active): ?><div class="notice warn">Seu plano ainda não está ativo. O administrador precisa ativar a assinatura antes de conectar números ou enviar templates.</div><?php endif; ?>
<?php if($oneTimeKey&&$activeSection==='api'): ?><section class="box" style="margin-bottom:20px;border-color:#8bd7b3"><h2>Chave de API recém-criada — copie agora</h2>
<p class="help">Por segurança, ela aparece somente nesta tela. Guarde em um gerenciador de senhas; não a envie por e-mail ou a inclua em arquivos públicos.</p>
<label>Chave secreta <input type="text" readonly value="<?=metaE($oneTimeKey)?>" autocomplete="off"></label>
</section><?php endif; ?>
<div class="grid meta-settings-grid" data-meta-settings data-section="<?=metaE($activeSection)?>">
<section class="box" id="conectar" data-meta-section-panel="conectar" <?=$activeSection==='conectar'?'':'hidden'?> >
<h2>1. Conectar número e WABA</h2>
<p class="help">Em <a class="link" href="https://developers.facebook.com/apps/" rel="noreferrer">Meta for Developers</a>, abra seu aplicativo WhatsApp e localize WABA ID, Phone Number ID e o token de acesso do usuário de sistema. A plataforma testa as permissões antes de salvar.</p>
<form class="form" method="post" action="/painel/meta">
<input type="hidden" name="csrf" value="<?=metaE($csrf)?>"><input type="hidden" name="action" value="connect">
<label>Nome da conexão <input name="name" required maxlength="120" placeholder="Ex.: Atendimento principal" value="<?=metaE($current['name']??'')?>"></label>
<div class="twocol">
<label>WhatsApp Business Account ID (WABA) <input name="waba_id" required inputmode="numeric" pattern="[0-9]+" maxlength="40" placeholder="Ex.: 123456789012345" value="<?=metaE($current['waba_id']??'')?>"></label>
<label>Phone Number ID <input name="phone_number_id" required inputmode="numeric" pattern="[0-9]+" maxlength="40" placeholder="Ex.: 987654321098765" value="<?=metaE($current['phone_number_id']??'')?>"></label>
</div>
<label>Token de acesso de longa duração da Meta <input type="password" name="access_token" required minlength="30" maxlength="4096" autocomplete="new-password" placeholder="Cole o token de usuário de sistema"><small><?php if($current): ?>Os dados da conexão cadastrada estão preenchidos. Para trocar o token, mantenha-os e informe apenas o novo token. <?php endif; ?>Use o token permanente do usuário de sistema, com permissões whatsapp_business_management e whatsapp_business_messaging. Nunca exibiremos o token após salvar.</small></label>
<button type="submit" class="btn" <?=$active?'':'disabled'?>>Validar e salvar integração</button>
</form>
<div class="notice warn" style="margin-top:17px;margin-bottom:0">O WABA é exclusivo do seu tenant. O plano permite até <?=metaE($user['max_numbers']??0)?> número(s). Não coloque o App Secret na caixa do token.</div>
</section>
<section class="box" id="conexoes" data-meta-section-panel="conexoes" <?=$activeSection==='conexoes'?'':'hidden'?>><h2>2. Números conectados</h2><p class="help">Somente as conexões do seu ambiente são listadas. Tokens permanecem criptografados no banco.</p>
<?php if(!$accounts): ?><div class="aside"><b>Nenhum número cadastrado</b><p class="help" style="margin:7px 0 0">Cadastre um número na seção Número e WABA. Após validar sua conta na Meta, ela aparecerá aqui.</p></div>
<?php else: ?>
<?php foreach($accounts as $a): ?>
<div class="summaryrow"><div>
<strong><?=metaE($a['name'])?></strong> <span class="status <?=$a['status']==='active'?'active':''?>"><?=metaE($a['status'])?></span>
<small>WABA <span class="number"><?=metaE($a['waba_id'])?></span></small>
<small>Número ID <span class="number"><?=metaE($a['phone_number_id'])?></span></small>
</div><div class="buttonrow">
<a class="btn tiny secondary" href="/painel/meta?conta=<?=rawurlencode((string)$a['id'])?>&amp;secao=templates#templates">Templates</a>
<form method="post" action="/painel/meta"><input type="hidden" name="csrf" value="<?=metaE($csrf)?>"><input type="hidden" name="action" value="check"><input type="hidden" name="account_id" value="<?=metaE($a['id'])?>"><button class="btn tiny light" type="submit">Testar</button></form>
<form method="post" action="/painel/meta" onsubmit="return confirm('Remover este número da ZapApi? O histórico de mensagens, contatos, campanhas, eventos e credenciais vinculados será apagado. Isso não remove o número da Meta.');"><input type="hidden" name="csrf" value="<?=metaE($csrf)?>"><input type="hidden" name="action" value="delete_account"><input type="hidden" name="account_id" value="<?=metaE($a['id'])?>"><input type="hidden" name="confirm_delete" value="1"><button class="btn tiny danger" type="submit">Apagar número</button></form>
</div></div>
<?php endforeach; ?>
<?php endif; ?>
<div class="aside" style="margin-top:20px"><strong>Checklist Meta</strong><ol class="steplist">
<li>WABA e número criados no Business Manager</li>
<li>Usuário de sistema com acesso e permissões corretas</li>
<li>Token permanente (não usar temporário em produção)</li>
<li>Perfil empresarial e número habilitados na plataforma</li>
<li>Webhook inscrito para receber eventos da Meta</li></ol></div>
</section>
<section class="box span2" id="templates" data-meta-section-panel="templates" <?=$activeSection==='templates'?'':'hidden'?> >
<h2>3. Criar e enviar template para aprovação</h2>
<p class="help">O envio utiliza <span class="codeinline">POST /{WABA_ID}/message_templates</span> da Graph API oficial. O retorno geralmente é <strong>PENDING</strong>; somente a Meta decide a aprovação. Templates aprovados poderão ser usados depois no envio de mensagens.</p>
<?php if(!$accounts): ?><div class="notice warn">Conecte primeiro seu WABA e número para habilitar o editor de templates.</div><?php else: ?>
<form class="form" action="/painel/meta" method="post">
<input type="hidden" name="csrf" value="<?=metaE($csrf)?>"><input type="hidden" name="action" value="submit">
<div class="twocol">
<label>Conexão Meta
<select name="account_id" required><?php foreach($accounts as $a): ?><option value="<?=metaE($a['id'])?>" <?=$selected && $a['id']===$selected['id']?'selected':''?>><?=metaE($a['name'].' · '.$a['phone_number_id'])?></option><?php endforeach;?></select></label>
<label>Modo de criação
<select name="template_mode"><option value="simple" <?=($draft["template_mode"]??"simple")==="simple"?"selected":""?>>Editor de texto</option><option value="advanced" <?=($draft["template_mode"]??"")==="advanced"?"selected":""?>>JSON avançado (usa campo abaixo)</option></select><small>Para autenticação OTP, mídia e botões avançados, selecione JSON avançado.</small></label>
</div>
<div class="twocol">
<label>Nome interno <input name="template_name" value="<?=metaE($draft["template_name"]??"")?>" pattern="[a-z][a-z0-9_]{2,127}" maxlength="128" placeholder="confirmacao_reserva"></label>
<label>Idioma <select name="template_language"><option value="pt_BR" <?=($draft["template_language"]??"pt_BR")==="pt_BR"?"selected":""?>>Português (Brasil) — pt_BR</option><option value="en_US" <?=($draft["template_language"]??"pt_BR")==="en_US"?"selected":""?>>English — en_US</option><option value="es_ES" <?=($draft["template_language"]??"pt_BR")==="es_ES"?"selected":""?>>Español — es_ES</option></select></label>
</div>
<label>Categoria <select name="template_category">
<option value="UTILITY" <?=($draft["template_category"]??"UTILITY")==="UTILITY"?"selected":""?>>UTILITY — atualizações transacionais</option><option value="MARKETING" <?=($draft["template_category"]??"UTILITY")==="MARKETING"?"selected":""?>>MARKETING — campanhas/promocional</option></select>
<small>A Meta pode reclassificar o template; não marque promoção como UTILITY.</small></label>
<label>Cabeçalho opcional <input name="template_header" value="<?=metaE($draft["template_header"]??"")?>" maxlength="60" placeholder="Confirmação de reserva {{1}}"></label>
<label>Exemplo para variável do cabeçalho <input name="header_examples" value="<?=metaE($draft["header_examples"]??"")?>" maxlength="220" placeholder="ABC123"><small>Preencha somente quando houver {{1}} no cabeçalho.</small></label>
<label>Mensagem principal (BODY)
<textarea name="template_body" maxlength="1024" placeholder="Olá {{1}}, sua reserva para {{2}} foi confirmada." rows="4"><?=metaE($draft["template_body"]??"")?></textarea><small>Variáveis devem ser sequenciais: {{1}}, {{2}} etc.</small></label>
<label>Exemplos de cada variável do BODY (um por linha)
<textarea name="body_examples" maxlength="1500" rows="3" placeholder="João&#10;20/11/2026"><?=metaE($draft["body_examples"]??"")?></textarea><small>Se houver {{1}} e {{2}}, informe dois exemplos em linhas separadas. Exigido pela Meta.</small></label>
<label>Rodapé opcional <input name="template_footer" value="<?=metaE($draft["template_footer"]??"")?>" maxlength="60" placeholder="Equipe de atendimento"></label>
<details class="details"><summary>Editor JSON avançado — AUTHENTICATION, mídia e botões</summary>
<p class="help">Selecione o modo JSON avançado acima; informe um objeto com <span class="codeinline">name</span>, <span class="codeinline">language</span>, <span class="codeinline">category</span> e <span class="codeinline">components</span>. Exemplo ilustrativo de OTP (ajuste ao esquema da Meta):</p>
<textarea name="advanced_json" class="code" maxlength="18000" rows="12"><?=metaE($draft["advanced_json"]??$advancedExample)?></textarea>
<p class="help">Para cabeçalho de imagem/vídeo/documento, obtenha antes o <span class="codeinline">header_handle</span> pelo processo de upload de exemplos da Meta. O editor não faz esse upload ainda.</p></details>
<button class="btn" type="submit" <?=$active?'':'disabled'?>>Enviar template para análise da Meta →</button>
</form>
<?php endif; ?>
</section>
<section class="box span2" id="aprovacoes" data-meta-section-panel="aprovacoes" <?=$activeSection==='aprovacoes'?'':'hidden'?> >
<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap">
<div><h2>4. Templates enviados e situação da aprovação</h2><p class="help">A lista é consultada diretamente na Meta e mostra PENDING, APPROVED, REJECTED ou PAUSED quando disponível.</p></div>
<a class="btn secondary" href="/painel/meta<?= $selected?'?conta='.rawurlencode((string)$selected['id']).'&amp;secao=aprovacoes#aprovacoes':'?secao=aprovacoes#aprovacoes' ?>">Atualizar status ↻</a></div>
<?php if($listError): ?><div class="notice bad"><?=metaE($listError)?></div><?php endif; ?>
<?php if(!$selected): ?><p class="help">Conecte um WABA para consultar os templates.</p>
<?php elseif(!$list): ?><p class="help">Nenhum template retornado para esta conta.</p>
<?php else: ?>
<div class="tablewrap"><table class="table"><thead><tr><th>Nome</th><th>Idioma</th><th>Categoria</th><th>Status</th><th>ID Meta / motivo</th></tr></thead><tbody>
<?php foreach($list as $item): ?>
<tr><td><b><?=metaE($item['name']??'')?></b></td><td><?=metaE($item['language']??'')?></td>
<td><?=metaE($item['category']??'')?></td>
<td><span class="status <?=metaE($item['status']??'')?>"><?=metaE($item['status']??'—')?></span></td>
<td><span class="mono"><?=metaE($item['id']??'')?></span>
<?php if(!empty($item['rejected_reason'])): ?><div style="font-size:.77rem;color:#b24a34;margin-top:5px"><?=metaE($item['rejected_reason'])?></div><?php endif; ?></td></tr>
<?php endforeach; ?></tbody></table></div>
<?php endif;?>
<?php if($next && $selected): ?><a class="btn secondary" style="margin-top:16px" href="/painel/meta?conta=<?=rawurlencode((string)$selected['id'])?>&amp;after=<?=rawurlencode($next)?>&amp;secao=aprovacoes#aprovacoes">Carregar próxima página</a><?php endif; ?>
</section>
<section class="box" id="webhooks" data-meta-section-panel="webhooks" <?=$activeSection==='webhooks'?'':'hidden'?>><h2>5. Webhooks da Meta</h2>
<?php if(($_GET['webhook_token_saved']??'')==='1'): ?><div class="notice ok" role="status">Token de verificação atualizado. Use exatamente este mesmo valor na configuração de Webhooks da Meta.</div><?php endif; ?>
<p class="help">Configure os webhooks para que mensagens recebidas, entregas e mudanças de status dos templates cheguem ao gateway.</p>
<label style="font-size:.82rem;font-weight:750">URL pública de callback
<input readonly value="https://zapapi.inf.br/webhooks/meta" onclick="this.select()"></label>
<p class="help" style="margin-top:10px">Cada empresa usa o próprio aplicativo Meta. Configure aqui o App ID e o App Secret deste tenant; os dados ficam isolados dos demais clientes. A URL de callback deve ser cadastrada na configuração de Webhooks do app mostrado nos seus prints.</p>
<div class="aside" style="margin-top:12px"><strong>Aplicativo Meta deste tenant</strong>
<form method="post" action="/painel/meta" class="form" autocomplete="off" style="margin-top:10px">
<input type="hidden" name="csrf" value="<?=metaE($csrf)?>"><input type="hidden" name="action" value="save_tenant_meta_app">
<label>Meta App ID
<input name="tenant_app_id" required inputmode="numeric" pattern="[0-9]{1,40}" maxlength="40" value="<?=metaE($tenantMetaSettings['app_id'])?>" placeholder="Ex.: 1501868268424646"></label>
<label>App Secret do tenant
<input type="password" name="tenant_app_secret" maxlength="256" autocomplete="new-password" placeholder="<?=!empty($tenantMetaSettings['has_secret'])?'Salvo e criptografado; deixe vazio para manter':'Gere um novo na Meta e cole aqui'?>">
<small>O segredo nunca será exibido novamente. Se foi exposto, redefina-o na Meta e salve o novo valor aqui.</small></label>
<label>Token de verificação do webhook
<div style="display:flex;gap:8px;align-items:center"><input id="tenantWebhookVerifyToken" type="password" name="tenant_verify_token" minlength="8" maxlength="128" pattern="[A-Za-z0-9._*~-]+" value="<?=metaE($tenantMetaSettings['verify_token'])?>" autocomplete="off" placeholder="Crie um token e use o mesmo na Meta" style="flex:1;min-width:0"><button class="btn tiny light" type="button" data-webhook-token-toggle aria-controls="tenantWebhookVerifyToken" aria-pressed="false">Mostrar</button></div>
<small>Opcional: se vazio, continua valendo o token legado do servidor. Para isolar também esta validação, use um token próprio para este tenant.</small></label>
<button class="btn secondary" type="submit" <?=$active?'':'disabled'?>>Salvar configuração deste tenant</button>
</form>
<?php if(!empty($tenantMetaSettings['configured'])&&!empty($tenantMetaSettings['app_id'])&&empty($tenantMetaSettings['has_secret'])): ?><div class="notice warn" style="margin-top:12px">O App ID foi salvo, mas o App Secret deste tenant ainda não foi configurado. Webhooks deste app serão recusados até salvar o segredo novo.</div><?php elseif(empty($tenantMetaSettings['configured'])): ?><div class="notice warn" style="margin-top:12px">Ainda não há um App ID próprio salvo para esta empresa.</div><?php endif; ?>
<p style="margin:10px 0 0;font-size:.8rem;color:#567065">Versão da Graph API: <?=metaE(config('GRAPH_VERSION','v27.0'))?> · Callback: <span class="mono">https://zapapi.inf.br/webhooks/meta</span></p>
</div>
<div class="aside"><b>Eventos recomendados</b><p class="mono" style="margin:10px 0">messages<br>message_template_status_update<br>message_template_quality_update<br>template_category_update</p><span style="font-size:.78rem;color:#567065">A disponibilidade exata depende das permissões do seu aplicativo e dos campos atuais da Meta.</span></div>
<?php if($accounts): ?><form method="post" action="/painel/meta" style="margin-top:16px" class="form">
<input type="hidden" name="csrf" value="<?=metaE($csrf)?>"><input type="hidden" name="action" value="subscribe">
<label>WABA para inscrição <select name="account_id"><?php foreach($accounts as $a): ?><option value="<?=metaE($a['id'])?>" <?=$current && (int)$a['id']===(int)$current['id']?'selected':''?>><?=metaE($a['name'].' · '.$a['waba_id'])?></option><?php endforeach; ?></select></label>
<button class="btn secondary" type="submit" <?=$active?'':'disabled'?>>Solicitar inscrição do app no WABA</button></form><?php endif; ?>
<?php if($accounts): ?><form method="post" action="/painel/meta" style="margin-top:8px" class="form">
<input type="hidden" name="csrf" value="<?=metaE($csrf)?>"><input type="hidden" name="action" value="check_subscription">
<label>WABA para verificar <select name="account_id"><?php foreach($accounts as $a): ?><option value="<?=metaE($a['id'])?>" <?=$current && (int)$a['id']===(int)$current['id']?'selected':''?>><?=metaE($a['name'].' · '.$a['waba_id'])?></option><?php endforeach; ?></select></label>
<button class="btn light" type="submit" <?=$active?'':'disabled'?>>Verificar App ID inscrito</button></form><?php endif; ?>
<div class="notice warn" style="margin-top:16px;margin-bottom:0">A inscrição do WABA, o App ID e o App Secret precisam pertencer ao mesmo aplicativo deste tenant.</div>
</section>

<section class="box" id="api" data-meta-section-panel="api" <?=$activeSection==='api'?'':'hidden'?>><h2>6. Chaves de API do seu tenant</h2>
<p class="help">O token inicial da ZapAPI é criado automaticamente no cadastro. Consulte ou copie seu token abaixo; ele pertence exclusivamente à sua empresa. Para integrações adicionais, gere tokens limitados a um número e selecione apenas as permissões necessárias.</p>
<?php if($initialApiToken): ?>
<div class="notice ok"><strong>Meu token ZapAPI (MCP e API)</strong><p style="margin:6px 0">Validade inicial de 90 dias. A operação exige assinatura ativa e, quando necessário, número conectado.</p>
<label for="zapapi-initial-token">Token de integração</label>
<input class="mono" id="zapapi-initial-token" type="password" readonly autocomplete="off" spellcheck="false" value="<?=metaE($initialApiToken)?>">
<div class="buttonrow" style="margin-top:10px"><button class="btn tiny light" type="button" id="zapapi-token-reveal">Mostrar token</button><button class="btn tiny" type="button" id="zapapi-token-copy">Copiar token</button><span id="zapapi-token-status" role="status" aria-live="polite"></span></div></div>
<script>
(function(){
 const field=document.getElementById('zapapi-initial-token'), reveal=document.getElementById('zapapi-token-reveal'), copy=document.getElementById('zapapi-token-copy'), status=document.getElementById('zapapi-token-status');
 reveal.addEventListener('click',()=>{field.type=field.type==='password'?'text':'password';reveal.textContent=field.type==='password'?'Mostrar token':'Ocultar token';});
 copy.addEventListener('click',async()=>{try{await navigator.clipboard.writeText(field.value);status.textContent='Token copiado!';}catch(e){field.type='text';reveal.textContent='Ocultar token';field.focus();field.select();status.textContent='Selecione e copie o token manualmente.';}});
})();
</script>
<?php else: ?><div class="notice warn">Não há token inicial consultável. Tokens antigos gravados somente como hash não podem ser recuperados; tokens expirados ou revogados não são reativados automaticamente. Se necessário, crie um novo token de integração abaixo.</div><?php endif; ?>
<?php if($accounts): ?><form class="form" action="/painel/meta" method="post">
<input type="hidden" name="csrf" value="<?=metaE($csrf)?>"><input type="hidden" name="action" value="key_create">
<label>Nome da integração <input name="key_name" maxlength="100" placeholder="ERP principal" required></label>
<label>Número autorizado <select name="account_id"><?php foreach($accounts as $a): ?><option value="<?=metaE($a['id'])?>"><?=metaE($a['name'].' · '.$a['phone_number_id'])?></option><?php endforeach; ?></select></label>
<label>Validade do token <select name="key_expires_days"><option value="30">30 dias</option><option value="90" selected>90 dias</option><option value="180">180 dias</option><option value="365">365 dias</option></select></label>
<fieldset class="api-scope-grid"><legend>Permissões</legend><?php foreach($apiScopeLabels as $scope=>$label): $checked=in_array($scope,['mcp:connect','accounts:read','conversations:read','conversations:mark_read','messages:read','messages:send','templates:read','events:read','jobs:read'],true); ?><label><input type="checkbox" name="key_scopes[]" value="<?=metaE($scope)?>" <?=$checked?'checked':''?>> <span><?=metaE($label)?></span></label><?php endforeach; ?></fieldset>
<button class="btn" type="submit" <?=$active?'':'disabled'?>>Gerar token adicional</button>
</form><?php else: ?><div class="notice warn">Conecte um número para criar chaves adicionais específicas. O token inicial independe dessa conexão.</div><?php endif; ?>
<?php if($keys): ?><hr><h3>Chaves existentes</h3>
<?php foreach($keys as $k): $keyScopes=is_string($k['scopes_json']??null)?json_decode($k['scopes_json'],true):null; ?><div class="summaryrow"><div><strong><?=metaE($k['name'])?></strong>
<small><?=metaE($k['account_name']??'Todo tenant')?> · <?=metaE($k['created_at'])?> · <?=($k['active']?'Ativa':'Revogada')?></small>
<?php if(($k['credential_type']??'')==='token'): ?><small>Expira: <?=metaE($k['expires_at'])?> · Escopos: <?=metaE(implode(', ',is_array($keyScopes)?$keyScopes:[]))?></small><?php else: ?><small style="color:#9a5a17">Chave legada sem expiração e sem escopos. Substitua por token limitado e revogue esta chave.</small><?php endif; ?></div>
<?php if($k['active']): ?><form method="post" action="/painel/meta">
<input type="hidden" name="csrf" value="<?=metaE($csrf)?>"><input type="hidden" name="action" value="key_revoke"><input type="hidden" name="credential_type" value="<?=metaE($k['credential_type'])?>"><input type="hidden" name="key_id" value="<?=metaE($k['id'])?>"><?php if($selected): ?><input type="hidden" name="account_id" value="<?=metaE($selected['id'])?>"><?php endif; ?>
<button class="btn tiny light" type="submit">Revogar</button></form><?php endif; ?></div><?php endforeach; ?>
<?php endif; ?>
<p class="help" style="margin-top:19px">Use o token como <span class="codeinline">Authorization: Bearer wg_...</span>. Endpoint MCP: <span class="codeinline">https://zapapi.inf.br/mcp</span>. <a class="link" href="/mcp-docs">Documentação e exemplos do MCP</a>. O token é independente do token Meta. Tokens REST antigos continuam ativos até revogação; para MCP, gere um novo token com “Conectar via MCP” e revogue as chaves legadas.</p>
</section>
<section class="box span2" id="mcp-hook" data-meta-section-panel="mcp_hook" <?=$activeSection==='mcp_hook'?'':'hidden'?>><h2>7. MCP-hook · chamadas recebidas pela ZapAPI</h2>
<p class="help">Mostra transações autenticadas de outros programas para a API REST e o MCP da ZapAPI: o que foi enviado, qual resposta a ZapAPI devolveu, empresa, credencial, horário e duração. Webhooks da Meta e tráfego interno ZapAPI↔Meta não são registrados nesta tela. Campos de autenticação e segredos são removidos; anexos aparecem apenas como metadados.</p>
<form class="audit-filter" method="get" action="/painel/meta">
<input type="hidden" name="secao" value="mcp_hook">
<label>Número da conta<select name="audit_account_id"><option value="">Todos os números</option><?php foreach($accounts as $a): ?><option value="<?=metaE($a['id'])?>" <?=$auditAccountId===(int)$a['id']?'selected':''?>><?=metaE($a['name'].' · '.$a['phone_number_id'])?></option><?php endforeach; ?></select></label>
<label>Buscar por operação, integração ou ID<input type="search" name="audit_q" maxlength="100" value="<?=metaE($auditSearch)?>" placeholder="Ex.: messages_send"></label>
<button class="btn secondary" type="submit">Filtrar</button>
</form>
<?php if(!$auditRows): ?><div class="aside"><b>Nenhuma chamada registrada ainda</b><p class="help" style="margin:7px 0 0">Quando um programa chamar a API REST ou o MCP com uma credencial válida deste tenant, a solicitação e a resposta aparecerão aqui.</p></div>
<?php else: foreach($auditRows as $row):
    $requestData=json_decode((string)($row['request_payload']??''),true);
    $responseData=json_decode((string)($row['response_payload']??''),true);
    $requestPretty=json_encode($requestData,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE)?:'{}';
    $responsePretty=json_encode($responseData,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE)?:'{}';
    $timeLabel=(new DateTimeImmutable((string)$row['created_at'],new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('America/Sao_Paulo'))->format('d/m/Y H:i:s');
    $accountLabel=empty($row['account_id'])?'Sem número específico':'Conta removida · ID '.(string)$row['account_id'];
    foreach($accounts as $a)if((int)$a['id']===(int)($row['account_id']??0)){$accountLabel=(string)$a['name'].' · '.(string)$a['phone_number_id'];break;}
?>
<details class="audit-record"><summary><span class="status <?=$row['http_status']>=200&&$row['http_status']<400?'active':'REJECTED'?>">HTTP <?=metaE($row['http_status'])?></span><span><?=metaE($row['operation'])?></span><span class="mono"><?=metaE($row['credential_name']??'Credencial removida')?></span></summary>
<div class="audit-meta"><span><b>Recebida:</b> <?=metaE($timeLabel)?></span><span><b>Canal:</b> <?=metaE(strtoupper($row['protocol']))?></span><span><b>Conta:</b> <?=metaE($accountLabel)?></span><span><b>Duração:</b> <?=metaE($row['duration_ms'])?> ms</span><span><b>IP:</b> <?=metaE($row['source_ip']??'indisponível')?></span><span><b>Request ID:</b> <code><?=metaE($row['request_id'])?></code></span></div>
<?php if(!empty($row['idempotency_key'])): ?><div class="audit-meta"><span><b>Idempotência:</b> <code><?=metaE($row['idempotency_key'])?></code></span></div><?php endif; ?>
<details style="margin-top:12px"><summary>Entrada enviada à ZapAPI (<?=metaE($row['request_body_bytes'])?> bytes)</summary><pre><?=metaE($requestPretty)?></pre></details>
<details style="margin-top:10px"><summary>Resposta da ZapAPI</summary><pre><?=metaE($responsePretty)?></pre></details>
</details>
<?php endforeach; if(count($auditRows)===50): $last=(int)$auditRows[count($auditRows)-1]['id']; ?>
<div style="margin-top:16px"><a class="btn secondary" href="/painel/meta?secao=mcp_hook&amp;audit_before_id=<?=$last?>&amp;audit_account_id=<?=metaE($auditAccountId??'')?>&amp;audit_q=<?=rawurlencode($auditSearch)?>">Carregar chamadas anteriores</a></div>
<?php endif; endif; ?>
</section>
</div>
</main>
<footer class="whatsapp-app-footer">ZapApi · Integração Cloud API oficial da Meta · Os templates ficam sujeitos às políticas e revisão da Meta.</footer>
</div></div>
<script>
document.addEventListener('click',function(event){
    const button=event.target.closest('[data-webhook-token-toggle]');
    if(!button)return;
    const input=document.getElementById(button.getAttribute('aria-controls'));
    if(!input)return;
    const revealing=input.type==='password';
    input.type=revealing?'text':'password';
    button.textContent=revealing?'Ocultar':'Mostrar';
    button.setAttribute('aria-pressed',revealing?'true':'false');
    if(revealing)input.select();
});
(function(){
    const root=document.querySelector('[data-meta-settings]');
    if(!root)return;
    const panels=Array.from(root.querySelectorAll('[data-meta-section-panel]'));
    const links=Array.from(document.querySelectorAll('[data-meta-section-link]'));
    const valid=new Set(panels.map(panel=>panel.dataset.metaSectionPanel));
    const querySection=new URLSearchParams(window.location.search).get('secao');
    const hashSection=window.location.hash.slice(1);
    const section=valid.has(querySection)?querySection:
        (valid.has(hashSection)?hashSection:root.dataset.section);
    if(!valid.has(section))return;
    root.dataset.section=section;
    panels.forEach(panel=>{panel.hidden=panel.dataset.metaSectionPanel!==section;});
    links.forEach(link=>{
        const current=link.dataset.metaSectionLink===section;
        link.classList.toggle('is-current',current);
        if(current)link.setAttribute('aria-current','page');
        else link.removeAttribute('aria-current');
    });
})();
</script>
</body></html>
