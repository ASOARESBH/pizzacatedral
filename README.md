# Pizza Catedral ERP Delivery

ERP operacional modular para a Pizza Catedral, preparado para receber pedidos do site exclusivamente por API REST. O projeto combina PHP 8.x, PDO, MySQL/MariaDB em produção, SQLite para desenvolvimento local e frontend em HTML, CSS e JavaScript Vanilla.

> O ERP é a fonte única dos dados operacionais. O site é o canal comercial e não possui acesso direto ao banco.

## Estrutura

| Pasta | Responsabilidade |
| --- | --- |
| `api/v1/` | Roteador REST versionado, autenticação e contratos públicos |
| `src/` | Bootstrap, ambiente, banco, sessões, CSRF, RBAC, rate limit, auditoria e logs |
| `database/` | Schemas MySQL/SQLite e instalador/seed |
| `admin/` | Painel de operação em Vanilla JS |
| `assets/` | CSS e JavaScript compartilhados do painel |
| `scripts/` | Worker de webhooks e rotina de backup |
| `docs/` | OpenAPI, integração com o site e mapa de implementação |
| `tests/` | Smoke test de API e fluxo de pedido |
| `storage/` | Logs, backups e banco SQLite local; dados são ignorados pelo Git |

## Instalação local

```bash
cp .env.example .env
php database/install.php
php -S 127.0.0.1:8080 -t .
```

A loja fica em `http://127.0.0.1:8080/` e o painel em `http://127.0.0.1:8080/admin/`. O seed cria um usuário de desenvolvimento `admin@pizzacatedral.com.br` com a senha temporária `admin123`. **Troque a senha e todos os segredos antes de qualquer uso real.**

Para validar a instalação:

```bash
./tests/smoke.sh
php -l api/v1/index.php
node --check js/script.js
node --check assets/js/admin.js
```

## API

O contrato completo está em [`docs/openapi.yaml`](docs/openapi.yaml). A API aceita `X-API-Key` ou `Authorization: Bearer ...` para integrações servidor-servidor. O site usa `X-Site-Token` para mutações públicas limitadas. Leituras de catálogo podem ser públicas quando `API_PUBLIC_READ=true`, com rate limit e CORS.

Endpoints essenciais:

```text
GET  /api/v1/menu
GET  /api/v1/products
GET  /api/v1/categories
GET  /api/v1/addons
GET  /api/v1/combos
GET  /api/v1/settings
GET  /api/v1/delivery-areas
POST /api/v1/orders
GET  /api/v1/orders/{id}
POST /api/v1/orders/{id}/cancel
POST /api/v1/orders/{id}/status
POST /api/v1/customers
GET  /api/v1/customers/{id}
GET  /api/v1/customers/{id}/loyalty
POST /api/v1/coupons/validate
POST /api/v1/delivery
```

## Operação e automação

O painel contém visão geral, pedidos, cozinha, expedição, produtos, categorias, adicionais, combos, delivery, entregadores, clientes, estoque/ficha, cupons, fidelidade, marketing, financeiro, relatórios, auditoria e integrações. Cada módulo registra eventos de diagnóstico no navegador; as mutações importantes gravam auditoria com usuário, IP, antes e depois.

Configure os jobs abaixo no cron do servidor:

```cron
*/2 * * * * /usr/bin/php /caminho/pizzacatedral/scripts/process-webhooks.php >> /caminho/pizzacatedral/storage/logs/cron.log 2>&1
15 3 * * * /usr/bin/php /caminho/pizzacatedral/scripts/backup.php >> /caminho/pizzacatedral/storage/logs/backup.log 2>&1
```

O worker faz retry com backoff exponencial, limite de cinco tentativas e registro em `integration_logs`. O backup mantém a quantidade definida por `BACKUP_RETENTION`.

## Deploy em hospedagem PHP/cPanel

Crie um banco MySQL/MariaDB isolado, importe [`database/schema.sql`](database/schema.sql), configure `.env` fora de qualquer área pública quando possível e aponte o document root para o projeto. Habilite HTTPS, mod_rewrite e PHP 8.x com PDO MySQL. O `.htaccess` bloqueia `src/`, `database/`, `storage/`, `.env`, SQLite e logs.

Separe valores para `development`, `staging` e `production`; nunca copie credenciais produtivas para desenvolvimento. Após o primeiro login, altere senha, API keys e segredo HMAC. Faça um teste de restauração do backup, verifique permissões de escrita em `storage/` e valide os webhooks com assinatura real.

## Segurança implementada

As consultas utilizam prepared statements, os valores oficiais são recalculados no servidor, sessões usam cookie HttpOnly/SameSite, mutações do painel exigem CSRF, o painel usa RBAC, a API aplica rate limit, webhooks usam HMAC, logs redigem segredos e dados de cartão e o sistema não armazena dados completos de cartão.

## Integração do site

Leia [`docs/pizza-catedral-site-integration.md`](docs/pizza-catedral-site-integration.md) para configurar catálogo, pedidos, clientes, UTM, delivery, cupons, idempotência, eventos de status e fallback comercial.
