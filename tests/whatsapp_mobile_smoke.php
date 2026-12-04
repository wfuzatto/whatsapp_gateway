<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('APP_ENV')!=='test')exit(1);
require dirname(__DIR__).'/src/whatsapp_Mobile.php';
require_once dirname(__DIR__).'/src/whatsapp_Fcm.php';
require_once dirname(__DIR__).'/src/whatsapp_Campaigns.php';
function ensureMobile(bool $condition,string $name): void {
    if(!$condition)throw new RuntimeException('Mobile test failed: '.$name);
    echo "OK: $name\n";
}
// Criacao idempotente e sem alteracao nas tabelas legadas.
$schema=file_get_contents(dirname(__DIR__).'/database/whatsapp_mobile.sql');
preg_match_all('/CREATE TABLE IF NOT EXISTS whatsapp_[a-z_]+\s*\(.*?\)\s*ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;/s',$schema,$m);
ensureMobile(count($m[0])===2,'mobile schema includes two prefixed tables');
foreach($m[0] as $ddl)db()->exec($ddl);
foreach($m[0] as $ddl)db()->exec($ddl);
WhatsAppFcm::ensureSchema();
WhatsAppFcm::ensureSchema();
WhatsAppFcm::ensureReadCursorSchema();
WhatsAppFcm::ensureReadCursorSchema();
WhatsAppCampaigns::ensureSchema();
WhatsAppCampaigns::ensureSchema();
ensureMobile((int)db()->query("SELECT COUNT(*) FROM information_schema.tables
    WHERE table_schema=DATABASE() AND table_name LIKE 'whatsapp_mobile_%'")->fetchColumn()===3,
    'mobile and FCM outbox migrations idempotent');
ensureMobile((int)db()->query("SELECT COUNT(*) FROM information_schema.tables
    WHERE table_schema=DATABASE() AND table_name='whatsapp_conversation_read_cursors'")->fetchColumn()===1,
    'conversation read-cursor migration is idempotent');
$conversationColumns=db()->query('SHOW COLUMNS FROM whatsapp_conversations')->fetchAll(PDO::FETCH_COLUMN,0);
ensureMobile(count(array_intersect(['archived_at','pinned_at','manual_unread'],$conversationColumns))===3,
    'conversation filters are available to mobile API');
$conversationIndexes=db()->query('SHOW INDEX FROM whatsapp_conversations')->fetchAll(PDO::FETCH_COLUMN,2);
ensureMobile(in_array('idx_conversation_tenant_flags',$conversationIndexes,true),
    'conversation flag index supports ordered filters');
ensureMobile(WhatsAppMobile::countVariables('Olá {{1}} {{2}} {{1}}')===2,'template variables unique');
ensureMobile(WhatsAppMobile::countVariables('Sem variáveis')===0,'template without variables');
echo "All mobile smoke tests passed\n";
