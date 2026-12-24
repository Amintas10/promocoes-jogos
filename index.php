<?php
date_default_timezone_set('America/Fortaleza');
// Promoções de jogos — Steam, Epic Games e GOG, direto das lojas, preços em reais.

// Atualiza sozinho: guarda em cache por 1 minuto e busca de novo depois.

function buscarJson($url, $cacheFile) {
    if (file_exists($cacheFile) && (time() - filemtime($cacheFile) < 60)) {
        return json_decode(file_get_contents($cacheFile), true);
    }
    $ctx = stream_context_create(['http' => ['timeout' => 8, 'header' => "User-Agent: Mozilla/5.0\r\n"]]);
    $json = @file_get_contents($url, false, $ctx);
    if ($json) {
        $dados = json_decode($json, true);
        if ($dados) { file_put_contents($cacheFile, $json); return $dados; }
    }
    return file_exists($cacheFile) ? json_decode(file_get_contents($cacheFile), true) : null;
}

function preco($centavos) {
    if ($centavos === null || $centavos === 0) return 'Grátis';
    return 'R$ ' . number_format($centavos / 100, 2, ',', '.');
}

// ---------- Jogos recentes em promoções ----------
// Cada oferta tem uma chave (loja + link). A lista de chaves com a data em que
// cada uma apareceu pela primeira vez vai embutida no index.html gerado
// (script#ofertas-estado), então a próxima geração sabe o que já estava na
// lista e destaca só o que acabou de entrar. Pedido de José em 24/12/2026:
// o destaque dura no máximo 10 minutos da geração que detectou o jogo;
// depois ele sai do carrossel de recentes e fica normal na lista da loja.
// A expiração é feita no navegador (data-expira), mesmo sem recarregar.
function chaveJogo($j) {
    return $j['loja'] . '|' . rtrim(trim($j['link']), '/');
}

function estadoDaPagina($html, $agora) {
    if (!$html) return null;
    if (preg_match('#<script type="application/json" id="ofertas-estado">(.*?)</script>#s', $html, $m)) {
        $estado = json_decode($m[1], true);
        if (is_array($estado) && $estado) return $estado;
    }
    // Página antiga, sem o estado embutido: usa os cards dela como base,
    // marcando todos como antigos para não destacar a lista inteira na estreia.
    if (preg_match_all('#<article class="jogo"[^>]*data-loja="([^"]+)"[^>]*>\s*<a href="([^"]+)"#s', $html, $cards, PREG_SET_ORDER)) {
        $estado = [];
        foreach ($cards as $c) {
            $estado[$c[1] . '|' . rtrim(html_entity_decode($c[2], ENT_QUOTES, 'UTF-8'), '/')] = $agora - 3 * 86400;
        }
        if ($estado) return $estado;
    }
    return null;
}

function estadoAnterior($agora) {
    $local = __DIR__ . '/index.html';
    if (file_exists($local) && filesize($local) > 0) {
        $estado = estadoDaPagina(@file_get_contents($local), $agora);
        if ($estado) return $estado;
    }
    // No GitHub Actions o index.html é truncado antes do PHP rodar
    // (php index.php > index.html), então busca a versão publicada no ar.
    $ctx = stream_context_create(['http' => ['timeout' => 8, 'header' => "User-Agent: Mozilla/5.0\r\n"]]);
    $html = @file_get_contents('https://amintas10.github.io/promocoes-jogos/', false, $ctx);
    return estadoDaPagina($html, $agora);
}

$jogos = [];

// ---------- STEAM ----------
$steam = buscarJson('https://store.steampowered.com/api/featuredcategories?cc=br&l=portuguese', __DIR__ . '/cache-steam.json');
if ($steam) {
    $vistos = [];
    foreach (['specials', 'top_sellers', 'new_releases'] as $secao) {
        foreach ($steam[$secao]['items'] ?? [] as $item) {
            if (($item['discount_percent'] ?? 0) > 0 && !isset($vistos[$item['id']])) {
                $vistos[$item['id']] = true;
                $jogos[] = [
                    'loja' => 'Steam', 'nome' => $item['name'],
                    'imagem' => $item['large_capsule_image'] ?? $item['header_image'] ?? '',
                    'link' => 'https://store.steampowered.com/app/' . (int)$item['id'] . '/',
                    'desconto' => (int)$item['discount_percent'],
                    'antigo' => preco($item['original_price'] ?? null),
                    'novo' => preco($item['final_price'] ?? null),
                    'precoCentavos' => (int)($item['final_price'] ?? 0),
                ];
            }
        }
    }
}

// STEAM promoções além dos destaques (busca de especiais, ex.: ICARUS)
$steamIds = [];
foreach ([0, 100, 200] as $inicio) {
$steamEsp = buscarJson('https://store.steampowered.com/search/results/?query&start=' . $inicio . '&count=100&specials=1&cc=br&l=portuguese&json=1', __DIR__ . '/cache-steam-especiais-' . $inicio . '.json');
foreach ($steamEsp['items'] ?? [] as $item) {
    if (preg_match('#/apps/(\d+)/#', $item['logo'] ?? '', $m) && !isset($vistos[(int)$m[1]])) {
        $steamIds[(int)$m[1]] = $item;
    }
}
}
foreach (array_chunk(array_keys($steamIds), 50) as $i => $lote) {
    $precos = buscarJson('https://store.steampowered.com/api/appdetails?appids=' . implode(',', $lote) . '&cc=br&l=portuguese&filters=price_overview', __DIR__ . '/cache-steam-precos-' . $i . '.json');
    foreach ($lote as $id) {
        $po = $precos[$id]['data']['price_overview'] ?? null;
        if (!$po || ($po['discount_percent'] ?? 0) <= 0 || ($po['discount_percent'] ?? 0) >= 100) continue;
        $vistos[$id] = true;
        $jogos[] = [
            'loja' => 'Steam', 'nome' => $steamIds[$id]['name'],
            'imagem' => $steamIds[$id]['logo'] ?? '',
            'link' => 'https://store.steampowered.com/app/' . $id . '/',
            'desconto' => (int)$po['discount_percent'],
            'antigo' => preco($po['initial'] ?? null), 'novo' => preco($po['final'] ?? null),
            'precoCentavos' => (int)($po['final'] ?? 0),
        ];
    }
}

