<?php
declare(strict_types=1);
/**
 * Entrega: busca de CEP, geolocalização, distância e cálculo da taxa.
 *
 * Serviços gratuitos (sem chave), sempre chamados pelo servidor e com cache em storage/cache/geo:
 *   CEP ............ ViaCEP → BrasilAPI → AwesomeAPI
 *   Coordenadas .... Nominatim/OpenStreetMap (endereço com número) → AwesomeAPI (centro do CEP) → BrasilAPI
 *   Distância ...... OSRM (rota pelas ruas) → linha reta × fator de estrada
 *
 * Regra da taxa (fallback em cascata):
 *   1. Modo "distância": km (só ida ou ida e volta) × valor do km do NÍVEL do cliente/dia
 *      (sem nível correspondente → valor padrão do km), respeitando taxa mínima e raio máximo.
 *   2. Se não der para localizar o endereço → taxa da área cadastrada para o bairro/CEP.
 *   3. Se o bairro não estiver cadastrado → "a confirmar" ou recusar (configuração delivery_unlisted).
 */

const GEO_UA = 'PizzaCatedral-Delivery/1.0 (+https://pizzacatedral.com.br)';

/* ---------- HTTP com cache ---------- */

function geo_cache_dir(): string {
    $dir = APP_ROOT . '/storage/cache/geo';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    return $dir;
}

/** GET JSON com timeout curto e cache (dias). Em testes (fora de produção) aceita respostas simuladas. */
function geo_get_json(string $url, int $cacheDays = 30, int $timeout = 5): ?array {
    $fixtures = (string)env_value('GEO_FIXTURES', '');
    if ($fixtures !== '' && env_value('APP_ENV', 'development') !== 'production') {
        // Mesma regra do Nominatim real: busca livre (q) junto com campos estruturados dá erro 400.
        if (str_contains($url, 'nominatim.openstreetmap.org') && preg_match('/[?&]q=/', $url) && preg_match('/[?&](street|city|state|country|postalcode)=/', $url)) return null;
        $map = json_decode((string)@file_get_contents(APP_ROOT . '/' . $fixtures), true) ?: [];
        foreach ($map as $needle => $response) if (str_contains($url, $needle)) return $response;
        return null;
    }
    $file = geo_cache_dir() . '/' . sha1($url) . '.json';
    if (is_file($file) && filemtime($file) > time() - $cacheDays * 86400) {
        $cached = json_decode((string)file_get_contents($file), true);
        if (is_array($cached)) return $cached ?: null;
    }
    if (str_contains($url, 'nominatim.openstreetmap.org')) geo_nominatim_wait();
    $body = null; $status = 0;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_USERAGENT => GEO_UA,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Accept-Language: pt-BR'], CURLOPT_FOLLOWLOCATION => false]);
        $body = curl_exec($ch); $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    } else {
        $ctx = stream_context_create(['http' => ['timeout' => $timeout, 'header' => "User-Agent: " . GEO_UA . "\r\nAccept: application/json\r\n", 'ignore_errors' => true]]);
        $body = @file_get_contents($url, false, $ctx);
        $status = isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m) ? (int)$m[1] : 0;
    }
    $data = is_string($body) && $status >= 200 && $status < 300 ? json_decode($body, true) : null;
    if (is_array($data)) { @file_put_contents($file, json_encode($data)); return $data; }
    if ($status === 404 || $status === 400) @file_put_contents($file, '[]'); // CEP inexistente: não repetir a consulta
    log_debug('geo', 'Falha em serviço externo', ['url' => preg_replace('/\?.*/', '?…', $url), 'status' => $status]);
    return null;
}

/**
 * O OpenStreetMap (Nominatim) aceita no máximo 1 consulta por segundo e recusa (429) o excesso.
 * Um cálculo de taxa pode fazer várias consultas seguidas (endereço, rua, bairro), então espaçamos
 * as chamadas entre todos os acessos do servidor com um arquivo de trava.
 */
