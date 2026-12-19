<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/store.php';

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$allowedOrigin = (string)env_value('SITE_ORIGIN', $origin ?: '*');
header('Access-Control-Allow-Origin: ' . ($allowedOrigin ?: '*'));
header('Access-Control-Allow-Credentials: true');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-API-Key, X-CSRF-Token, X-Site-Token, Idempotency-Key');
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
if (method() === 'OPTIONS') { http_response_code(204); exit; }

$route = trim((string)($_GET['route'] ?? ''), '/');
if ($route === '') {
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
    $route = trim(preg_replace('#^/api/v1(?:/index\.php)?#', '', $path), '/');
}
$segments = $route === '' ? [] : explode('/', $route);
$resource = $segments[0] ?? '';
$id = isset($segments[1]) && ctype_digit($segments[1]) ? (int)$segments[1] : null;
$sub = $segments[2] ?? '';

try {
    log_debug('api', 'Requisição recebida', ['method' => method(), 'route' => $route]);
    if ($resource === 'auth') { auth_routes($segments); }
    if ($resource === 'webhooks') { incoming_webhook($segments); }
    if ($resource === 'health') { ok(['status' => 'ok', 'time' => now_utc()]); }
    if ($resource === 'store') { store_routes($segments); }

    $publicGet = method() === 'GET' && in_array($resource, ['products', 'categories', 'addons', 'combos', 'settings', 'delivery-areas', 'menu'], true);
    if ($publicGet) {
        if (!is_public_read()) verify_api_access(false);
        else rate_limit('public:' . client_ip(), (int)env_value('API_RATE_LIMIT', '120'));
    } elseif (in_array($resource, ['orders', 'customers', 'coupons', 'delivery'], true) && !current_user(false)) {
        if (!empty($_SERVER['HTTP_X_SITE_TOKEN'])) verify_site_access(); else verify_api_access(method() !== 'GET');
    } else {
        current_user(true);
        if (!in_array($resource, ['orders', 'customers', 'coupons', 'delivery'], true) || method() !== 'GET') require_csrf();
    }

    switch ($resource) {
        case 'products': catalog_products(); break;
        case 'categories': catalog_categories(); break;
        case 'addons': catalog_addons(); break;
        case 'combos': catalog_combos(); break;
        case 'settings': catalog_settings(); break;
        case 'delivery-areas': catalog_delivery_areas(); break;
        case 'menu': menu(); break;
        case 'customers': customers_route($id, $sub); break;
        case 'orders': orders_route($id, $sub); break;
        case 'coupons': coupons_route($segments[1] ?? $sub); break;
        case 'delivery': delivery_check(); break;
        case 'dashboard': dashboard(); break;
        case 'reports': reports_route(); break;
        case 'admin':
            $adminAction = $segments[1] ?? '';
            if ($adminAction === 'catalog') { if (method() === 'GET' && !$id && !isset($segments[2])) admin_catalog(); $cid = isset($segments[2]) && ctype_digit($segments[2]) ? (int)$segments[2] : null; if (in_array(method(), ['POST', 'PUT'], true)) admin_catalog_save($cid); }
            if ($adminAction === 'bulk-price' && method() === 'POST') admin_bulk_price();
            if ($adminAction === 'settings') admin_settings();
            if ($adminAction === 'upload') admin_upload();
            admin_route($segments); break;
        case 'sync': sync_route(); break;
        default: fail('Endpoint não encontrado.', 404);
    }
} catch (Throwable $e) {
    log_debug('api', 'Erro não tratado', ['error' => $e->getMessage(), 'trace' => substr($e->getTraceAsString(), 0, 2000)]);
    fail(env_value('APP_ENV', 'development') === 'production' ? 'Erro interno.' : $e->getMessage(), 500);
}