// STEAM grátis (100% de desconto)
$steamGratis = buscarJson('https://store.steampowered.com/search/results/?query&start=0&count=20&specials=1&maxprice=free&cc=br&l=portuguese&json=1', __DIR__ . '/cache-steam-gratis.json');
foreach ($steamGratis['items'] ?? [] as $item) {
    if (!preg_match('#/apps/(\d+)/#', $item['logo'] ?? '', $m)) continue;
    $jogos[] = [
        'loja' => 'Steam', 'nome' => $item['name'],
        'imagem' => $item['logo'] ?? ('https://shared.fastly.steamstatic.com/store_item_assets/steam/apps/' . $m[1] . '/header.jpg'),
        'link' => 'https://store.steampowered.com/app/' . $m[1] . '/',
        'desconto' => 100, 'antigo' => '', 'novo' => 'Grátis', 'precoCentavos' => 0,
    ];
}

// STEAM grátis pra sempre (Counter-Strike 2, Dota 2, Warframe...)
$steamF2P = buscarJson('https://store.steampowered.com/search/results/?query&start=0&count=50&maxprice=free&cc=br&l=portuguese&json=1', __DIR__ . '/cache-steam-f2p.json');
$steamVistos = array_column(array_filter($jogos, fn($j) => $j['loja'] === 'Steam'), 'nome');
foreach ($steamF2P['items'] ?? [] as $item) {
    if (!preg_match('#/apps/(\d+)/#', $item['logo'] ?? '', $m)) continue;
    if (in_array($item['name'], $steamVistos)) continue;
    $jogos[] = [
        'loja' => 'Steam', 'nome' => $item['name'],
        'imagem' => $item['logo'] ?? ('https://shared.fastly.steamstatic.com/store_item_assets/steam/apps/' . $m[1] . '/header.jpg'),
        'link' => 'https://store.steampowered.com/app/' . $m[1] . '/',
        'desconto' => 100, 'antigo' => '', 'novo' => 'Grátis', 'precoCentavos' => 0,
    ];
}

// ---------- EPIC GAMES (jogos grátis) ----------
$epic = buscarJson('https://store-site-backend-static-ipv4.ak.epicgames.com/freeGamesPromotions?locale=pt-BR&country=BR&allowCountries=BR', __DIR__ . '/cache-epic.json');
foreach ($epic['data']['Catalog']['searchStore']['elements'] ?? [] as $e) {
    $promo = $e['promotions'] ?? [];
    $gratisAgora = !empty($promo['promotionalOffers']);
    $gratisDepois = !empty($promo['upcomingPromotionalOffers']);
    if (!$gratisAgora && !$gratisDepois) continue;
    $imagem = '';
    foreach ($e['keyImages'] ?? [] as $img) {
        if (in_array($img['type'], ['OfferImageWide', 'Thumbnail', 'DieselStoreFrontWide'])) { $imagem = $img['url']; break; }
    }
    $slug = $e['catalogNs']['mappings'][0]['pageSlug'] ?? ($e['productSlug'] ?? '');
    if (!is_string($slug) || !preg_match('/^[a-z0-9][a-z0-9\-_\/]*$/i', $slug)) $slug = '';
    $jogos[] = [
        'loja' => 'Epic', 'nome' => $e['title'] . ($gratisAgora ? '' : ' (grátis em breve)'),
        'imagem' => $imagem,
        // Jogo misterioso/em breve ainda não tem página própria: cai na página de jogos grátis da Epic (com a contagem)
        'link' => ($gratisAgora && $slug) ? 'https://store.epicgames.com/pt-BR/p/' . $slug : 'https://store.epicgames.com/pt-BR/free-games',
        'desconto' => 100, 'antigo' => '', 'novo' => $gratisAgora ? 'Grátis' : 'Em breve grátis',
        'precoCentavos' => 0,
    ];
}

// EPIC promoções pagas (vitrine da loja, direto da Epic)
$epicLoja = buscarJson('https://store-site-backend-static-ipv4.ak.epicgames.com/storefrontLayout?locale=pt-BR&country=BR&allowCountries=BR&category=cat%3DcatNavLayout&start=0&count=30', __DIR__ . '/cache-epic-loja.json');
$epicOfertas = [];
$coletar = function ($no, $modulo = '') use (&$coletar, &$epicOfertas) {
    if (!is_array($no)) return;
    if (isset($no['title'], $no['offers']) && is_string($no['title'])) $modulo = $no['title'];
    if (isset($no['offer']['price']['totalPrice'], $no['offer']['title'])) {
        $oferta = $no['offer'];
        $oferta['_modulo'] = $modulo;
        if (!isset($epicOfertas[$oferta['title']]) || stripos($modulo, 'grátis') !== false) {
            $epicOfertas[$oferta['title']] = $oferta;
        }
    }
    foreach ($no as $v) if (is_array($v)) $coletar($v, $modulo);
};
$coletar($epicLoja);
$epicVistos = array_column(array_filter($jogos, fn($j) => $j['loja'] === 'Epic'), 'nome');
foreach ($epicOfertas as $e) {
    $tp = $e['price']['totalPrice'];
    $emBreve = ($tp['originalPrice'] ?? 0) === 0 && !empty($e['releaseDate']) && strtotime($e['releaseDate']) > time() + 86400;
    $gratisPermanente = !$emBreve && ($tp['originalPrice'] ?? 0) === 0 && ($tp['discountPrice'] ?? 0) === 0
        && (stripos($e['_modulo'] ?? '', 'grátis') !== false || in_array($e['title'], [
            // Grátis pra sempre conferidos um por um na Epic em 23/12/2026
            'Apex Legends™','Arena Breakout: Infinite','Asphalt Legends','Blue Protocol: Star Resonance',
            'Crystal of Atlan','Delta Force','Disney Speedstorm','Honkai Impact 3rd','Infinity Nikki',
            'Marvel Rivals','Neverwinter','Once Human','Path of Exile','RAVEN2','Star Trek Online',
            'Warframe','Where Winds Meet','World of Warships','Wuthering Waves','skate.™',
        ]))
        && !preg_match('/demo|v-bucks|vbucks|credits|pacote|pack/i', $e['title']);
    if (!$emBreve && !$gratisPermanente && (($tp['originalPrice'] ?? 0) <= ($tp['discountPrice'] ?? 0) || ($tp['discountPrice'] ?? 0) <= 0)) continue;
    if (in_array($e['title'], $epicVistos)) continue;
    $imagem = '';
    foreach ($e['keyImages'] ?? [] as $img) {
        if (in_array($img['type'], ['OfferImageWide','Thumbnail','DieselStoreFrontWide'])) { $imagem = $img['url']; break; }
    }
    $slug = $e['catalogNs']['mappings'][0]['pageSlug'] ?? ($e['productSlug'] ?? '');
    $jogos[] = [
        'loja' => 'Epic', 'nome' => $e['title'], 'imagem' => $imagem,
        'link' => $slug ? 'https://store.epicgames.com/pt-BR/p/' . $slug : 'https://store.epicgames.com/pt-BR/browse?onSale=true',
        'desconto' => $emBreve ? 0 : ($gratisPermanente ? 100 : (int)round((1 - $tp['discountPrice'] / $tp['originalPrice']) * 100)),
        'antigo' => $gratisPermanente ? '' : preco($tp['originalPrice']), 'novo' => $emBreve ? 'Em breve' : ($gratisPermanente ? 'Grátis' : preco($tp['discountPrice'])),
        'precoCentavos' => (int)$tp['discountPrice'],
    ];
}