function geo_nominatim_wait(): void {
    $fh = @fopen(geo_cache_dir() . '/nominatim.lock', 'c+');
    if (!$fh) { usleep(1100000); return; }
    flock($fh, LOCK_EX);
    $last = (float)stream_get_contents($fh);
    $wait = $last + 1.1 - microtime(true);
    if ($wait > 0) usleep((int)min(1500000, $wait * 1000000));
    ftruncate($fh, 0); rewind($fh); fwrite($fh, (string)microtime(true)); fflush($fh);
    flock($fh, LOCK_UN); fclose($fh);
}

/* ---------- CEP ---------- */

function cep_lookup(string $cep): ?array {
    $cep = preg_replace('/\D/', '', $cep) ?? '';
    if (strlen($cep) !== 8) return null;
    $out = null;
    if (($v = geo_get_json("https://viacep.com.br/ws/$cep/json/")) && empty($v['erro']) && !empty($v['localidade'])) {
        $out = ['cep' => $cep, 'street' => $v['logradouro'] ?? '', 'neighborhood' => $v['bairro'] ?? '', 'city' => $v['localidade'], 'state' => $v['uf'] ?? '', 'source' => 'viacep'];
    }
    $b = geo_get_json("https://brasilapi.com.br/api/cep/v2/$cep");
    if (!$out && $b && !empty($b['city'])) {
        $out = ['cep' => $cep, 'street' => $b['street'] ?? '', 'neighborhood' => $b['neighborhood'] ?? '', 'city' => $b['city'], 'state' => $b['state'] ?? '', 'source' => 'brasilapi'];
    }
    $a = geo_get_json("https://cep.awesomeapi.com.br/json/$cep");
    if (!$out && $a && !empty($a['city'])) {
        $out = ['cep' => $cep, 'street' => $a['address'] ?? '', 'neighborhood' => $a['district'] ?? '', 'city' => $a['city'], 'state' => $a['state'] ?? '', 'source' => 'awesomeapi'];
    }
    if (!$out) return null;
    // Coordenadas do centro do CEP (quando o serviço informa)
    if ($a && is_numeric($a['lat'] ?? null) && is_numeric($a['lng'] ?? null)) { $out['lat'] = (float)$a['lat']; $out['lng'] = (float)$a['lng']; $out['coord_source'] = 'awesomeapi'; }
    elseif ($b && is_numeric($b['location']['coordinates']['latitude'] ?? null)) { $out['lat'] = (float)$b['location']['coordinates']['latitude']; $out['lng'] = (float)$b['location']['coordinates']['longitude']; $out['coord_source'] = 'brasilapi'; }
    return $out;
}

/* ---------- Coordenadas ---------- */

function valid_coords($lat, $lng): bool { return is_numeric($lat) && is_numeric($lng) && abs((float)$lat) <= 90 && abs((float)$lng) <= 180 && !((float)$lat == 0.0 && (float)$lng == 0.0); }

/** Distância máxima (km) entre o ponto achado e o centro do bairro informado. Acima disso o ponto é descartado. */
const GEO_MAX_KM_FROM_NEIGHBORHOOD = 3.0;

/**
 * Coordenadas do endereço do cliente, da mais precisa para a menos precisa:
 * endereço com número → rua → centro do CEP → centro do bairro.
 * Cada ponto é conferido com o centro do bairro: alguns serviços de CEP devolvem o centro da cidade
 * (ex.: Praça Sete em BH) quando não conhecem o CEP, e uma rua com o mesmo nome pode existir em outro bairro.
 */
