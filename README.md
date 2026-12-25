# Plataforma multi-lojas — Pizza Catedral (loja virtual + ERP Delivery)

E-commerce de pizzaria no modelo "site + painel" (como o WordPress), **multi-tenant**: uma única instalação atende várias lojas, cada uma no seu domínio, com cardápio, pedidos, clientes, usuários, configurações e credenciais isolados. A primeira loja é a Pizza Catedral (`pizzacatedral.com.br`). Tudo roda em PHP 8 + PDO (MySQL/MariaDB em produção, SQLite no desenvolvimento) e HTML/CSS/JavaScript puro, em hospedagem cPanel comum.

| Endereço (em cada domínio de loja) | O que é |
| --- | --- |
| `/` (raiz, `index.php`) | Loja virtual da loja dona do domínio, pronta para celular e computador: cardápio, meio a meio, carrinho, entrega/retirada, pagamento e acompanhamento |
| `/painel/` | Painel da loja (login dos usuários **daquela** loja). `/admin` e `/wp-admin` redirecionam para cá |
| `/plataforma/` | Painel do administrador da plataforma: cria lojas, domínios, 1º usuário, suspende/ativa, gera credenciais (pode ser restrito a um domínio com `PLATFORM_DOMAINS`) |
| `/entregadores/` | Plataforma do entregador (celular): cadastro, código por e-mail, turno online, entregas liberadas, aceite, rota no Google Maps/Waze e TMA |
| `/?pedido=CODIGO` | Acompanhamento do pedido |
| `/cardapio.html` | Link antigo — redireciona para a loja |

A loja não tem link para os painéis, e `/painel` e `/plataforma` não são indexados pelo Google (`robots.txt` + `X-Robots-Tag`).

## Multi-tenant

- **Um banco, coluna `tenant_id`**: as 31 tabelas de negócio têm `tenant_id`; slugs, códigos de cupom, chaves de configuração e ids externos de pedido são únicos **por loja**. Toda consulta da API filtra pela loja atual (`tid()`); chaves estrangeiras enviadas pelo painel são conferidas contra a loja.
- **Loja identificada pelo domínio** (`tenants` + `tenant_domains`, `www.` é ignorado). Em `localhost`/desenvolvimento, domínios não cadastrados usam `DEFAULT_TENANT`. Em produção, domínio desconhecido mostra "loja não encontrada".
- **Sessão por loja**: o login vale só no domínio da loja em que foi feito; o administrador da plataforma é um usuário sem loja (`tenant_id` NULL, papel `super_admin`).
- **Credenciais por loja**: API key, token do site e segredo de webhook próprios (guardados como hash/segredo na tabela `tenants`), exibidos uma única vez e regeneráveis no painel da loja ou da plataforma. O worker de webhooks usa a URL e o segredo de cada loja.
- **Página inicial por loja**: `index.php` gera título, descrição, prévia de compartilhamento (`og:*`), logo, cor e dados estruturados da loja do domínio, e já embute o cardápio no HTML.
- **Mídia por loja**: uploads ficam em `assets/uploads/<identificador-da-loja>/`.
- **Suspensão**: loja suspensa sai do ar (vitrine e API pública), mas os dados permanecem.

### Colocar uma nova loja no ar

1. Em `/plataforma/` → **Nova loja**: nome, domínio(s), e-mail do administrador (senha opcional) e, se quiser, o cardápio modelo de pizzaria. Ou pelo terminal: `php scripts/create-tenant.php "Nome" dominio.com.br admin@dominio.com.br --modelo`.
2. No cPanel, adicione o domínio como **domínio adicional/alias apontando para a mesma pasta** da instalação e ative o SSL dele.
3. O dono da loja entra em `https://dominio/painel/`, troca a senha, ajusta **Configurações da loja** (logo, WhatsApp, textos), **Cardápio e preços** e **Áreas de delivery**.

## Como funciona a loja

1. O cardápio é dividido em abas por categoria (**Pizzas**, **Bebidas**, **Sobremesas**; categoria vazia mostra "Em breve"). Nas pizzas o cliente escolhe o tamanho (P/M/G), inteira ou **meio a meio** (cobra o maior preço entre os dois sabores).
   **Combo** configurável no painel (ex.: Pizza Grande + Coca-Cola 2 L por R$ 63,00): o desconto entra sozinho no carrinho e é recalculado pelo servidor.
