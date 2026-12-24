# Agente de WhatsApp (Minasbyte) via MCP

A loja expõe um servidor MCP. O agente do hub consulta o cardápio, calcula a entrega, cria o pedido e gera o Pix pelas mesmas regras do checkout do site (`store_checkout`). Tudo é configurado em **Integrações → Agente de WhatsApp (Minasbyte)**.

## Ligar

1. No painel, em Integrações, clique em **Criar conexão e gerar token**. O token (`mcp_<loja>_...`) aparece uma única vez.
2. Clique em **Testar conexão**.
3. No Minasbyte, crie a Conexão MCP com a URL exibida no painel (`https://<domínio>/api/v1/index.php?route=mcp`; `/api/v1/mcp` também funciona), transporte Streamable HTTP e o token.
4. Faça um pedido de teste pelo WhatsApp e confira em Pedidos, filtro **WhatsApp**.

Autenticação: `Authorization: Bearer <token>`. Também são aceitos `X-API-Key` e `X-MCP-Token`. O token define a loja; não há parâmetro de loja.

As tabelas (`mcp_clients`, `mcp_sessions`, `mcp_orders`, `mcp_customer_codes`) são criadas sozinhas no primeiro uso.

## Protocolo

JSON-RPC por POST, sem sessão no servidor e sem canal GET (405). Versões: `2026-07-28` (`server/discover`) e, com `initialize`, `2025-11-25`, `2025-06-18`, `2025-03-26` e `2024-11-05`.

## Ferramentas

| Ferramenta | Uso |
| --- | --- |
| `loja.status` | Aberta ou fechada, próximo horário, formas de pagamento |
| `cliente.reconhecer` | Busca pelo telefone ou pelo código de 4 dígitos com o nome |
| `cliente.cadastrar` | Cria ou atualiza o cliente, com consentimento |
| `cardapio.listar` | Produtos, tamanhos, preços, bordas e combos |
| `entrega.cotar` | Taxa, prazo e total |
| `cupom.validar` | Confere o cupom |
| `pedido.criar` | Cria o pedido; exige `confirmado: true` e `idempotency_key` |
| `pedido.status` | Situação do pedido da conversa |
| `pedido.cancelar` | Cancela, até o status configurado |

O argumento `conversa` identifica a conversa. Se o hub enviar os cabeçalhos `X-Minasbyte-Conversation-Id` e `X-Minasbyte-Contact-Phone` (nomes ajustáveis no painel), eles valem mais que os argumentos. Se o hub não aceitar ponto no nome das ferramentas, marque **Nomes de ferramenta sem ponto**; as duas formas são sempre aceitas na chamada.

## Regras

- Telefone vindo do cabeçalho do hub é confiável. Telefone digitado mostra só o primeiro nome e endereços mascarados.
- Repetir a mesma `idempotency_key`, ou reenviar o mesmo pedido em até 2 minutos, devolve o pedido já criado.
- O cancelamento pelo agente vale, por padrão, só enquanto o pedido está Recebido. Pedido com pagamento online aprovado nunca é cancelado pelo agente.
- O Pix exige um e-mail do pagador. Sem o do cliente, usa o e-mail configurado ou `pedido-<código>@<domínio>`.
- Se o Mercado Pago falhar, o pedido é criado mesmo assim. Repetir `pedido.criar` com a mesma chave e outra forma troca para pagamento na entrega.
- Padrão de 60 chamadas por minuto por conexão. Cinco falhas internas em 60 segundos pausam a conexão por um minuto.

## Erros

Erro de negócio volta como resultado com `isError: true`, texto para o cliente e `structuredContent.error_code`: `RATE_LIMITED`, `CIRCUIT_OPEN`, `STORE_CLOSED`, `OUT_OF_AREA`, `BELOW_MINIMUM`, `INVALID_ARGS`, `NOT_FOUND`, `CANCEL_NOT_ALLOWED`, `TENANT_MISMATCH` ou `INTERNAL`. Token inválido responde HTTP 401.

## Avisos automáticos

O MCP não permite que a loja inicie a conversa. Com **Enviar avisos ao hub** ligado, a loja faz POST na URL informada quando o Pix é aprovado (`payment.approved`) e quando o pedido fica pronto (`order.ready`), sai (`order.out-for-delivery`), é entregue (`order.delivered`) ou cancelado (`order.cancelled`):

```json
{
  "event": "order.ready",
  "conversa": "wa:ev52:5531999990000",
  "telefone": "5531999990000",
  "nome": "Marina",
  "pedido": 12,
  "codigo": "6988329E",
  "status": "ready",
  "texto": "Seu pedido #12 ficou pronto e sai para entrega em instantes.",
  "link": "https://pizzacatedral.com.br/?pedido=6988329E",
  "enviado_em": "2026-12-24T23:19:00+00:00"
}
```

Cabeçalhos: `X-Webhook-Event`, `X-Webhook-Id`, `X-Webhook-Signature` (HMAC-SHA256 do corpo com o segredo de webhook da loja) e, se configurado, `Authorization: Bearer <token do hub>`. O envio é imediato; se falhar, o worker do cron repete, com 5 tentativas no total.

## A confirmar com o Minasbyte

1. Quais cabeçalhos o hub envia com o ID da conversa e o telefone do contato?
2. O telefone chega completo ao agente ou mascarado?
3. O hub aceita ponto no nome das ferramentas?
4. Existe um endereço para receber os avisos e enviar a mensagem ao cliente?
5. O hub mostra a imagem do QR Code devolvida pela ferramenta?
