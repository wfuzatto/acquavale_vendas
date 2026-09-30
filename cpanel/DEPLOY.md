# Deploy no cPanel / HostGator

Este projeto foi estruturado para **PHP + MySQL nativos**, sem Docker e sem Composer obrigatório.

## Estrutura recomendada

Envie ou clone o repositório para uma pasta da sua conta, por exemplo:

```
/home/SEU_USUARIO/acquavale_vendas/
├── app/
├── config/
├── database/
├── storage/
└── public_html/   <- DocumentRoot do domínio/subdomínio
```

A recomendação é que somente a pasta `public_html/` seja acessível pela web. `config/` contém a senha do banco e `storage/private/visitors/` contém as fotos de identificação.

## 1. PHP

No MultiPHP Manager do cPanel selecione PHP 8.2 ou superior para o domínio do sistema.

Extensões necessárias:
- PDO
- pdo_mysql
- fileinfo
- json
- session

Ative **PHP-FPM** para o domínio de vendas no cPanel. Após registrar o pagamento, PHP-FPM envia o redirecionamento ao cliente e inicia imediatamente o webhook para o Vale Visitor. Assim o cliente segue para os QR Codes sem aguardar o sistema de catracas. Mantenha o cron ativo para repetir envios pendentes ou recuperar pedidos quando o serviço estiver indisponível.

Sem PHP-FPM, o envio imediato é omitido para preservar a resposta rápida; o próximo envio depende do cron, que roda a cada minuto quando configurado. Confirme que PHP-FPM está ativado para o domínio usado pelos clientes.

## 2. MySQL

No cPanel:
1. Crie um banco MySQL.
2. Crie um usuário MySQL.
3. Vincule o usuário ao banco.
4. Conceda todos os privilégios ao usuário nesse banco.

Não é necessário importar SQL manualmente se você usar o instalador.

Todas as tabelas criadas por este projeto usam o prefixo `acquavale_vendas_` (por exemplo, `acquavale_vendas_products` e `acquavale_vendas_orders`). Isso permite compartilhar o mesmo banco com outras aplicações sem colisão de nomes.

## 3. DocumentRoot

Aponte o domínio ou subdomínio usado para vendas para:

`/home/SEU_USUARIO/acquavale_vendas/public_html`

Exemplo recomendado: `ingressos.acquavale.com.br`.

Se o cPanel usar outro caminho para a conta, mantenha a mesma lógica: o DocumentRoot deve terminar na pasta `public_html` deste projeto.

## 4. Instalador

Abra:

`https://SEU_DOMINIO/install.php`

Informe banco, usuário, senha MySQL e crie a conta administrativa.

Defina `app.url` com a origem HTTPS e o caminho público corretos (por exemplo, `https://exemplo.com.br/sites/acquavale/public_html`) e mantenha `app.session_secure` como `true`. O bootstrap redireciona o domínio público de HTTP para HTTPS antes de abrir a sessão; `localhost` continua disponível para desenvolvimento.

O instalador:
- testa os requisitos PHP;
- conecta ao banco já criado pelo cPanel;
- cria as tabelas;
- cadastra os produtos iniciais;
- cria `config/config.local.php` fora do DocumentRoot;
- gera uma API key aleatória;
- cria `storage/install.lock` para impedir reinstalação.

## 5. Permissões

Normalmente as permissões padrão do cPanel bastam. Se necessário:
- diretórios: 750 ou 755;
- arquivos PHP privados: 640 ou 644;
- `config/` e `storage/` precisam ser graváveis pelo PHP durante a instalação.

Evite 777.

## 6. Depois da instalação

Teste:
- Loja: `/`
- Administração: `/admin.php`
- Validador: `/validator.php`
- API health: `/api.php?action=health` com Bearer API key.

A API key fica em `config/config.local.php`.

## Atualização via Git

O arquivo `config/config.local.php`, o lock de instalação e as fotos não entram no Git. Assim é possível atualizar o código sem sobrescrever senha do banco, credenciais da API ou imagens dos visitantes.


## 7. Validação de reserva

A compra começa no **Passo 0 - Reserva**.

### Provedor padrão: Expresso

Produção deve usar, por padrão, a mesma consulta de detalhes de reserva que já funciona na instalação local:

