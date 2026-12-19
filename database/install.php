<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Execute pelo terminal: php database/install.php'); }
require_once dirname(__DIR__) . '/src/bootstrap.php';

$pdo = db();
$driver = strtolower((string)env_value('DB_DRIVER', 'sqlite'));
$schema = file_get_contents(APP_ROOT . '/database/' . ($driver === 'sqlite' ? 'schema.sqlite.sql' : 'schema.sql'));
if ($schema === false) throw new RuntimeException('Schema não encontrado.');
if ($driver !== 'sqlite') {
    $schema = preg_replace('/^CREATE DATABASE.*?;\s*/is', '', $schema);
    $schema = preg_replace('/^USE .*?;\s*/im', '', $schema);
}
$statements = preg_split('/;\s*(?:\n|$)/', (string)$schema);
foreach ($statements as $statement) { $statement = trim($statement); if ($statement !== '') $pdo->exec($statement); }

$insert = $driver === 'sqlite' ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
$now = now_utc();
$roles = [
    ['Super Admin','super_admin'], ['Administrador','admin'], ['Gerente','manager'], ['Atendente','attendant'],
    ['Cozinha','kitchen'], ['Expedição','dispatch'], ['Entregador','driver'], ['Financeiro','finance'], ['Estoque','inventory'], ['Consulta','viewer']
];
$stmt = $pdo->prepare("$insert INTO roles(name,slug,created_at) VALUES(?,?,?)"); foreach ($roles as $role) $stmt->execute([$role[0],$role[1],$now]);
$permissions = ['dashboard.view','orders.view','orders.manage','customers.view','customers.manage','catalog.view','catalog.manage','delivery.manage','inventory.manage','finance.view','reports.view','integrations.manage','admin.manage','audit.view'];
$stmt = $pdo->prepare("$insert INTO permissions(name,slug,created_at) VALUES(?,?,?)"); foreach ($permissions as $permission) $stmt->execute([$permission,$permission,$now]);
$roleId=(int)$pdo->query("SELECT id FROM roles WHERE slug='super_admin'")->fetchColumn();
$permissionIds=array_flip($pdo->query('SELECT id,slug FROM permissions')->fetchAll(PDO::FETCH_KEY_PAIR));$stmt=$pdo->prepare("$insert INTO role_permissions(role_id,permission_id) VALUES(?,?)");foreach($permissionIds as $pid)$stmt->execute([$roleId,$pid]);
$rolePermissions=['admin'=>array_keys($permissionIds),'manager'=>['dashboard.view','orders.view','orders.manage','customers.view','customers.manage','catalog.view','catalog.manage','delivery.manage','inventory.manage','finance.view','reports.view','integrations.manage'],'attendant'=>['dashboard.view','orders.view','orders.manage','customers.view','customers.manage','catalog.view'],'kitchen'=>['dashboard.view','orders.view','orders.manage'],'dispatch'=>['dashboard.view','orders.view','orders.manage','delivery.manage'],'driver'=>['orders.view','delivery.manage'],'finance'=>['dashboard.view','orders.view','finance.view','reports.view'],'inventory'=>['dashboard.view','catalog.view','inventory.manage','reports.view'],'viewer'=>['dashboard.view','orders.view','customers.view','catalog.view','reports.view']];foreach($rolePermissions as $slug=>$slugs){$ridStmt=$pdo->prepare('SELECT id FROM roles WHERE slug=?');$ridStmt->execute([$slug]);$rid=(int)$ridStmt->fetchColumn();foreach($slugs as $permission)$stmt->execute([$rid,$permissionIds[$permission]]);}
$adminEmail=(string)env_value('ADMIN_EMAIL','admin@pizzacatedral.com.br');
$adminPassword=(string)env_value('ADMIN_PASSWORD','');$generatedPassword=false;
if($adminPassword===''){$adminPassword=substr(strtr(base64_encode(random_bytes(12)),'+/=','xyz'),0,14);$generatedPassword=true;}
$check=$pdo->prepare('SELECT id FROM users WHERE email=?');$check->execute([$adminEmail]);$adminCreated=false;
if(!$check->fetchColumn()){$stmt=$pdo->prepare('INSERT INTO users(role_id,name,email,password_hash,active,created_at,updated_at) VALUES(?,?,?,?,?,?,?)');$stmt->execute([$roleId,'Administrador Pizza Catedral',$adminEmail,password_hash($adminPassword,PASSWORD_DEFAULT),1,$now,$now]);$adminCreated=true;}