2. Na finalização informa nome, WhatsApp, entrega (bairro, rua, número…) ou retirada, forma de pagamento (Pix, cartão ou dinheiro com troco), cupom e observações.
3. O servidor recalcula tudo: preço oficial de cada item, taxa do bairro (cadastrada em *Áreas de delivery*), pedido mínimo e cupom. Valores enviados pelo navegador são ignorados.
   **Entrega:** o cliente digita o CEP e o endereço é preenchido sozinho (ViaCEP, com BrasilAPI e AwesomeAPI de reserva). Com o número, a loja mostra a taxa na hora.
   **Pagamento:** *Pagar agora com Mercado Pago* (recomendado) — Pix com QR Code e copia e cola, ou cartão de crédito/débito no formulário seguro do Mercado Pago (Card Payment Brick), na própria tela — ou *Pagar na entrega* (dinheiro com troco, maquininha ou Pix na entrega). Se o pagamento online falhar, o cliente troca para outra forma ali mesmo.
4. O pedido entra no painel como **Recebido**, com aviso sonoro. O cliente recebe número e código, acompanha o status na loja e pode mandar o comprovante pelo WhatsApp.
5. Se a API estiver fora do ar, a loja mostra o cardápio de contingência e envia o pedido direto pelo WhatsApp da loja.

## O que se gerencia no painel

| Módulo | Uso |
| --- | --- |
| **Cardápio e preços** | Produtos com foto (upload), descrição, tamanhos e preços; pausar/ativar; "preço único por tamanho" para promoções do tipo *qualquer sabor* |
| **Configurações da loja** | Abrir/fechar a loja, horário, nome, slogan, faixa de promoção, WhatsApp que recebe pedidos, endereço, Instagram, retirada, regra para bairro sem taxa, pedido mínimo |
| **Pedidos / Cozinha / Expedição** | Detalhe do pedido (itens, endereço, troco, observações), mudança de status, impressão, atribuição de entregador |
| **Integrações → Mercado Pago** | Access Token, Public Key e assinatura secreta do webhook (segredos mascarados), Pix e/ou cartão, parcelas máximas, validade do Pix, nome na fatura, formas de pagamento na entrega, teste de conexão e URL de notificações para colar no Mercado Pago |
| **Taxa de entrega** | Por bairro ou **por distância**: ponto de saída da sede (link do Google Maps, coordenadas ou endereço), ida e volta ou só ida, valor do km, taxa mínima, raio máximo, entrega grátis acima de um valor, **níveis de R$/km por quantidade de entregas** (do cliente ou da loja no dia) e simulador. Fallback: distância → bairro → "a confirmar"/recusar |
| **Áreas de delivery** | Taxa, pedido mínimo e prazo por bairro (ou prefixo de CEP) — também é o fallback do cálculo por distância |
| **Entregadores** | Cadastro (nome, CPF, celular, e-mail), habilitar/desabilitar, quem está online, forçar saída, resumo do dia (entregas, taxas, TMA), **turno** (dias, início, fim, antecedência) e **taxa do entregador** (taxa do pedido ou valor fixo) |
| **Expedição** | Distribuição **manual** (vincular e liberar) ou **fila automática** (rodízio pela ordem de cadastro entre os online, preferindo quem está livre), liberação automática quando o pedido fica pronto, pedidos em rota com tempo correndo e entregues hoje com TMA |
| **Integrações → E-mail** | Remetente e chave opcional do **Brevo** (sem ela usa o `mail()` da hospedagem) e envio de teste |
| **Integrações → Agente de WhatsApp** | Servidor MCP para o agente do Minasbyte criar pedidos: conexões e tokens, permissões, regras de cancelamento, avisos automáticos e últimas chamadas ([guia](docs/integracao-minasbyte.md)) |
| Categorias, Cupons, Clientes, Estoque, Relatórios, Auditoria | Módulos do ERP já existentes |

## Estrutura

