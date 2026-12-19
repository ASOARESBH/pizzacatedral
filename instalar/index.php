<?php
declare(strict_types=1);
/*
 * Instalador pelo navegador (para hospedagens sem Terminal).
 * Só funciona enquanto o sistema NÃO está instalado e exige a chave INSTALL_KEY definida no .env.
 */
require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/src/installer.php';
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
start_session();
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

// ---------- Diagnóstico ----------
$driver = strtolower((string)env_value('DB_DRIVER', 'sqlite'));
$checks = [];
$checks[] = ['PHP 8.1 ou mais novo', version_compare(PHP_VERSION, '8.1.0', '>='), 'Versão atual: ' . PHP_VERSION . '. Ajuste em "Selecionar versão do PHP" no cPanel.'];
$checks[] = ['Arquivo .env na pasta do site', is_file(APP_ROOT . '/.env'), 'Crie o .env a partir do .env.example (mesma pasta do index.php).'];
$checks[] = ['Banco configurado como MySQL', $driver === 'mysql', 'Aviso: no .env use DB_DRIVER=mysql para produção (hoje está "' . $driver . '"). Sem isso o sistema usa um arquivo SQLite.', false];
$checks[] = ['Extensão PDO ' . ($driver === 'mysql' ? 'MySQL' : 'SQLite'), extension_loaded($driver === 'mysql' ? 'pdo_mysql' : 'pdo_sqlite'), 'Ative a extensão no "Selecionar versão do PHP" do cPanel.'];
$dbOk = false; $dbMsg = '';
try { db()->query('SELECT 1'); $dbOk = true; } catch (Throwable $ex) { $dbMsg = $ex->getMessage(); }
$checks[] = ['Conexão com o banco', $dbOk, $dbOk ? '' : 'Erro: ' . $dbMsg . ' — confira DB_HOST, DB_DATABASE, DB_USERNAME e DB_PASSWORD no .env e se o usuário tem acesso ao banco.'];
$checks[] = ['Modo produção (APP_ENV=production)', env_value('APP_ENV', 'development') === 'production', 'Aviso: no .env use APP_ENV=production no servidor, para não exibir detalhes técnicos de erros.', false];
foreach (['storage', 'storage/logs', 'assets/uploads'] as $dir) {
    $path = APP_ROOT . '/' . $dir; if (!is_dir($path)) @mkdir($path, 0775, true);
    $checks[] = ["Pasta $dir com permissão de escrita", is_writable($path), 'Dê permissão 755 (ou 775) à pasta no Gerenciador de Arquivos.'];
}
$installed = $dbOk && system_installed();
$key = (string)env_value('INSTALL_KEY', '');
$ready = !array_filter($checks, fn($c) => !$c[1] && ($c[3] ?? true));