1. POST JSON em `https://vale.expresso.app/api/obter_token`;
2. recebe um token válido;
3. POST JSON em `https://vale.expresso.app/api/reserva`;
4. envia `token` + `numero_reserva`;
5. somente após a reserva ser validada o sistema libera a compra;
6. antes de criar o pedido, a reserva é consultada novamente no servidor.

Instalações novas devem selecionar **Expresso (recomendado)** no instalador e informar CPF/senha da API.

Configuração:

```php
'reservation' => [
    'provider' => 'expresso',
],
'expresso' => [
    'token_url' => 'https://vale.expresso.app/api/obter_token',
    'reservation_url' => 'https://vale.expresso.app/api/reserva',
    'cpf' => 'SEU_CPF_EXPRESSO',
    'password' => 'SUA_SENHA_EXPRESSO',
    'timeout_seconds' => 20,
],
```

### Backend iPlate opcional

O backend iPlate continua disponível como alternativa:

```php
'reservation' => [
    'provider' => 'iplate',
],
'iplate' => [
    'server_url' => 'https://SERVIDOR/iplate/backend/api/vehicle-entry-create.php',
    'username' => 'USUARIO_IPLATE',
    'password' => 'SENHA_IPLATE',
    'timeout_seconds' => 20,
],
```

O endereço informado precisa realmente publicar `login.php` e `reservation-search.php`.
Um HTTP 404 nesses endpoints significa que o caminho do backend iPlate não existe naquele servidor.

### Atualização de instalações antigas

Se `reservation.provider` não existir, o AcquaVale tenta automaticamente:

1. Expresso, quando `expresso.cpf` (ou o legado `expresso.user`) e `expresso.password` estão configurados;
2. iPlate, somente quando Expresso não está configurado.

Para evitar qualquer ambiguidade em produção, defina explicitamente:

```php
'reservation' => ['provider' => 'expresso'],
```

As credenciais ficam somente em `config/config.local.php` e nunca devem ser versionadas.


## 8. Vale Visitor local / HikCentral

Depois que o pagamento é aprovado, o AcquaVale Vendas tenta enviar a venda para o Vale Visitor local.

Configure em `config/config.local.php`:

```php
'visitor_receiver' => [
    'url' => 'https://SEU-ENDERECO-PUBLICO:8443/acquavale_receive.php',
    'shared_secret' => 'MESMA_CHAVE_HMAC_DO_VALE_VISITOR',
    'consumer' => 'vale-visitor',
    'tls_verify' => true,
],
```

O certificado do receiver precisa ser válido para o hostname configurado, apresentar a cadeia completa e usar uma chave aceita pelo OpenSSL atual (RSA de pelo menos 2048 bits ou ECDSA equivalente). Mantenha `tls_verify` habilitado; não use HTTPS com certificado fraco ou autoassinado.

O pull de contingência autentica em `api.php` com `Authorization: Bearer ...`. A chave em `visitor/config.local.php` (`VALE_AQV_API_KEY`) precisa ser exatamente igual a `api.key` do **servidor de vendas online**. Pedidos pagos cujo push falhou ficam em `error` e passam a ser elegíveis para `sale-next`, permitindo que o worker local os recupere assim que a chave estiver correta.

A entrega usa:
- JSON por HTTPS;
- `X-AQV-Timestamp`;
- `X-AQV-Delivery-Id`;
- `X-AQV-Signature: sha256=...`.

Se o Vale Visitor estiver offline, o pagamento não é revertido. A falha do push fica registrada como `error`, estado que o worker local também pode buscar em `sale-next`; o cron repete tentativas do push após o intervalo de claim:

```bash
php /home/SEU_USUARIO/acquavale_vendas/scripts/dispatch_visitor.php
```

Cadastre esse comando no Cron Jobs do cPanel, idealmente a cada minuto.

O Vale Visitor faz o processamento HikCentral em segundo plano e devolve:
1. `sale-ticket-status=imported/syncing/confirmed/failed`;
2. `sale-ack` somente quando todos os tickets do pedido estiverem confirmados nas catracas.

Para produção, use HTTPS. Não publique o HikCentral diretamente na internet.