// ---------- GOG ----------
$gog = buscarJson('https://catalog.gog.com/v1/catalog?limit=100&order=desc:bestselling&productType=in:game,pack&discounted=eq:true&countryCode=BR&locale=en-US&currencyCode=BRL', __DIR__ . '/cache-gog.json');
foreach ($gog['products'] ?? [] as $p) {
    $desconto = (int)preg_replace('/\D/', '', $p['price']['discount'] ?? '0');
    if ($desconto <= 0) continue;
    $jogos[] = [
        'loja' => 'GOG', 'nome' => $p['title'],
        'imagem' => $p['coverHorizontal'] ?? '',
        'link' => str_replace('/en/game/', '/pt/game/', $p['storeLink'] ?? 'https://www.gog.com'),
        'desconto' => $desconto,
        'antigo' => str_replace("\xc2\xa0", ' ', $p['price']['base'] ?? ''),
        'novo' => str_replace("\xc2\xa0", ' ', $p['price']['final'] ?? ''),
        'precoCentavos' => (int)round(((float)($p['price']['finalMoney']['amount'] ?? 0)) * 100),
    ];
}

// GOG grátis (quando tem jogo 100% off / giveaway, aparece aqui)
$gogGratis = buscarJson('https://catalog.gog.com/v1/catalog?limit=10&order=desc:bestselling&productType=in:game,pack&discounted=eq:true&price=between:0,0&countryCode=BR&locale=en-US&currencyCode=BRL', __DIR__ . '/cache-gog-gratis.json');
foreach ($gogGratis['products'] ?? [] as $p) {
    $jogos[] = [
        'loja' => 'GOG', 'nome' => $p['title'], 'imagem' => $p['coverHorizontal'] ?? '',
        'link' => str_replace('/en/game/', '/pt/game/', $p['storeLink'] ?? 'https://www.gog.com'),
        'desconto' => 100, 'antigo' => str_replace("\xc2\xa0", ' ', $p['price']['base'] ?? ''),
        'novo' => 'Grátis', 'precoCentavos' => 0,
    ];
}

// GOG grátis pra sempre (preço zero, sem demo/prólogo)
$gogF2P = buscarJson('https://catalog.gog.com/v1/catalog?limit=50&order=desc:bestselling&productType=in:game,pack&price=between:0,0&countryCode=BR&locale=en-US&currencyCode=BRL', __DIR__ . '/cache-gog-f2p.json');
$gogVistos = array_column(array_filter($jogos, fn($j) => $j['loja'] === 'GOG'), 'nome');
foreach ($gogF2P['products'] ?? [] as $p) {
    if (preg_match('/\bdemo\b|prologue|prólogo/i', $p['title'])) continue;
    if (in_array($p['title'], $gogVistos)) continue;
    $jogos[] = [
        'loja' => 'GOG', 'nome' => $p['title'], 'imagem' => $p['coverHorizontal'] ?? '',
        'link' => str_replace('/en/game/', '/pt/game/', $p['storeLink'] ?? 'https://www.gog.com'),
        'desconto' => 100, 'antigo' => '', 'novo' => 'Grátis', 'precoCentavos' => 0,
    ];
}

usort($jogos, fn($a, $b) => $b['desconto'] <=> $a['desconto']);
$atualizado = date('d/m/Y H:i');