// Categorias da loja (as vazias ficam ocultas na loja até receberem produtos)
$categoryStmt=$pdo->prepare("$insert INTO categories(name,slug,display_order,active,created_at,updated_at) VALUES(?,?,?,?,?,?)");
foreach([['Pizzas','pizzas',1],['Bebidas','bebidas',2],['Sobremesas','sobremesas',3]] as $cat){$categoryStmt->execute([$cat[0],$cat[1],$cat[2],1,$now,$now]);}
$catIds=[];foreach($pdo->query('SELECT id,slug FROM categories') as $r)$catIds[$r['slug']]=(int)$r['id'];

// Cardápio de inauguração: qualquer sabor P R$ 35,00 · M R$ 43,00 · G R$ 49,99
$pizzaSizes=[['Pequena 25 cm','p',35.00],['Média 30 cm','m',43.00],['Grande 35 cm','g',49.99]];
$pizzas=[
  ['À Moda da Casa','a-moda-da-casa','Molho, muçarela, presunto, calabresa, bacon, tomate, cebola, pimentão e orégano.','moda-da-casa.jpg',1],
  ['Calabresa','calabresa','Molho, muçarela, calabresa, cebola e orégano.','calabresa.jpg',1],
  ['Napolitana','napolitana','Molho, muçarela, presunto e orégano.','napolitana.jpg',0],
  ['3 Queijos','3-queijos','Molho, muçarela, requeijão cremoso, queijo minas e orégano.','3-queijos.jpg',0],
  ['Portuguesa','portuguesa','Molho, muçarela, presunto, tomate, azeitona, ovo e orégano.','portuguesa.jpg',0],
  ['Caipira','caipira','Molho, muçarela, milho, bacon, azeitona e orégano.','caipira.jpg',0],
  ['Muçarela','mucarela','Molho, muçarela, tomate e orégano.','mucarela.jpg',0],
  ['Lombinho','lombinho','Molho, muçarela, lombinho, cheddar e orégano.','lombinho.jpg',0],
  ['Frango com Requeijão','frango-com-requeijao','Molho, muçarela, frango desfiado, requeijão cremoso e orégano.','frango-requeijao.jpg',0],
];
$productStmt=$pdo->prepare("$insert INTO products(category_id,name,slug,description,image_url,featured,display_order,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?)");
$sizeCheck=$pdo->prepare('SELECT COUNT(*) FROM product_sizes WHERE product_id=?');
$sizeStmt=$pdo->prepare('INSERT INTO product_sizes(product_id,name,slug,price,display_order,created_at,updated_at) VALUES(?,?,?,?,?,?,?)');
$ps=$pdo->prepare('SELECT id FROM products WHERE slug=?');
foreach($pizzas as $i=>$p){$productStmt->execute([$catIds['pizzas'],$p[0],$p[1],$p[2],'assets/images/cardapio/'.$p[3],$p[4],$i+1,$now,$now]);$ps->execute([$p[1]]);$pid=(int)$ps->fetchColumn();$sizeCheck->execute([$pid]);if(!(int)$sizeCheck->fetchColumn()){foreach($pizzaSizes as $o=>$sz)$sizeStmt->execute([$pid,$sz[0],$sz[1],$sz[2],$o+1,$now,$now]);}}

// Configurações da loja (editáveis no painel em "Configurações da loja")
$settingStmt=$pdo->prepare("$insert INTO settings(setting_key,setting_value,is_public,updated_at) VALUES(?,?,?,?)");
foreach([
  ['store_name','Pizza Catedral',1],['tagline','Sabor Divino!',1],['city','Belo Horizonte - MG',1],
  ['whatsapp','5531982573496',1],['phone','5531982573496',1],['phone_display','(31) 98257-3496',1],
  ['address','Rua Geraldo Ferreira de Abreu, 383 – Jardim Guanabara – BH',1],['instagram','pizzacatedralbh',1],['ifood_url','',1],
  ['promo_title','Preço promocional de inauguração',1],['promo_subtitle','Qualquer sabor',1],['promo_note','Preços promocionais por tempo limitado.',1],
  ['store_open','1',1],['closed_message','Estamos fechados no momento. Volte mais tarde!',1],['opening_hours','',1],
  ['pickup_enabled','1',1],['delivery_unlisted','accept',1],['order_minimum','0',1],['currency','BRL',1],
] as $setting)$settingStmt->execute([...$setting,$now]);
log_debug('installer','Banco instalado e seed executado',['driver'=>$driver]);
$out=['success'=>true,'message'=>'Banco instalado com sucesso.','driver'=>$driver,'painel'=>'/painel/','admin_email'=>$adminEmail];
if($adminCreated)$out['admin_password']=$generatedPassword?$adminPassword.'  (gerada agora: anote e troque no painel)':'(definida em ADMIN_PASSWORD)';else $out['admin']='já existia, senha mantida';
echo json_encode($out,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE) . PHP_EOL;