function geocode_address(array $a): ?array {
    $street = trim((string)($a['street'] ?? '')); $number = trim((string)($a['number'] ?? ''));
    $city = trim((string)($a['city'] ?? '')); $state = trim((string)($a['state'] ?? ''));
    $hoodName = trim((string)($a['neighborhood'] ?? ''));
    $cepInfo = !empty($a['cep']) ? cep_lookup((string)$a['cep']) : null;
    if ($cepInfo) { $city = $city ?: $cepInfo['city']; $state = $state ?: $cepInfo['state']; $street = $street ?: $cepInfo['street']; $hoodName = $hoodName ?: (string)$cepInfo['neighborhood']; }
    $osm = function (array $params): ?array {
        // Busca livre (q) não aceita campos estruturados como country: o Nominatim responde 400.
        $extra = isset($params['q']) ? [] : ['country' => 'Brasil'];
        $n = geo_get_json('https://nominatim.openstreetmap.org/search?' . http_build_query($params + $extra + ['format' => 'jsonv2', 'limit' => 1, 'countrycodes' => 'br']), 60);
        return $n && valid_coords($n[0]['lat'] ?? null, $n[0]['lon'] ?? null) ? ['lat' => (float)$n[0]['lat'], 'lng' => (float)$n[0]['lon']] : null;
    };
    $hood = null; $hoodDone = false;
    $getHood = function () use (&$hood, &$hoodDone, $osm, $hoodName, $city, $state): ?array {
        if (!$hoodDone) { $hoodDone = true; $hood = $hoodName !== '' && $city !== '' ? $osm(['q' => implode(', ', array_filter([$hoodName, $city, $state, 'Brasil']))]) : null; }
        return $hood;
    };
    $plausible = function (array $p) use ($getHood): bool {
        $h = $getHood();
        // BrasilAPI costuma devolver o centro da cidade quando não conhece o CEP: só vale se o bairro confirmar.
        if (!$h) return $p['source'] !== 'brasilapi';
        return haversine_km($p['lat'], $p['lng'], $h['lat'], $h['lng']) <= GEO_MAX_KM_FROM_NEIGHBORHOOD;
    };
    $candidates = [];
    if ($street !== '' && $city !== '') {
        if ($number !== '') $candidates[] = fn() => ($p = $osm(['street' => "$number $street", 'city' => $city, 'state' => $state])) ? $p + ['precision' => 'endereco', 'source' => 'openstreetmap'] : null;
        $candidates[] = fn() => ($p = $osm(['street' => $street, 'city' => $city, 'state' => $state])) ? $p + ['precision' => 'rua', 'source' => 'openstreetmap'] : null;
    }
    if ($cepInfo && valid_coords($cepInfo['lat'] ?? null, $cepInfo['lng'] ?? null)) {
        $candidates[] = fn() => ['lat' => (float)$cepInfo['lat'], 'lng' => (float)$cepInfo['lng'], 'precision' => 'cep', 'source' => $cepInfo['coord_source'] ?? $cepInfo['source']];
    }
    $fallback = null;
    foreach ($candidates as $c) {
        $p = $c();
        if (!$p) continue;
        if ($plausible($p)) return $p;
        $fallback ??= $p;
        log_debug('geo', 'Ponto descartado: longe do bairro informado', ['precision' => $p['precision'], 'source' => $p['source'], 'bairro' => $hoodName]);
    }
    if ($h = $getHood()) return $h + ['precision' => 'bairro', 'source' => 'openstreetmap'];
    // Sem bairro para conferir: não usa ponto da BrasilAPI (a taxa cai para área/"a confirmar" em vez de sair errada).
    return $fallback && $fallback['source'] !== 'brasilapi' ? $fallback : null;
}

/**
 * Lê coordenadas de: "lat, lng" | link do Google Maps (@lat,lng / !3d…!4d… / ?q=lat,lng) |
 * link curto do Google (maps.app.goo.gl, goo.gl/maps, g.page — o servidor segue o redirecionamento).
 */
function parse_location_input(string $input): ?array {
    $input = trim($input);
    $grab = function (string $s): ?array {
        $s = urldecode($s);
        foreach (['/!3d(-?\d{1,2}\.\d+)!4d(-?\d{1,3}\.\d+)/', '/[?&](?:q|ll|query|destination|center)=(-?\d{1,2}\.\d+),\s*(-?\d{1,3}\.\d+)/', '/@(-?\d{1,2}\.\d+),(-?\d{1,3}\.\d+)/', '/^\s*(-?\d{1,2}\.\d+)\s*[,; ]\s*(-?\d{1,3}\.\d+)\s*$/'] as $re) {
            if (preg_match($re, $s, $m) && valid_coords($m[1], $m[2])) return ['lat' => (float)$m[1], 'lng' => (float)$m[2]];
        }
        return null;
    };
    if ($c = $grab($input)) return $c;
    $url = $input;
    for ($i = 0; $i < 5 && preg_match('#^https?://#i', $url); $i++) {
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        // Só segue links do Google (evita acessar endereços arbitrários pelo servidor)
        if (!preg_match('/(^|\.)(google\.[a-z.]+|goo\.gl|g\.page|app\.goo\.gl)$/', $host) || !function_exists('curl_init')) break;
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_NOBODY => false, CURLOPT_TIMEOUT => 6, CURLOPT_FOLLOWLOCATION => false, CURLOPT_USERAGENT => 'Mozilla/5.0']);
        $resp = (string)curl_exec($ch); curl_close($ch);
        if (preg_match('/^location:\s*(\S+)/im', $resp, $m)) { $url = $m[1]; if ($c = $grab($url)) return $c; continue; }
        if ($c = $grab($resp)) return $c;
        break;
    }
    return null;
}