| Pasta | Responsabilidade |
| --- | --- |
| `index.php`, `css/store.css`, `js/store.js` | Loja virtual (página inicial, por domínio) |
| `painel/` | Painel da loja (usa `assets/css/admin.css` e `assets/js/admin.js`) |
| `plataforma/` | Painel da plataforma (usa `assets/js/platform.js`) |
| `src/tenant.php`, `src/platform.php` | Resolução da loja pelo domínio, provisionamento de lojas e API da plataforma |
| `api/v1/` | API REST versionada |
| `src/bootstrap.php` | Ambiente, banco, sessão, CSRF, RBAC, rate limit, auditoria e logs |
| `src/store.php` | Rotas da loja (`store/*`) e do painel para cardápio, configurações e mídia |
| `database/` | Schemas MySQL/SQLite e instalador com o cardápio de inauguração |
| `assets/images/cardapio/` | Fotos dos sabores · `assets/uploads/` recebe as fotos enviadas pelo painel |
| `scripts/`, `tests/`, `docs/`, `storage/` | Worker de webhooks e backup, testes, documentação, logs/backups (bloqueados na web) |

## Plataforma dos entregadores (`/entregadores/`)

1. A loja cadastra o entregador em **Entregadores** (nome, CPF, celular e e-mail) ou ele faz o **Novo cadastro** no link e a loja habilita.
2. **Novo cadastro** (1º acesso): o sistema confere CPF, celular ou e-mail com o cadastro do painel e manda um **código de 6 números para o e-mail cadastrado** (não para o digitado). Validou, fica **online**.
3. **Iniciar turno** (nos outros dias): digita o celular, recebe o código no e-mail e fica online. **Sair** deixa offline e sempre exige um novo código. Um aparelho por vez.
4. **Turno:** com o horário ligado, só entra dentro dele (com a antecedência configurada). No fim do turno o entregador sai sozinho; quem está em rota sai depois de finalizar. Turnos que passam da meia-noite funcionam.
5. **Entregas:** a expedição vincula (manual ou fila) e **libera**. Só então aparece no app: cliente, taxa a receber e valor a cobrar (com troco). O **endereço, o telefone e os botões do Google Maps e do Waze aparecem depois de aceitar**; o aceite marca o pedido como *Saiu para entrega* e começa o **TMA**, que termina em *Confirmar entrega*.
6. Se o entregador sair sem aceitar, as entregas liberadas voltam para a expedição (e para a fila, no modo automático).

As colunas e a tabela novas (`drivers.email/cpf/online…`, `deliveries.released_at/accepted_at/driver_fee…`, `driver_codes`) são criadas sozinhas na primeira chamada, também num banco MySQL já instalado.

## Instalação local (XAMPP ou PHP embutido)

```bash
cp .env.example .env                 # DB_DRIVER=sqlite para testar; DEFAULT_TENANT=pizza-catedral
ADMIN_PASSWORD='senha-da-loja' PLATFORM_ADMIN_PASSWORD='senha-da-plataforma' php database/install.php
php -S 127.0.0.1:8080 -t .           # ou acesse pelo Apache do XAMPP (localhost usa DEFAULT_TENANT)
```

Loja em `http://127.0.0.1:8080/`, painel da loja em `/painel/` e plataforma em `/plataforma/`. Senhas não informadas são geradas e exibidas uma única vez. Para testar outra loja localmente, crie-a com um domínio `*.test` e aponte esse nome para `127.0.0.1` no arquivo `hosts`.

## Publicação na hospedagem (cPanel)

1. Crie um banco MySQL/MariaDB e um usuário no cPanel.
2. Envie os arquivos do repositório para `public_html` (sem `.git`, `tests/` e `docs/` se preferir).
3. Crie o `.env` a partir de `.env.example` com `APP_ENV=production`, `DB_DRIVER=mysql`, dados do banco e segredos fortes (`ERP_API_KEY`, `ERP_API_TOKEN`, `ERP_WEBHOOK_SECRET`, `SITE_PUBLIC_TOKEN`).
4. No Terminal do cPanel: `ADMIN_PASSWORD='senha-forte' PLATFORM_ADMIN_PASSWORD='outra-senha-forte' php database/install.php` (só roda pelo terminal). Ele cria a plataforma e a primeira loja com os domínios de `FIRST_TENANT_DOMAINS` (padrão `pizzacatedral.com.br`).
   O domínio principal deve apontar para a pasta da instalação (`public_html`), para que `https://www.pizzacatedral.com.br/` abra a loja direto na raiz.
