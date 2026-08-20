<?php
declare(strict_types=1);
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
$adminEmail='admin@pizzacatedral.com.br';$check=$pdo->prepare('SELECT id FROM users WHERE email=?');$check->execute([$adminEmail]);if(!$check->fetchColumn()){$stmt=$pdo->prepare('INSERT INTO users(role_id,name,email,password_hash,active,created_at,updated_at) VALUES(?,?,?,?,?,?,?)');$stmt->execute([$roleId,'Administrador Pizza Catedral',$adminEmail,password_hash('admin123',PASSWORD_DEFAULT),1,$now,$now]);}

$categoryStmt=$pdo->prepare("$insert INTO categories(name,slug,display_order,active,created_at,updated_at) VALUES(?,?,?,?,?,?)");
$categories=[['Pizzas','pizzas',1],['Bebidas','bebidas',2],['Sobremesas','sobremesas',3]];foreach($categories as $cat){$categoryStmt->execute([$cat[0],$cat[1],$cat[2],1,$now,$now]);}
$catIds=[];$q=$pdo->query('SELECT id,slug FROM categories');foreach($q as $r)$catIds[$r['slug']]=(int)$r['id'];
$products=[['Calabresa Especial','calabresa-especial','Mussarela, calabresa fatiada e cebola.','assets/images/pizza_1.jpg',1],['Marguerita Divina','marguerita-divina','Mussarela, tomate fresco, manjericão e parmesão.','assets/images/pizza_2.jpg',1],['Portuguesa','portuguesa','Presunto, ovos, cebola e ervilha.','assets/images/pizza_3.jpg',0],['Frango com Catupiry','frango-com-catupiry','Frango desfiado com Catupiry original.','assets/images/pizza_4.jpg',0],['Bacon Especial','bacon-especial','Mussarela, bacon crocante e milho.','assets/images/pizza_1.jpg',0],['Coca-Cola 2L','coca-cola-2l','Gelada.','',0],['Guaraná 2L','guarana-2l','Gelada.','',0],['Pizza Chocolate','pizza-chocolate','Chocolate com morango.','',0]];
$productStmt=$pdo->prepare("$insert INTO products(category_id,name,slug,description,image_url,featured,display_order,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?)");$sizeStmt=$pdo->prepare("$insert INTO product_sizes(product_id,name,slug,price,display_order,created_at,updated_at) VALUES(?,?,?,?,?,?,?)");foreach($products as $index=>$p){$category=str_contains($p[1],'coca')||str_contains($p[1],'guarana')?'bebidas':(str_contains($p[1],'chocolate')?'sobremesas':'pizzas');$productStmt->execute([$catIds[$category],$p[0],$p[1],$p[2],$p[3],$p[4],$index+1,$now,$now]);$ps=$pdo->prepare('SELECT id FROM products WHERE slug=?');$ps->execute([$p[1]]);$pid=(int)$ps->fetchColumn();if($category==='pizzas'){$basePrices=[[35,45,55],[32,42,52],[38,48,58],[36,46,56],[37,47,57]][$index]??[35,45,55];foreach([['P',$basePrices[0]],['M',$basePrices[1]],['G',$basePrices[2]]] as $s){$sizeStmt->execute([$pid,$s[0],strtolower($s[0]),$s[1],$s[0]==='P'?1:($s[0]==='M'?2:3),$now,$now]);}}else{$sizeStmt->execute([$pid,'Único','unico',$p[1]==='coca-cola-2l'?12:($p[1]==='guarana-2l'?10:35),1,$now,$now]);}}
$areaStmt=$pdo->prepare("$insert INTO delivery_areas(name,slug,city,state,cep,neighborhood,delivery_fee,minimum_order,estimated_min,estimated_max,active,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)");$areaStmt->execute(['Centro','centro','Belo Horizonte','MG','30100','Centro',5,30,30,50,1,$now,$now]);
$settingStmt=$pdo->prepare("$insert INTO settings(setting_key,setting_value,is_public,updated_at) VALUES(?,?,?,?)");foreach([['store_name','Pizza Catedral',1],['city','Belo Horizonte - MG',1],['phone','5531999999999',1],['currency','BRL',1],['order_minimum','30.00',1]] as $setting)$settingStmt->execute([...$setting,$now]);
$couponStmt=$pdo->prepare("$insert INTO coupons(code,type,value,minimum_order,active,created_at,updated_at) VALUES(?,?,?,?,?,?,?)");$couponStmt->execute(['BEMVINDO','percent',10,40,1,$now,$now]);
log_debug('installer','Banco instalado e seed executado',['driver'=>$driver]);
echo json_encode(['success'=>true,'message'=>'Banco instalado com sucesso.','driver'=>$driver,'admin_email'=>$adminEmail,'admin_password'=>'admin123','warning'=>'Troque a senha padrão antes da produção.'],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE) . PHP_EOL;
