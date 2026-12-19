<?php
declare(strict_types=1);
/*
 * Cria uma loja pelo terminal (alternativa ao painel /plataforma).
 * Uso: php scripts/create-tenant.php "Nome da Loja" dominio.com.br admin@dominio.com.br [--modelo]
 *      --modelo  copia o cardápio modelo de pizzaria
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once dirname(__DIR__) . '/src/bootstrap.php';
[$name, $domains, $email] = [$argv[1] ?? '', $argv[2] ?? '', $argv[3] ?? ''];
if ($name === '' || $domains === '' || $email === '') { fwrite(STDERR, "Uso: php scripts/create-tenant.php \"Nome\" dominio.com.br[,outro.com.br] admin@email [--modelo]\n"); exit(1); }
$r = provision_tenant(['name' => $name, 'domains' => explode(',', $domains), 'admin_email' => $email, 'template_menu' => in_array('--modelo', $argv, true)]);
echo json_encode($r + ['aviso' => 'Guarde a senha e as credenciais: não serão exibidas novamente.'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
