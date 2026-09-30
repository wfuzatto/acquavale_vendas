# Alinhamento loja, Vale Visitor e HikCentral — 24/09/2026

## Publicação online

O pacote contém alterações de código. Extrair na raiz da aplicação, preservando
as pastas `app`, `config` e `public_html`. Não substituir `config/config.local.php`
nem `storage`; eles contêm a configuração e os arquivos reais da instalação.
Fazer backup dos arquivos correspondentes antes da substituição e invalidar o
OPcache/reiniciar o PHP pelo painel após publicar.

Manter a URL pública configurada com HTTPS e o caminho
`/sites/acquavale/public_html`. A chave da API deve corresponder à configuração
local do integrador. Não colocar chaves no JavaScript.

O banco configurado no checkout deste computador é remoto: alterações nele
afetam a loja real. Este pacote não executa migração ou alteração de vendas.

## Comportamento

- Pagamento responde ao cliente antes do envio ao integrador em PHP-FPM;
  sem FPM, o pedido permanece na fila durável para o consumidor local/cron.
- A tela de ingressos consulta o andamento a cada 5 segundos, por até 10 minutos,
  sem bloquear a compra. Falhas de comunicação preservam a tela atual.
- O código AQV identifica o ingresso. O QR exibido para acesso é a imagem oficial
  retornada pelo HikCentral, após confirmação de entrega; não é gerado a partir
  do código AQV. A imagem depende do callback do integrador atualizado.
- O retorno da compra distingue pagamento de preparação dos ingressos.
- O endpoint `sale-next` inclui os mesmos dados de reserva enviados pelo push.

## Operação local aplicada

A tarefa `ValeVisitor-AcquaValeSync` executa
`C:\xampp\php\php-win.exe C:\xampp\htdocs\visitor\acquavale_worker.php --watch`.
Consulta a loja, processa a fila e espera 5 segundos entre ciclos. Falhas de
cadastro são tentadas novamente após pelo menos 1 minuto. A duração das chamadas
de rede soma-se a esse intervalo; não há garantia de latência zero.

A tarefa atual usa a sessão interativa do usuário. Manter o computador ligado,
conectado e o usuário autenticado. Para operação após logout, provisionar uma
conta de serviço e reinstalar a tarefa com esse contexto no Windows.

O push de entrada no endereço público do servidor local ainda depende da
correção do certificado TLS desse endereço. O consumidor local consulta a loja
por HTTPS para recuperar vendas, sem desabilitar validação de certificados.

## Diagnóstico e correção de dados

Na página local `visitor/acquavale_imports.php`, cada ingresso pendente permite
enviar uma foto corrigida. A foto fica em armazenamento privado, é convertida
para JPEG, orientada conforme a câmera, limitada a 1280 pixels/200 KB e enviada
à reserva existente. Dados pessoais, datas e identificadores da reserva são
preservados; esse procedimento não realiza check-in. Uma nova coluna local
`hcp_photo_update_pending` mantém o reenvio pendente até a resposta do HikCentral.
Os originais são preservados. Fotos sem rosto ou inadequadas continuam sujeitas
à recusa das catracas mesmo com formato e tamanho corretos.

A consulta de entrega registra o retorno individual de todas as catracas,
separando face e credenciais. O erro de reaplicação não oculta esse diagnóstico.
Pedido só recebe ACK depois das confirmações de todos os ingressos e do envio
dessas confirmações à loja.

No teste real desta data, quatro pedidos permaneceram pendentes: uma foto
ausente (HTTP 404), um documento em conflito e duas fotos recusadas pelas sete
catracas. A substituição dessas fotos e a resolução do conflito dependem dos
dados corretos do visitante. Não foram canceladas reservas nem abertas catracas.

## Verificação

Executar `php scripts/test_delivery_report.php` e
`php scripts/test_acquavale_import.php` na pasta `visitor`.
O segundo teste usa registros isolados e remove apenas esses registros.
`php scripts/test_photo_queue.php` verifica o upload HTTP e o enfileiramento
da foto em registros isolados, com o consumidor bloqueado durante o teste;
nenhuma foto fictícia desse teste é enviada ao HikCentral.
Consultar `visitor/storage/logs/acquavale-worker-last.json` para horário do ciclo,
modo de execução e quantidades pendentes; ciclo sem trabalho não significa
ausência de pendências.

Após publicar, abrir um pedido pago e conferir que as pendências aparecem na
loja. Com uma foto válida, acompanhar até face/credencial confirmadas em todas
as catracas e ACK online. Validar uma passagem física acompanhada pelo operador
para comprovar funcionamento dos leitores e do mecanismo das catracas.