/** Coordenadas a partir de um endereço em texto (ex.: endereço da loja). */
function geocode_text(string $text): ?array {
    $q = http_build_query(['q' => $text . ', Brasil', 'format' => 'jsonv2', 'limit' => 1, 'countrycodes' => 'br']);
    $n = geo_get_json("https://nominatim.openstreetmap.org/search?$q", 60);
    return $n && valid_coords($n[0]['lat'] ?? null, $n[0]['lon'] ?? null) ? ['lat' => (float)$n[0]['lat'], 'lng' => (float)$n[0]['lon'], 'label' => $n[0]['display_name'] ?? ''] : null;
}

/* ---------- Distância ---------- */

function haversine_km(float $lat1, float $lng1, float $lat2, float $lng2): float {
    $r = 6371.0; $dLat = deg2rad($lat2 - $lat1); $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
    return 2 * $r * asin(min(1, sqrt($a)));
}

/** Distância só de ida em km: rota pelas ruas (OSRM) ou linha reta × fator. */
function route_km(array $from, array $to, array $settings): array {
    if (($settings['delivery_routing'] ?? 'osrm') === 'osrm') {
        $coords = sprintf('%.6f,%.6f;%.6f,%.6f', $from['lng'], $from['lat'], $to['lng'], $to['lat']);
        $r = geo_get_json("https://router.project-osrm.org/route/v1/driving/$coords?overview=false", 30, 6);
        if ($r && ($r['code'] ?? '') === 'Ok' && isset($r['routes'][0]['distance'])) {
            return ['km' => round($r['routes'][0]['distance'] / 1000, 2), 'method' => 'rota', 'minutes' => (int)round(($r['routes'][0]['duration'] ?? 0) / 60)];
        }
    }
    $factor = (float)str_replace(',', '.', (string)($settings['delivery_road_factor'] ?? '1.3')) ?: 1.3;
    return ['km' => round(haversine_km($from['lat'], $from['lng'], $to['lat'], $to['lng']) * $factor, 2), 'method' => 'linha_reta', 'minutes' => null];
}

/* ---------- Níveis ---------- */

function delivery_levels(array $settings): array {
    $levels = json_decode((string)($settings['delivery_levels'] ?? '[]'), true);
    $out = [];
    foreach (is_array($levels) ? $levels : [] as $i => $l) {
        if (!is_array($l) || !is_numeric(str_replace(',', '.', (string)($l['price'] ?? '')))) continue;
        $out[] = ['name' => safe_string($l['name'] ?? ('Nível ' . ($i + 1)), 40), 'min' => max(0, (int)($l['min'] ?? 0)),
            'max' => ($l['max'] ?? '') === '' || $l['max'] === null ? null : (int)$l['max'], 'price' => money(str_replace(',', '.', (string)$l['price']))];
    }
    return $out;
}

/** Quantidade de entregas que define o nível: do cliente (pelo WhatsApp) ou da loja no dia. */
function delivery_level_count(array $settings, string $phone): ?int {
    if (($settings['delivery_level_basis'] ?? 'customer') === 'day') {
        $s = db()->prepare("SELECT COUNT(*) FROM orders WHERE tenant_id=? AND status<>'cancelled' AND delivery_fee>0 AND substr(created_at,1,10)=?");
        $s->execute([tid(), gmdate('Y-m-d')]);
        return (int)$s->fetchColumn();
    }
    $phone = preg_replace('/\D/', '', $phone) ?? '';
    if (strlen($phone) < 10) return null;
    $s = db()->prepare("SELECT COUNT(*) FROM orders o JOIN customers c ON c.id=o.customer_id AND c.tenant_id=o.tenant_id WHERE o.tenant_id=? AND c.phone=? AND o.status='delivered'");
    $s->execute([tid(), $phone]);
    return (int)$s->fetchColumn();
}

