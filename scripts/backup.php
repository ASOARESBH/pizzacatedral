<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/src/bootstrap.php';

$dir = APP_ROOT . '/storage/backups'; if (!is_dir($dir)) mkdir($dir, 0775, true);
$stamp = gmdate('Ymd_His'); $driver = strtolower((string)env_value('DB_DRIVER','sqlite')); $file = $dir . '/pizza-catedral-' . $stamp . ($driver==='sqlite'?'.sqlite':'.sql');
if ($driver === 'sqlite') {
    $source = APP_ROOT . '/' . ltrim((string)env_value('DB_PATH','storage/pizza.sqlite'), '/');
    if (!is_file($source)) throw new RuntimeException('Banco SQLite ainda não foi instalado.');
    if (!copy($source, $file)) throw new RuntimeException('Falha ao copiar banco SQLite.');
} else {
    $command = sprintf('mysqldump --single-transaction --host=%s --port=%s --user=%s --password=%s %s > %s', escapeshellarg((string)env_value('DB_HOST','127.0.0.1')), escapeshellarg((string)env_value('DB_PORT','3306')), escapeshellarg((string)env_value('DB_USERNAME','root')), escapeshellarg((string)env_value('DB_PASSWORD','')), escapeshellarg((string)env_value('DB_DATABASE','pizza_catedral')), escapeshellarg($file));
    exec($command, $output, $status); if ($status !== 0) throw new RuntimeException('mysqldump falhou.');
}
$retention = max(1,(int)env_value('BACKUP_RETENTION','14'));$files=glob($dir.'/pizza-catedral-*');rsort($files);foreach(array_slice($files,$retention) as $old)@unlink($old);
log_debug('backup','Backup concluído',['driver'=>$driver,'file'=>basename($file),'retention'=>$retention]);echo json_encode(['success'=>true,'file'=>basename($file),'retention'=>$retention],JSON_UNESCAPED_UNICODE).PHP_EOL;