// Marca o que entrou recentemente: compara com a lista da geração anterior.
// Sem base anterior, nada é marcado como novo (não destaca a lista inteira).
$agora = time();
$estadoAnterior = estadoAnterior($agora);
$estado = $estadoAnterior ?? [];
foreach ($jogos as &$j) {
    $chave = chaveJogo($j);
    if (!isset($estado[$chave])) {
        $estado[$chave] = $estadoAnterior ? $agora : $agora - 3 * 86400;
    }
    $j['novoNaLista'] = $j['desconto'] > 0 && ($agora - (int)$estado[$chave]) < 600;
    $j['primeiroVisto'] = (int)$estado[$chave];
}
unset($j);
// Esquece ofertas que saíram há mais de 30 dias (se voltarem, contam como novas).
foreach ($estado as $chave => $quando) {
    if ($agora - (int)$quando > 30 * 86400) unset($estado[$chave]);
}
$recentes = array_values(array_filter($jogos, fn($j) => $j['novoNaLista']));
usort($recentes, fn($a, $b) => ($b['primeiroVisto'] <=> $a['primeiroVisto']) ?: ($b['desconto'] <=> $a['desconto']));
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Promoções de Jogos — Steam, Epic e GOG em tempo real</title>
<meta name="description" content="Jogos em promoção na Steam, Epic Games e GOG, com preço em reais e desconto, atualizados direto das lojas.">
<link rel="icon" href="data:image/svg+xml,<svg xmlns=%22http://www.w3.org/2000/svg%22 viewBox=%220 0 100 100%22><text y=%22.9em%22 font-size=%2290%22>🎮</text></svg>">
<link rel="stylesheet" href="css/style.css?v=20261224b">
</head>
<body>
<header>
  <h1>🎮 Promoções de Jogos</h1>
  <p class="atualizado" id="atualizado" data-data="<?= $atualizado ?>" data-total="<?= count($jogos) ?>">Atualizado em <?= $atualizado ?> • <?= count($jogos) ?> ofertas</p>
  <button id="copiar-link" type="button" style="margin-top:10px;background:#22c55e;color:#052e16;border:0;border-radius:999px;padding:10px 20px;font-size:15px;font-weight:700;cursor:pointer">🔗 Copiar link do site</button>
  <span id="idioma" style="margin-left:8px;white-space:nowrap"><button id="idioma-pt" type="button" style="margin-top:10px;background:#1e293b;color:#e2e8f0;border:1px solid #475569;border-radius:999px 0 0 999px;padding:10px 14px;font-size:15px;font-weight:700;cursor:pointer">PT</button><button id="idioma-en" type="button" style="margin-top:10px;background:#1e293b;color:#e2e8f0;border:1px solid #475569;border-left:0;border-radius:0 999px 999px 0;padding:10px 14px;font-size:15px;font-weight:700;cursor:pointer">EN</button></span>
  <button id="apoiar-pix" type="button" title="Copiar a chave Pix para apoiar o site" style="margin-top:10px;margin-left:8px;background:#0ea5e9;color:#082f49;border:0;border-radius:999px;padding:10px 20px;font-size:15px;font-weight:700;cursor:pointer">💙 Apoie o site via Pix</button>
  <p id="contador-visitas" style="margin:10px 0 0"><a href="https://hits.sh/amintas10.github.io/promocoes-jogos/" target="_blank" rel="noopener" title="Ver visitas do site"><img id="contador-img" alt="Visitas hoje / total" height="20" style="vertical-align:middle"></a></p>
  <script>
  function idiomaSite() {
    try { const salvo = localStorage.getItem('idioma-site'); if (salvo === 'en' || salvo === 'pt') return salvo; } catch (e) {}
    return (navigator.language || '').toLowerCase().startsWith('en') ? 'en' : 'pt';
  }
  document.getElementById('copiar-link').addEventListener('click', async function () {
    try { await navigator.clipboard.writeText(location.href); this.textContent = idiomaSite() === 'en' ? '✅ Link copied!' : '✅ Link copiado!'; }
    catch (e) { prompt(idiomaSite() === 'en' ? 'Copy the link:' : 'Copia o link:', location.href); }
    setTimeout(() => this.textContent = idiomaSite() === 'en' ? '🔗 Copy site link' : '🔗 Copiar link do site', 2000);
  });
  document.getElementById('apoiar-pix').addEventListener('click', async function () {
    const chave = 'jose14amintas@gmail.com';
    try { await navigator.clipboard.writeText(chave); this.textContent = idiomaSite() === 'en' ? '✅ Pix key copied!' : '✅ Chave Pix copiada!'; }
    catch (e) { prompt(idiomaSite() === 'en' ? 'Copy the Pix key:' : 'Copia a chave Pix:', chave); }
    setTimeout(() => this.textContent = idiomaSite() === 'en' ? '💙 Support the site via Pix' : '💙 Apoie o site via Pix', 2500);
  });
  // Contador gratuito sem cadastro (Hits.sh): visitas de hoje / total.
  // Só conta no site público, para abertura local/teste não inflar o número.
  if (location.hostname === 'amintas10.github.io') {
    const rotulo = idiomaSite() === 'en' ? 'visits today / total' : 'visitas hoje / total';
    document.getElementById('contador-img').src = 'https://hits.sh/amintas10.github.io/promocoes-jogos.svg?view=today-total&label=' + encodeURIComponent(rotulo) + '&color=22c55e&labelColor=1e293b';
  } else {
    document.getElementById('contador-visitas').hidden = true;
  }
  </script>

  <button id="menu-btn" type="button" aria-label="Abrir menu de categorias" aria-expanded="false">☰</button>
  <div class="abas" id="abas" role="tablist">
    <button class="aba ativa" data-loja="Steam">Steam</button>
    <button class="aba" data-loja="Epic">Epic Games</button>
    <button class="aba" data-loja="GOG">GOG</button>
    <button class="aba aba-gratis" data-loja="Steam-gratis">🎁 Steam Grátis</button>
    <button class="aba aba-gratis" data-loja="Epic-gratis">🎁 Epic Grátis</button>
    <button class="aba aba-gratis" data-loja="GOG-gratis">🎁 GOG Grátis</button>
  </div>
  <div class="controles">
    <input type="search" id="busca" placeholder="Buscar jogo..." aria-label="Buscar jogo">
    <select id="filtro" aria-label="Filtrar por desconto">
      <option value="0">Todos os descontos</option>
      <option value="50">50% ou mais</option>
      <option value="75">75% ou mais</option>
    </select>
    <select id="ordem" aria-label="Ordenar">
      <option value="desconto">Maior desconto</option>
      <option value="preco">Menor preço</option>
      <option value="nome">Nome (A-Z)</option>
    </select>
  </div>
</header>

