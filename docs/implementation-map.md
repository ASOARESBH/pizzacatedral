# Mapa de implementação do ERP Pizza Catedral

## Decisão arquitetural

O repositório será evoluído de storefront estático para uma aplicação híbrida hospedável em hospedagem PHP tradicional. O frontend continuará em HTML, CSS e JavaScript Vanilla; o backend será PHP 8.x com PDO; a persistência principal será MySQL/MariaDB, com suporte a SQLite em ambiente local de testes. O site comercial não acessará o banco: consumirá somente `/api/v1/` por HTTPS.

A aplicação será organizada por camadas simples e explícitas: `config/` para ambiente e conexão, `src/` para autenticação, autorização, validação, auditoria, integrações e relatórios, `api/v1/` para o roteador REST, `admin/` para o painel operacional, `database/` para schema e seed, `docs/` para contratos e operação e `tests/` para smoke tests determinísticos. Essa divisão evita um monólito e mantém compatibilidade com cPanel/Apache.

## Contratos principais

| Área | Contrato | Implementação |
| --- | --- | --- |
| Site → ERP | catálogo, áreas, clientes, cupons e pedidos | API REST versionada, API key + bearer token, idempotência por `external_order_id`/`idempotency_key` |
| ERP → Site | alterações de status e catálogo | webhook assinado com HMAC, fila persistida em `webhooks`, retry com backoff exponencial |
| Usuários | acesso ao painel | sessão PHP com cookie seguro, CSRF, RBAC por papel e permissão |
| Dados | fonte única | ERP é a autoridade para catálogo, preço, disponibilidade, taxas e status operacional |
| Observabilidade | diagnóstico e conformidade | `integration_logs`, `audit_logs`, log por módulo/página, respostas JSON padronizadas |
| Operação | cozinha e expedição | painéis filtrados por status, atribuição de entregador e transições controladas |

## Módulos entregues

O painel terá dashboard operacional, pedidos, cozinha, expedição, clientes, catálogo, delivery, estoque, ficha técnica, combos, adicionais, cupons, fidelidade, CRM/marketing, financeiro, relatórios, usuários/permissões, integrações/webhooks, auditoria e configurações. Os módulos compartilham componentes de tabela, formulário, modal, toast, filtros, cards de KPI e exportação CSV.

## Tabelas normalizadas

O schema será criado com as entidades requeridas: `users`, `roles`, `permissions`, `role_permissions`, `user_roles`, `customers`, `customer_addresses`, `categories`, `products`, `product_sizes`, `addons`, `combos`, `combo_items`, `orders`, `order_items`, `order_item_addons`, `payments`, `delivery_areas`, `drivers`, `deliveries`, `ingredients`, `recipes`, `inventory`, `inventory_movements`, `coupons`, `coupon_redemptions`, `loyalty_accounts`, `loyalty_transactions`, `loyalty_rewards`, `marketing_campaigns`, `integration_logs`, `webhooks`, `audit_logs`, `settings` e `cash_closings`.

O pedido preservará os campos operacionais do prompt e os relacionamentos de itens, adicionais, cliente, endereço, pagamento, área e entregador. Valores monetários serão `DECIMAL(12,2)`, datas serão `DATETIME` em UTC e JSON será usado somente para dados naturalmente semiestruturados, como UTM e snapshots de endereço/item.

## Segurança

Todas as consultas usarão prepared statements. A API validará método, autenticação, autorização, payload, tamanho, tipos e idempotência. O painel usará `password_hash`, sessão regenerada após login, CSRF em mutações, escape de saída e headers de segurança. Webhooks aceitarão apenas assinatura HMAC com comparação em tempo constante. Logs redigirão tokens, segredos, senhas, dados completos de cartão e outros dados sensíveis.

## Estratégia de integração

O site atual será mantido como fallback estático, mas `js/script.js` será reescrito para carregar menu e áreas da API quando `window.PIZZA_API_BASE_URL` estiver configurado. O checkout enviará cliente e pedido ao ERP com `Idempotency-Key`, mantendo fallback explícito para WhatsApp quando a API estiver indisponível. A documentação em `docs/pizza-catedral-site-integration.md` descreverá a integração sem acoplamento ao banco.

## Critérios técnicos de aceite

A implementação será considerada pronta quando houver schema e seed reproduzíveis, login com RBAC, dashboard com métricas, CRUDs essenciais, fluxo de pedido completo, API documentada em OpenAPI, webhooks com retry, logs e auditoria, exportação CSV, testes smoke executáveis sem framework e instruções de instalação/deploy. Onde um provedor externo não estiver configurado, o sistema exibirá estado de configuração e manterá adaptadores internos, sem simular pagamentos ou rastreamento GPS.
