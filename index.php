<?php
declare(strict_types=1);
/*
 * Página inicial = loja virtual da loja (tenant) dona do domínio acessado.
 * Título, prévia de compartilhamento, logo e cardápio vêm do banco de cada loja.
 */
require_once __DIR__ . '/src/bootstrap.php';

$tenant = null; $data = null; $offline = false;
try {
    $tenant = current_tenant(false);
    if ($tenant && $tenant['status'] === 'active') $data = store_bootstrap_data();
} catch (Throwable $e) {
    // Banco fora do ar ou sistema ainda não instalado: a loja abre mesmo assim, em modo contingência
    // (cardápio padrão embutido em js/store.js e pedidos pelo WhatsApp).
    $offline = true; $tenant = null;
    error_log('[loja] modo contingência: ' . $e->getMessage());
}
if (!$offline && (!$tenant || $tenant['status'] !== 'active')) {
    http_response_code($tenant ? 503 : 404);
    $msg = $tenant ? 'Esta loja está temporariamente indisponível.' : 'Nenhuma loja está configurada para este endereço.';
    echo '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>' . htmlspecialchars($tenant['name'] ?? 'Loja não encontrada') . '</title><style>body{font-family:system-ui,sans-serif;display:grid;place-items:center;min-height:100vh;margin:0;background:#f6f7fb;color:#202332;text-align:center;padding:20px}</style></head><body><div><h1>' . htmlspecialchars($tenant['name'] ?? 'Loja não encontrada') . '</h1><p>' . $msg . '</p></div></body></html>';
    exit;
}
if ($offline) {
    // Dados mínimos da loja principal para montar o HTML; o cardápio vem do js/store.js.
    $data = ['settings' => ['store_name' => 'Pizza Catedral', 'tagline' => 'Sabor Divino!', 'logo_url' => 'assets/images/logo.jpg', 'whatsapp' => '5531982573496', 'phone_display' => '(31) 98257-3496',
        'address' => 'Rua Geraldo Ferreira de Abreu, 383 – Jardim Guanabara – BH', 'city' => 'Belo Horizonte - MG', 'instagram' => 'pizzacatedralbh',
        'promo_title' => 'Preço promocional de inauguração', 'promo_subtitle' => 'Qualquer sabor', 'promo_note' => 'Preços promocionais por tempo limitado.', 'google_business_url' => 'https://www.google.com/search?q=Pizza+Catedral+BH&stick=H4sIAAAAAAAA_-NgU1I2qEg0szA1TTEztEhKMzWztDKoME82TTRJTjE0NTQ2NU82Sl3EKhiQWVWVqOCcWJKaUpSYo-DkAQC4h4xjOwAAAA&hl=pt-BR'], 'products' => []];
}
$st = $data['settings'];
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$name = $st['store_name'] ?? ($tenant['name'] ?? 'Pizza Catedral');
$tagline = $st['tagline'] ?? '';
$logo = ($st['logo_url'] ?? '') ?: 'assets/images/loja-padrao.svg';
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' ? 'https' : 'http';
$host = (string)($_SERVER['HTTP_HOST'] ?? request_host());
$base = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/\\');
$url = $scheme . '://' . $host . $base . '/';
$abs = fn($p) => preg_match('#^https?://#', $p) ? $p : $url . ltrim($p, '/');
$prices = [];
foreach ($data['products'] as $p) foreach ($p['sizes'] as $sz) $prices[] = (float)$sz['price'];
$from = $prices ? 'A partir de R$ ' . number_format(min($prices), 2, ',', '.') . '. ' : ($offline ? 'A partir de R$ 35,00. ' : '');
$desc = trim(($st['promo_title'] ?? '') . ' ' . ($st['promo_subtitle'] ?? '')) ?: 'Peça online com entrega ou retirada.';
$description = "Peça online na $name" . (($st['address'] ?? '') ? ' – ' . $st['address'] : '') . ". $from$desc";
$theme = preg_match('/^#[0-9a-fA-F]{6}$/', $st['theme_color'] ?? '') ? $st['theme_color'] : '#7a0d0d';
?><!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="<?= $e($theme) ?>">
<title><?= $e($name) ?><?= $tagline ? ' · ' . $e($tagline) : '' ?> | Peça online</title>
<meta name="description" content="<?= $e($description) ?>">
<link rel="canonical" href="<?= $e($url) ?>">
<meta property="og:type" content="website">
<meta property="og:site_name" content="<?= $e($name) ?>">
<meta property="og:title" content="<?= $e($name) ?> 🍕 <?= $e($tagline ?: 'Peça online') ?>">
<meta property="og:description" content="<?= $e($description) ?>">
<meta property="og:image" content="<?= $e($abs($logo)) ?>">
<meta property="og:url" content="<?= $e($url) ?>">
<link rel="icon" href="<?= $e($logo) ?>">
<link rel="apple-touch-icon" href="<?= $e($logo) ?>">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Baloo+2:wght@600;700;800&family=Poppins:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="assets/vendor/fontawesome/css/fontawesome.min.css">
<link rel="stylesheet" href="assets/vendor/fontawesome/css/brands.min.css">
<link rel="stylesheet" href="assets/vendor/fontawesome/css/solid.min.css">
<link rel="stylesheet" href="assets/vendor/fontawesome/css/regular.min.css">
<link rel="stylesheet" href="css/store.css?v=10">
<script type="application/ld+json"><?= json_encode(['@context' => 'https://schema.org', '@type' => 'Restaurant', 'name' => $name, 'servesCuisine' => 'Pizza', 'url' => $url, 'image' => $abs($logo), 'telephone' => $st['phone_display'] ?? null, 'address' => $st['address'] ?? null], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?></script>
<?php if (!$offline): ?><script>window.__STORE__ = <?= json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script><?php endif; ?>
</head>
<body>
<a class="skip" href="#cardapio">Pular para o cardápio</a>

<header class="topbar">
  <div class="wrap topbar-in">
    <a class="brand" href="./" aria-label="<?= $e($name) ?>, início">
      <img src="<?= $e($logo) ?>" alt="" width="44" height="44" data-logo>
      <span><b data-s="store_name"><?= $e($name) ?></b><small data-s="tagline"><?= $e($tagline) ?></small></span>
    </a>
    <button class="track-link hidden" id="trackLink" type="button">Meu pedido</button>
    <button class="cart-top" id="cartTop" type="button" aria-label="Abrir carrinho"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 18a2 2 0 1 0 0 4 2 2 0 0 0 0-4Zm10 0a2 2 0 1 0 0 4 2 2 0 0 0 0-4ZM5.2 4H2V2h4.8l.9 2H21l-3.4 8.2a2 2 0 0 1-1.8 1.3H8.1l-1 1.8V16h12v2H6a1.9 1.9 0 0 1-1.7-2.9l1.4-2.5L5.2 4Z"/></svg><span id="cartTopCount">0</span></button>
  </div>
</header>

<div class="closed-bar hidden" id="closedBar" role="status"></div>

<section class="hero">
  <div class="wrap hero-in">
    <img class="hero-logo" src="<?= $e($logo) ?>" alt="<?= $e($name) ?>" width="150" height="150" data-logo>
    <div>
      <h1>Peça sua pizza <span>online</span></h1>
      <?php if (!empty($st['promo_title'])): ?><div class="promo"><span data-s="promo_title"><?= $e($st['promo_title']) ?></span><small data-s="promo_subtitle"><?= $e($st['promo_subtitle'] ?? '') ?></small></div><?php endif; ?>
      <ul class="perks"><li>🛵 Delivery</li><li>🏠 Retirada</li><li>🍕 Meio a meio</li></ul>
    </div>
  </div>
</section>

<div class="sizes-bar" id="sizesBar">
  <div class="wrap">
    <nav class="cats hidden" id="cats" role="tablist" aria-label="Cardápio"></nav>
    <div id="pizzaControls">
    <div class="sizes-head">
      <p class="step">1. Tamanho</p>
      <div class="mode" role="group" aria-label="Tipo de pizza">
        <button type="button" data-mode="whole" aria-pressed="true">Inteira</button>
        <button type="button" data-mode="half" aria-pressed="false">Meio a meio</button>
      </div>
    </div>
    <div class="sizes" id="sizes" role="group" aria-label="Tamanho da pizza"></div>
    </div>
  </div>
</div>

<div class="wrap layout">
<main id="cardapio">
  <div class="half-hint hidden" id="halfHint" role="status"></div>
  <div id="catalog"><p class="loading">Carregando cardápio…</p></div>

  <section class="info" aria-label="Contato e endereço">
    <a class="line" id="waLink" href="#" target="_blank" rel="noopener"><span class="ic ic-wa"><i class="fa-brands fa-whatsapp" aria-hidden="true"></i></span><span><b data-s="phone_display"><?= $e($st['phone_display'] ?? '') ?></b><small>Pedir pelo WhatsApp</small></span></a>
    <a class="line" id="igLink" href="#" target="_blank" rel="noopener"><span class="ic ic-ig"><i class="fa-brands fa-instagram" aria-hidden="true"></i></span><span><b id="igText">@<?= $e($st['instagram'] ?? '') ?></b><small>Siga no Instagram</small></span></a>
    <a class="line" id="gLink" href="<?= $e($st['google_business_url'] ?? '#') ?>" target="_blank" rel="noopener"><span class="ic ic-g"><i class="fa-brands fa-google" aria-hidden="true"></i></span><span><b><?= $e($st['store_name'] ?? 'Nossa loja') ?> no Google</b><small>Avaliações, fotos e horários · deixe sua avaliação</small></span></a>
    <a class="line" id="mapLink" href="#" target="_blank" rel="noopener"><span class="ic ic-map"><i class="fa-solid fa-location-dot" aria-hidden="true"></i></span><span><b data-s="address"><?= $e($st['address'] ?? '') ?></b><small>Como chegar</small></span></a>
    <div class="line hidden" id="hoursLine"><span class="ic ic-clock"><i class="fa-regular fa-clock" aria-hidden="true"></i></span><span><b data-s="opening_hours"></b><small>Horário de funcionamento</small></span></div>
  </section>
  <p class="note" data-s="promo_note"><?= $e($st['promo_note'] ?? '') ?></p>
</main>
<aside class="desk-cart" id="deskCart" aria-label="Resumo do pedido">
  <h2>Seu pedido</h2>
  <div id="deskItems"></div>
  <div class="desk-sum" id="deskSum"></div>
  <button class="send" type="button" id="deskGo" disabled>Finalizar pedido</button>
</aside>
</div>

<footer class="foot"><div class="wrap">© <span id="year"></span> <?= $e($name) ?><?= !empty($st['city']) ? ' · ' . $e($st['city']) : '' ?></div></footer>

<div class="cartbar" id="cartbar">
  <button class="btn" id="cartBtn" type="button" aria-haspopup="dialog">
    <span><span class="count" id="cartCount">0</span>&nbsp; Ver carrinho</span>
    <span class="tot" id="cartTot">R$ 0,00</span>
  </button>
</div>

<!-- Carrinho e finalização -->
<div class="panel" id="panel" aria-hidden="true">
  <div class="backdrop" data-close></div>
  <div class="sheet" role="dialog" aria-modal="true" aria-labelledby="sheetTitle">
    <div class="sheet-in">
      <div class="grab"></div>
      <div class="sheet-head"><h2 id="sheetTitle">Seu pedido</h2><button class="x" type="button" data-close aria-label="Fechar">×</button></div>

      <div id="cartView">
        <div id="cartItems"></div>
        <div id="checkoutBox">
          <form id="checkout" novalidate>
            <fieldset>
              <legend>Como quer receber?</legend>
              <div class="seg" id="fulfillSeg">
                <label><input type="radio" name="fulfillment" value="delivery" checked><span>🛵 Entrega</span></label>
                <label id="pickupOpt"><input type="radio" name="fulfillment" value="pickup"><span>🏠 Retirar no local</span></label>
              </div>
            </fieldset>

            <div class="grid2">
              <label class="f">Seu nome<input name="name" autocomplete="name" required placeholder="Como podemos te chamar?"></label>
              <label class="f">WhatsApp<input name="phone" type="tel" inputmode="tel" autocomplete="tel" required placeholder="(31) 9 9999-9999"></label>
            </div>
            <label class="f" id="emailBox"><span>E-mail <small id="emailHint">(para acompanhar o pedido)</small></span><input name="email" type="email" autocomplete="email" inputmode="email" placeholder="voce@email.com"></label>

            <div id="addrBox">
              <div class="grid-cep">
                <label class="f">CEP<input name="cep" inputmode="numeric" autocomplete="postal-code" placeholder="00000-000" maxlength="9"></label>
                <button type="button" class="cep-btn" id="cepBtn"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i> Buscar</button>
              </div>
              <p class="cep-msg" id="cepMsg"><a href="https://buscacepinter.correios.com.br/app/endereco/index.php" target="_blank" rel="noopener">Não sei meu CEP</a></p>
              <div class="grid-addr">
                <label class="f">Rua<input name="street" autocomplete="address-line1" required></label>
                <label class="f">Número<input name="number" inputmode="numeric" autocomplete="address-line2" required></label>
              </div>
              <div class="grid2">
                <label class="f">Bairro<input name="neighborhood" list="areasList" autocomplete="address-level3" required></label>
                <label class="f" id="fComplement"><span>Complemento <small class="opt"></small></span><input name="complement" placeholder="Apto, bloco…"></label>
              </div>
              <datalist id="areasList"></datalist>
              <label class="f" id="fReference"><span>Referência <small class="opt"></small></span><input name="reference" placeholder="Perto de…"></label>
              <input type="hidden" name="city"><input type="hidden" name="state">
              <p class="fee-msg" id="feeMsg" role="status" aria-live="polite"></p>
            </div>

            <fieldset id="payBox">
              <legend>Pagamento</legend>
              <div class="pay-group hidden" id="payOnline">
                <p class="pay-title"><i class="fa-solid fa-shield-halved" aria-hidden="true"></i> Pagar agora com <b>Mercado Pago</b> <span class="pay-tag">recomendado</span></p>
                <div class="pay-opts" id="payOnlineOpts"></div>
              </div>
              <label class="pay-switch hidden" id="paySwitch"><input type="checkbox" id="payOnDelivery"><span class="pay-switch-ui" aria-hidden="true"></span><span><b>Pagar na entrega</b><small>Dinheiro, cartão na maquininha ou Pix na hora de receber</small></span></label>
              <div class="pay-group hidden" id="payDelivery">
                <p class="pay-title"><i class="fa-solid fa-motorcycle" aria-hidden="true"></i> Como vai pagar na entrega?</p>
                <div class="pay-opts" id="payDeliveryOpts"></div>
              </div>
            </fieldset>
            <label class="f hidden" id="changeBox">Troco para quanto?<input name="change_for" inputmode="decimal" placeholder="Ex.: 100"></label>

            <div class="coupon" id="fCoupon">
              <label class="f">Cupom<input name="coupon_code" autocapitalize="characters" placeholder="Opcional"></label>
            </div>
            <label class="f" id="fNotes"><span>Observações <small class="opt"></small></span><textarea name="notes" placeholder="Ex.: sem cebola, bem assada…"></textarea></label>

            <div class="sum" id="sum"></div>
            <button class="send" id="sendBtn" type="submit">Fazer pedido</button>
            <p class="err hidden" id="err" role="alert"></p>
            <p class="help">Você recebe o número do pedido e acompanha o status por aqui.</p>
          </form>
        </div>
      </div>

      <div id="doneView" class="hidden"></div>
    </div>
  </div>
</div>

<div class="toast" id="toast" role="status" aria-live="polite"></div>
<script src="js/store.js?v=11"></script>
</body>
</html>
