# API de integração ZapApi V2

A API serve sistemas externos autenticados por token próprio da ZapApi. O servidor guarda as credenciais da Meta e chama a WhatsApp Cloud API; o sistema cliente nunca recebe o token Meta.

## Autenticação e isolamento

1. No painel **Integração Meta → Chaves de API**, consulte o token inicial automático da empresa ou crie um token adicional para o sistema que vai integrar. Os tokens têm 256 bits e hash SHA-256; o inicial também possui cópia cifrada para consulta autenticada. Tokens adicionais são vinculados a um número e aparecem somente uma vez.
2. Selecione somente as permissões necessárias e uma validade de 30, 90, 180 ou 365 dias. Para MCP, inclua `mcp:connect`.
3. Envie o token em `Authorization: Bearer wg_...` por HTTPS. Nunca o coloque em JavaScript público, URL, logs, repositório ou conversa.
4. Para rotacionar, crie e configure o token novo no sistema cliente e depois revogue o anterior no painel. A revogação passa a valer nas próximas chamadas.

O tenant e o número autorizado vêm do token, nunca de campos enviados no JSON. O `X-WhatsApp-Phone-Id` só é necessário para chaves legadas de tenant com mais de um número; um token novo do painel já é limitado a um número. As chamadas exigem tenant, conta e assinatura ativos.

Cada credencial permite até **1.000.000 de chamadas autenticadas por minuto** na API REST e no MCP. Operações de escrita continuam limitadas separadamente a **30 por minuto por credencial**. Excesso retorna HTTP `429` e `Retry-After: 60`. O painel do superadministrador exibe o total agregado e um gráfico por minuto da última hora; os dados não são separados por endereço IP. Tokens legados continuam funcionando na REST por compatibilidade, mas não têm escopos nem expiração e não podem autenticar o MCP; substitua-os e revogue-os.

## Permissões

| Escopo | Acesso |
|---|---|
| `tenant:read` | Dados básicos do tenant |
| `accounts:read` | Números autorizados |
| `conversations:read` | Lista de conversas e estado de leitura |
| `conversations:mark_read` | Confirma leitura à Meta e sincroniza o cursor com aparelhos Android |
| `messages:read` | Histórico de mensagens |
| `messages:send` | Envio de mensagens pela fila |
| `messages:read_receipt` | Confirmação de leitura de uma mensagem Meta |
| `templates:read` | Consulta de templates e status |
| `templates:manage` | Criação, alteração e exclusão de templates |
| `contacts:read` | Lista de contatos |
| `contacts:consent` | Registrar ou revogar consentimento de contato |
| `events:read` | Leitura incremental dos webhooks recebidos |
| `jobs:read` | Situação de um envio |
| `jobs:retry` | Recolocar um envio falho/incerto na fila; pode duplicar |
| `media:upload` | Enviar mídia à Meta |
| `media:read` | Consultar metadados e baixar mídia por proxy da ZapApi |
| `media:delete` | Excluir mídia da Meta |
| `meta:manage` | Operações administrativas de número, perfil, WABA e Flows |
| `mcp:connect` | Conectar ao endpoint MCP; é adicional aos escopos das ferramentas |

Um escopo ausente retorna HTTP `403`. Para integrações MCP, as ferramentas são filtradas pelos mesmos escopos REST.

## REST

Base: `https://zapapi.inf.br`. Todas as rotas `/v1/*` exigem Bearer token.

`GET /health` é público e retorna somente o estado básico do gateway. `GET /webhooks/meta` é o handshake da Meta; `POST /webhooks/meta` aceita apenas eventos autenticados com a assinatura Meta.

