# Pagamento rapido e envio da integracao

## Alteracao

Ao confirmar o pagamento, o pedido e os ingressos ativos sao primeiro gravados no MySQL. PHP-FPM envia o redirecionamento ao cliente para a pagina de QR Codes e inicia o envio para o Vale Visitor em seguida, dentro do mesmo processo. O comprador nao aguarda a resposta do sistema de catracas. O envio continua imediato; a interface deixa de depender dele.

Se o Vale Visitor estiver indisponivel, o pedido permanece na fila persistida e o cron configurado em `cpanel/DEPLOY.md` pode repeti-lo. Em servidores sem PHP-FPM o pedido permanece na fila, e a proxima tentativa ocorre pelo cron.

## Evidencia

O fluxo com Playwright foi medido em 24/09/2026. A simulacao da aprovacao do pagamento demorou 3,43 s do clique ate a pagina final. A requisicao POST esperou 3,18 s pela resposta do servidor, proximo do limite de conexao de 3 s configurado no cURL usado para entregar a venda ao Vale Visitor. Recarregamentos posteriores da pagina levaram entre 0,11 e 0,19 s. O fluxo gerou e mostrou o QR Code.

A estimativa de 22,31 s entre o resumo e o pagamento contabilizava toda a operacao do clique do Playwright. O registro HTTP aponta aproximadamente 0,22 s do envio do formulario ao primeiro byte e 0,09 s ate o primeiro byte da pagina de destino. Portanto, nao atribuir os 22 s ao servidor ou ao cliente: a medicao original nao separou o tempo anterior ao envio HTTP.

Nao se inspecionaram os logs do servidor publicado nem se mediu o fluxo de novo com esta alteracao. Confirmar o comportamento em producao exige PHP-FPM ativado no cPanel e implantacao deste commit. O cron deve continuar configurado para recuperar envios pendentes.