function auth_routes(array $segments): never {
    $action = $segments[1] ?? '';
    if ($action === 'login' && method() === 'POST') {
        $data = request_json(); validate_required($data, ['email', 'password']);
        $stmt = db()->prepare('SELECT u.*, r.slug role FROM users u LEFT JOIN roles r ON r.id = u.role_id WHERE u.email = ? AND u.active = 1 LIMIT 1');
        $stmt->execute([safe_string($data['email'], 180)]); $user = $stmt->fetch();
        if (!$user || !password_verify((string)$data['password'], (string)$user['password_hash'])) fail('Credenciais inválidas.', 401);
        start_session();
        session_regenerate_id(true);
        $permissions = db()->prepare('SELECT p.slug FROM permissions p INNER JOIN role_permissions rp ON rp.permission_id = p.id WHERE rp.role_id = ?');
        $permissions->execute([(int)$user['role_id']]);
        $_SESSION['user'] = ['id' => (int)$user['id'], 'name' => $user['name'], 'email' => $user['email'], 'role' => $user['role'] ?? 'consulta', 'permissions' => array_column($permissions->fetchAll(), 'slug')];
        audit('login', 'user', (int)$user['id'], [], ['email' => $user['email']], 'panel');
        ok(['user' => $_SESSION['user'], 'csrf_token' => csrf_token()]);
    }
    if ($action === 'logout' && method() === 'POST') { $user = current_user(false); if ($user) audit('logout', 'user', (int)$user['id']); session_destroy(); ok(); }
    if ($action === 'me' && method() === 'GET') ok(['user' => current_user(false), 'csrf_token' => csrf_token()]);
    if ($action === 'csrf' && method() === 'GET') ok(['csrf_token' => csrf_token()]);
    fail('Ação de autenticação inválida.', 404);
}

function catalog_products(): never {
    $where = ['p.active = 1']; $params = [];
    if (!empty($_GET['category'])) { $where[] = 'c.slug = ?'; $params[] = safe_string($_GET['category']); }
    $sql = 'SELECT p.id,p.category_id,p.name,p.slug,p.description,p.image_url,p.cost,p.available,p.featured,p.display_order,c.name category_name FROM products p LEFT JOIN categories c ON c.id=p.category_id WHERE ' . implode(' AND ', $where) . ' ORDER BY p.featured DESC,p.display_order,p.name';
    $stmt = db()->prepare($sql); $stmt->execute($params); $products = $stmt->fetchAll();
    $sizes = db()->query('SELECT * FROM product_sizes WHERE active = 1 ORDER BY display_order, name')->fetchAll();
    foreach ($products as &$product) { $product['sizes'] = array_values(array_filter($sizes, fn($s) => (int)$s['product_id'] === (int)$product['id'])); }
    ok($products);
}
function catalog_categories(): never { ok(db()->query('SELECT * FROM categories WHERE active=1 ORDER BY display_order,name')->fetchAll()); }
function catalog_addons(): never { ok(db()->query('SELECT * FROM addons WHERE active=1 ORDER BY type,display_order,name')->fetchAll()); }
function catalog_combos(): never { ok(db()->query('SELECT c.*, GROUP_CONCAT(ci.product_id) product_ids FROM combos c LEFT JOIN combo_items ci ON ci.combo_id=c.id WHERE c.active=1 GROUP BY c.id ORDER BY c.display_order,c.name')->fetchAll()); }
function catalog_settings(): never { $rows = db()->query('SELECT setting_key, setting_value, is_public FROM settings WHERE is_public=1')->fetchAll(); $data=[]; foreach($rows as $row) $data[$row['setting_key']]=$row['setting_value']; ok($data); }
function catalog_delivery_areas(): never { $stmt=db()->prepare('SELECT id,name,slug,city,state,cep,latitude,longitude,radius,delivery_fee,minimum_order,estimated_min,estimated_max,active FROM delivery_areas WHERE active=1 ORDER BY name'); $stmt->execute(); ok($stmt->fetchAll()); }
function menu(): never { catalog_products(); }