| Método | Endpoint | Escopo |
|---|---|---|
| GET | `/v1/tenant` | `tenant:read` |
| GET | `/v1/accounts`, `/v1/me` | `accounts:read` |
| GET | `/v1/conversations?before_id=ID&limit=50&q=termo` | `conversations:read` |
| GET | `/v1/conversations/{wa_id}/messages?before_id=ID&limit=50` | `messages:read` |
| POST | `/v1/conversations/{wa_id}/read` | `conversations:mark_read` |
| GET | `/v1/messages?wa_id={wa_id}&before_id=ID&limit=50` | `messages:read` |
| POST | `/v1/messages` | `messages:send` |
| POST | `/v1/messages/read` | `messages:read_receipt` |
| GET | `/v1/contacts` | `contacts:read` |
| POST | `/v1/contacts/consent` | `contacts:consent` |
| GET | `/v1/events?after_id=ID&limit=50` | `events:read` |
| GET | `/v1/jobs/{id}` | `jobs:read` |
| POST | `/v1/jobs/{id}?action=retry` | `jobs:retry` |
| POST | `/v1/media` | `media:upload` |
| GET | `/v1/media/{id}` | `media:read` |
| GET | `/v1/media/{id}/content` | `media:read` |
| DELETE | `/v1/media/{id}` | `media:delete` |
| GET | `/v1/templates` | `templates:read` |
| POST/DELETE | `/v1/templates` | `templates:manage` |
| POST | `/v1/templates/{id}` | `templates:manage` |
| GET | `/v1/phone`, `/v1/phone-numbers` | `meta:manage` |
| POST | `/v1/phone/register`, `/v1/phone/deregister` | `meta:manage` |
| GET/POST/DELETE | `/v1/webhook-subscriptions` | `meta:manage` |
| GET/POST | `/v1/business-profile`, `/v1/flows` | `meta:manage` |
| GET/POST/DELETE | `/v1/flows/{id}` | `meta:manage` |
| GET | `/v1/graph` | `meta:manage` (somente edges permitidas) |

### Enviar mensagem

Envios dos tokens novos são assíncronos e exigem `Idempotency-Key` estável por intenção. O mesmo valor evita criar um segundo job em uma repetição de rede. O retorno `202` confirma que o job foi colocado na fila, não que a Meta entregou a mensagem.

```http
POST /v1/messages
Authorization: Bearer wg_TOKEN
Idempotency-Key: pedido-123-mensagem-1
Content-Type: application/json

{"to":"5511999999999","type":"template","template":{"name":"hello_world","language":{"code":"en_US"}}}
```

Consulte o `job_id` retornado com `GET /v1/jobs/{id}`. Templates precisam estar aprovados para o idioma e a conta. Mensagens livres estão sujeitas à janela de atendimento e as regras de consentimento do gateway.

### Receber mensagens e eventos

`GET /v1/events` retorna os eventos verificados e armazenados pelo webhook da Meta, em ordem crescente quando usado `after_id`. Guarde `next_after_id` e envie-o na chamada seguinte; isso permite polling idempotente sem pular eventos. Para cada evento, as mensagens recebidas ficam em `payload.entry[].changes[].value.messages`; mudanças de entrega ficam em `statuses`. Use também `/v1/conversations` e `/v1/messages?wa_id=...` para consultar o estado normalizado.

Este endpoint é **polling**: o MCP/API não abre uma conexão persistente nem envia uma notificação espontânea ao cliente. Configure uma rotina de consulta incremental; evite consultar em intervalos muito curtos para respeitar os limites.

### Marcar conversa como lida

```http
POST /v1/conversations/5511999999999/read
Authorization: Bearer wg_TOKEN
Content-Type: application/json

{"message_id":"12345"}
```

`message_id` é o ID local da última mensagem recebida que foi visualizada. A ZapApi confirma leitura à Meta e avança o cursor monotônico da empresa/número/conversa; quando avança, os aparelhos Android ativos recebem o evento FCM correspondente. Repetir um cursor antigo é idempotente.

### Mídia

`POST /v1/media` aceita `multipart/form-data` com o campo `file`. A resposta inclui o ID de mídia da Meta. Use `GET /v1/media/{id}/content` para buscar mídia recebida ou carregada por proxy autenticado: o token Meta e a URL assinada não são expostos; o endpoint de metadados remove a URL da CDN. A resposta é um anexo com `nosniff` e sem cache público.

## Respostas e erros

