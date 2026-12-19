# Integração do site Pizza Catedral com o ERP

## Princípio de fonte única

O site `pizzacatedral.com.br` é a interface comercial. O ERP é a fonte oficial para produtos, tamanhos, preços, disponibilidade, combos, adicionais, áreas, taxas e status de pedidos. O site não acessa o banco do ERP e não deve duplicar regras de cálculo.

## Loja própria (página inicial)

A página inicial deste repositório já é a loja virtual e conversa com o ERP pelas rotas públicas `store/bootstrap`, `store/checkout` e `store/track/{codigo}`, no mesmo domínio, sem token no navegador. As seções abaixo valem para canais externos (outro site, app, marketplace) que precisem criar pedidos via API.

## Configuração

No ambiente do ERP, defina `ERP_API_KEY`, `ERP_API_TOKEN`, `ERP_WEBHOOK_SECRET`, `SITE_PUBLIC_TOKEN`, `SITE_ORIGIN` e `SITE_WEBHOOK_URL` em `.env`. O token público do site deve ser restrito a chamadas do frontend e nunca deve ser confundido com o segredo HMAC ou com a chave administrativa. Em produção, use HTTPS e valores diferentes dos ambientes de desenvolvimento e staging.

O frontend aceita `window.PIZZA_API_BASE_URL` para apontar para a API e `window.PIZZA_SITE_TOKEN` para chamadas de mutação feitas pelo site. Leituras públicas podem permanecer habilitadas por `API_PUBLIC_READ=true`, sempre protegidas por rate limit e CORS configurado.

## Catálogo consumido pelo site

| Método | Endpoint | Uso |
| --- | --- | --- |
| GET | `/api/v1/menu` | Atalho para o cardápio publicado |
| GET | `/api/v1/products` | Produtos ativos, tamanhos e preços oficiais |
| GET | `/api/v1/categories` | Categorias ativas |
| GET | `/api/v1/addons` | Bordas, ingredientes, bebidas e extras |
| GET | `/api/v1/combos` | Combos válidos |
| GET | `/api/v1/delivery-areas` | Áreas, taxas, mínimos e prazos |

Toda resposta segue o envelope `{ success, data, request_id }`. Erros seguem `{ success: false, error: { message, details }, request_id }`.

## Criação de pedido

O site envia `POST /api/v1/orders` com `X-Site-Token` e um `Idempotency-Key` único. O mesmo valor também pode ser enviado no corpo como `idempotency_key`. O ERP recalcula os preços a partir de `product_id` e `size_id`; valores exibidos pelo navegador nunca são considerados fonte de verdade.

```json
{
  "external_order_id": "site-2026-000123",
  "idempotency_key": "site-2026-000123-attempt-1",
  "customer": {
    "name": "Cliente Pizza",
    "phone": "31999990000",
    "email": "cliente@example.com"
  },
  "items": [
    {"product_id": 1, "size_id": 3, "quantity": 1, "addons": []}
  ],
  "payment_method": "pix",
  "delivery_address": {
    "street": "Rua Exemplo, 10",
    "neighborhood": "Centro",
    "city": "Belo Horizonte",
    "state": "MG",
    "cep": "30100-000"
  },
  "source": "site",
  "utm": {"source": "google", "medium": "cpc", "campaign": "inverno"}
}
```

O retorno `201` contém o identificador oficial e os totais calculados pelo ERP. Se o mesmo identificador externo ou chave idempotente for reenviado, o retorno permanece bem-sucedido e informa `duplicate: true`, sem criar pedido duplicado.

## Verificação de delivery e cupons

Antes do checkout, o site pode chamar `POST /api/v1/delivery` com `cep`, `neighborhood` e `subtotal`. O ERP informa área, taxa, pedido mínimo e janela estimada. O cupom é validado com `POST /api/v1/coupons/validate`; o site não deve aplicar percentual localmente.

## Status e webhooks

O ERP publica os eventos `order.confirmed`, `order.preparing`, `order.ready`, `order.out-for-delivery`, `order.delivered` e `order.cancelled`. Cada entrega possui `X-Webhook-Event` e `X-Webhook-Signature`, calculado como `HMAC-SHA256(raw_body, ERP_WEBHOOK_SECRET)`. O receptor deve responder com `2xx` somente após persistir o evento ou tratá-lo de forma idempotente.

Falhas são persistidas em `webhooks` e `integration_logs`. O worker `php scripts/process-webhooks.php` tenta no máximo cinco vezes, registrando cada tentativa e usando backoff exponencial. Se o endpoint do site não estiver configurado, o evento fica `skipped` e não vaza payload sensível.

## Fallback comercial

Se o ERP estiver indisponível no checkout, o storefront abre o WhatsApp da loja com os dados essenciais do pedido. Esse comportamento é somente contingência comercial; o pedido deve ser conferido e lançado no ERP pela operação, evitando que o WhatsApp se torne uma segunda fonte oficial.

## Checklist de produção

1. Criar banco separado para desenvolvimento, staging e produção.
2. Executar o schema adequado ao driver e remover a senha padrão `admin123`.
3. Configurar HTTPS, CORS por origem exata, tokens fortes e permissões mínimas.
4. Apontar o cron para `scripts/process-webhooks.php` e `scripts/backup.php`.
5. Testar idempotência, assinatura HMAC, rate limit, status, backup e restauração antes de publicar.