function customers_route(?int $id, string $sub): never {
    if ($id && $sub === 'loyalty' && method() === 'GET') { $stmt=db()->prepare('SELECT la.*, (SELECT COALESCE(SUM(points),0) FROM loyalty_transactions lt WHERE lt.account_id=la.id) balance FROM loyalty_accounts la WHERE la.customer_id=?'); $stmt->execute([$id]); ok($stmt->fetch() ?: ['customer_id'=>$id,'balance'=>0]); }
    if ($id && method() === 'GET') { $stmt=db()->prepare('SELECT c.*, (SELECT COUNT(*) FROM orders o WHERE o.customer_id=c.id) order_count, (SELECT MAX(created_at) FROM orders o WHERE o.customer_id=c.id) last_order_at FROM customers c WHERE c.id=?'); $stmt->execute([$id]); $customer=$stmt->fetch(); if(!$customer) fail('Cliente não encontrado.',404); $a=db()->prepare('SELECT * FROM customer_addresses WHERE customer_id=? ORDER BY is_default DESC,id DESC'); $a->execute([$id]); $customer['addresses']=$a->fetchAll(); ok($customer); }
    if (method() === 'POST') { $data=request_json(); validate_required($data,['name','phone']); $pdo=db(); $pdo->beginTransaction(); try { $stmt=$pdo->prepare('SELECT id FROM customers WHERE phone=? OR (email IS NOT NULL AND email=?) LIMIT 1'); $stmt->execute([safe_string($data['phone'],30), safe_string($data['email']??'',180)]); $existing=$stmt->fetchColumn(); if($existing){$customerId=(int)$existing; $stmt=$pdo->prepare('UPDATE customers SET name=?, whatsapp=?, email=?, cpf=?, notes=?, consent_marketing=?, updated_at=? WHERE id=?'); $stmt->execute([safe_string($data['name']),safe_string($data['whatsapp']??$data['phone'],30),safe_string($data['email']??'',180),safe_string($data['cpf']??'',20),safe_string($data['notes']??'',1000),(int)($data['consent_marketing']??0),now_utc(),$customerId]);} else {$stmt=$pdo->prepare('INSERT INTO customers(name,phone,whatsapp,email,cpf,notes,consent_marketing,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?)');$stmt->execute([safe_string($data['name']),safe_string($data['phone'],30),safe_string($data['whatsapp']??$data['phone'],30),safe_string($data['email']??'',180),safe_string($data['cpf']??'',20),safe_string($data['notes']??'',1000),(int)($data['consent_marketing']??0),now_utc(),now_utc()]);$customerId=(int)$pdo->lastInsertId();} if(!empty($data['address'])) save_address($customerId,(array)$data['address']); $pdo->commit(); audit('upsert','customer',$customerId,[],['name'=>$data['name'],'phone'=>$data['phone']]); ok(['id'=>$customerId],201);} catch(Throwable $e){$pdo->rollBack();throw $e;} }
    fail('Rota de clientes inválida.',404);
}
function save_address(int $customerId,array $a): void { validate_required($a,['street','number','neighborhood','city','state']); $stmt=db()->prepare('INSERT INTO customer_addresses(customer_id,label,street,number,complement,neighborhood,city,state,cep,reference,is_default,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)'); $stmt->execute([$customerId,safe_string($a['label']??'Principal'),safe_string($a['street']),safe_string($a['number'],30),safe_string($a['complement']??'',120),safe_string($a['neighborhood']),safe_string($a['city']),safe_string($a['state'],2),safe_string($a['cep']??'',12),safe_string($a['reference']??'',255),(int)($a['is_default']??1),now_utc()]); }