<?php $destaques = array_values(array_filter($jogos, fn($j) => $j['desconto'] >= 90 && $j['desconto'] < 100)); ?>
<?php if ($destaques): ?>
<section class="carrossel" aria-label="Jogos em destaque com 90% ou mais de desconto">
  <h2 class="carrossel-titulo">⭐ Destaques 90%+</h2>
  <div class="carrossel-palco">
    <?php foreach ($destaques as $i => $j): ?>
    <?php $imgDestaque = $j['imagem']; $headerDestaque = ''; if ($j['loja'] === 'Steam' && preg_match('#/app/(\d+)/#', $j['link'], $mApp)) { $headerDestaque = 'https://shared.fastly.steamstatic.com/store_item_assets/steam/apps/' . $mApp[1] . '/header.jpg'; $imgDestaque = 'https://shared.fastly.steamstatic.com/store_item_assets/steam/apps/' . $mApp[1] . '/library_hero.jpg'; } ?>
    <a class="slide<?= $i === 0 ? ' ativo' : '' ?>" data-preco="<?= $j['precoCentavos'] ?>" href="<?= htmlspecialchars($j['link']) ?>" target="_blank" rel="noopener">
      <img src="<?= htmlspecialchars($imgDestaque) ?>" data-header="<?= htmlspecialchars($headerDestaque) ?>" data-reserva="<?= htmlspecialchars($j['imagem']) ?>" alt="<?= htmlspecialchars($j['nome']) ?>" onerror="if(this.src.includes('library_hero')){var r=this.dataset.reserva||'';this.src=/capsule_[^/]+\.jpg/.test(r)?r.replace(/capsule_[^/?]+\.jpg/,'capsule_616x353.jpg').split('?')[0]:(this.dataset.header||r)}else if(this.src.includes('capsule_616x353'))this.src=this.src.replace('capsule_616x353.jpg','capsule_231x87.jpg');else if(this.src.includes('capsule_231x87')&&this.dataset.header)this.src=this.dataset.header;else if(this.dataset.reserva&&this.src!==this.dataset.reserva)this.src=this.dataset.reserva;else this.onerror=null">
      <span class="slide-info">
        <strong><?= htmlspecialchars($j['nome']) ?></strong>
        <span class="slide-precos"><span class="desconto top">-<?= $j['desconto'] ?>%</span><?php if ($j['antigo']): ?> <span class="antigo"><?= htmlspecialchars($j['antigo']) ?></span><?php endif; ?> <span class="novo"><?= htmlspecialchars($j['novo']) ?></span> <span class="slide-loja"><?= $j['loja'] === 'Epic' ? 'Epic Games' : $j['loja'] ?></span></span>
      </span>
    </a>
    <?php endforeach; ?>
    <button class="carrossel-btn anterior" type="button" aria-label="Destaque anterior">‹</button>
    <button class="carrossel-btn proximo" type="button" aria-label="Próximo destaque">›</button>
  </div>
  <div class="carrossel-pontos">
    <?php foreach ($destaques as $i => $j): ?><button type="button" class="ponto<?= $i === 0 ? ' ativo' : '' ?>" aria-label="Ir para destaque <?= $i + 1 ?>"></button><?php endforeach; ?>
  </div>
</section>
<?php endif; ?>

<?php if ($recentes): ?>
<section class="carrossel carrossel-recentes" aria-label="Jogos recentes em promoções">
  <h2 class="carrossel-titulo recentes-titulo">🆕 Jogos recentes em promoções</h2>
  <div class="carrossel-palco">
    <?php foreach ($recentes as $i => $j): ?>
    <?php $imgRec = $j['imagem']; $headerRec = ''; if ($j['loja'] === 'Steam' && preg_match('#/app/(\d+)/#', $j['link'], $mRec)) { $headerRec = 'https://shared.fastly.steamstatic.com/store_item_assets/steam/apps/' . $mRec[1] . '/header.jpg'; $imgRec = 'https://shared.fastly.steamstatic.com/store_item_assets/steam/apps/' . $mRec[1] . '/library_hero.jpg'; } ?>
    <a class="slide<?= $i === 0 ? ' ativo' : '' ?>" data-preco="<?= $j['precoCentavos'] ?>" data-expira="<?= $j['primeiroVisto'] + 600 ?>" href="<?= htmlspecialchars($j['link']) ?>" target="_blank" rel="noopener">
      <img src="<?= htmlspecialchars($imgRec) ?>" data-header="<?= htmlspecialchars($headerRec) ?>" data-reserva="<?= htmlspecialchars($j['imagem']) ?>" alt="<?= htmlspecialchars($j['nome']) ?>" onerror="if(this.src.includes('library_hero')){var r=this.dataset.reserva||'';this.src=/capsule_[^/]+\.jpg/.test(r)?r.replace(/capsule_[^/?]+\.jpg/,'capsule_616x353.jpg').split('?')[0]:(this.dataset.header||r)}else if(this.src.includes('capsule_616x353'))this.src=this.src.replace('capsule_616x353.jpg','capsule_231x87.jpg');else if(this.src.includes('capsule_231x87')&&this.dataset.header)this.src=this.dataset.header;else if(this.dataset.reserva&&this.src!==this.dataset.reserva)this.src=this.dataset.reserva;else this.onerror=null">
      <span class="slide-info">
        <strong><?= htmlspecialchars($j['nome']) ?></strong>
        <span class="slide-precos"><span class="selo-novo-slide">Novo</span> <span class="desconto<?= $j['desconto'] >= 90 && $j['desconto'] < 100 ? ' top' : '' ?>">-<?= $j['desconto'] ?>%</span><?php if ($j['antigo']): ?> <span class="antigo"><?= htmlspecialchars($j['antigo']) ?></span><?php endif; ?> <span class="novo"><?= htmlspecialchars($j['novo']) ?></span> <span class="slide-loja"><?= $j['loja'] === 'Epic' ? 'Epic Games' : $j['loja'] ?></span></span>
      </span>
    </a>
    <?php endforeach; ?>
    <button class="carrossel-btn anterior" type="button" aria-label="Jogo recente anterior">‹</button>
    <button class="carrossel-btn proximo" type="button" aria-label="Próximo jogo recente">›</button>
  </div>
  <div class="carrossel-pontos">
    <?php foreach ($recentes as $i => $j): ?><button type="button" class="ponto<?= $i === 0 ? ' ativo' : '' ?>" data-expira="<?= $j['primeiroVisto'] + 600 ?>" aria-label="Ir para jogo recente <?= $i + 1 ?>"></button><?php endforeach; ?>
  </div>
</section>
<?php endif; ?>

<script>
document.querySelectorAll('.carrossel').forEach(function (carrossel) {
  let atual = 0, timer;
  const slides = () => [...carrossel.querySelectorAll('.slide')];
  const pontos = () => [...carrossel.querySelectorAll('.ponto')];
  function mostrar(i) {
    const s = slides(), p = pontos();
    if (!s.length) { carrossel.remove(); return; }
    atual = ((i % s.length) + s.length) % s.length;
    s.forEach((el, k) => el.classList.toggle('ativo', k === atual));
    p.forEach((el, k) => el.classList.toggle('ativo', k === atual));
  }
  function girar() { clearInterval(timer); timer = setInterval(() => mostrar(atual + 1), 4000); }
  carrossel.querySelector('.anterior')?.addEventListener('click', () => { mostrar(atual - 1); girar(); });
  carrossel.querySelector('.proximo')?.addEventListener('click', () => { mostrar(atual + 1); girar(); });
  pontos().forEach((p, k) => p.addEventListener('click', () => { mostrar(k); girar(); }));
  girar();
});

