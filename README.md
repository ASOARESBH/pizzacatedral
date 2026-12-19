# Pizza Catedral — Loja virtual + ERP Delivery

Sistema de e-commerce da Pizza Catedral no modelo "site + painel" (como o WordPress): a **loja** é a página inicial pública e o **painel administrativo** fica num endereço separado, com login. Tudo roda em PHP 8 + PDO (MySQL/MariaDB em produção, SQLite no desenvolvimento) e HTML/CSS/JavaScript puro, sem framework, em hospedagem cPanel comum.

| Endereço | O que é |
| --- | --- |
| `https://pizzacatedral.com.br/` | Loja virtual: cardápio, carrinho, meio a meio, entrega/retirada, pagamento e acompanhamento do pedido |
| `https://pizzacatedral.com.br/painel/` | Painel administrativo (login). `/admin` e `/wp-admin` redirecionam para cá |
| `https://pizzacatedral.com.br/cardapio.html` | Link antigo do cardápio — redireciona para a loja |
| `https://pizzacatedral.com.br/?pedido=CODIGO` | Página de acompanhamento do pedido |

A loja não tem link para o painel e o painel não é indexado pelo Google (`robots.txt` + `X-Robots-Tag`).

## Como funciona a loja

1. O cliente escolhe o tamanho (P/M/G), inteira ou **meio a meio** (cobra o maior preço entre os dois sabores) e adiciona ao carrinho.
2. Na finalização informa nome, WhatsApp, entrega (bairro, rua, número…) ou retirada, forma de pagamento (Pix, cartão ou dinheiro com troco), cupom e observações.
3. O servidor recalcula tudo: preço oficial de cada item, taxa do bairro (cadastrada em *Áreas de delivery*), pedido mínimo e cupom. Valores enviados pelo navegador são ignorados.
4. O pedido entra no painel como **Recebido**, com aviso sonoro. O cliente recebe número e código, acompanha o status na loja e pode mandar o comprovante pelo WhatsApp.
5. Se a API estiver fora do ar, a loja mostra o cardápio de contingência e envia o pedido direto pelo WhatsApp da loja.

## O que se gerencia no painel

| Módulo | Uso |
| --- | --- |
| **Cardápio e preços** | Produtos com foto (upload), descrição, tamanhos e preços; pausar/ativar; "preço único por tamanho" para promoções do tipo *qualquer sabor* |
| **Configurações da loja** | Abrir/fechar a loja, horário, nome, slogan, faixa de promoção, WhatsApp que recebe pedidos, endereço, Instagram, retirada, regra para bairro sem taxa, pedido mínimo |
| **Pedidos / Cozinha / Expedição** | Detalhe do pedido (itens, endereço, troco, observações), mudança de status, impressão, atribuição de entregador |
| **Áreas de delivery** | Taxa, pedido mínimo e prazo por bairro (ou prefixo de CEP) |
| Categorias, Cupons, Clientes, Entregadores, Estoque, Relatórios, Auditoria | Módulos do ERP já existentes |

## Estrutura

| Pasta | Responsabilidade |
| --- | --- |
| `index.html`, `css/store.css`, `js/store.js` | Loja virtual (página inicial) |
| `painel/` | Painel administrativo (usa `assets/css/admin.css` e `assets/js/admin.js`) |
| `api/v1/` | API REST versionada |
| `src/bootstrap.php` | Ambiente, banco, sessão, CSRF, RBAC, rate limit, auditoria e logs |
| `src/store.php` | Rotas da loja (`store/*`) e do painel para cardápio, configurações e mídia |
| `database/` | Schemas MySQL/SQLite e instalador com o cardápio de inauguração |
| `assets/images/cardapio/` | Fotos dos sabores · `assets/uploads/` recebe as fotos enviadas pelo painel |
| `scripts/`, `tests/`, `docs/`, `storage/` | Worker de webhooks e backup, testes, documentação, logs/backups (bloqueados na web) |

## Instalação local (XAMPP ou PHP embutido)

```bash
cp .env.example .env                 # ajuste segredos; DB_DRIVER=sqlite para testar
ADMIN_PASSWORD='sua-senha' php database/install.php
php -S 127.0.0.1:8080 -t .           # ou acesse pelo Apache do XAMPP
```

Loja em `http://127.0.0.1:8080/` e painel em `http://127.0.0.1:8080/painel/`. Sem `ADMIN_PASSWORD`, o instalador gera uma senha aleatória e mostra uma única vez.

## Publicação na hospedagem (cPanel)

1. Crie um banco MySQL/MariaDB e um usuário no cPanel.
2. Envie os arquivos do repositório para `public_html` (sem `.git`, `tests/` e `docs/` se preferir).
3. Crie o `.env` a partir de `.env.example` com `APP_ENV=production`, `DB_DRIVER=mysql`, dados do banco e segredos fortes (`ERP_API_KEY`, `ERP_API_TOKEN`, `ERP_WEBHOOK_SECRET`, `SITE_PUBLIC_TOKEN`).
4. No Terminal do cPanel: `ADMIN_PASSWORD='senha-forte' php database/install.php` (o instalador só roda pelo terminal).
5. Garanta permissão de escrita em `storage/` e `assets/uploads/`, HTTPS ativo e `mod_rewrite` ligado.
6. Entre em `/painel/`, cadastre as **Áreas de delivery** com as taxas reais e revise as **Configurações da loja**.
7. Configure no cron o worker de webhooks e o backup:

```cron
*/2 * * * * /usr/bin/php /caminho/pizzacatedral/scripts/process-webhooks.php >> /caminho/pizzacatedral/storage/logs/cron.log 2>&1
15 3 * * * /usr/bin/php /caminho/pizzacatedral/scripts/backup.php >> /caminho/pizzacatedral/storage/logs/backup.log 2>&1
```

## Testes

```bash
ADMIN_PASSWORD=admin123 php database/install.php   # banco de teste
php -S 127.0.0.1:8080 -t . &
./tests/smoke.sh && ./tests/store.sh && ./tests/security.sh && ./tests/webhook.sh
```

`tests/store.sh` cobre vitrine, checkout inteiro e meio a meio, taxa por bairro, cupom com limite, idempotência, loja fechada, acompanhamento e as rotas do painel.

## API

Contrato em [`docs/openapi.yaml`](docs/openapi.yaml). A loja usa as rotas públicas `GET store/bootstrap`, `POST store/checkout` e `GET store/track/{codigo}` (rate limit por IP). Integrações externas continuam com `X-API-Key`/Bearer nas rotas `orders`, `customers`, `coupons`, `delivery` etc.; o painel usa sessão + CSRF + RBAC.

## Segurança

Prepared statements em todas as consultas; preços, taxas e descontos recalculados no servidor; sessão HttpOnly/SameSite e CSRF no painel; RBAC por papel; rate limit na API e na loja; HMAC nos webhooks; logs com segredos mascarados; upload só de imagens validadas, com execução de scripts bloqueada em `assets/uploads/`; `.env`, banco, logs, scripts, testes e docs bloqueados pelo `.htaccess`; instalador apenas por linha de comando e sem senha padrão.