function orders_route(?int $id,string $sub): never {
    if ($id && $sub === 'cancel' && method()==='POST') { transition_order($id,'cancelled'); }
    if ($id && $sub === 'status' && method()==='POST') { $d=request_json(); validate_required($d,['status']); transition_order($id,safe_string($d['status'],30)); }
    if ($id && method()==='GET') { $stmt=db()->prepare('SELECT o.*,c.name customer_name,c.phone customer_phone,da.name delivery_area_name,d.name driver_name FROM orders o LEFT JOIN customers c ON c.id=o.customer_id LEFT JOIN delivery_areas da ON da.id=o.delivery_area_id LEFT JOIN deliveries de ON de.order_id=o.id LEFT JOIN drivers d ON d.id=de.driver_id WHERE o.id=?');$stmt->execute([$id]);$order=$stmt->fetch();if(!$order)fail('Pedido não encontrado.',404);$i=db()->prepare('SELECT oi.*,p.name product_name,ps.name size_name FROM order_items oi LEFT JOIN products p ON p.id=oi.product_id LEFT JOIN product_sizes ps ON ps.id=oi.size_id WHERE oi.order_id=?');$i->execute([$id]);$order['items']=$i->fetchAll(); ok($order); }
    if (method()==='GET') { [$page,$per,$offset]=pagination(); $status=$_GET['status']??''; $where=[];$params=[];if($status){$where[]='o.status=?';$params[]=$status;} $count=db()->prepare('SELECT COUNT(*) FROM orders o'.($where?' WHERE '.implode(' AND ',$where):''));$count->execute($params);$stmt=db()->prepare('SELECT o.*,c.name customer_name,c.phone customer_phone FROM orders o LEFT JOIN customers c ON c.id=o.customer_id'.($where?' WHERE '.implode(' AND ',$where):'').' ORDER BY o.created_at DESC LIMIT '.$per.' OFFSET '.$offset);$stmt->execute($params);ok(['items'=>$stmt->fetchAll(),'pagination'=>['page'=>$page,'per_page'=>$per,'total'=>(int)$count->fetchColumn()]]); }
    if (method()==='POST') { create_order(request_json()); }
    fail('Rota de pedidos inválida.',404);
}
function normalize_item_addons(PDO $pdo, array $addons, int $itemQuantity): array { $total=0.0;$normalized=[];foreach($addons as $addon){$addonId=is_array($addon)?(int)($addon['addon_id']??$addon['id']??0):(int)$addon;$quantity=max(1,min(10,(int)(is_array($addon)?($addon['quantity']??1):1)));$s=$pdo->prepare('SELECT id,name,price FROM addons WHERE id=? AND active=1 AND available=1');$s->execute([$addonId]);$row=$s->fetch();if(!$row)fail('Adicional indisponível.',422,['addon_id'=>$addonId]);$unit=money($row['price']);$line=money($unit*$quantity*$itemQuantity);$total+=$line;$normalized[]=['addon_id'=>$addonId,'quantity'=>$quantity,'unit_price'=>$unit,'line_total'=>$line];}return ['total'=>$total,'items'=>$normalized]; }
function create_order(array $data): never {
    validate_required($data,['items','payment_method']); if(!is_array($data['items'])||count($data['items'])<1)fail('O pedido precisa ter itens.',422); $pdo=db();$pdo->beginTransaction();
    try { $external=safe_string($data['external_order_id']??'',120);$idem=safe_string($_SERVER['HTTP_IDEMPOTENCY_KEY']??$data['idempotency_key']??'',120);if($external||$idem){$s=$pdo->prepare('SELECT id FROM orders WHERE (external_order_id IS NOT NULL AND external_order_id=?) OR (idempotency_key IS NOT NULL AND idempotency_key=?) LIMIT 1');$s->execute([$external,$idem]);if($found=$s->fetchColumn()){$pdo->rollBack();ok(['id'=>(int)$found,'duplicate'=>true]);}}
        $customerId=(int)($data['customer_id']??0); if(!$customerId&&isset($data['customer'])){$customerPayload=$data['customer'];$s=$pdo->prepare('SELECT id FROM customers WHERE phone=? LIMIT 1');$s->execute([safe_string($customerPayload['phone']??'',30)]);$customerId=(int)($s->fetchColumn()?:0);if(!$customerId){$s=$pdo->prepare('INSERT INTO customers(name,phone,whatsapp,email,created_at,updated_at) VALUES(?,?,?,?,?,?)');$s->execute([safe_string($customerPayload['name']??'Cliente'),safe_string($customerPayload['phone']??'',30),safe_string($customerPayload['whatsapp']??'',30),safe_string($customerPayload['email']??'',180),now_utc(),now_utc()]);$customerId=(int)$pdo->lastInsertId();}}
        $subtotal=0.0;$normalized=[];foreach($data['items'] as $item){$qty=max(1,min(99,(int)($item['quantity']??1)));$productId=(int)($item['product_id']??0);$sizeId=(int)($item['size_id']??0);$unit=0.0;$productName=safe_string($item['name']??'Item');if($productId){$q=$pdo->prepare('SELECT p.name,p.available,ps.price FROM products p LEFT JOIN product_sizes ps ON ps.product_id=p.id AND ps.id=? WHERE p.id=? AND p.active=1');$q->execute([$sizeId,$productId]);$row=$q->fetch();if(!$row||!(int)$row['available'])fail('Produto indisponível.',422,['product_id'=>$productId]);$unit=money($row['price']);$productName=$row['name'];}if($unit<=0)fail('Item sem preço oficial.',422,['item'=>$productName]);$addonData=normalize_item_addons($pdo,(array)($item['addons']??[]),$qty);$line=money($unit*$qty+$addonData['total']);$subtotal+=$line;$normalized[]=['product_id'=>$productId,'size_id'=>$sizeId?:null,'name'=>$productName,'quantity'=>$qty,'unit_price'=>$unit,'line_total'=>$line,'addons'=>$addonData['items']];}
        $discount=0.0;if(!empty($data['coupon_code'])){$coupon=coupon_for_code(safe_string($data['coupon_code']));if($coupon){$discount=calculate_discount($coupon,$subtotal);}}
        $deliveryFee=money($data['delivery_fee']??0);$total=max(0,money($subtotal-$discount+$deliveryFee));$stmt=$pdo->prepare('INSERT INTO orders(external_order_id,idempotency_key,customer_id,status,subtotal,discount,delivery_fee,total,payment_method,payment_status,delivery_address,notes,source,utm,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');$address=$data['delivery_address']??[];$stmt->execute([$external?:null,$idem?:null,$customerId?:null,'received',$subtotal,$discount,$deliveryFee,$total,safe_string($data['payment_method'],30),'pending',json_encode($address,JSON_UNESCAPED_UNICODE),safe_string($data['notes']??'',1000),safe_string($data['source']??'site',40),json_encode($data['utm']??[],JSON_UNESCAPED_UNICODE),now_utc(),now_utc()]);$orderId=(int)$pdo->lastInsertId();$itemStmt=$pdo->prepare('INSERT INTO order_items(order_id,product_id,size_id,name,quantity,unit_price,line_total,created_at) VALUES(?,?,?,?,?,?,?,?)');$addonStmt=$pdo->prepare('INSERT INTO order_item_addons(order_item_id,addon_id,quantity,unit_price) VALUES(?,?,?,?)');foreach($normalized as $item){$itemStmt->execute([$orderId,$item['product_id']?:null,$item['size_id'],$item['name'],$item['quantity'],$item['unit_price'],$item['line_total'],now_utc()]);$itemId=(int)$pdo->lastInsertId();foreach($item['addons'] as $addon)$addonStmt->execute([$itemId,$addon['addon_id'],$addon['quantity'],$addon['unit_price']]);}$paymentStmt=$pdo->prepare('INSERT INTO payments(order_id,method,status,amount,created_at,updated_at) VALUES(?,?,?,?,?,?)');$paymentStmt->execute([$orderId,safe_string($data['payment_method'],30),'pending',$total,now_utc(),now_utc()]);
        if($customerId){$pdo->prepare('UPDATE customers SET total_orders=total_orders+1,last_order_at=?,updated_at=? WHERE id=?')->execute([now_utc(),now_utc(),$customerId]);} $pdo->commit();audit('create','order',$orderId,[],['total'=>$total,'source'=>$data['source']??'site']);enqueue_webhook('order.created',['order_id'=>$orderId,'status'=>'received']);ok(['id'=>$orderId,'status'=>'received','subtotal'=>$subtotal,'discount'=>$discount,'delivery_fee'=>$deliveryFee,'total'=>$total],201);
    } catch(Throwable $e){$pdo->rollBack();throw $e;}
}
function transition_order(int $id,string $status): never { $allowed=['new','received','confirmed','preparing','ready','out_for_delivery','delivered','cancelled'];if(!in_array($status,$allowed,true))fail('Status inválido.',422);$s=db()->prepare('SELECT * FROM orders WHERE id=?');$s->execute([$id]);$order=$s->fetch();if(!$order)fail('Pedido não encontrado.',404);$set=['status=?','updated_at=?'];$params=[$status,now_utc()];$timestampColumns=['delivered'=>'delivered_at','out_for_delivery'=>'out_for_delivery_at','ready'=>'ready_at','cancelled'=>'cancelled_at'];if(isset($timestampColumns[$status])){$set[]=$timestampColumns[$status].'=?';$params[]=now_utc();}$params[]=$id;$stmt=db()->prepare('UPDATE orders SET '.implode(',',$set).' WHERE id=?');$stmt->execute($params);audit('status_change','order',$id,['status'=>$order['status']],['status'=>$status]);enqueue_webhook('order.'.str_replace('_','-',$status),['order_id'=>$id,'status'=>$status]);ok(['id'=>$id,'status'=>$status]); }