// Jogos recentes: destaque por no maximo 10 minutos da deteccao, depois somem
// do carrossel e perdem o selo Novo (continuam normais nas listas das lojas).
(function () {
  function expirar() {
    const agora = Date.now() / 1000;
    document.querySelectorAll('[data-expira]').forEach(el => {
      if (parseInt(el.dataset.expira, 10) <= agora) el.remove();
    });
    const recentes = document.querySelector('.carrossel-recentes');
    if (recentes && !recentes.querySelector('.slide')) recentes.remove();
  }
  expirar();
  setInterval(expirar, 5000);
})();
</script>

<main id="lista">
<?php if (!$jogos): ?>
  <p class="vazio">Não consegui falar com as lojas agora. Atualiza a página (F5) daqui a pouco.</p>
<?php endif; ?>
<?php foreach ($jogos as $j): ?>
  <article class="jogo"<?= ($j['loja'] !== 'Steam' || $j['desconto'] >= 100 || $j['desconto'] <= 0) ? ' hidden' : '' ?> data-loja="<?= $j['loja'] ?>" data-nome="<?= htmlspecialchars(mb_strtolower($j['nome'])) ?>" data-desconto="<?= $j['desconto'] ?>" data-preco="<?= $j['precoCentavos'] ?>">
    <a href="<?= htmlspecialchars($j['link']) ?>" target="_blank" rel="noopener">
      <span class="loja loja-<?= strtolower($j['loja']) ?>"><?= $j['loja'] === 'Epic' ? 'Epic Games' : $j['loja'] ?></span>
      <?php if (!empty($j['novoNaLista'])): ?><span class="selo-novo" data-expira="<?= $j['primeiroVisto'] + 600 ?>">Novo</span><?php endif; ?>
      <?php $imgCard = $j['imagem']; $headerCard = ''; if ($j['loja'] === 'Steam' && preg_match('#/app/(\d+)/#', $j['link'], $mCard)) { $headerCard = 'https://shared.fastly.steamstatic.com/store_item_assets/steam/apps/' . $mCard[1] . '/header.jpg'; $imgCard = preg_match('#/apps/\d+/[a-f0-9]{20,}/capsule#', $j['imagem']) ? preg_replace('#capsule_[^/?]+\.jpg#', 'capsule_616x353.jpg', strtok($j['imagem'], '?')) : 'https://shared.fastly.steamstatic.com/store_item_assets/steam/apps/' . $mCard[1] . '/library_hero.jpg'; } ?>
      <img src="<?= htmlspecialchars($imgCard) ?>" data-header="<?= htmlspecialchars($headerCard) ?>" data-reserva="<?= htmlspecialchars($j['imagem']) ?>" alt="<?= htmlspecialchars($j['nome']) ?>" loading="lazy" onerror="if(this.src.includes('library_hero')){var r=this.dataset.reserva||'';this.src=/capsule_[^/]+\.jpg/.test(r)?r.replace(/capsule_[^/?]+\.jpg/,'capsule_616x353.jpg').split('?')[0]:(this.dataset.header||r)}else if(this.src.includes('capsule_616x353'))this.src=this.src.replace('capsule_616x353.jpg','capsule_231x87.jpg');else if(this.src.includes('capsule_231x87')&&this.dataset.header)this.src=this.dataset.header;else if(this.dataset.reserva&&this.src!==this.dataset.reserva)this.src=this.dataset.reserva;else this.onerror=null">
      <div class="info">
        <h2><?= htmlspecialchars($j['nome']) ?></h2>
        <div class="precos">
          <span class="desconto<?= $j['desconto'] >= 90 && $j['desconto'] < 100 ? ' top' : '' ?>">-<?= $j['desconto'] ?>%</span>
          <?php if ($j['antigo']): ?><span class="antigo"><?= htmlspecialchars($j['antigo']) ?></span><?php endif; ?>
          <span class="novo"><?= htmlspecialchars($j['novo']) ?></span>
        </div>
      </div>
    </a>
  </article>
<?php endforeach; ?>
</main>
<p class="vazio" id="sem-resultado" hidden>Nenhum jogo encontrado com esse filtro.</p>

<footer>
  <p>Feito por José Amintas • Preços e descontos direto das lojas, podem mudar a qualquer momento.</p>
  <p>Site independente, sem ligação com Valve, Epic Games ou GOG. Steam, Epic Games e GOG são marcas de suas respectivas empresas.</p>
</footer>

<script>
const busca = document.getElementById('busca');
const filtro = document.getElementById('filtro');
const ordem = document.getElementById('ordem');
const lista = document.getElementById('lista');
const semResultado = document.getElementById('sem-resultado');
let lojaAtual = 'Steam';

const menuBtn = document.getElementById('menu-btn');
const abas = document.getElementById('abas');
menuBtn.addEventListener('click', () => {
  const aberto = abas.classList.toggle('aberto');
  menuBtn.textContent = aberto ? '✕' : '☰';
  menuBtn.setAttribute('aria-expanded', aberto);
});
document.querySelectorAll('.aba').forEach(aba => aba.addEventListener('click', () => {
  abas.classList.remove('aberto');
  menuBtn.textContent = '☰';
  menuBtn.setAttribute('aria-expanded', 'false');
  document.querySelectorAll('.aba').forEach(a => a.classList.remove('ativa'));
  aba.classList.add('ativa');
  lojaAtual = aba.dataset.loja;
  aplicar();
}));