5. Garanta permissão de escrita em `storage/` e `assets/uploads/`, HTTPS ativo e `mod_rewrite` ligado.
6. Entre em `/painel/`, cadastre as **Áreas de delivery** com as taxas reais e revise as **Configurações da loja**. Novas lojas são criadas em `/plataforma/`.
7. Configure no cron o worker de webhooks e o backup:

```cron
*/2 * * * * /usr/bin/php /caminho/pizzacatedral/scripts/process-webhooks.php >> /caminho/pizzacatedral/storage/logs/cron.log 2>&1
15 3 * * * /usr/bin/php /caminho/pizzacatedral/scripts/backup.php >> /caminho/pizzacatedral/storage/logs/backup.log 2>&1
```

## Testes

```bash
ADMIN_PASSWORD=admin123 PLATFORM_ADMIN_PASSWORD=plataforma123 php database/install.php   # banco de teste
MAIL_FAKE=1 MP_FAKE=1 GEO_FIXTURES=tests/fixtures/geo.json php -S 127.0.0.1:8080 -t . &
./tests/smoke.sh && ./tests/store.sh && ./tests/delivery.sh && ./tests/payments.sh && ./tests/order_flow.sh && ./tests/tenancy.sh && ./tests/security.sh && ./tests/webhook.sh && ./tests/drivers.sh && ./tests/manual_order.sh && ./tests/order_edit.sh && ./tests/store_hours.sh && ./tests/dashboard.sh && ./tests/finance.sh
```

`tests/order_flow.sh` cobre a sequência do pedido e os campos ocultos/opcionais/obrigatórios.

`tests/dashboard.sh` cobre a Visão geral: o dia de operação no fuso da loja (vira às 04h, as datas do banco ficam em UTC), faturamento sem cancelados e sem Pix/cartão online não pago, entregues pela hora da entrega, ticket médio e o relatório de vendas por dia com a mesma regra.

`tests/finance.sh` cobre o Financeiro e os Relatórios: período diário, semanal (seg a dom), mensal e personalizado no dia de operação da loja, vendas pela mesma regra da Visão geral, despesas (lançar, editar, excluir), conciliação por forma de pagamento, maquininha com taxa estimada, despesas com entrega, produtividade e valor dos entregadores e a exportação CSV (Excel, `;` e vírgula decimal). O PDF sai pelo botão Imprimir / PDF do painel.

`tests/mcp.sh` cobre o agente de WhatsApp: protocolo, token, reconhecimento do cliente, cotação, pedido, Pix, cancelamento, avisos, limites e isolamento entre lojas. Rode em um banco recém-criado, com o servidor em `MP_FAKE=1`.

`tests/store_hours.sh` cobre o horário de funcionamento por dia da semana: texto na loja, recusa ao finalizar fora do horário com o aviso de quando a loja retorna, a opção "aceitar pedidos fora do horário", horário que passa da meia-noite e o pedido manual liberado.

`tests/payments.sh` cobre o Mercado Pago com o servidor rodando em `MP_FAKE=1` (simulação, ignorada em produção): segredos protegidos, Pix + webhook assinado, cartão recusado/aprovado, limite de parcelas, troca para pagamento na entrega e baixa manual.

`tests/drivers.sh` cobre a plataforma dos entregadores com `MAIL_FAKE=1` (e-mails gravados em `storage/logs/mail-outbox.json`, ignorado em produção): cadastro, código para o e-mail cadastrado, código errado/reutilizado, liberação, endereço só após o aceite, TMA, fila automática em rodízio, devolução ao sair e turno.

`tests/delivery.sh` cobre CEP, localização da sede, km ida/volta, níveis, mínimo, raio, checkout e fallbacks; o servidor de teste roda com `GEO_FIXTURES=tests/fixtures/geo.json` (respostas simuladas das APIs, ignorado em produção).