function coupons_route(string $sub): never { if($sub==='validate'&&method()==='POST'){$d=request_json();validate_required($d,['code','subtotal']);$coupon=coupon_for_code(safe_string($d['code']));if(!$coupon)fail('Cupom inválido ou expirado.',422);$discount=calculate_discount($coupon,money($d['subtotal']));ok(['valid'=>true,'discount'=>$discount,'coupon'=>$coupon]);} fail('Rota de cupons inválida.',404); }
function coupon_for_code(string $code): ?array { $s=db()->prepare('SELECT * FROM coupons WHERE code=? AND active=1 AND (valid_from IS NULL OR valid_from<=?) AND (valid_until IS NULL OR valid_until>=?) LIMIT 1');$s->execute([$code,now_utc(),now_utc()]);return $s->fetch()?:null; }
function calculate_discount(array $coupon,float $subtotal): float { if($subtotal<(float)$coupon['minimum_order'])return 0.0;return $coupon['type']==='percent'?round($subtotal*(float)$coupon['value']/100,2):min($subtotal,(float)$coupon['value']); }
function delivery_check(): never { $d=method()==='GET'?$_GET:request_json();validate_required($d,['subtotal']);$cep=safe_string($d['cep']??'',12);$neighborhood=safe_string($d['neighborhood']??'',120);$sql="SELECT * FROM delivery_areas WHERE active=1 AND (?='' OR cep=? OR neighborhood=?) ORDER BY id LIMIT 1";$s=db()->prepare($sql);$s->execute([$cep,$cep,$neighborhood]);$area=$s->fetch();if(!$area)fail('Endereço fora da área de entrega.',422);if(money($d['subtotal'])<(float)$area['minimum_order'])fail('Pedido abaixo do mínimo da área.',422,['minimum_order'=>(float)$area['minimum_order']]);ok(['available'=>true,'area'=>$area]); }