// ---------- Instalação ----------
$result = null; $error = '';
$_SESSION['install_csrf'] ??= bin2hex(random_bytes(16));
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !$installed) {
    try {
        rate_limit('install:' . client_ip(), 5);
        if (!hash_equals($_SESSION['install_csrf'], (string)($_POST['csrf'] ?? ''))) throw new RuntimeException('Sessão expirada. Recarregue a página.');
        if ($key === '' || strlen($key) < 12) throw new RuntimeException('Defina INSTALL_KEY no .env (mínimo 12 caracteres).');
        if (!hash_equals($key, (string)($_POST['install_key'] ?? ''))) throw new RuntimeException('Chave de instalação incorreta.');
        if (!$ready) throw new RuntimeException('Corrija os itens do diagnóstico antes de instalar.');
        foreach (['admin_password' => 'senha da loja', 'platform_password' => 'senha da plataforma'] as $f => $label) {
            if (strlen((string)($_POST[$f] ?? '')) < 8) throw new RuntimeException("A $label precisa ter pelo menos 8 caracteres.");
        }
        $result = run_installer([
            'tenant_name' => trim((string)($_POST['tenant_name'] ?? '')),
            'domains' => trim((string)($_POST['domains'] ?? '')),
            'admin_email' => trim((string)($_POST['admin_email'] ?? '')),
            'admin_password' => (string)$_POST['admin_password'],
            'platform_email' => trim((string)($_POST['platform_email'] ?? '')),
            'platform_password' => (string)$_POST['platform_password'],
        ]);
        $installed = true;
    } catch (Throwable $ex) {
        $error = $ex->getMessage();
    }
}
$host = request_host();
?><!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Instalação da loja</title>
<link rel="stylesheet" href="../assets/css/admin.css">
<style>.wrapi{max-width:760px;margin:30px auto;padding:0 16px}.ck{display:flex;gap:10px;padding:9px 0;border-bottom:1px solid var(--line)}.ck b{min-width:22px}.ok{color:#18734e}.no{color:#b62d2e}.ck small{display:block;color:var(--muted)}.grid-2{display:grid;grid-template-columns:1fr 1fr;gap:14px}@media(max-width:640px){.grid-2{grid-template-columns:1fr}}</style>
</head>
<body>
<div class="wrapi">
  <p class="eyebrow">INSTALAÇÃO</p>
  <h1 style="margin:0 0 14px">Instalar a loja</h1>

  <?php if ($result): ?>
    <section class="panel">
      <h3>✅ Sistema instalado</h3>
      <div class="secret-box"><p><b>Guarde estas informações agora — elas não serão exibidas de novo.</b></p>
      <?php foreach (['plataforma' => 'Plataforma', 'primeira_loja' => 'Loja'] as $k => $label): if (!empty($result[$k])): ?>
        <p><b><?= $label ?></b></p>
        <?php foreach ($result[$k] as $kk => $vv): ?><p><?= $e(str_replace('_', ' ', $kk)) ?><code><?= $e(is_array($vv) ? implode(', ', $vv) : $vv) ?></code></p><?php endforeach; ?>
      <?php endif; endforeach; ?>
      </div>
      <p>Próximos passos: <b>apague a linha INSTALL_KEY do .env</b>, abra <a href="../">a loja</a>, entre no <a href="../painel/">painel da loja</a> e cadastre as áreas de entrega.</p>
    </section>
  <?php elseif ($installed): ?>
    <section class="panel"><h3>O sistema já está instalado</h3><p class="muted">Por segurança, esta página não faz mais nada. Use o <a href="../painel/">painel da loja</a> ou a <a href="../plataforma/">plataforma</a>.</p></section>
  <?php else: ?>
    <section class="panel">
      <div class="panel-heading"><h3>1. Diagnóstico do servidor</h3></div>
      <?php foreach ($checks as $c): [$label, $ok, $hint] = $c; $warn = !$ok && ($c[3] ?? true) === false; ?>
        <div class="ck"><b class="<?= $ok ? 'ok' : 'no' ?>"><?= $ok ? '✔' : ($warn ? '!' : '✖') ?></b><div><?= $e($label) ?><?php if (!$ok): ?><small><?= $e($hint) ?></small><?php endif; ?></div></div>
      <?php endforeach; ?>
      <?php if (!$ready): ?><p class="form-error">Corrija os itens marcados com ✖ e recarregue esta página.</p><?php endif; ?>
    </section>

    <section class="panel">
      <div class="panel-heading"><h3>2. Dados da instalação</h3></div>
      <?php if ($key === ''): ?>
        <p class="form-error">Para liberar a instalação pelo navegador, adicione ao .env uma linha <code>INSTALL_KEY=uma-chave-secreta-sua</code> (12+ caracteres) e recarregue a página.</p>
      <?php else: ?>
        <?php if ($error): ?><p class="form-error"><?= $e($error) ?></p><?php endif; ?>
        <form method="post" class="stack-form">
          <input type="hidden" name="csrf" value="<?= $e($_SESSION['install_csrf']) ?>">
          <label>Chave de instalação (INSTALL_KEY do .env)<input name="install_key" type="password" required autocomplete="off"></label>
          <div class="grid-2">
            <label>Nome da loja<input name="tenant_name" value="<?= $e($_POST['tenant_name'] ?? env_value('FIRST_TENANT_NAME', 'Pizza Catedral')) ?>" required></label>
            <label>Domínio da loja<input name="domains" value="<?= $e($_POST['domains'] ?? env_value('FIRST_TENANT_DOMAINS', $host ?: 'pizzacatedral.com.br')) ?>" required></label>
            <label>E-mail do administrador da loja<input name="admin_email" type="email" value="<?= $e($_POST['admin_email'] ?? env_value('ADMIN_EMAIL', 'admin@pizzacatedral.com.br')) ?>" required></label>
            <label>Senha do administrador da loja<input name="admin_password" type="password" minlength="8" required autocomplete="new-password"></label>
            <label>E-mail do administrador da plataforma<input name="platform_email" type="email" value="<?= $e($_POST['platform_email'] ?? env_value('PLATFORM_ADMIN_EMAIL', 'plataforma@pizzacatedral.com.br')) ?>" required></label>
            <label>Senha da plataforma<input name="platform_password" type="password" minlength="8" required autocomplete="new-password"></label>
          </div>
          <button class="button primary" type="submit" <?= $ready ? '' : 'disabled' ?>>Instalar agora</button>
        </form>
      <?php endif; ?>
    </section>
  <?php endif; ?>
</div>
</body>
</html>
