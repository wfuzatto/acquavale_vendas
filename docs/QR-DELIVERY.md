# Entrega do QR confirmado

O pagamento grava o pedido na fila. O site não gera mais um QR de acesso com `AQV-...`.
Esse código é somente a referência do ingresso. Um `confirmed` antigo, sem credencial,
também não libera QR. Não usar `hcp_reference` ou `hcp_visitor_id` como conteúdo do QR.

## Fluxo recomendado

1. O serviço **local** consulta `POST api.php?action=sale-next` a cada 2–3 segundos,
   autenticado por Bearer sobre HTTPS, e persiste o pedido localmente antes de processar.
2. Usando `ticket_code` como chave idempotente, cadastra/recupera o visitante no HikCentral,
   configura validade e permissão de acesso e obtém a imagem/conteúdo real do QR.
3. Confere a distribuição da credencial para **todos os leitores destinados ao ingresso**.
   HTTP 200, visitante criado ou foto recebida não são confirmação de acesso.
4. Retorna `sale-ticket-status` com o contrato abaixo. O site salva o QR original.
5. Só depois envia `sale-ack`. O cliente acompanha a liberação por `ticket-delivery.php`.

O site consulta apenas seu próprio banco ao acompanhar a liberação. A chamada lenta
ao HikCentral ocorre no serviço local. Se a rede local estiver indisponível, a tela
permanece em preparação; não existe código provisório. Não é possível garantir entrega
imediata de uma credencial válida sem confirmação do sistema de acesso.

Para o modo de busca local, depois de instalar o worker compatível, configure
`visitor_receiver.transport = 'pull'` em `config.local.php`. Isso desliga o push após
pagamento e no dispatcher de cron, permitindo claim imediato pelo worker. O valor
padrão continua `push` para preservar a instalação existente. O push agora anuncia
`version: 2` e `credential_contract: hikcentral-qr-v1`. Ambos os modos usam o mesmo retorno.
Não deixar push e pull competirem como processamento principal.

## Retorno autenticado obrigatório

`POST api.php?action=sale-ticket-status`, com `Authorization: Bearer <api.key>`:

```json
{
  "consumer": "vale-visitor",
  "order_code": "PED-...",
  "ticket_code": "AQV-...",
  "claim_token": "claim recebido no push ou sale-next",
  "state": "confirmed",
  "hcp_visitor_id": "ID real do visitante",
  "qr_credential": {
    "source": "hikcentral",
    "format": "png_base64",
    "value": "BASE64_DA_IMAGEM_REAL_SEM_PREFIXO_DATA_URI",
    "valid_from": "2030-10-25T00:00:00-03:00",
    "valid_until": "2030-10-27T00:00:00-03:00",
    "devices_confirmed": true,
    "reader_ids": ["ID_REAL_DO_LEITOR"]
  }
}
```

Validade é um intervalo com fim exclusivo: o exemplo atende ingresso de 25 a 26/10.
Use os horários efetivamente autorizados e o fuso correto. A validade não pode exceder
a do ingresso. QR vencido é recusado e ocultado. Aceitam-se `png_base64`, `jpeg_base64`
ou `payload` (texto exato a codificar, somente quando documentado pelo HikCentral).
Não reencodar a string base64 de uma imagem em um novo QR.

`devices_confirmed` é uma declaração do worker confiável baseada na resposta real de
distribuição; o site não consulta os equipamentos para confirmar essa declaração.
`reader_ids` precisa conter todos os leitores exigidos pela configuração local.
Conferir também limites de uso/uma vez por dia: a validação da API AcquaVale não impõe
essas regras automaticamente à catraca que opera pelo HikCentral.

Todos os estados agora exigem o `claim_token` atual. Claim antigo é rejeitado com 409;
confirmação sem QR válido ou sem distribuição é rejeitada com 422. Estados `pending`,
`imported`, `syncing` e `failed` removem a credencial disponível online. Retornos repetidos
com os mesmos dados são seguros. O worker deve enviar atualizações em ordem e nunca
reenviar um estado antigo depois de `confirmed`. Após falha de ACK, consultar `sale-status`
e repetir ACK, sem recriar o visitante. Em recuperação de claim, reutilizar o visitante
persistido por `ticket_code` e devolver o novo claim.

Para QR dinâmico/curto, o worker precisa renovar a credencial e retornar a nova validade
antes de vencer, inclusive depois do ACK. A tela não prolonga validade por conta própria.
Para ingresso impresso, preferir credencial estática suportada pela instalação e válida
no período do ingresso. Uma revogação precisa ser aplicada no HikCentral e reportada
ao site: nenhuma tela consegue garantir detectar mudanças locais que não foram reportadas.

## Interface e implantação

A consulta do comprador exige sessão do pedido e CSRF, sem expor a API key. Respostas
e página do pedido usam `no-store`. O endereço do pedido continua sendo o link privado
de acesso já utilizado pela aplicação. Os QR de pedidos não pagos, bloqueados, usados,
reembolsados, sem confirmação ou vencidos são omitidos da resposta ao comprador.
Cada ingresso é liberado individualmente. A impressão só inclui os liberados.
Falhas de consulta escondem o QR até nova confirmação; a tela verifica a expiração
localmente e acompanha o banco a cada 3–10 segundos, inclusive depois de liberar.

A migração automática `20260928_confirmed_access_qr` adiciona a coluna JSON nullable
`qr_credential`, preservando dados existentes. Não converte ingressos antigos em credenciais.
Pedidos antigos `processed` precisam ser reconciliados pelo worker e ter o QR real retornado
com o claim correspondente; não recriar visitantes nem marcar todos como confirmados.

Implantar site e worker coordenadamente. Um worker antigo que retorna apenas IDs será
recusado e os ingressos permanecerão em preparação. O código do Vale Visitor não foi
localizado neste repositório; sua adaptação e a leitura em equipamento real continuam
necessárias para finalizar a integração. Não foram alteradas configurações de produção.

## Referência HikCentral

A documentação oficial da [OpenAPI V3.1.1](https://enpinfo.hikvision.com/hkwsen/unzip/20260723200832_95640_doc/index.html)
lista `POST /artemis/api/visitor/v1/visitor/qr/get` e
`POST /artemis/api/visitor/v1/person/ID/elementDownloadDetail`.
Verificar os contratos e suporte na versão instalada antes de usá-los; não são endpoints
implementados pelo site. O adaptador local existente deve fazer a autenticação HikCentral.

Testes locais isolados: `php tests/ticket_delivery_test.php` e
`node tests/ticket_delivery_ui_test.js`. Para homologar: venda sintética → importação →
distribuição pendente (sem QR) → distribuição confirmada (QR real) → leitura na catraca;
depois repetir retorno, simular falta de rede, expiração, revogação e reembolso.