function dashboard(): never { require_permission('dashboard.view');$today=gmdate('Y-m-d');$pdo=db();$stats=[];$stats['orders_now']=(int)$pdo->query("SELECT COUNT(*) FROM orders WHERE status NOT IN ('delivered','cancelled')")->fetchColumn();$stats['preparing']=(int)$pdo->query("SELECT COUNT(*) FROM orders WHERE status='preparing'")->fetchColumn();$stats['ready']=(int)$pdo->query("SELECT COUNT(*) FROM orders WHERE status='ready'")->fetchColumn();$stats['out_for_delivery']=(int)$pdo->query("SELECT COUNT(*) FROM orders WHERE status='out_for_delivery'")->fetchColumn();$stats['delivered_today']=(int)$pdo->query("SELECT COUNT(*) FROM orders WHERE status='delivered' AND substr(created_at,1,10)= '{$today}'")->fetchColumn();$stats['revenue_today']=(float)$pdo->query("SELECT COALESCE(SUM(total),0) FROM orders WHERE status<>'cancelled' AND substr(created_at,1,10)= '{$today}'")->fetchColumn();$stats['average_ticket']=$stats['delivered_today']?round($stats['revenue_today']/$stats['delivered_today'],2):0;$prepExpression = strtolower((string)env_value('DB_DRIVER','sqlite')) === 'sqlite' ? '(julianday(ready_at)-julianday(created_at))*1440' : 'TIMESTAMPDIFF(MINUTE,created_at,ready_at)';$stats['avg_prep_min']=(float)$pdo->query("SELECT COALESCE(AVG($prepExpression),0) FROM orders WHERE ready_at IS NOT NULL AND substr(created_at,1,10)= '{$today}'")->fetchColumn();$latest=$pdo->query("SELECT o.id,o.status,o.total,o.created_at,c.name customer_name FROM orders o LEFT JOIN customers c ON c.id=o.customer_id ORDER BY o.created_at DESC LIMIT 12")->fetchAll();ok(['stats'=>$stats,'latest_orders'=>$latest]); }
function reports_route(): never { require_permission('reports.view');$type=safe_string($_GET['type']??'sales');$pdo=db();if($type==='products')$rows=$pdo->query("SELECT oi.name,SUM(oi.quantity) quantity,SUM(oi.line_total) revenue FROM order_items oi JOIN orders o ON o.id=oi.order_id WHERE o.status<>'cancelled' GROUP BY oi.name ORDER BY quantity DESC")->fetchAll();elseif($type==='customers')$rows=$pdo->query("SELECT c.name,c.phone,COUNT(o.id) orders,COALESCE(SUM(o.total),0) revenue FROM customers c LEFT JOIN orders o ON o.customer_id=c.id GROUP BY c.id ORDER BY revenue DESC")->fetchAll();else $rows=$pdo->query("SELECT substr(created_at,1,10) day,COUNT(*) orders,SUM(total) revenue,AVG(total) average_ticket FROM orders WHERE status<>'cancelled' GROUP BY day ORDER BY day DESC LIMIT 90")->fetchAll();if(($_GET['format']??'')==='csv'){header('Content-Type:text/csv; charset=utf-8');header('Content-Disposition:attachment; filename=relatorio-'.$type.'.csv');$out=fopen('php://output','w');if($rows)fputcsv($out,array_keys($rows[0]));foreach($rows as $row)fputcsv($out,$row);exit;}ok(['type'=>$type,'rows'=>$rows]); }

