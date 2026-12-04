<?php
declare(strict_types=1);
if(!defined('WHATSAPP_SIDEBAR_VIEW')){http_response_code(404);exit;}
$sidebarUser=$sidebarUser??($user??[]);
$sidebarPage=$sidebarPage??($page??($mode==='dashboard'?'dashboard':''));
$sidebarMetaSection=(string)($sidebarMetaSection??'conectar');
$sidebarCsrf=(string)($sidebarCsrf??($csrf??''));
$sidebarData=is_array($data??null)?$data:[];
$sidebarAccounts=$sidebarData['accounts']??[];
$sidebarAccountId=(int)($sidebarData['selected_account_id']??0);
$sidebarWaId=(string)($sidebarData['selected_wa_id']??'');
$sidebarCompany=(string)($sidebarUser['company']??$sidebarUser['name']??'Sua empresa');
$sidebarName=(string)($sidebarUser['name']??'Usuário');
$sidebarPlan=(string)($sidebarUser['plan_title']??'Plano da empresa');
$sidebarActive=(string)($sidebarUser['subscription_status']??'')==='active';
$sidebarOperation=in_array($sidebarPage,['dashboard','inbox','new','contacts'],true);
$sidebarEngagement=in_array($sidebarPage,['templates','campaigns','quick_replies'],true);
$sidebarConfiguration=$sidebarPage==='meta';
$sidebarE=static fn(mixed $value):string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
?>
<aside class="whatsapp-sidebar" id="whatsapp-sidebar" aria-label="Navegação da empresa">
  <a class="whatsapp-sidebar-brand" href="/painel" aria-label="ZapApi — visão geral">
    <img src="/whatsapp_assets/whatsapp_zapapi_logo.svg" width="154" height="44" alt="ZapApi">
  </a>
  <div class="whatsapp-sidebar-workspace">
    <span class="whatsapp-sidebar-dot" aria-hidden="true"></span>
    <span class="whatsapp-sidebar-workspace-copy"><b><?=$sidebarE($sidebarCompany)?></b><small><?=$sidebarE($sidebarPlan)?></small></span>
    <span class="whatsapp-sidebar-status <?=$sidebarActive?'is-active':'is-pending'?>" title="<?=$sidebarActive?'Assinatura ativa':'Assinatura aguardando ativação'?>" aria-label="<?=$sidebarActive?'Assinatura ativa':'Assinatura aguardando ativação'?>"></span>
  </div>
  <nav class="whatsapp-sidebar-nav">
    <a class="whatsapp-nav-overview <?=$sidebarPage==='dashboard'?'is-current':''?>" href="/painel" <?=$sidebarPage==='dashboard'?'aria-current="page"':''?>>
      <span aria-hidden="true">⌂</span> Visão geral
    </a>
    <details class="whatsapp-nav-group" <?=$sidebarOperation?'open':''?>>
      <summary><span>OPERAÇÃO</span><i aria-hidden="true"></i></summary>
      <div class="whatsapp-nav-items">
        <a class="<?=$sidebarPage==='inbox'||$sidebarPage==='new'?'is-current':''?>" href="/painel/conversas" <?=$sidebarPage==='inbox'?'aria-current="page"':''?>><span aria-hidden="true">▤</span> Conversas</a>
        <a class="<?=$sidebarPage==='contacts'?'is-current':''?>" href="/painel/contatos" <?=$sidebarPage==='contacts'?'aria-current="page"':''?>><span aria-hidden="true">♙</span> Contatos</a>
      </div>
    </details>
    <details class="whatsapp-nav-group" <?=$sidebarEngagement?'open':''?>>
      <summary><span>ENGAJAMENTO</span><i aria-hidden="true"></i></summary>
      <div class="whatsapp-nav-items">
        <a class="<?=$sidebarPage==='templates'?'is-current':''?>" href="/painel/templates" <?=$sidebarPage==='templates'?'aria-current="page"':''?>><span aria-hidden="true">▧</span> Templates <em>Meta</em></a>
        <a class="<?=$sidebarPage==='campaigns'?'is-current':''?>" href="/painel/campanhas" <?=$sidebarPage==='campaigns'?'aria-current="page"':''?>><span aria-hidden="true">◉</span> Campanhas</a>
        <a class="<?=$sidebarPage==='quick_replies'?'is-current':''?>" href="/painel/respostas-rapidas" <?=$sidebarPage==='quick_replies'?'aria-current="page"':''?>><span aria-hidden="true">✎</span> Respostas rápidas</a>
      </div>
    </details>
    <details class="whatsapp-nav-group" <?=$sidebarConfiguration?'open':''?>>
      <summary><span>CONFIGURAÇÃO</span><i aria-hidden="true"></i></summary>
      <div class="whatsapp-nav-items">
        <a class="<?=$sidebarConfiguration?'is-current':''?>" href="/painel/meta?secao=conectar#conectar"><span aria-hidden="true">⌘</span> Integração Meta</a>
        <?php if($sidebarConfiguration): ?>
        <a class="whatsapp-nav-subitem <?=$sidebarMetaSection==='conectar'?'is-current':''?>" data-meta-section-link="conectar" href="/painel/meta?secao=conectar#conectar" title="1. Conectar número e WABA" <?=$sidebarMetaSection==='conectar'?'aria-current="page"':''?>><span aria-hidden="true">1</span> Número e WABA</a>
        <a class="whatsapp-nav-subitem <?=$sidebarMetaSection==='conexoes'?'is-current':''?>" data-meta-section-link="conexoes" href="/painel/meta?secao=conexoes#conexoes" title="2. Números conectados" <?=$sidebarMetaSection==='conexoes'?'aria-current="page"':''?>><span aria-hidden="true">2</span> Números conectados</a>
        <a class="whatsapp-nav-subitem <?=$sidebarMetaSection==='templates'?'is-current':''?>" data-meta-section-link="templates" href="/painel/meta?secao=templates#templates" title="3. Criar e enviar template para aprovação" <?=$sidebarMetaSection==='templates'?'aria-current="page"':''?>><span aria-hidden="true">3</span> Criar template</a>
        <a class="whatsapp-nav-subitem <?=$sidebarMetaSection==='aprovacoes'?'is-current':''?>" data-meta-section-link="aprovacoes" href="/painel/meta?secao=aprovacoes#aprovacoes" title="4. Templates enviados e situação da aprovação" <?=$sidebarMetaSection==='aprovacoes'?'aria-current="page"':''?>><span aria-hidden="true">4</span> Aprovações</a>
        <a class="whatsapp-nav-subitem <?=$sidebarMetaSection==='webhooks'?'is-current':''?>" data-meta-section-link="webhooks" href="/painel/meta?secao=webhooks#webhooks" title="5. Webhooks da Meta" <?=$sidebarMetaSection==='webhooks'?'aria-current="page"':''?>><span aria-hidden="true">5</span> Webhooks</a>
        <a class="whatsapp-nav-subitem <?=$sidebarMetaSection==='api'?'is-current':''?>" data-meta-section-link="api" href="/painel/meta?secao=api#api" title="6. Chaves de API do seu tenant" <?=$sidebarMetaSection==='api'?'aria-current="page"':''?>><span aria-hidden="true">6</span> Chaves de API</a>
        <a class="whatsapp-nav-subitem <?=$sidebarMetaSection==='mcp_hook'?'is-current':''?>" data-meta-section-link="mcp_hook" href="/painel/meta?secao=mcp_hook#mcp-hook" title="7. MCP-hook — chamadas API e MCP recebidas pela ZapAPI" <?=$sidebarMetaSection==='mcp_hook'?'aria-current="page"':''?>><span aria-hidden="true">7</span> MCP-hook</a>
        <?php endif; ?>
      </div>
    </details>
  </nav>
  <?php if($sidebarPage==='inbox'&&$sidebarAccounts): ?>
  <form class="whatsapp-sidebar-connection" method="get" action="/painel/conversas">
    <label for="sidebar-account-filter">Conexão</label>
    <select id="sidebar-account-filter" name="account_id" onchange="this.form.submit()">
      <?php foreach($sidebarAccounts as $account): ?><option value="<?=(int)$account['id']?>" <?=(int)$account['id']===$sidebarAccountId?'selected':''?>><?=$sidebarE($account['name'])?> · <?=$sidebarE($account['phone_number_id'])?></option><?php endforeach; ?>
    </select>
    <?php if($sidebarWaId): ?><input type="hidden" name="wa_id" value="<?=$sidebarE($sidebarWaId)?>"><?php endif; ?>
  </form>
  <?php endif; ?>
  <div class="whatsapp-sidebar-account">
    <span class="whatsapp-sidebar-avatar"><?=function_exists('mb_strtoupper')?htmlspecialchars(mb_strtoupper(mb_substr($sidebarName,0,1,'UTF-8'),'UTF-8'),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'):htmlspecialchars(strtoupper(substr($sidebarName,0,1)),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')?></span>
    <span class="whatsapp-sidebar-account-copy"><b><?=$sidebarE($sidebarName)?></b><small><?=$sidebarE($sidebarUser['email']??'Conta da empresa')?></small></span>
    <form action="/sair" method="post"><input type="hidden" name="csrf" value="<?=$sidebarE($sidebarCsrf)?>"><button type="submit" aria-label="Sair" title="Sair">↪</button></form>
  </div>
</aside>
<button class="whatsapp-sidebar-scrim" type="button" data-sidebar-close tabindex="-1" aria-label="Fechar menu"></button>