`tests/tenancy.sh` cria uma segunda loja pela API da plataforma e confere o isolamento: vitrine por domínio, login e sessão por loja, cardápio, pedidos, rastreio, chaves de API e suspensão.

`tests/store.sh` cobre vitrine, checkout inteiro e meio a meio, taxa por bairro, cupom com limite, idempotência, loja fechada, acompanhamento e as rotas do painel.

`tests/manual_order.sh` cobre o pedido manual do painel (porta, telefone, WhatsApp): exige login, vale com a loja fechada, retirada sem telefone, pago na hora, taxa informada à mão, origem "manual" e o filtro Online/Manual.

`tests/order_edit.sh` cobre a edição do pedido no painel: recalcula preço, taxa e cupom, mantém a origem Online/Manual e bloqueia depois de sair para entrega, entregue, cancelado ou com pagamento online (Mercado Pago).

## API

Contrato em [`docs/openapi.yaml`](docs/openapi.yaml). Todas as rotas respondem pela loja do domínio da requisição. A loja usa as rotas públicas `GET store/bootstrap`, `POST store/checkout` e `GET store/track/{codigo}` (rate limit por IP). Integrações externas continuam com `X-API-Key`/Bearer nas rotas `orders`, `customers`, `coupons`, `delivery` etc.; o painel usa sessão + CSRF + RBAC.

## Serviços externos gratuitos (entrega)

Chamados só pelo servidor, com timeout curto e cache em `storage/cache/geo` (30–60 dias): ViaCEP, BrasilAPI e AwesomeAPI (CEP e coordenadas do CEP), Nominatim/OpenStreetMap (coordenadas do endereço com número; uso moderado, com cache) e OSRM público (distância pelas ruas; se falhar, linha reta × fator de estrada). Links curtos do Google Maps são seguidos pelo servidor apenas em domínios do Google. Nenhuma chave de API é necessária.

## Sequência do pedido e formulário

Em **Configurações da loja**:

- **Sequência do pedido:** *Livre* (o cliente escolhe as abas) ou *Sequência* — marque as categorias e a ordem (ex.: Pizzas 1º, Bebidas 2º, Sobremesas 3º). Ao adicionar um item, a loja abre a próxima etapa sozinha; o cliente escolhe ou toca em *Não, obrigado*, e na última etapa o carrinho abre para finalizar.
- **Formulário do pedido:** para e-mail, complemento, ponto de referência, observações e cupom, escolha *não mostrar*, *opcional* ou *obrigatório*. Nome, WhatsApp e endereço da entrega são sempre obrigatórios. O e-mail fica salvo no cliente (base para o acompanhamento por e-mail via Brevo) e é sempre pedido no Pix do Mercado Pago. As regras também são validadas no servidor.

## Mercado Pago

- Pix e cartão são criados pela API de pagamentos do Mercado Pago (`/v1/payments`) com o **valor do pedido gravado no banco** e chave de idempotência; o cartão é tokenizado no navegador pelo SDK oficial (os dados do cartão nunca passam pelo servidor da loja).
- Confirmação: webhook `/api/v1/index.php?route=payments/mercadopago` (assinatura `x-signature` validada quando a assinatura secreta está configurada) **e** consulta ativa enquanto o cliente acompanha o pedido — o status é sempre lido da API do Mercado Pago.
- Status do pagamento no pedido: `pending` (aguardando), `paid` (pago), `failed` (recusado), `on_delivery` (pagar na entrega), `refunded` (estornado), `review` (valor pago diferente do pedido: conferir).
- Credenciais `TEST-` funcionam em modo teste (sem cobrar); `APP_USR-` em produção. Cada loja usa a sua conta.

## Segurança

Prepared statements em todas as consultas; preços, taxas e descontos recalculados no servidor; sessão HttpOnly/SameSite e CSRF no painel; RBAC por papel; rate limit na API e na loja; HMAC nos webhooks; logs com segredos mascarados; upload só de imagens validadas, com execução de scripts bloqueada em `assets/uploads/`; `.env`, banco, logs, scripts, testes e docs bloqueados pelo `.htaccess`; instalador apenas por linha de comando e sem senha padrão.