function aplicar() {
  const termo = busca.value.trim().toLowerCase();
  const minimo = parseInt(filtro.value, 10);
  let visiveis = 0;
  document.querySelectorAll('.jogo').forEach(card => {
    const desc = parseInt(card.dataset.desconto, 10);
    const abaGratis = lojaAtual.endsWith('-gratis');
    const ok = (abaGratis
        ? (card.dataset.loja === lojaAtual.replace('-gratis','') && desc >= 100)
        : ((lojaAtual === 'todas' || card.dataset.loja === lojaAtual) && desc > 0 && desc < 100))
      && card.dataset.nome.includes(termo)
      && parseInt(card.dataset.desconto, 10) >= minimo;
    card.hidden = !ok;
    if (ok) visiveis++;
  });
  semResultado.hidden = visiveis > 0;

  const cards = [...document.querySelectorAll('.jogo')];
  cards.sort((a, b) => {
    if (ordem.value === 'preco') return a.dataset.preco - b.dataset.preco;
    if (ordem.value === 'nome') return a.dataset.nome.localeCompare(b.dataset.nome);
    return b.dataset.desconto - a.dataset.desconto;
  });
  cards.forEach(c => lista.appendChild(c));
}
[busca, filtro, ordem].forEach(el => el.addEventListener('input', aplicar));
const buscaUrl = new URLSearchParams(location.search).get('busca');
if (buscaUrl) {
  busca.value = buscaUrl;
  const termoUrl = buscaUrl.trim().toLowerCase();
  const achados = [...document.querySelectorAll('.jogo')].filter(c => c.dataset.nome.includes(termoUrl));
  const naAbaAtual = achados.some(c => c.dataset.loja === 'Steam' && parseInt(c.dataset.desconto, 10) > 0 && parseInt(c.dataset.desconto, 10) < 100);
  if (achados.length && !naAbaAtual) {
    const alvo = achados[0];
    lojaAtual = alvo.dataset.loja + (parseInt(alvo.dataset.desconto, 10) >= 100 ? '-gratis' : '');
    document.querySelectorAll('.aba').forEach(a => a.classList.toggle('ativa', a.dataset.loja === lojaAtual));
  }
  history.replaceState(null, '', location.pathname);
}
aplicar();

// Promoções pagas da Epic: busca pelo navegador do visitante (a Epic bloqueia o servidor)
(async () => {
  try {
    const vars = {allowCountries:'BR',category:'games/edition/base|bundles/games',count:40,country:'BR',keywords:'',locale:'pt-BR',onSale:true,sortBy:'currentPrice',sortDir:'ASC',start:0,tag:'',withPrice:true};
    const url = 'https://store.epicgames.com/graphql?operationName=searchStoreQuery&variables=' + encodeURIComponent(JSON.stringify(vars))
      + '&extensions=' + encodeURIComponent(JSON.stringify({persistedQuery:{version:1,sha256Hash:'29d49ab31d438cd90be2d554d2d54704951e4223a8fcd290fcf68308841a1979'}}));
    const resp = await fetch(url, {headers:{'Accept':'application/json'}});
    if (!resp.ok) return;
    const dados = await resp.json();
    const elementos = dados?.data?.Catalog?.searchStore?.elements || [];
    const jaTem = new Set([...document.querySelectorAll('.jogo[data-loja="Epic"] h2')].map(h => h.textContent.trim()));
    const fmt = c => c === 0 ? (idiomaSite() === 'en' ? 'Free' : 'Grátis') : 'R$ ' + (c/100).toFixed(2).replace('.', ',');
    for (const e of elementos) {
      const tp = e.price?.totalPrice;
      if (!tp || !tp.originalPrice || tp.discountPrice >= tp.originalPrice || jaTem.has(e.title)) continue;
      const desconto = Math.round((1 - tp.discountPrice / tp.originalPrice) * 100);
      const img = (e.keyImages || []).find(i => ['OfferImageWide','Thumbnail','DieselStoreFrontWide'].includes(i.type))?.url || '';
      const slug = e.productSlug || e.catalogNs?.mappings?.[0]?.pageSlug || '';
      const card = document.createElement('article');
      card.className = 'jogo'; card.dataset.loja = 'Epic';
      card.dataset.nome = e.title.toLowerCase(); card.dataset.desconto = desconto; card.dataset.preco = tp.discountPrice;
      card.innerHTML = `<a href="${slug ? 'https://store.epicgames.com/pt-BR/p/' + slug : 'https://store.epicgames.com/pt-BR/browse?onSale=true'}" target="_blank" rel="noopener">
        <span class="loja loja-epic">Epic Games</span>
        <img src="${img}" alt="" loading="lazy">
        <div class="info"><h2></h2><div class="precos">
          <span class="desconto${desconto>=90?' top':''}">-${desconto}%</span>
          <span class="antigo">${fmt(tp.originalPrice)}</span>
          <span class="novo">${fmt(tp.discountPrice)}</span>
        </div></div></a>`;
      card.querySelector('h2').textContent = e.title;
      lista.appendChild(card);
    }
    aplicar();
  } catch (_) { /* se a Epic bloquear, ficam os grátis */ }
})();

