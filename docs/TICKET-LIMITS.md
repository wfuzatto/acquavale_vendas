# Limites de ingressos e hóspedes

## Regra

O orçamento de acesso é `hóspedes × diárias ainda disponíveis`. O consumo é a
soma de `quantidade × validade em dias` de todos os ingressos. Adicionais sem
visitante, como locker, não consomem esse orçamento. O dia do check-out permanece
excluído; esta alteração não autoriza datas passadas nem amplia a hospedagem.

Na vitrine, cada hóspede escolhe uma única opção cadastrada em um carrossel de
cards. Selecionar outro ingresso substitui o anterior; o próprio card marca a
seleção. Opções com validade maior que a estadia ficam bloqueadas.
Adicionais como locker ficam em uma seção global ao final e não consomem diárias.

Para uma reserva com 2 hóspedes e 2 noites, cada pessoa pode escolher um
ingresso com validade de até 2 dias; a reserva inteira fica limitada a
4 dias-pessoa. Se a reserva tiver 3 noites, um ingresso de 4 dias aparece
desabilitado e, ao clicar, informa que o período da reserva é menor que o ingresso.

A soma de duração e preço é recalculada com os produtos selecionados. A
validação verifica o saldo individual e o saldo total; nenhum cartão permite
informar quantidades livres. O locker é adicional, aparece uma única vez ao
final como opção global e não consome dias-pessoa.

## Hóspedes e datas

Cada ingresso tem produto e data próprios e é vinculado a um dos cadastros de
hóspedes da reserva. O mesmo hóspede pode usar ingressos em datas diferentes;
datas sobrepostas para a mesma pessoa são recusadas.
O servidor identifica hóspedes pelo tipo e número normalizado do documento.
Não aceita mais documentos distintos do que hóspedes, nem datas sobrepostas
para o mesmo documento. Todos os produtos/quantidades atribuídos devem coincidir
exatamente com o carrinho, usando preços e durações do banco (nunca do navegador).

Essa verificação não comprova que um documento pertence à lista nominal do hotel:
o endpoint Expresso atual não fornece essa lista completa. A contagem autoritativa
continua sendo a enviada pela API; não é substituída por uma quantidade presumida.

## Pedidos anteriores e simultâneos

`ReservationQuotaService` consulta ingressos de pedidos `paid` e `pending_payment`
da mesma reserva, por código canônico ou ID. Somente os dias que coincidem com o
período ainda disponível consomem o saldo novo. Ingressos cancelados e pedidos
cancelados/reembolsados não consomem saldo. Documentos anteriores continuam
identificando os hóspedes da mesma reserva.

A criação do pedido usa `GET_LOCK` no MySQL/MariaDB por reserva, antes de abrir
a transação, e verifica novamente o histórico sob o bloqueio. A liberação ocorre
em `finally`, inclusive em erro. Falha/timeout ao adquirir o bloqueio impede a
compra. Pedidos cancelados/reembolsados não podem ser reativados pelo pagamento
simulado. Nenhuma tabela nova é necessária para este controle.

**Pedidos aguardando pagamento retêm o saldo.** Não há expiração automática nova
nesta alteração. A operação deve cancelar pedidos abandonados pelo fluxo
administrativo autorizado antes de liberar novamente o saldo; não remover registros
diretamente nem presumir pagamento expirado por tempo decorrido.

## Publicação (arquivos devem ir juntos)

- `app/helpers.php`
- `app/OrderService.php`
- `app/ReservationQuotaService.php` (novo)
- `public_html/reservation.php`
- `public_html/index.php`
- `public_html/assets/js/app.js`
- `public_html/assets/js/reservation-policy.js` (novo)
- `public_html/assets/css/wizard.css`

A página envia `Cache-Control: no-store` e usa a data de modificação dos assets
como versão. Isso evita manter o JavaScript antigo após a publicação. Caso a
hospedagem use OPcache sem revalidação, também é necessário recarregar o PHP pelo
painel da hospedagem. Não é preciso alterar o esquema para este ajuste de limites.

## Verificação

- `php tests/reservation_cart_limit_test.php`
- `php tests/reservation_quota_test.php`
- `php tests/order_quota_integration_test.php`
- `node tests/reservation_summary_ui_test.js`
- `node tests/reservation_policy_test.js`

O teste de `OrderService` usa o serviço real com SQLite e armazenamento temporário;
simula somente autenticação da reserva, uploads HTTP e locks MySQL. Testa gravação
de uma combinação de 2 ingressos de 1 dia e 1 de 2 dias com 2 hóspedes/fotos,
total, rollback/rejeição da segunda compra e também 2 ingressos de 2 dias,
saldo de pendentes e liberação por cancelamento. Não substitui um teste concorrente
com o MySQL da hospedagem. A configuração local/serviços reais não são usados.

Para conferir o layout real com dados sintéticos, defina `AQV_UI_FIXTURE=1` e
execute `php -S 127.0.0.1:18089 -t public_html tests/fixtures/purchase-ui.php`.
Esse fixture só funciona no servidor CLI e em loopback; bloqueia POST/vendas.