/** Escolhe o valor do km: primeiro nível cuja faixa contém a quantidade; senão o valor padrão (fallback). */
function delivery_price_per_km(array $settings, ?int $count): array {
    $default = money(str_replace(',', '.', (string)($settings['delivery_km_price'] ?? '0')));
    if ($count !== null) foreach (delivery_levels($settings) as $l) {
        if ($count >= $l['min'] && ($l['max'] === null || $count <= $l['max'])) return ['price' => $l['price'], 'level' => $l['name'], 'count' => $count];
    }
    return ['price' => $default, 'level' => null, 'count' => $count];
}

/* ---------- Cotação da taxa ---------- */

/**
 * Calcula a taxa para um endereço. Usado pela loja (prévia) e pelo checkout (valor oficial).
 * Retorna: fee, pending, method (distancia|area|a_confirmar), km, km_total, price_per_km, level, area, message…
 */
function delivery_quote(array $address, string $phone, float $subtotal, ?array $settings = null): array {
    $settings ??= store_settings();
    $base = ['fee' => 0.0, 'pending' => false, 'method' => 'a_confirmar', 'km' => null, 'km_total' => null, 'round_trip' => null, 'price_per_km' => null, 'level' => null, 'area' => null, 'minutes' => null, 'precision' => null, 'message' => ''];
    $mode = $settings['delivery_mode'] ?? 'area';
    $originOk = valid_coords($settings['delivery_origin_lat'] ?? null, $settings['delivery_origin_lng'] ?? null);

    // 1) Por distância
    if ($mode === 'distance' && $originOk) {
        $dest = geocode_address($address);
        if ($dest) {
            $origin = ['lat' => (float)$settings['delivery_origin_lat'], 'lng' => (float)$settings['delivery_origin_lng']];
            $route = route_km($origin, $dest, $settings);
            $maxKm = (float)str_replace(',', '.', (string)($settings['delivery_max_km'] ?? '0'));
            if ($maxKm > 0 && $route['km'] > $maxKm) {
                return array_merge($base, ['out_of_range' => true, 'method' => 'fora_do_raio', 'km' => $route['km'],
                    'message' => sprintf('Endereço a %s km. Entregamos até %s km. Você pode retirar no local.', number_format($route['km'], 1, ',', '.'), number_format($maxKm, 1, ',', '.'))]);
            }
            $roundTrip = filter_var($settings['delivery_round_trip'] ?? '1', FILTER_VALIDATE_BOOLEAN);
            $kmTotal = round($route['km'] * ($roundTrip ? 2 : 1), 2);
            $p = delivery_price_per_km($settings, delivery_level_count($settings, $phone));
            $fee = (float)ceil(money($kmTotal * $p['price'])); // taxa sempre redonda, para cima (9,38 → 10,00)
            $min = money(str_replace(',', '.', (string)($settings['delivery_min_fee'] ?? '0')));
            if ($fee < $min) $fee = $min;
            $freeAbove = money(str_replace(',', '.', (string)($settings['delivery_free_above'] ?? '0')));
            $free = $freeAbove > 0 && $subtotal >= $freeAbove;
            if ($free) $fee = 0.0;
            return array_merge($base, ['fee' => $fee, 'method' => 'distancia', 'km' => $route['km'], 'km_total' => $kmTotal, 'round_trip' => $roundTrip,
                'price_per_km' => $p['price'], 'level' => $p['level'], 'level_count' => $p['count'], 'minutes' => $route['minutes'], 'route' => $route['method'],
                'precision' => $dest['precision'], 'free_delivery' => $free, 'lat' => $dest['lat'], 'lng' => $dest['lng'],
                'message' => $free ? 'Entrega grátis para este pedido.' : sprintf('%s km%s · %s', number_format($route['km'], 1, ',', '.'), $roundTrip ? ' (ida e volta ' . number_format($kmTotal, 1, ',', '.') . ' km)' : '', 'R$ ' . number_format($fee, 2, ',', '.'))]);
        }
    }
    // 2) Por área (bairro/CEP) — modo área ou fallback do modo distância
    $area = store_find_area((string)($address['neighborhood'] ?? ''), (string)($address['cep'] ?? ''));
    if ($area) {
        return array_merge($base, ['fee' => money($area['delivery_fee']), 'method' => 'area', 'area' => $area,
            'message' => 'Entrega em ' . $area['name'] . ': R$ ' . number_format((float)$area['delivery_fee'], 2, ',', '.')]);
    }
    // 3) Sem cálculo possível
    if (($settings['delivery_unlisted'] ?? 'accept') === 'reject') {
        return array_merge($base, ['method' => 'recusado', 'message' => 'Ainda não entregamos nesse endereço. Você pode retirar no local.']);
    }
    return array_merge($base, ['pending' => true, 'message' => 'A taxa de entrega será confirmada pela loja no WhatsApp.']);
}

