#!/usr/bin/env bash
set -Eeuo pipefail
if ! command -v python3 >/dev/null 2>&1 || ! python3 --version >/dev/null 2>&1; then
  command -v py >/dev/null 2>&1 || { echo "Python 3 is required"; exit 1; }
  python3() { py -3 "$@"; }
fi
export APP_ENV=test APP_REQUIRE_HTTPS=0
export MASTER_KEY_BASE64="$(php -r "echo base64_encode(str_repeat('K',32));")"
tmp="$(mktemp -d)"
pid=''
graph_pid=''
cleanup() {
  [[ -z "$pid" ]] || kill "$pid" 2>/dev/null || true
  [[ -z "$graph_pid" ]] || kill "$graph_pid" 2>/dev/null || true
  rm -rf "$tmp"
}
trap cleanup EXIT
graph_port=18885
export GRAPH_API_BASE_URL="http://127.0.0.1:$graph_port"
export GRAPH_MEDIA_DOWNLOAD_BASE_URL="http://127.0.0.1:$graph_port"
php -r '
require "src/whatsapp_bootstrap.php";
$p=db();
$profiles=[
    ["cliente1@portal-test.invalid","333333331","555000001","5511999911111","Privado da Empresa Sol A"],
    ["cliente2@portal-test.invalid","333333332","555000002","5511999922222","Privado da Empresa Lua B"]
];
foreach($profiles as $row) {
    [$email,$waba,$phoneId,$from,$body]=$row;
    $s=$p->prepare("SELECT tenant_id FROM whatsapp_users WHERE email=?");
    $s->execute([$email]);$tenant=$s->fetchColumn();
    if(!$tenant)throw new RuntimeException("Tenant de teste ausente: ".$email);
    $p->prepare("UPDATE whatsapp_subscriptions SET status='\''active'\'' WHERE tenant_id=?")->execute([$tenant]);
    $p->prepare("INSERT INTO whatsapp_wabas(tenant_id,waba_id) VALUES (?,?)")->execute([$tenant,$waba]);
    $p->prepare("INSERT INTO whatsapp_accounts(tenant_id,name,waba_id,phone_number_id,token_box)
         VALUES (?,?,?,?,?)")->execute([$tenant,"Mobile CI ".$email,$waba,$phoneId,seal("private-meta-ci-token")]);
    $account=(int)$p->lastInsertId();
    $p->prepare("INSERT INTO whatsapp_contacts(tenant_id,account_id,wa_id,display_name,last_inbound_at)
       VALUES (?,?,?,?,UTC_TIMESTAMP())")->execute([$tenant,$account,$from,$email]);
    if($email==="cliente1@portal-test.invalid"){
        $photo="qa-contact-photo";
        $p->prepare("UPDATE whatsapp_contacts SET photo_data=?,photo_mime=?,photo_hash=?
            WHERE tenant_id=? AND account_id=? AND wa_id=?")
          ->execute([$photo,"image/png",hash("sha256",$photo),$tenant,$account,$from]);
    }
    $p->prepare("INSERT INTO whatsapp_messages(tenant_id,account_id,wa_id,direction,whatsapp_id,
        message_type,status,payload) VALUES (?,?,?,'\''inbound'\'',?,'\''text'\'','\''received'\'',?)")
      ->execute([$tenant,$account,$from,"wamid.test.".$account,
        jsonString(["type"=>"text","text"=>["body"=>$body]])]);
}
'
python3 tests/whatsapp_graph_mock.py "$graph_port" "$tmp/graph.jsonl" > "$tmp/graph.log" 2>&1 &
graph_pid=$!
php -d upload_max_filesize=110M -d post_max_size=110M -S 127.0.0.1:18884 -t public public/whatsapp_index.php > "$tmp/http.log" 2>&1 &
pid=$!
base="http://127.0.0.1:18884/mobile-api/v1"
for i in $(seq 1 40); do
 if curl -fsS "$base/health" >/dev/null 2>&1; then break; fi
 sleep 0.2
done
function login() {
 local email="$1" target="$2" code
 code="$(curl -sS -o "$target" -w '%{http_code}' -H 'Content-Type: application/json' \
   -X POST "$base/auth/login" \
   -d '{"email":"'"$email"'","password":"SenhaForteEmCI789"}')"
 [[ "$code" == 200 ]] || { echo "Login falhou: $code"; cat "$target"; exit 1; }
 python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["access_token"])' "$target"
}
token1="$(login cliente1@portal-test.invalid "$tmp/login1.json")"
token2="$(login cliente2@portal-test.invalid "$tmp/login2.json")"
[[ "$token1" == za_* && "$token2" == za_* && "$token1" != "$token2" ]]
echo "OK: dois logins móveis distintos"
curl -fsS -H "Authorization: Bearer $token1" "$base/conversations" -o "$tmp/a.json"
curl -fsS -H "Authorization: Bearer $token2" "$base/conversations" -o "$tmp/b.json"
grep -q 'Privado da Empresa Sol A' "$tmp/a.json"
! grep -q 'Privado da Empresa Lua B' "$tmp/a.json"
grep -q 'Privado da Empresa Lua B' "$tmp/b.json"
! grep -q 'Privado da Empresa Sol A' "$tmp/b.json"
echo "OK: conversas isoladas pelo tenant"
python3 - "$tmp/a.json" "$tmp/b.json" <<'PY'
import hashlib,json,sys
own=json.load(open(sys.argv[1]))['data'][0]
foreign=json.load(open(sys.argv[2]))['data'][0]
assert own['has_photo'] is True
assert own['photo_version']==hashlib.sha256(b'qa-contact-photo').hexdigest()
assert foreign['has_photo'] is False and foreign['photo_version']==''
print('OK: resumo de conversa informa foto e versão sem cruzar tenants')
PY
idA="$(python3 -c 'import json; print(json.load(open("'"$tmp/a.json"'"))["data"][0]["id"])')"
accountA="${idA%%-*}"
phoneA="${idA#*-}"
code="$(curl -sS -D "$tmp/contact_photo_headers" -o "$tmp/contact_photo.bin" -w '%{http_code}' \
  -H "Authorization: Bearer $token1" "$base/contacts/$idA/photo")"
[[ "$code" == 200 ]] || { echo "Foto do tenant não foi entregue: HTTP $code"; cat "$tmp/contact_photo_headers"; exit 1; }
python3 - "$tmp/contact_photo_headers" "$tmp/contact_photo.bin" <<'PY'
import sys
headers=open(sys.argv[1],encoding='latin-1').read().lower()
body=open(sys.argv[2],'rb').read()
assert body==b'qa-contact-photo'
assert 'content-type: image/png' in headers and 'x-content-type-options: nosniff' in headers
assert 'authorization:' not in headers and 'fbsbx.com' not in headers and 'graph.facebook.com' not in headers
print('OK: foto privada do contato entregue sem URL ou token Meta')
PY
code="$(curl -sS -o "$tmp/contact_photo_foreign" -w '%{http_code}' \
  -H "Authorization: Bearer $token2" "$base/contacts/$idA/photo")"
[[ "$code" == 404 ]] || { echo "Foto vazou para outro tenant: HTTP $code"; exit 1; }
echo "OK: foto de contato isolada por tenant"
code="$(curl -sS -o "$tmp/denied" -w '%{http_code}' -H "Authorization: Bearer $token2" \
 "$base/conversations/$idA/messages")"
[[ "$code" == 404 ]] || { echo "Vazamento entre tenants: HTTP $code"; exit 1; }
echo "OK: bloqueio de ID de conversa estrangeiro"
code="$(curl -sS -o "$tmp/text_send.json" -w '%{http_code}' \
  -H "Authorization: Bearer $token1" -H 'Content-Type: application/json' \
  -d '{"text":"Texto para testar correlacao"}' "$base/conversations/$idA/messages")"
[[ "$code" == 200 ]] || { echo "Envio de texto falhou: HTTP $code"; cat "$tmp/text_send.json"; exit 1; }
python3 - "$tmp/text_send.json" <<'PY'
import json,sys
data=json.load(open(sys.argv[1]))
assert data['id'].isdigit() and data['whatsapp_id']=='wamid.mock.mobile.media.text.123456789'
assert data['status']=='accepted'
print('OK: POST de texto devolve ID local e WAMID separados')
PY
text_local_id="$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["id"])' "$tmp/text_send.json")"
curl -fsS -H "Authorization: Bearer $token1" \
  "$base/conversations/$idA/messages?after_id=0&ids=$text_local_id" -o "$tmp/text_poll.json"
python3 - "$tmp/text_poll.json" "$text_local_id" <<'PY'
import json,sys
rows=json.load(open(sys.argv[1]))['data']; row=next(x for x in rows if x['id']==sys.argv[2])
assert row['whatsapp_id']=='wamid.mock.mobile.media.text.123456789' and row['status']=='accepted'
print('OK: polling correlaciona o texto pelo ID local e pelo WAMID')
PY
php -r '
require "src/whatsapp_bootstrap.php";
$parts=explode("-",$argv[1],2);$account=(int)$parts[0];$phone=$parts[1]??"";$p=db();
$s=$p->prepare("SELECT tenant_id FROM whatsapp_accounts WHERE id=?");$s->execute([$account]);$tenant=$s->fetchColumn();
if(!$tenant||!$phone)throw new RuntimeException("Mobile template fixture missing");
$p->prepare("UPDATE whatsapp_contacts SET opt_in_at=UTC_TIMESTAMP() WHERE tenant_id=? AND account_id=? AND wa_id=?")
  ->execute([$tenant,$account,$phone]);
' "$idA"
code="$(curl -sS -o "$tmp/template_send.json" -w '%{http_code}' \
  -H "Authorization: Bearer $token1" -H 'Content-Type: application/json' \
  -d '{"name":"mobile_ci_template","language":"en_US","parameters":[],"header_parameters":[]}' \
  "$base/conversations/$idA/templates")"
[[ "$code" == 200 ]] || { echo "Envio de template falhou: HTTP $code"; cat "$tmp/template_send.json"; exit 1; }
python3 - "$tmp/template_send.json" <<'PY'
import json,sys
data=json.load(open(sys.argv[1]))
assert data['id'].isdigit() and data['whatsapp_id']=='wamid.mock.mobile.media.template.123456789'
assert data['status']=='accepted'
print('OK: POST de template devolve ID local e WAMID separados')
PY
template_local_id="$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["id"])' "$tmp/template_send.json")"
curl -fsS -H "Authorization: Bearer $token1" \
  "$base/conversations/$idA/messages?after_id=0&ids=$template_local_id" -o "$tmp/template_poll.json"
python3 - "$tmp/template_poll.json" "$template_local_id" <<'PY'
import json,sys
rows=json.load(open(sys.argv[1]))['data']; row=next(x for x in rows if x['id']==sys.argv[2])
assert row['whatsapp_id']=='wamid.mock.mobile.media.template.123456789' and row['message_type']=='template'
print('OK: polling correlaciona o template pelo ID local e pelo WAMID')
PY
php -r '
require "src/whatsapp_bootstrap.php";
$p=db();$parts=explode("-",$argv[1],2);$account=(int)$parts[0];$phone=$parts[1]??"";
$s=$p->prepare("SELECT tenant_id FROM whatsapp_accounts WHERE id=?");$s->execute([$account]);$tenant=$s->fetchColumn();
if(!$tenant||!$phone)throw new RuntimeException("Mobile pagination fixture missing");
$insert=$p->prepare("INSERT INTO whatsapp_messages(tenant_id,account_id,wa_id,direction,whatsapp_id,message_type,status,payload)
    VALUES (?,?,?,?,?,?,?,?)");
for($i=1;$i<=25;$i++)$insert->execute([$tenant,$account,$phone,"outbound","wamid.page.test.".$account.".".$i,
    "text","sent",jsonString(["type"=>"text","text"=>["body"=>"Mobile page fixture ".$i]])]);
' "$idA"
curl -fsS -H "Authorization: Bearer $token1" "$base/conversations/$idA/messages?limit=10" -o "$tmp/page1.json"
python3 - "$tmp/page1.json" <<'PY'
import json,sys
page=json.load(open(sys.argv[1])); rows=page['data']; ids=[int(row['id']) for row in rows]
assert len(rows)==10 and ids==sorted(ids) and page['has_more'] is True and page['window_open'] is True
print('OK: mobile API returns latest ten messages and indicates older pages')
print(ids[0])
PY
before_id="$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["data"][0]["id"])' "$tmp/page1.json")"
curl -fsS -H "Authorization: Bearer $token1" \
 "$base/conversations/$idA/messages?limit=10&before_id=$before_id" -o "$tmp/page2.json"
python3 - "$tmp/page1.json" "$tmp/page2.json" <<'PY'
import json,sys
newer=json.load(open(sys.argv[1]))['data']; older=json.load(open(sys.argv[2])); rows=older['data']
ids=[int(row['id']) for row in rows]
assert len(rows)==10 and ids==sorted(ids) and max(ids)<int(newer[0]['id']) and older['has_more'] is True
print('OK: before_id returns the preceding ten messages without overlap')
PY
media_message_id="$(python3 -c 'import json,sys; row=json.load(open(sys.argv[1]))["data"][0]; print(row["account_id"],row["phone"])' "$tmp/a.json" | {
  read -r account_id phone
  php -r '
    require "src/whatsapp_bootstrap.php";
    $p=db();$s=$p->prepare("SELECT tenant_id FROM whatsapp_accounts WHERE id=?");
    $s->execute([(int)$argv[1]]);$tenant=$s->fetchColumn();
    if(!$tenant)throw new RuntimeException("Media test account missing");
    $p->prepare("INSERT INTO whatsapp_messages(tenant_id,account_id,wa_id,direction,whatsapp_id,message_type,status,payload)
      VALUES (?,?,?,?,?,?,?,?)")
      ->execute([$tenant,(int)$argv[1],$argv[2],"inbound","wamid.media.test.".$argv[1],"image","received",
        jsonString(["type"=>"image","image"=>["id"=>"invalid-media-id"]])]);
    echo $p->lastInsertId();
  ' "$account_id" "$phone"
})"
code="$(curl -sS -o "$tmp/media_method" -w '%{http_code}' -X POST \
  -H "Authorization: Bearer $token1" "$base/media/$media_message_id")"
[[ "$code" == 405 ]] || { echo "Rota de mídia não tratou o método POST: HTTP $code"; cat "$tmp/media_method"; exit 1; }
echo "OK: rota de mídia exige GET"
code="$(curl -sS -o "$tmp/media_foreign" -w '%{http_code}' \
  -H "Authorization: Bearer $token2" "$base/media/$media_message_id")"
[[ "$code" == 404 ]] && grep -q 'Mídia não encontrada nesta empresa' "$tmp/media_foreign" || {
  echo "Rota de mídia não isolou tenant: HTTP $code"; cat "$tmp/media_foreign"; exit 1;
}
echo "OK: mídia de outro tenant não é acessível"
code="$(curl -sS -o "$tmp/media_invalid" -w '%{http_code}' \
  -H "Authorization: Bearer $token1" "$base/media/$media_message_id")"
[[ "$code" == 404 ]] && grep -q 'Identificador da mídia indisponível' "$tmp/media_invalid" || {
  echo "Rota de mídia não validou o media ID: HTTP $code"; cat "$tmp/media_invalid"; exit 1;
}
echo "OK: validação do identificador Meta antes do download"
media_retry_message_id="$(php -r '
require "src/whatsapp_bootstrap.php";
$p=db();$s=$p->prepare("SELECT tenant_id FROM whatsapp_accounts WHERE id=?");$s->execute([(int)$argv[1]]);$tenant=$s->fetchColumn();
if(!$tenant)throw new RuntimeException("Media retry account missing");
$p->prepare("INSERT INTO whatsapp_messages(tenant_id,account_id,wa_id,direction,whatsapp_id,message_type,status,payload)
  VALUES (?,?,?,?,?,?,?,?)")
  ->execute([$tenant,(int)$argv[1],$argv[2],"inbound","wamid.media.retry.test.".$argv[1],"image","received",
    jsonString(["type"=>"image","image"=>["id"=>"777000001"]])]);
echo $p->lastInsertId();
' "$accountA" "$phoneA")"
code="$(curl -sS -D "$tmp/media_retry_headers" -o "$tmp/media_retry.bin" -w '%{http_code}' \
  -H "Authorization: Bearer $token2" "$base/media/$media_retry_message_id")"
[[ "$code" == 404 ]] || { echo "Outro tenant acessou mídia: HTTP $code"; exit 1; }
code="$(curl -sS -D "$tmp/media_retry_headers" -o "$tmp/media_retry.bin" -w '%{http_code}' \
  -H "Authorization: Bearer $token1" "$base/media/$media_retry_message_id")"
[[ "$code" == 200 ]] || { echo "Mídia não recuperou URL assinada expirada: HTTP $code"; cat "$tmp/media_retry_headers"; exit 1; }
python3 - "$tmp/media_retry_headers" "$tmp/media_retry.bin" <<'PY'
import base64,sys
headers=open(sys.argv[1],encoding='latin-1').read().lower()
body=open(sys.argv[2],'rb').read()
assert body==base64.b64decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/GccAAAAASUVORK5CYII=')
assert 'content-type: image/png' in headers
assert 'authorization:' not in headers and 'lookaside.fbsbx.com' not in headers and 'signature=' not in headers
print('OK: GET /media renova uma URL expirada e retorna só o arquivo')
PY
media_gone_message_id="$(php -r '
require "src/whatsapp_bootstrap.php";
$p=db();$s=$p->prepare("SELECT tenant_id FROM whatsapp_accounts WHERE id=?");$s->execute([(int)$argv[1]]);$tenant=$s->fetchColumn();
if(!$tenant)throw new RuntimeException("Old media account missing");
$p->prepare("INSERT INTO whatsapp_messages(tenant_id,account_id,wa_id,direction,whatsapp_id,message_type,status,payload)
  VALUES (?,?,?,?,?,?,?,?)")
  ->execute([$tenant,(int)$argv[1],$argv[2],"inbound","wamid.media.gone.test.".$argv[1],"image","received",
    jsonString(["type"=>"image","image"=>["id"=>"777000002"]])]);
echo $p->lastInsertId();
' "$accountA" "$phoneA")"
code="$(curl -sS -D "$tmp/media_gone_headers" -o "$tmp/media_gone.json" -w '%{http_code}' \
  -H "Authorization: Bearer $token1" "$base/media/$media_gone_message_id")"
[[ "$code" == 410 ]] || { echo "Mídia removida da Meta não retornou 410 seguro: HTTP $code"; cat "$tmp/media_gone.json"; exit 1; }
grep -q 'A Meta não disponibiliza mais esta mídia antiga' "$tmp/media_gone.json"
! grep -qi 'lookaside.fbsbx.com\|signature=\|private-meta-ci-token' "$tmp/media_gone.json" "$tmp/media_gone_headers"
echo "OK: mídia realmente indisponível retorna erro sem expor URL ou token"
python3 - "$tmp/graph.jsonl" <<'PY'
import json,sys
rows=[json.loads(line) for line in open(sys.argv[1],encoding='utf-8')]
lookups=[row for row in rows if row.get('kind')=='media_url' and row.get('media_id')=='777000001']
downloads=[row for row in rows if row.get('kind')=='media_download' and row.get('media_id')=='777000001']
gone_lookups=[row for row in rows if row.get('kind')=='media_url' and row.get('media_id')=='777000002']
gone_downloads=[row for row in rows if row.get('kind')=='media_download' and row.get('media_id')=='777000002']
assert len(lookups)==2 and all(row['server_token'] for row in lookups)
assert [(row['location'],row['status']) for row in downloads]==[('expired',404),('fresh',200)]
assert len(gone_lookups)==2 and len(gone_downloads)==2 and all(row['server_token'] for row in gone_lookups+gone_downloads)
assert [row['status'] for row in gone_downloads]==[404,404]
print('OK: mídia revalidada no phone_number_id correto; Meta token fica no servidor')
PY
idNew="$(curl -fsS -H "Authorization: Bearer $token1" \
 -H 'Content-Type: application/json' -d '{"phone":"5511999933333"}' \
 "$base/conversations" | python3 -c 'import sys,json; print(json.load(sys.stdin)["id"])')"
curl -fsS -H "Authorization: Bearer $token1" "$base/conversations/$idNew/messages?limit=10" -o "$tmp/closed_window.json"
python3 - "$tmp/closed_window.json" <<'PY'
import json,sys
state=json.load(open(sys.argv[1]))
assert state['window_open'] is False and state['data']==[]
print('OK: empty conversation reports closed 24-hour window')
PY
code="$(curl -sS -o "$tmp/window" -w '%{http_code}' \
  -H "Authorization: Bearer $token1" -H 'Content-Type: application/json' \
  -d '{"text":"Mensagem fora da janela"}' \
  "$base/conversations/$idNew/messages")"
[[ "$code" == 409 ]] || { echo "Janela 24 h nao bloqueou envio: $code"; cat "$tmp/window"; exit 1; }
echo "OK: janela de 24 horas validada no backend"
code="$(curl -sS -o "$tmp/media_no_idempotency.json" -w '%{http_code}' \
 -H "Authorization: Bearer $token1" -F "file=@/dev/null;filename=empty.jpg;type=image/jpeg" "$base/conversations/$idA/media")"
[[ "$code" == 422 ]] || { echo "Envio sem Idempotency-Key não foi negado: HTTP $code"; exit 1; }
python3 - "$tmp/valid.jpg" "$tmp/oversized.jpg" "$tmp/invalid.gif" "$tmp/valid.mp4" "$tmp/valid.mp3" "$tmp/valid.pdf" "$tmp/valid.webp" <<'PY'
import base64,sys
jpeg=base64.b64decode('/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAb/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFQEBAQAAAAAAAAAAAAAAAAAAAAX/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIRAxEAPwCdAB//2Q==')
open(sys.argv[1],'wb').write(jpeg)
open(sys.argv[2],'wb').write(jpeg+b'\0'*(5*1024*1024+1-len(jpeg)))
open(sys.argv[3],'wb').write(b'GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;')
open(sys.argv[4],'wb').write((24).to_bytes(4,'big')+b'ftypisom'+bytes(4)+b'isomiso2')
open(sys.argv[5],'wb').write((b'\xff\xfb\x90\x64'+bytes(413))*4)
open(sys.argv[6],'wb').write(b'%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF\n')
open(sys.argv[7],'wb').write(base64.b64decode('UklGRiIAAABXRUJQVlA4IBYAAAAwAQCdASoBAAEAAUAmJaQAA3AA/v89WAAAAA=='))
PY
send_url="$base/conversations/$idA/media"
idempotency_key='mobile-media-ci-attempt-0001'
code="$(curl -sS -o "$tmp/media_send.json" -w '%{http_code}' \
 -H "Authorization: Bearer $token1" -H "Idempotency-Key: $idempotency_key" \
 -F "file=@$tmp/valid.jpg;type=image/jpeg" -F 'caption=Legenda de teste' -F 'tenant_id=999999' \
 "$send_url")"
[[ "$code" == 200 ]] || { echo "Upload e envio autorizados falharam: HTTP $code"; cat "$tmp/media_send.json"; exit 1; }
python3 - "$tmp/media_send.json" <<'PY'
import json,sys
data=json.load(open(sys.argv[1])); assert data['id'].isdigit() and data['status']=='accepted' and data['type']=='image'
wire=open(sys.argv[1]).read(); assert 'private-meta-ci-token' not in wire and 'graph.facebook.com' not in wire and '9088177000000001' not in wire
print('OK: upload mobile autorizado sem credencial Meta no cliente; resposta usa ID local numérico')
PY
local_media_id="$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["id"])' "$tmp/media_send.json")"
curl -fsS -H "Authorization: Bearer $token1" \
 "$base/conversations/$idA/messages?after_id=0&ids=$local_media_id" -o "$tmp/media_poll.json"
python3 - "$tmp/media_poll.json" "$local_media_id" <<'PY'
import json,sys
rows=json.load(open(sys.argv[1]))['data']; row=next(x for x in rows if x['id']==sys.argv[2])
assert row['direction']=='outbound' and row['message_type']=='image' and row['status']=='accepted'
print('OK: ID local é reconciliável pelo polling móvel')
PY
code="$(curl -sS -o "$tmp/media_replay.json" -w '%{http_code}' \
 -H "Authorization: Bearer $token1" -H "Idempotency-Key: $idempotency_key" \
 -F "file=@$tmp/valid.jpg;type=image/jpeg" -F 'caption=Legenda de teste' \
 "$send_url")"
[[ "$code" == 200 ]] || {
  echo "Replay idempotente não retornou a mesma resposta: HTTP $code"; cat "$tmp/media_replay.json"; exit 1;
}
python3 - "$tmp/media_send.json" "$tmp/media_replay.json" <<'PY'
import json,sys
assert json.load(open(sys.argv[1]))==json.load(open(sys.argv[2]))
PY
echo "OK: replay da Idempotency-Key não duplica envio"
code="$(curl -sS -o "$tmp/media_reuse.json" -w '%{http_code}' \
 -H "Authorization: Bearer $token1" -H "Idempotency-Key: $idempotency_key" \
 -F "file=@$tmp/valid.jpg;type=image/jpeg" -F 'caption=Legenda diferente' "$send_url")"
[[ "$code" == 409 ]] || { echo "Idempotency-Key reutilizada com outro conteúdo não foi negada: $code"; exit 1; }
echo "OK: chave idempotente vinculada ao conteúdo da requisição"
code="$(curl -sS -o "$tmp/video_send.json" -w '%{http_code}' \
 -H "Authorization: Bearer $token1" -H 'Idempotency-Key: mobile-media-ci-gif-mp4-0001' \
 -F "file=@$tmp/valid.mp4;type=video/mp4" -F 'type=video' -F 'gif_playback=true' "$send_url")"
[[ "$code" == 200 ]] || { echo "Vídeo MP4 compatível com GIF falhou: HTTP $code"; cat "$tmp/video_send.json"; exit 1; }
video_local_id="$(python3 -c 'import json,sys; data=json.load(open(sys.argv[1])); assert data["type"]=="video"; print(data["id"])' "$tmp/video_send.json")"
curl -fsS -H "Authorization: Bearer $token1" \
 "$base/conversations/$idA/messages?after_id=0&ids=$video_local_id" -o "$tmp/video_poll.json"
python3 - "$tmp/video_poll.json" "$video_local_id" <<'PY'
import json,sys
rows=json.load(open(sys.argv[1]))['data']; row=next(x for x in rows if x['id']==sys.argv[2])
assert row['message_type']=='video' and row['gif_playback'] is True
print('OK: polling expõe gif_playback booleano sem payload Meta')
PY
code="$(curl -sS -o "$tmp/sticker_send.json" -w '%{http_code}' \
 -H "Authorization: Bearer $token1" -H 'Idempotency-Key: mobile-media-ci-sticker-static-0001' \
 -F "file=@$tmp/valid.webp;type=image/webp" -F 'type=sticker' "$send_url")"
[[ "$code" == 200 ]] || { echo "Sticker WebP estático falhou: HTTP $code"; cat "$tmp/sticker_send.json"; exit 1; }
code="$(curl -sS -o "$tmp/audio_send.json" -w '%{http_code}' \
 -H "Authorization: Bearer $token1" -H 'Idempotency-Key: mobile-media-ci-audio-mp3-0001' \
 -F "file=@$tmp/valid.mp3;type=audio/mpeg" "$send_url")"
[[ "$code" == 200 ]] || { echo "Áudio MP3 falhou: HTTP $code"; cat "$tmp/audio_send.json"; exit 1; }
code="$(curl -sS -o "$tmp/document_send.json" -w '%{http_code}' \
 -H "Authorization: Bearer $token1" -H 'Idempotency-Key: mobile-media-ci-document-pdf-0001' \
 -F "file=@$tmp/valid.pdf;type=application/pdf" "$send_url")"
[[ "$code" == 200 ]] || { echo "Documento PDF falhou: HTTP $code"; cat "$tmp/document_send.json"; exit 1; }
code="$(curl -sS -o "$tmp/media_ext_invalid.json" -w '%{http_code}' \
 -H "Authorization: Bearer $token1" -H 'Idempotency-Key: mobile-media-ci-bad-ext-0001' \
 -F "file=@$tmp/valid.jpg;filename=renamed.png;type=image/png" "$send_url")"
[[ "$code" == 422 ]] || { echo "MIME/extensão incompatíveis não foram negados: HTTP $code"; cat "$tmp/media_ext_invalid.json"; exit 1; }
code="$(curl -sS -o "$tmp/media_gif_invalid.json" -w '%{http_code}' \
 -H "Authorization: Bearer $token1" -H 'Idempotency-Key: mobile-media-ci-raw-gif-0001' \
 -F "file=@$tmp/invalid.gif;type=image/gif" "$send_url")"
[[ "$code" == 422 ]] || { echo "GIF bruto incompatível não foi negado: HTTP $code"; cat "$tmp/media_gif_invalid.json"; exit 1; }
code="$(curl -sS -o "$tmp/media_too_large.json" -w '%{http_code}' \
 -H "Authorization: Bearer $token1" -H 'Idempotency-Key: mobile-media-ci-too-large-0001' \
 -F "file=@$tmp/oversized.jpg;type=image/jpeg" "$send_url")"
[[ "$code" == 413 ]] || { echo "Limite de imagem não foi aplicado: HTTP $code"; cat "$tmp/media_too_large.json"; exit 1; }
echo "OK: formatos incompatíveis e limite de tamanho rejeitados antes da Graph"
idB="$(python3 -c 'import json; print(json.load(open("'"$tmp/b.json"'"))["data"][0]["id"])')"
phoneB="${idB#*-}"
accountA="${idA%%-*}"
graph_count_before_denied="$(wc -l < "$tmp/graph.jsonl")"
code="$(curl -sS -o "$tmp/media_foreign_account.json" -w '%{http_code}' \
 -H "Authorization: Bearer $token2" -H 'Idempotency-Key: mobile-media-ci-foreign-account-0001' \
 -F "file=@$tmp/valid.jpg;type=image/jpeg" "$base/conversations/$idA/media")"
[[ "$code" == 404 ]] || { echo "Conta de outro tenant não foi negada: HTTP $code"; exit 1; }
code="$(curl -sS -o "$tmp/media_foreign_conversation.json" -w '%{http_code}' \
 -H "Authorization: Bearer $token1" -H 'Idempotency-Key: mobile-media-ci-foreign-conversation-0001' \
 -F "file=@$tmp/valid.jpg;type=image/jpeg" "$base/conversations/$accountA-$phoneB/media")"
[[ "$code" == 404 ]] || { echo "Conversa sem vínculo na conta/tenant não foi negada: HTTP $code"; exit 1; }
[[ "$(wc -l < "$tmp/graph.jsonl")" == "$graph_count_before_denied" ]] || { echo "Requisição inválida/estrangeira alcançou a Graph API"; cat "$tmp/graph.jsonl"; exit 1; }
echo "OK: contas e conversas de outro tenant são negadas antes da Graph"
SUSPEND_WRITE_DIAG="$tmp/suspension_write.json" TEST_TOKEN_2="$token2" php <<'PHP'
require "src/whatsapp_bootstrap.php";
$pdo=db();$token=(string)getenv("TEST_TOKEN_2");
$s=$pdo->prepare("SELECT tenant_id FROM whatsapp_mobile_sessions WHERE token_hash=? AND revoked_at IS NULL LIMIT 1");
$s->execute([hash("sha256",$token)]);
$tenantId=(int)$s->fetchColumn();
if($tenantId<1)throw new RuntimeException("Mobile session tenant not found");
$update=$pdo->prepare("UPDATE whatsapp_tenants SET status=? WHERE id=?");
$update->execute(["suspended",$tenantId]);
$check=$pdo->prepare("SELECT status FROM whatsapp_tenants WHERE id=?");
$check->execute([$tenantId]);
$localStatus=$check->fetchColumn();
$localDb=$pdo->query("SELECT DATABASE() AS db, @@hostname AS host, @@port AS port, @@server_uuid AS uuid, @@autocommit AS autocommit")->fetch();
file_put_contents((string)getenv("SUSPEND_WRITE_DIAG"),json_encode(["tenant"=>$tenantId,"status"=>$localStatus,"affected"=>$update->rowCount(),"db"=>$localDb]));
if($localStatus!=="suspended")throw new RuntimeException("Tenant suspension setup failed");
PHP
cat "$tmp/suspension_write.json"
SUSPEND_READ_DIAG="$tmp/suspension_read.json" TEST_TOKEN_2="$token2" php -r '
require "src/whatsapp_bootstrap.php";
$token=(string)getenv("TEST_TOKEN_2");
$s=db()->prepare("SELECT t.id,t.slug,t.status FROM whatsapp_tenants t JOIN whatsapp_mobile_sessions ms ON ms.tenant_id=t.id WHERE ms.token_hash=? AND ms.revoked_at IS NULL LIMIT 1");
$s->execute([hash("sha256",$token)]);
$row=$s->fetch();
$meta=db()->query("SELECT DATABASE() AS db, @@hostname AS host, @@port AS port, @@server_uuid AS uuid, @@autocommit AS autocommit")->fetch();
file_put_contents((string)getenv("SUSPEND_READ_DIAG"),json_encode(["row"=>$row,"db"=>$meta]));
if(($row["status"]??null)!=="suspended")throw new RuntimeException("Suspended tenant state was not committed");
'
cat "$tmp/suspension_read.json"
code="$(curl -sS -o "$tmp/suspended_me.json" -w '%{http_code}' \
 -H "Authorization: Bearer $token2" "$base/me")"
[[ "$code" == 401 ]] || { echo "Sessão de tenant suspenso autenticou no /me: HTTP $code"; cat "$tmp/suspended_me.json"; exit 1; }
code="$(curl -sS -o "$tmp/media_suspended.json" -w '%{http_code}' \
 -H "Authorization: Bearer $token2" -H 'Idempotency-Key: mobile-media-ci-suspended-0001' \
 -F "file=@$tmp/valid.jpg;type=image/jpeg" "$base/conversations/$idB/media")"
TEST_TOKEN_2="$token2" php <<'PHP'
require "src/whatsapp_bootstrap.php";
$token=(string)getenv("TEST_TOKEN_2");
$s=db()->prepare("SELECT tenant_id FROM whatsapp_mobile_sessions WHERE token_hash=? AND revoked_at IS NULL LIMIT 1");
$s->execute([hash("sha256",$token)]);
$tenantId=(int)$s->fetchColumn();
db()->prepare("UPDATE whatsapp_tenants SET status=? WHERE id=?")
    ->execute(["active",$tenantId]);
PHP
[[ "$code" == 401 ]] || { echo "Sessão suspensa não foi negada: HTTP $code"; exit 1; }
echo "OK: sessão suspensa negada"
python3 - "$tmp/graph.jsonl" "$accountA" <<'PY'
import json,sys
rows=[json.loads(line) for line in open(sys.argv[1])]
assert all(row['server_token'] for row in rows)
uploads=[row for row in rows if row['kind']=='upload']
assert len(uploads)==5
assert all(row['messaging_product'] and row['file'] for row in uploads)
assert [row['media_type'] for row in uploads]==['image/jpeg','video/mp4','image/webp','audio/mpeg','application/pdf']
payloads=[row['payload'] for row in rows if row['kind']=='send']
assert [p['type'] for p in payloads]==['text','template','image','video','sticker','audio','document']
assert payloads[0]['text']['body']=='Texto para testar correlacao'
assert payloads[1]['template']['name']=='mobile_ci_template'
assert payloads[2]['image']['id']=='9088177000000001' and payloads[2]['image']['caption']=='Legenda de teste'
assert payloads[3]['video']['gif_playback'] is True and payloads[4]['sticker']['id']=='9088177000000001'
assert payloads[5]['audio']['id']=='9088177000000001' and payloads[6]['document']['filename']=='valid.pdf'
assert all('access_token' not in p for p in payloads)
print('OK: imagem, vídeo/GIF MP4, sticker, áudio e documento usam apenas credencial Meta do servidor')
PY
curl -fsS -H "Authorization: Bearer $token1" -H 'Content-Type: application/json' \
 -X POST -d '{}' "$base/auth/logout" >/dev/null
code="$(curl -sS -o /dev/null -w '%{http_code}' \
 -H "Authorization: Bearer $token1" "$base/conversations")"
[[ "$code" == 401 ]] || { echo "Logout nao revogou sessao: $code"; exit 1; }
code="$(curl -sS -o "$tmp/media_revoked.json" -w '%{http_code}' \
 -H "Authorization: Bearer $token1" -H 'Idempotency-Key: mobile-media-ci-revoked-0001' \
 -F "file=@$tmp/valid.jpg;type=image/jpeg" "$send_url")"
[[ "$code" == 401 ]] || { echo "Sessão revogada ainda enviou mídia: HTTP $code"; exit 1; }
echo "OK: revogacao de sessao"