// Atualiza sozinho a cada 3 minutos pra pegar promoção nova sem apertar F5
const elAtualizado = document.getElementById('atualizado');
const versaoAtual = elAtualizado ? 'Atualizado em ' + elAtualizado.dataset.data + ' • ' + elAtualizado.dataset.total + ' ofertas' : '';
setInterval(async () => {
  try {
    const r = await fetch(location.pathname + '?v=' + Date.now(), {cache: 'no-store'});
    const t = await r.text();
    const m = t.match(/id="atualizado">([^<]+)</);
    if (m && versaoAtual && m[1] !== versaoAtual) location.reload();
  } catch (e) {}
}, 3 * 60 * 1000);
</script>
<button id="topo" onclick="window.scrollTo({top:0,behavior:'smooth'})" title="Voltar ao topo">↑</button>
<script>
// Botão PT/EN (24/12/2026): site para brasileiro e estrangeiro.
// Primeira visita segue o idioma do navegador; a escolha fica salva.
(function () {
  const TAXA_USD = 5.5; // R$ por US$, só para mostrar valor aproximado em EN
  const textos = {
    pt: { titulo: 'Promoções de Jogos — Steam, Epic e GOG em tempo real', h1: '🎮 Promoções de Jogos',
      atualizado: (d, n) => 'Atualizado em ' + d + ' • ' + n + ' ofertas',
      copiar: '🔗 Copiar link do site', pix: '💙 Apoie o site via Pix', pixTitle: 'Copiar a chave Pix para apoiar o site',
      menu: 'Abrir menu de categorias', gratis: 'Grátis', busca: 'Buscar jogo...', filtro: 'Filtrar por desconto', ordem: 'Ordenar',
      opcoes: ['Todos os descontos', '50% ou mais', '75% ou mais', 'Maior desconto', 'Menor preço', 'Nome (A-Z)'],
      destaques: '⭐ Destaques 90%+', recentes: '🆕 Jogos recentes em promoções', novo: 'Novo',
      vazioLoja: 'Não consegui falar com as lojas agora. Atualiza a página (F5) daqui a pouco.',
      semResultado: 'Nenhum jogo encontrado com esse filtro.',
      rodape1: 'Feito por José Amintas • Preços e descontos direto das lojas, podem mudar a qualquer momento.',
      rodape2: 'Site independente, sem ligação com Valve, Epic Games ou GOG. Steam, Epic Games e GOG são marcas de suas respectivas empresas.',
      topo: 'Voltar ao topo' },
    en: { titulo: 'Game Deals — Steam, Epic and GOG in real time', h1: '🎮 Game Deals',
      atualizado: (d, n) => 'Updated on ' + d + ' • ' + n + ' deals',
      copiar: '🔗 Copy site link', pix: '💙 Support the site via Pix', pixTitle: 'Copy the Pix key to support the site',
      menu: 'Open categories menu', gratis: 'Free', busca: 'Search games...', filtro: 'Filter by discount', ordem: 'Sort by',
      opcoes: ['All discounts', '50% or more', '75% or more', 'Biggest discount', 'Lowest price', 'Name (A-Z)'],
      destaques: '⭐ 90%+ Highlights', recentes: '🆕 Recently added deals', novo: 'New',
      vazioLoja: "Couldn't reach the stores right now. Refresh the page (F5) in a bit.",
      semResultado: 'No games found with this filter.',
      rodape1: 'Made by José Amintas • Prices and discounts straight from the stores, they can change at any time.',
      rodape2: 'Independent site, not affiliated with Valve, Epic Games or GOG. Steam, Epic Games and GOG are trademarks of their respective companies.',
      topo: 'Back to top' }
  };
  function traduzirPreco(el, lang) {
    if (!el.dataset.pt) el.dataset.pt = el.textContent;
    const pt = el.dataset.pt;
    if (lang === 'pt') { el.textContent = pt; return; }
    if (pt === 'Grátis') { el.textContent = 'Free'; return; }
    if (pt === 'Em breve grátis') { el.textContent = 'Free soon'; return; }
    if (pt === 'Em breve') { el.textContent = 'Coming soon'; return; }
    const dono = el.closest('[data-preco]');
    const centavos = dono ? parseInt(dono.dataset.preco, 10) : 0;
    el.textContent = pt + (centavos > 0 ? ' (≈ US$ ' + (centavos / 100 / TAXA_USD).toFixed(2) + ')' : '');
  }
  function aplicarIdioma(lang) {
    const t = textos[lang];
    document.documentElement.lang = lang === 'en' ? 'en' : 'pt-BR';
    document.title = t.titulo;
    document.querySelector('header h1').textContent = t.h1;
    const at = document.getElementById('atualizado');
    at.textContent = t.atualizado(at.dataset.data, at.dataset.total);
    document.getElementById('copiar-link').textContent = t.copiar;
    const pix = document.getElementById('apoiar-pix');
    pix.textContent = t.pix; pix.title = t.pixTitle;
    document.getElementById('menu-btn').setAttribute('aria-label', t.menu);
    document.querySelectorAll('.aba-gratis').forEach(a => a.textContent = '🎁 ' + a.dataset.loja.replace('-gratis', '').replace('Epic', 'Epic Games') + ' ' + t.gratis);
    const busca = document.getElementById('busca');
    busca.placeholder = t.busca; busca.setAttribute('aria-label', t.busca.replace('...', ''));
    document.getElementById('filtro').setAttribute('aria-label', t.filtro);
    document.getElementById('ordem').setAttribute('aria-label', t.ordem);
    document.querySelectorAll('#filtro option, #ordem option').forEach((o, i) => o.textContent = t.opcoes[i]);
    const titD = document.querySelector('.carrossel:not(.carrossel-recentes) .carrossel-titulo');
    if (titD) titD.textContent = t.destaques;
    const titR = document.querySelector('.recentes-titulo');
    if (titR) titR.textContent = t.recentes;
    document.querySelectorAll('.selo-novo, .selo-novo-slide').forEach(el => el.textContent = t.novo);
    document.querySelectorAll('.precos .novo, .slide-precos .novo').forEach(el => traduzirPreco(el, lang));
    document.querySelectorAll('.jogo h2, .slide strong').forEach(el => {
      if (!el.dataset.pt) el.dataset.pt = el.textContent;
      el.textContent = lang === 'en' ? el.dataset.pt.replace(' (grátis em breve)', ' (free soon)') : el.dataset.pt;
    });
    const vazio = document.querySelector('main .vazio');
    if (vazio) vazio.textContent = t.vazioLoja;
    document.getElementById('sem-resultado').textContent = t.semResultado;
    const rodapes = document.querySelectorAll('footer p');
    if (rodapes[0]) rodapes[0].textContent = t.rodape1;
    if (rodapes[1]) rodapes[1].textContent = t.rodape2;
    document.getElementById('topo').title = t.topo;
    [['idioma-pt', 'pt'], ['idioma-en', 'en']].forEach(([id, l]) => {
      const b = document.getElementById(id);
      b.style.background = l === lang ? '#22c55e' : '#1e293b';
      b.style.color = l === lang ? '#052e16' : '#e2e8f0';
    });
    try { localStorage.setItem('idioma-site', lang); } catch (e) {}
  }
  document.getElementById('idioma-pt').addEventListener('click', () => aplicarIdioma('pt'));
  document.getElementById('idioma-en').addEventListener('click', () => aplicarIdioma('en'));
  aplicarIdioma(idiomaSite());
})();
</script>

<script type="application/json" id="ofertas-estado"><?= json_encode($estado, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?></script>
</body>
</html>