/* ---------- Rotas públicas e do painel ---------- */

function store_cep_route(string $cep): never {
    $info = cep_lookup($cep);
    if (!$info) fail('CEP não encontrado.', 404);
    unset($info['lat'], $info['lng'], $info['coord_source']);
    ok($info);
}

function store_quote_route(array $d): never {
    $a = (array)($d['address'] ?? []);
    $address = ['street' => safe_string($a['street'] ?? '', 160), 'number' => safe_string($a['number'] ?? '', 20), 'neighborhood' => safe_string($a['neighborhood'] ?? '', 80),
        'cep' => preg_replace('/\D/', '', (string)($a['cep'] ?? '')) ?? '', 'city' => safe_string($a['city'] ?? '', 80), 'state' => safe_string($a['state'] ?? '', 2)];
    $q = delivery_quote($address, (string)($d['phone'] ?? ''), money($d['subtotal'] ?? 0));
    unset($q['lat'], $q['lng']);
    if (is_array($q['area'])) $q['area'] = ['name' => $q['area']['name'], 'minimum_order' => money($q['area']['minimum_order']), 'estimated_min' => (int)$q['area']['estimated_min'], 'estimated_max' => (int)$q['area']['estimated_max']];
    ok($q);
}

/** Painel: localizar a base da loja (link do Google, coordenadas ou endereço) e simular a taxa. */
function admin_delivery_route(array $segments): never {
    require_permission('delivery.manage');
    $action = $segments[2] ?? '';
    $d = request_json();
    if ($action === 'locate' && method() === 'POST') {
        $input = trim((string)($d['input'] ?? ''));
        $c = $input !== '' ? parse_location_input($input) : null;
        if (!$c && $input !== '' && !preg_match('#^https?://#i', $input)) $c = geocode_text($input);
        if (!$c) fail('Não consegui ler a localização. Cole as coordenadas (ex.: -19.8563, -43.9312) ou o link do Google Maps do ponto da loja (Compartilhar → Copiar link).', 422);
        ok(['lat' => round($c['lat'], 6), 'lng' => round($c['lng'], 6), 'label' => $c['label'] ?? '']);
    }
    if ($action === 'simulate' && method() === 'POST') {
        $a = (array)($d['address'] ?? []);
        $cep = preg_replace('/\D/', '', (string)($a['cep'] ?? '')) ?? '';
        $info = $cep ? cep_lookup($cep) : null;
        $address = ['cep' => $cep, 'number' => safe_string($a['number'] ?? '', 20), 'street' => safe_string($a['street'] ?? ($info['street'] ?? ''), 160),
            'neighborhood' => safe_string($a['neighborhood'] ?? ($info['neighborhood'] ?? ''), 80), 'city' => $info['city'] ?? '', 'state' => $info['state'] ?? ''];
        $settings = array_merge(store_settings(), array_filter((array)($d['settings'] ?? []), fn($v) => is_scalar($v)));
        $q = delivery_quote($address, (string)($d['phone'] ?? ''), money($d['subtotal'] ?? 0), $settings);
        ok(['address' => $address, 'quote' => array_merge($q, ['area' => is_array($q['area']) ? $q['area']['name'] : null])]);
    }
    fail('Ação de entrega inválida.', 404);
}