function admin_route(array $segments): never { $resource=$segments[1]??'';$id=isset($segments[2])&&ctype_digit($segments[2])?(int)$segments[2]:null;$permissionMap=['products'=>'catalog.manage','categories'=>'catalog.manage','addons'=>'catalog.manage','combos'=>'catalog.manage','delivery-areas'=>'delivery.manage','drivers'=>'delivery.manage','deliveries'=>'delivery.manage','customers'=>'customers.manage','coupons'=>'catalog.manage','ingredients'=>'inventory.manage'];require_permission($permissionMap[$resource]??'admin.manage');$map=['products'=>['table'=>'products','fields'=>['category_id','name','slug','description','image_url','cost','available','featured','display_order']],'categories'=>['table'=>'categories','fields'=>['name','slug','display_order','active']],'addons'=>['table'=>'addons','fields'=>['type','name','description','price','cost','available','display_order']],'combos'=>['table'=>'combos','fields'=>['name','slug','description','price','valid_from','valid_until','available','display_order']],'delivery-areas'=>['table'=>'delivery_areas','fields'=>['name','slug','city','state','cep','neighborhood','latitude','longitude','radius','delivery_fee','minimum_order','estimated_min','estimated_max','active']],'drivers'=>['table'=>'drivers','fields'=>['name','phone','status','document','notes','active']],'deliveries'=>['table'=>'deliveries','fields'=>['order_id','driver_id','status','route_notes']],'customers'=>['table'=>'customers','fields'=>['name','phone','whatsapp','email','cpf','notes','consent_marketing']],'coupons'=>['table'=>'coupons','fields'=>['code','type','value','minimum_order','valid_from','valid_until','usage_limit','active']],'ingredients'=>['table'=>'ingredients','fields'=>['name','unit','minimum_stock','average_cost','active']]];if(!isset($map[$resource]))fail('Recurso administrativo não suportado.',404);$cfg=$map[$resource];$table=$cfg['table'];if(method()==='GET'){if($id){$s=db()->prepare("SELECT * FROM $table WHERE id=?");$s->execute([$id]);$row=$s->fetch();if(!$row)fail('Registro não encontrado.',404);ok($row);}[$page,$per,$offset]=pagination();$rows=db()->query("SELECT * FROM $table ORDER BY id DESC LIMIT $per OFFSET $offset")->fetchAll();ok(['items'=>$rows,'pagination'=>['page'=>$page,'per_page'=>$per]]);} $data=request_json();if(method()==='POST'&&in_array('slug',$cfg['fields'],true)&&trim((string)($data['slug']??''))===''&&!empty($data['name']??$data['code']??''))$data['slug']=(string)($data['name']??$data['code']);if(method()==='POST'&&$table==='delivery_areas'){$data['city']=($data['city']??'')!==''?$data['city']:'Belo Horizonte';$data['state']=($data['state']??'')!==''?$data['state']:'MG';if(($data['neighborhood']??'')==='')$data['neighborhood']=$data['name']??'';}$fields=$cfg['fields'];$values=[];$columns=[];foreach($fields as $field){if(array_key_exists($field,$data)&&$data[$field]!==''&&$data[$field]!==null){$columns[]=$field;$values[]=$field==='slug'?normalize_slug((string)$data[$field]):$data[$field];}}if(!$columns)fail('Nenhum campo válido.',422);if(method()==='POST'){$marks=implode(',',array_fill(0,count($columns),'?'));$s=db()->prepare("INSERT INTO $table (".implode(',',$columns).",created_at,updated_at) VALUES ($marks,?,?)");$s->execute([...$values,now_utc(),now_utc()]);$newId=(int)db()->lastInsertId();audit('create',$table,$newId,[],$data);ok(['id'=>$newId],201);}if($id&&(method()==='PUT'||method()==='PATCH')){$set=implode(',',array_map(fn($c)=>"$c=?",$columns));$s=db()->prepare("UPDATE $table SET $set,updated_at=? WHERE id=?");$s->execute([...$values,now_utc(),$id]);audit('update',$table,$id,[],$data);ok(['id'=>$id]);}if($id&&method()==='DELETE'){$s=db()->prepare("UPDATE $table SET active=0,updated_at=? WHERE id=?");$s->execute([now_utc(),$id]);audit('archive',$table,$id);ok(['id'=>$id]);}fail('Método não suportado.',405); }
function sync_route(): never { require_permission('integrations.manage');$resource=safe_string($_GET['resource']??'menu');if($resource==='menu')catalog_products();fail('Sincronização não suportada.',404); }