- `200`: consulta ou operação concluída.
- `202`: envio enfileirado; consulte o job.
- `401`: token ausente, inválido, expirado ou integração inativa.
- `403`: escopo não concedido.
- `404`: recurso fora do tenant/número ou inexistente.
- `422`: parâmetros ou regra de envio inválidos.
- `429`: limite por minuto atingido.
- `502`: falha de rede com a Meta ou resultado de envio incerto.

Respostas de erro seguem `{"error":"..."}`; falhas da Meta podem incluir `upstream_status`. Trate timeout de envio como incerto e repita com a mesma chave de idempotência.

Webhooks Meta recebidos pelo gateway são autenticados com `X-Hub-Signature-256`. Callbacks de integração já configurados usam `X-Gateway-Signature-256` e `X-Gateway-Event-ID` (HMAC SHA-256). A entrada e a saída do gateway devem usar HTTPS.
Paginação do histórico: `?before_id=123&limit=50`. APIs Graph usam versão configurável em `GRAPH_VERSION`; recursos comerciais adicionais da Meta exigem permissões e testes próprios.

## Consulta móvel de mídia e fotos

`GET /mobile-api/v1/media/{message_id}` recebe o ID local numérico da mensagem, confere a mensagem e a conta no tenant da sessão e busca o ID Meta apenas no payload privado do servidor. O servidor pede uma URL nova à Graph, informando também o `phone_number_id`, e baixa o binário com o token da conta. Se a URL temporária responder `404`, o servidor consulta o ID Meta novamente e tenta o download mais uma vez. URLs assinadas e tokens nunca são retornados ao APK. Se a própria Meta já não reconhecer o ID de mídia, a API retorna `404`; um arquivo que a Meta removeu não pode ser recuperado por uma nova URL.

`GET /mobile-api/v1/conversations` inclui `has_photo` e `photo_version` derivados das fotos do contato guardadas pelo painel web. Quando `has_photo=true`, o APK pode buscar os bytes em `GET /mobile-api/v1/contacts/{account_id}-{phone}/photo` usando o mesmo Bearer. A consulta é restrita ao tenant da sessão e serve a foto em cache privado, sem URL da Meta.

## Correlação de mensagens móveis

`POST /mobile-api/v1/conversations/{account_id}-{phone}/messages` envia texto e `POST /mobile-api/v1/conversations/{account_id}-{phone}/templates` envia template aprovado. Em ambos, a resposta distingue o ID local da mensagem do WAMID retornado pela Meta:

```json
{"id":"456789","whatsapp_id":"wamid.HBg...","status":"accepted"}
```

`id` é o ID local numérico (representado como string, igual ao campo `id` do histórico) e deve ser usado no polling. `whatsapp_id` é o identificador da mensagem na Meta. Cada item de `GET /mobile-api/v1/conversations/{account_id}-{phone}/messages` também inclui `whatsapp_id` (string ou `null`), lido da mesma linha de mensagem dentro do tenant, conta e conversa autenticados. Assim, o APK pode reconciliar por `id` local e usar o WAMID para correlacionar o retorno do POST com o histórico sem expor payload privado.

Exemplo de texto:

```http
POST /mobile-api/v1/conversations/123-5511999999999/messages
Authorization: Bearer za_<sessão ZapAPI>
Content-Type: application/json

{"text":"Olá!"}
```

Envios aceitos podem aparecer inicialmente com `status="accepted"`; os eventos posteriores da Meta atualizam o status da mesma mensagem local, correlacionada pelo WAMID. O cliente deve manter a mensagem pendente nesse estado e continuar consultando o histórico.

## Envio móvel de mídia (ZapAPI)

O APK usa somente a sessão ZapAPI. A rota abaixo resolve a conta e a conversa pelo par `account_id-phone` e confirma ambos dentro do tenant autenticado. Nenhum `tenant_id`, token Meta ou URL Meta deve ser enviado pelo app.

```http
POST /mobile-api/v1/conversations/{account_id}-{phone}/media
Authorization: Bearer za_<sessão ZapAPI>
Idempotency-Key: <chave única desta tentativa>
Content-Type: multipart/form-data
```

Partes multipart:

| Parte | Obrigatória | Uso |
|---|---|---|
| `file` | Sim | Arquivo binário; MIME real e extensão precisam corresponder. |
| `caption` | Não | Legenda de até 1.024 caracteres; aceita imagem, vídeo e documento. |
| `type` | Não | Valores: `image`, `audio`, `video`, `document`, `sticker`. Se omitido, o servidor identifica o tipo pelo arquivo. Use `sticker` para WebP enviado como figurinha. |
| `gif_playback` | Não | `true` para MP4 compatível enviado como GIF; válido somente para vídeo MP4. |

Envie os pares filename/MIME: `.jpg` ou `.jpeg`/`image/jpeg`, `.png`/`image/png`, `.webp`/`image/webp`; `.aac`/`audio/aac`, `.amr`/`audio/amr`, `.mp3`/`audio/mpeg`, `.m4a`/`audio/mp4`, `.ogg`/`audio/ogg` (codec Opus); `.mp4`/`video/mp4`, `.3gp`/`video/3gpp`; e `.txt`/`text/plain`, `.xls`/`application/vnd.ms-excel`, `.xlsx`/`application/vnd.openxmlformats-officedocument.spreadsheetml.sheet`, `.doc`/`application/msword`, `.docx`/`application/vnd.openxmlformats-officedocument.wordprocessingml.document`, `.ppt`/`application/vnd.ms-powerpoint`, `.pptx`/`application/vnd.openxmlformats-officedocument.presentationml.presentation`, `.pdf`/`application/pdf`. O servidor confirma MIME pelo conteúdo e compara a extensão.

O limite é 5 MiB para imagens JPEG/PNG/WebP estático, 16 MiB para áudio e vídeo, 100 MiB para documentos e 100 KiB para sticker WebP estático ou 500 KiB para animado. Stickers devem medir até 512 × 512 pixels. O limite também respeita `MAX_UPLOAD_BYTES`, `upload_max_filesize` e `post_max_size` do PHP.

`Idempotency-Key` é obrigatório: use de 8 a 128 caracteres ASCII (`A-Z`, `a-z`, `0-9`, `.`, `_`, `:`, `-`); UUID v4 é recomendado. Configure `upload_max_filesize` com o limite desejado e `post_max_size` um pouco acima para incluir o overhead multipart (por exemplo, 110 MiB para arquivos de até 100 MiB).

Stickers estáticos e animados em WebP são aceitos diretamente; o app precisa enviar WebP válido com `type=sticker` (estático até 100 KiB; animado até 500 KiB; ambos até 512 × 512). GIF bruto (`image/gif`, `.gif`) não é aceito e não é convertido pelo backend. Para exibição compatível como GIF, converta no app para MP4 H.264/AAC, envie `file` com nome `.mp4` e MIME `video/mp4`, `type=video` e `gif_playback=true`.

Exemplo de envio de imagem:

```bash
curl 'https://zapapi.inf.br/mobile-api/v1/conversations/123-5511999999999/media' \
  -H 'Authorization: Bearer za_<sessão ZapAPI>' \
  -H 'Idempotency-Key: 8c818e66-5673-4a6d-a8e7-7af11cf61670' \
  -F 'file=@foto.jpg;type=image/jpeg' \
  -F 'caption=Segue a foto'
```

Resposta aceita:

```json
{"id":"456789","status":"accepted","type":"image"}
```

`id` é o ID local numérico da mensagem, usado em `GET /mobile-api/v1/conversations/{account_id}-{phone}/messages?after_id=...&ids=...` para polling de status. A resposta não inclui o ID da mídia Meta. Repetir a mesma chave com o mesmo conteúdo devolve a resposta original; a mesma chave com conteúdo diferente retorna `409`. Para uma tentativa cujo resultado ficou incerto, consulte a conversa antes de tentar novamente com uma chave nova. Se a tentativa falhar antes de ser aceita, corrija o problema e use também uma chave nova.

Cada item de `GET /mobile-api/v1/conversations/{account_id}-{phone}/messages` inclui `gif_playback` booleano. Ele é `true` somente quando a mensagem de vídeo foi enviada com essa opção, permitindo ao APK repetir o MP4 como GIF sem receber o payload privado da Meta.