function incoming_webhook(array $segments): never { if(method()!=='POST')fail('Método não suportado.',405);$signature=$_SERVER['HTTP_X_WEBHOOK_SIGNATURE']??'';$payload=file_get_contents('php://input')?:'';$secret=(string)env_value('ERP_WEBHOOK_SECRET','');$expected=hash_hmac('sha256',$payload,$secret);if(!$secret||!$signature||!hash_equals($expected,$signature))fail('Assinatura de webhook inválida.',401);$data=json_decode($payload,true)?:[];$stmt=db()->prepare('INSERT INTO webhooks(direction,event,payload,signature,status,retry_count,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?)');$stmt->execute(['inbound',$segments[1]??'unknown',json_encode(redact($data),JSON_UNESCAPED_UNICODE),$signature,'received',0,now_utc(),now_utc()]);ok(['received'=>true],202); }
function enqueue_webhook(string $event,array $payload): void { try{$stmt=db()->prepare('INSERT INTO webhooks(direction,event,payload,status,retry_count,created_at,updated_at) VALUES(?,?,?,?,?,?,?)');$stmt->execute(['outbound',$event,json_encode($payload,JSON_UNESCAPED_UNICODE),'pending',0,now_utc(),now_utc()]);}catch(Throwable $e){log_debug('webhook','Falha ao enfileirar webhook',['error'=>$e->getMessage()]);} }
