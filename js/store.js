/* Pizza Catedral — loja virtual (página inicial).
 * Os dados vêm do ERP em /api/v1/store/*. Se a API estiver fora do ar, a loja usa o
 * cardápio de contingência abaixo e envia o pedido pelo WhatsApp. */
(() => {
  'use strict';
  const API = window.PIZZA_API_BASE_URL || 'api/v1/index.php?route=';
  const FALLBACK = {
    settings: { store_name: 'Pizza Catedral', tagline: 'Sabor Divino!', whatsapp: '5531982573496', phone_display: '(31) 98257-3496',
      address: 'Rua Geraldo Ferreira de Abreu, 383 – Jardim Guanabara – BH', instagram: 'pizzacatedralbh', promo_title: 'Preço promocional de inauguração',
      promo_subtitle: 'Qualquer sabor', promo_note: 'Preços promocionais por tempo limitado.', store_open: '1', pickup_enabled: '1', delivery_unlisted: 'accept',
      google_business_url: 'https://www.google.com/search?q=Pizza+Catedral+BH&stick=H4sIAAAAAAAA_-NgU1I2qEg0szA1TTEztEhKMzWztDKoME82TTRJTjE0NTQ2NU82Sl3EKhiQWVWVqOCcWJKaUpSYo-DkAQC4h4xjOwAAAA&hl=pt-BR',
      combo_label: 'Combo: Pizza Grande + Coca-Cola 2 L', combo_price: '63.00', combo_size_slug: 'g', combo_product_slug: 'coca-cola-2l' },
    categories: [{ id: 1, name: 'Pizzas', slug: 'pizzas' }, { id: 2, name: 'Bebidas', slug: 'bebidas' }, { id: 3, name: 'Sobremesas', slug: 'sobremesas' }],
    delivery_areas: [],
    products: [
      ['À Moda da Casa', 'Molho, muçarela, presunto, calabresa, bacon, tomate, cebola, pimentão e orégano.', 'moda-da-casa', 1],
      ['Calabresa', 'Molho, muçarela, calabresa, cebola e orégano.', 'calabresa', 1],
      ['Napolitana', 'Molho, muçarela, presunto e orégano.', 'napolitana', 0],
      ['3 Queijos', 'Molho, muçarela, requeijão cremoso, queijo minas e orégano.', '3-queijos', 0],
      ['Portuguesa', 'Molho, muçarela, presunto, tomate, azeitona, ovo e orégano.', 'portuguesa', 0],
      ['Caipira', 'Molho, muçarela, milho, bacon, azeitona e orégano.', 'caipira', 0],
      ['Muçarela', 'Molho, muçarela, tomate e orégano.', 'mucarela', 0],
      ['Lombinho', 'Molho, muçarela, lombinho, cheddar e orégano.', 'lombinho', 0],
      ['Frango com Requeijão', 'Molho, muçarela, frango desfiado, requeijão cremoso e orégano.', 'frango-requeijao', 0],
    ].map(([name, description, img, featured], i) => ({ id: i + 1, category_id: 1, category_slug: 'pizzas', name, description, featured, image_url: `assets/images/cardapio/${img}.jpg`,
      sizes: [['Pequena 25 cm', 'p', 35], ['Média 30 cm', 'm', 43], ['Grande 35 cm', 'g', 49.99]].map(([n, s, price], k) => ({ id: (i + 1) * 10 + k, name: n, slug: s, price })) }))
      .concat([
        ['Coca-Cola 2 L', 'coca-cola-2l', 'Garrafa 2 litros, gelada.', 'cola-2l', 15], ['Coca-Cola Zero 2 L', 'coca-cola-zero-2l', 'Garrafa 2 litros, gelada.', 'cola-zero-2l', 15],
        ['Guaraná 2 L', 'guarana-2l', 'Garrafa 2 litros, gelada.', 'guarana-2l', 12], ['Guarapan 2 L', 'guarapan-2l', 'Garrafa 2 litros, gelada.', 'guarapan-2l', 12],
        ['Kuat 2 L', 'kuat-2l', 'Garrafa 2 litros, gelada.', '', 9], ['Coca-Cola 1 L', 'coca-cola-1l', 'Garrafa individual 1 litro, gelada.', 'cola-2l', 10],
        ['Coca-Cola Zero 600 ml', 'coca-cola-zero-600ml', 'Garrafa individual 600 ml, gelada.', 'cola-zero-2l', 10],
        ['Coca-Cola lata', 'coca-cola-lata', 'Lata 350 ml, gelada.', 'cola-lata', 6], ['Coca-Cola Zero lata', 'coca-cola-zero-lata', 'Lata 350 ml, gelada.', 'cola-zero-lata', 6],
      ].map(([name, slug, description, img, price], i) => ({ id: 100 + i, category_id: 2, category_slug: 'bebidas', name, slug, description, featured: 0,
        image_url: img ? `assets/images/bebidas/${img}.jpg` : '', sizes: [{ id: 1000 + i, name: 'Unidade', slug: 'un', price }] })))
  };
  const TAB_ICON = { pizzas: '🍕', bebidas: '🥤', sobremesas: '🍰', combos: '🔥' };
  const STATUS = [['received', 'Pedido recebido'], ['confirmed', 'Confirmado pela loja'], ['preparing', 'No forno'], ['ready', 'Pronto'], ['out_for_delivery', 'Saiu para entrega'], ['delivered', 'Entregue']];

  const $ = s => document.querySelector(s);
  const $$ = s => [...document.querySelectorAll(s)];
  const esc = v => String(v ?? '').replace(/[&<>'"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#39;', '"': '&quot;' }[c]));
  const brl = v => Number(v || 0).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
  const norm = v => String(v || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/[^a-z0-9]+/g, ' ').trim();
  const store = {
    get(k, d) { try { const v = localStorage.getItem('pc_' + k); return v === null ? d : JSON.parse(v); } catch (e) { return d; } },
    set(k, v) { try { localStorage.setItem('pc_' + k, JSON.stringify(v)); } catch (e) { /* modo privado */ } }
  };

  const S = { payments: null, payPoll: null, brick: null, quote: null, quoteKey: '', quoteTimer: null, cepDone: '', tab: null, settings: {}, categories: [], products: [], areas: [], apiOk: false, size: store.get('size', 'g'), mode: 'whole', halfFirst: null, cart: store.get('cart', []), pollTimer: null };

  async function api(route, opts = {}) {
    const headers = { ...(opts.headers || {}) };
    if (opts.body) headers['Content-Type'] = 'application/json';
    const res = await fetch(API + route, { ...opts, headers });
    const body = await res.json().catch(() => ({}));
    if (!res.ok || body.success === false) { const e = new Error(body.error?.message || `Falha de comunicação (${res.status})`); e.status = res.status; e.details = body.error?.details; throw e; }
    return body.data;
  }
  const flag = (k, d = true) => { const v = S.settings[k]; return v === undefined || v === '' ? d : ['1', 'true', 'sim', 'on', 'yes'].includes(String(v).toLowerCase()); };
  const product = id => S.products.find(p => Number(p.id) === Number(id));
  const sizeOf = (p, slug) => (p?.sizes || []).find(s => s.slug === slug);
  const isPizza = p => p && (p.category_slug === 'pizzas' || (!p.category_slug && p.sizes.length > 1));
  // Fatias por tamanho (Configurações → "Fatias por tamanho", ex.: p:4, m:6, g:8, gg:12)
  const slicesOf = slug => { const m = {}; String(S.settings.pizza_slices ?? 'p:4, m:6, g:8, gg:12').split(',').forEach(x => { const [k, v] = x.split(':').map(t => t.trim()); if (k && Number(v) > 0) m[k.toLowerCase()] = Math.min(24, Math.round(Number(v))); }); return m[slug] || 0; };
  const sliceSvg = n => { let l = ''; for (let i = 0; i < n; i++) { const a = 2 * Math.PI * i / n - Math.PI / 2; l += `<line x1="16" y1="16" x2="${(16 + 13 * Math.cos(a)).toFixed(2)}" y2="${(16 + 13 * Math.sin(a)).toFixed(2)}"/>`; } return `<svg viewBox="0 0 32 32" aria-hidden="true"><circle cx="16" cy="16" r="14.5" class="crust"/><circle cx="16" cy="16" r="12.2" class="top"/>${l}</svg>`; };
  const splitSize = name => { const m = String(name).match(/^(.*?)\s*[·(-]?\s*(\d+\s*cm)\)?$/i); return m ? [m[1], m[2]] : [name, '']; };

  function toast(msg) { const t = $('#toast'); t.textContent = msg; t.classList.add('show'); clearTimeout(toast.t); toast.t = setTimeout(() => t.classList.remove('show'), 2000); }

  /* ---------- Dados ---------- */
  async function load() {
    let data;
    if (window.__STORE__) { data = window.__STORE__; S.apiOk = true; }
    else try { data = await api('store/bootstrap'); S.apiOk = true; }
    catch (e) { data = FALLBACK; S.apiOk = false; console.warn('[loja] usando cardápio de contingência:', e.message); }
    S.settings = data.settings || {}; S.categories = data.categories || []; S.products = data.products || []; S.areas = data.delivery_areas || [];
    S.fields = data.checkout_fields || {}; S.flow = data.order_flow || { mode: 'free', steps: [] };
    S.hours = data.hours || { enabled: false, open_now: true, can_order: true };
    S.payments = data.payments || { online: { pix: false, card: false }, delivery: { cash: true, card: true, pix: true } };
    renderPayOptions(); applyFields();
    S.cart = S.cart.filter(l => l.flavors.every(id => sizeOf(product(id), l.size)));
    const pizzaSizes = sizeSlugs();
    if (pizzaSizes.length && !pizzaSizes.includes(S.size)) S.size = pizzaSizes[pizzaSizes.length - 1];
    applySettings(); renderSizes(); renderCatalog(); renderCart(); fillAreas();
    const params = new URLSearchParams(location.search);
    if (params.get('pedido')) openTrack(params.get('pedido'));
  }

  function applySettings() {
    const st = S.settings;
    $$('[data-s]').forEach(el => { const v = st[el.dataset.s]; if (v !== undefined && v !== '') el.textContent = v; });
    const wa = (st.whatsapp || '').replace(/\D/g, '');
    $('#waLink').href = wa ? `https://wa.me/${wa}` : '#';
    $('#waLink').classList.toggle('hidden', !wa); $('#mapLink').classList.toggle('hidden', !st.address);
    $('#mapLink').href = 'https://www.google.com/maps/search/?api=1&query=' + encodeURIComponent((st.address || '') + ' Belo Horizonte MG');
    const ig = (st.instagram || '').replace(/^@/, '');
    $('#igLink').classList.toggle('hidden', !ig); $('#igLink').href = `https://instagram.com/${ig}`; $('#igText').textContent = '@' + ig;
    $('#hoursLine').classList.toggle('hidden', !st.opening_hours);
    const h = S.hours || {};
    $('#hoursLine small').textContent = !h.enabled ? 'Horário de funcionamento' : h.open_now ? `Aberto agora${h.closes_at ? ' · fecha às ' + h.closes_at : ''}` : `Fechado agora${h.next_open ? ' · abre ' + h.next_open : ''}`;
    $('#gLink').classList.toggle('hidden', !st.google_business_url); if (st.google_business_url) $('#gLink').href = st.google_business_url;
    $('#pickupOpt').classList.toggle('hidden', !flag('pickup_enabled'));
    const open = flag('store_open');
    // Fora do horário: avisa no topo. Com "aceitar pedidos fora do horário" o cliente pode pedir; sem, a loja recusa ao finalizar.
    const outside = open && h.enabled && !h.open_now;
    $('#closedBar').classList.toggle('hidden', open && !outside);
    $('#closedBar').textContent = !open ? (st.closed_message || 'Estamos fechados no momento.') : !outside ? '' : h.can_order ? `Estamos fora do horário de atendimento, mas você já pode fazer seu pedido.${h.next_open ? ' Retornaremos ' + h.next_open + '.' : ''}` : h.message;
    $('#sendBtn').disabled = !open; if (!open) $('#sendBtn').textContent = 'Loja fechada no momento';
    if (st.logo_url) $$('[data-logo]').forEach(img => { img.src = st.logo_url; });
    $('#deskGo').disabled = !open || !S.cart.length;
    if (st.store_name) document.title = `${st.store_name} · ${st.tagline || ''} | Peça online`;
    if (store.get('last_order', null)) $('#trackLink').classList.remove('hidden');
  }

  /* ---------- Tamanho e modo ---------- */
  function sizeSlugs() {
    const map = new Map();
    S.products.filter(isPizza).forEach(p => p.sizes.forEach(s => { if (!map.has(s.slug)) map.set(s.slug, s); }));
    return [...map.values()].sort((a, b) => (a.display_order ?? 0) - (b.display_order ?? 0) || a.price - b.price).map(s => s.slug);
  }
  function renderSizes() {
    const slugs = sizeSlugs();
    const pizzas = S.products.filter(isPizza);
    $('#sizes').style.setProperty('--n', Math.max(1, slugs.length));
    $('#sizes').innerHTML = slugs.map((slug, i) => {
      const prices = pizzas.map(p => sizeOf(p, slug)?.price).filter(Boolean).map(Number);
      const min = Math.min(...prices), same = prices.every(p => p === min);
      const [n, cm] = splitSize(pizzas.map(p => sizeOf(p, slug)).find(Boolean).name);
      return `<button type="button" class="size" data-size="${esc(slug)}" aria-pressed="${slug === S.size}">${i === slugs.length - 1 && slugs.length > 2 ? '<span class="best">MELHOR CUSTO-BENEFÍCIO</span>' : ''}<span class="n">${esc(n)}</span><span class="cm">${esc(cm)}</span>${slicesOf(slug) ? `<span class="slices" title="${slicesOf(slug)} fatias">${sliceSvg(slicesOf(slug))}<b>${slicesOf(slug)} fatias</b></span>` : ''}<span class="p">${same ? '' : 'a partir de '}${brl(min)}</span></button>`;
    }).join('');
  }
  function setMode(mode) {
    S.mode = mode; S.halfFirst = null;
    $$('[data-mode]').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.mode === mode)));
    renderCatalog(); renderHalfHint();
    if (mode === 'half') toast('Escolha o 1º sabor da sua pizza meio a meio');
  }
  function renderHalfHint() {
    const h = $('#halfHint');
    if (S.mode !== 'half') { h.classList.add('hidden'); return; }
    const first = product(S.halfFirst);
    h.innerHTML = first ? `<span>½ ${esc(first.name)} + … escolha o 2º sabor</span><button type="button" id="halfCancel">Trocar</button>` : '<span>Meio a meio: escolha o 1º sabor</span><button type="button" id="halfCancel">Voltar p/ inteira</button>';
    h.classList.remove('hidden');
    $('#halfCancel').onclick = () => first ? (S.halfFirst = null, renderCatalog(), renderHalfHint()) : setMode('whole');
  }

  /* ---------- Catálogo ---------- */
  function tabs() {
    const list = S.categories.map(c => ({ ...c, items: S.products.filter(p => Number(p.category_id) === Number(c.id)) }));
    const orphans = S.products.filter(p => !list.some(g => g.items.includes(p)));
    if (orphans.length) list.push({ id: 0, name: 'Outros', slug: 'outros', items: orphans });
    const shown = list.filter(g => g.items.length || g.slug === 'sobremesas' || g.slug === 'bebidas');
    const steps = flowSteps();
    if (steps.length) shown.sort((a, b) => ((steps.indexOf(a.slug) + 1) || 99) - ((steps.indexOf(b.slug) + 1) || 99));
    return shown;
  }
  /* ---------- Sequência do pedido (ex.: 1 Pizzas → 2 Bebidas → 3 Sobremesas) ---------- */
  function flowSteps() {
    const f = S.flow || {}; if (f.mode !== 'sequence') return [];
    return (f.steps || []).filter(slug => S.categories.some(c => c.slug === slug));
  }
  function catName(slug) { const c = S.categories.find(x => x.slug === slug); return c ? c.name : slug; }
  function goTab(slug) {
    S.tab = slug; renderCatalog();
    // rola até o início da etapa, descontando o cabeçalho e as abas fixas
    const stickyBottom = Math.max(...['header', '#cats'].map(q => { const el = document.querySelector(q); return el ? el.getBoundingClientRect().bottom : 0; }));
    const top = $('#catalog').getBoundingClientRect().top + window.scrollY - stickyBottom - 8;
    window.scrollTo({ top: Math.max(0, top), behavior: 'smooth' });
  }
  /* Depois de adicionar um item de uma etapa, leva o cliente para a próxima; na última, abre o carrinho */
  function flowNext(fromSlug) {
    const steps = flowSteps(); const i = steps.indexOf(fromSlug);
    if (i < 0) return;
    if (i < steps.length - 1) { goTab(steps[i + 1]); toast(`Agora escolha ${catName(steps[i + 1]).toLowerCase()} (ou pule)`); }
    else openPanel('cart');
  }
  function flowBar(slug) {
    const steps = flowSteps(); const i = steps.indexOf(slug);
    if (i < 0) return '';
    const dots = steps.map((s, k) => `<button type="button" class="fstep${k === i ? ' on' : ''}${k < i ? ' done' : ''}" data-tab="${esc(s)}"><span>${k + 1}</span>${esc(catName(s))}</button>`).join('<i class="fsep" aria-hidden="true">›</i>');
    const next = i < steps.length - 1 ? steps[i + 1] : '';
    const ask = i > 0 ? `<p class="fask">Vai querer ${esc(catName(slug).toLowerCase())}? Escolha abaixo ou siga sem.</p>` : '';
    const btns = i > 0 || S.cart.length ? `<div class="fbtns">${i > 0 ? `<button type="button" class="fskip" data-flow-skip="${esc(slug)}">${next ? `Não, obrigado → ${esc(catName(next))}` : 'Não, obrigado → finalizar'}</button>` : ''}${S.cart.length ? '<button type="button" class="fdone" data-flow-done>Finalizar pedido</button>' : ''}</div>` : '';
    return `<div class="flow-bar"><div class="fsteps">${dots}</div>${ask}${btns}</div>`;
  }
  function comboInfo() {
    const st = S.settings; const price = Number(String(st.combo_price || '').replace(',', '.'));
    const extra = S.products.find(p => p.slug === st.combo_product_slug);
    return price > 0 && extra && st.combo_size_slug ? { price, label: st.combo_label || 'Combo', size: st.combo_size_slug, extra } : null;
  }
  function comboBanner() {
    const c = comboInfo(); if (!c) return '';
    return `<div class="combo-banner"><span class="combo-fire" aria-hidden="true">🔥</span><div><b>${esc(c.label)}</b><small>por ${brl(c.price)} — o desconto entra sozinho no carrinho</small></div></div>`;
  }
  function renderCatalog() {
    const groups = tabs();
    if (!groups.length) { $('#catalog').innerHTML = '<p class="empty">Cardápio em atualização. Chame no WhatsApp!</p>'; return; }
    if (!groups.some(g => g.slug === S.tab)) S.tab = (groups.find(g => g.items.length) || groups[0]).slug;
    $('#cats').classList.toggle('hidden', groups.length < 2);
    $('#cats').innerHTML = groups.map(g => `<button type="button" role="tab" class="tab" data-tab="${esc(g.slug)}" aria-selected="${g.slug === S.tab}">${TAB_ICON[g.slug] || '🍽️'} ${esc(g.name)}${g.items.length ? ` <small>${g.items.length}</small>` : ''}</button>`).join('');
    const g = groups.find(x => x.slug === S.tab);
    const pizzaTab = g.items.some(isPizza);
    $('#pizzaControls').classList.toggle('hidden', !pizzaTab);
    $('#halfHint').classList.toggle('hidden', !pizzaTab || S.mode !== 'half');
    const halfOn = S.mode === 'half';
    const title = pizzaTab ? '2. Sabor' : esc(g.name);
    const banner = (pizzaTab || g.slug === 'bebidas') ? comboBanner() : '';
    $('#catalog').innerHTML = flowBar(g.slug) + `<h2 class="sec-title" id="cat-${esc(g.slug)}">${title}</h2>${banner}` + (g.items.length
      ? `<div class="list">${g.items.map(p => card(p, halfOn)).join('')}</div>`
      : `<div class="empty-tab"><span aria-hidden="true">${TAB_ICON[g.slug] || '🍽️'}</span><b>Em breve!</b><p>Estamos preparando novidades de ${esc(g.name.toLowerCase())}. Enquanto isso, pergunte pelo WhatsApp.</p></div>`);
  }
  function card(p, halfOn) {
    const icon = TAB_ICON[p.category_slug] || '🍽️';
    const img = p.image_url ? `<img src="${esc(p.image_url)}" alt="${esc(p.name)}" loading="lazy" width="120" height="100"${isPizza(p) ? '' : ' class="contain"'}>` : `<div class="ph" aria-hidden="true">${icon}</div>`;
    const inCart = S.cart.filter(l => l.flavors.includes(Number(p.id))).reduce((a, l) => a + l.qty, 0);
    let buy;
    if (isPizza(p)) {
      const s = sizeOf(p, S.size);
      const halfable = halfOn;
      const label = !s ? 'Indisponível' : halfable ? (Number(S.halfFirst) === Number(p.id) ? '✓ 1º sabor' : S.halfFirst ? '+ 2º sabor' : 'Escolher ½') : '+ Adicionar';
      buy = `<div class="row"><span class="price">${s ? brl(s.price) : '—'}<small>${s ? esc(splitSize(s.name)[0]) + (slicesOf(s.slug) ? ` · ${slicesOf(s.slug)} fatias` : '') : 'neste tamanho'}</small></span><button type="button" class="add" data-add="${p.id}" ${s ? '' : 'disabled'} aria-label="${esc(label + ' ' + p.name)}">${label}${inCart ? ` · ${inCart}` : ''}</button></div>`;
    } else {
      buy = p.sizes.length === 1
        ? `<div class="row"><span class="price">${brl(p.sizes[0].price)}</span><button type="button" class="add" data-add="${p.id}" data-size="${esc(p.sizes[0].slug)}" aria-label="Adicionar ${esc(p.name)}">+ Adicionar${inCart ? ` · ${inCart}` : ''}</button></div>`
        : `<div class="chips">${p.sizes.map(s => `<button type="button" class="chip" data-add="${p.id}" data-size="${esc(s.slug)}">${esc(s.name)} · ${brl(s.price)}</button>`).join('')}</div>`;
    }
    return `<article class="item${Number(S.halfFirst) === Number(p.id) ? ' picked' : ''}">${img}<div><h3>${esc(p.name)}${Number(p.featured) ? '<span class="tag">TOP</span>' : ''}</h3><p>${esc(p.description || '')}</p>${buy}</div></article>`;
  }

  /* ---------- Carrinho ---------- */
  function linePrice(l) { return Math.max(...l.flavors.map(id => Number(sizeOf(product(id), l.size)?.price || 0))); }
  function lineName(l) {
    const names = l.flavors.map(id => product(id)?.name || '?');
    const p = product(l.flavors[0]); const s = sizeOf(p, l.size);
    const nm = names.length === 2 ? `½ ${names[0]} + ½ ${names[1]}` : names[0];
    return [nm, isPizza(p) || (p?.sizes.length > 1) ? s?.name || '' : ''];
  }
  function addLine(flavors, size) {
    const key = flavors.slice().sort().join('+') + '@' + size;
    const l = S.cart.find(x => x.key === key);
    if (l) l.qty++; else S.cart.push({ key, flavors, size, qty: 1 });
    saveCart(); renderCart(); renderCatalog();
    const [nm, sz] = lineName({ flavors, size });
    toast(`${nm}${sz ? ' (' + splitSize(sz)[0] + ')' : ''} no carrinho`);
    const b = $('#cartBtn'); b.classList.remove('bump'); void b.offsetWidth; b.classList.add('bump');
    if (navigator.vibrate) navigator.vibrate(25);
  }
  function onAdd(btn) {
    const p = product(btn.dataset.add); if (!p) return;
    const cat = S.tab;
    if (!isPizza(p)) { addLine([Number(p.id)], btn.dataset.size); flowNext(cat); return; }
    if (S.mode !== 'half') { addLine([Number(p.id)], S.size); flowNext(cat); return; }
    if (!S.halfFirst) { S.halfFirst = Number(p.id); renderCatalog(); renderHalfHint(); return; }
    if (Number(S.halfFirst) === Number(p.id)) { S.halfFirst = null; renderCatalog(); renderHalfHint(); return; }
    addLine([Number(S.halfFirst), Number(p.id)], S.size); S.halfFirst = null; renderCatalog(); renderHalfHint(); flowNext(cat);
  }
  const saveCart = () => { store.set('cart', S.cart); if (S.quote) scheduleQuote(400); };
  const subtotal = () => S.cart.reduce((a, l) => a + linePrice(l) * l.qty, 0);
  /* Mesmo cálculo do servidor: cada par pizza do tamanho do combo + produto do combo sai pelo preço do combo */
  function comboDiscount() {
    const c = comboInfo(); if (!c) return { value: 0, n: 0 };
    const pizzas = [], extras = [];
    S.cart.forEach(l => {
      const p = product(l.flavors[0]);
      if (isPizza(p) && l.size === c.size) for (let i = 0; i < l.qty; i++) pizzas.push(linePrice(l));
      if (l.flavors.length === 1 && Number(l.flavors[0]) === Number(c.extra.id)) for (let i = 0; i < l.qty; i++) extras.push(linePrice(l));
    });
    pizzas.sort((a, b) => b - a); extras.sort((a, b) => b - a);
    const n = Math.min(pizzas.length, extras.length); let v = 0;
    for (let i = 0; i < n; i++) v += Math.max(0, pizzas[i] + extras[i] - c.price);
    return { value: Math.round(v * 100) / 100, n, label: c.label };
  }
  const itemsTotal = () => subtotal() - comboDiscount().value;

  function renderCart() {
    const n = S.cart.reduce((a, l) => a + l.qty, 0);
    $('#cartCount').textContent = n; $('#cartTopCount').textContent = n; $('#cartTot').textContent = brl(itemsTotal());
    $('#cartbar').classList.toggle('off', !n);
    $('#cartItems').innerHTML = n ? S.cart.map((l, i) => {
      const [nm, sz] = lineName(l); const p = product(l.flavors[0]);
      return `<div class="ci">${p?.image_url ? `<img src="${esc(p.image_url)}" alt="">` : '<div class="ph">🍕</div>'}<div class="t"><b>${esc(nm)}</b><small>${esc(sz)}${sz ? ' · ' : ''}${brl(linePrice(l))}</small></div><div class="stepper"><button type="button" data-d="-1" data-i="${i}" aria-label="Diminuir">−</button><span>${l.qty}</span><button type="button" data-d="1" data-i="${i}" aria-label="Aumentar">+</button></div></div>`;
    }).join('') : '<p class="empty-cart">Seu carrinho está vazio.<br>Escolha o tamanho e o sabor 🍕</p>';
    $('#checkoutBox').classList.toggle('hidden', !n);
    renderSummary(); renderDesk(n);
  }

  /* Resumo fixo na lateral (computador) */
  function renderDesk(n) {
    $('#deskItems').innerHTML = n ? S.cart.map((l, i) => { const [nm, sz] = lineName(l); return `<div class="di"><div><b>${esc(nm)}</b><small>${esc(splitSize(sz)[0])}${sz ? ' · ' : ''}${brl(linePrice(l))}</small></div><div class="stepper"><button type="button" data-d="-1" data-i="${i}" aria-label="Diminuir">−</button><span>${l.qty}</span><button type="button" data-d="1" data-i="${i}" aria-label="Aumentar">+</button></div></div>`; }).join('') : '<p class="desk-empty">Escolha o tamanho e os sabores ao lado. 🍕</p>';
    const cd = comboDiscount();
    $('#deskSum').innerHTML = n ? `${cd.value ? `<p class="combo-line">🔥 ${cd.n}x ${esc(cd.label)}: −${brl(cd.value)}</p>` : ''}<div><span>Subtotal</span><b>${brl(itemsTotal())}</b></div><small>Entrega calculada na finalização</small>` : '';
    $('#deskGo').disabled = !n || !flag('store_open');
  }

  /* ---------- Entrega ---------- */
  function fillAreas() { $('#areasList').innerHTML = S.areas.map(a => `<option value="${esc(a.neighborhood || a.name)}">`).join(''); }
  function currentArea() {
    const f = $('#checkout'); const n = norm(f.neighborhood.value); const cep = f.cep.value.replace(/\D/g, '');
    return S.areas.find(a => n && (norm(a.neighborhood) === n || norm(a.name) === n)) || S.areas.find(a => { const pre = String(a.cep || '').replace(/\D/g, ''); return pre && cep && cep.startsWith(pre); }) || null;
  }
  const delivering = () => $('#checkout').fulfillment.value !== 'pickup';
  /* ---------- CEP e taxa (calculada no servidor) ---------- */
  async function lookupCep(force) {
    const f = $('#checkout'); const cep = f.cep.value.replace(/\D/g, '');
    if (cep.length !== 8 || (!force && cep === S.cepDone)) return;
    S.cepDone = cep;
    const msg = $('#cepMsg'); msg.textContent = 'Buscando CEP…'; msg.className = 'cep-msg';
    try {
      if (!S.apiOk) throw new Error('offline');
      const c = await api('store/cep/' + cep);
      if (c.street) f.street.value = c.street;
      if (c.neighborhood) f.neighborhood.value = c.neighborhood;
      f.city.value = c.city || ''; f.state.value = c.state || '';
      msg.innerHTML = `<i class="fa-solid fa-location-dot" aria-hidden="true"></i> ${esc([c.street, c.neighborhood].filter(Boolean).join(' – '))}${c.city ? ' · ' + esc(c.city) + '/' + esc(c.state) : ''}`;
      msg.className = 'cep-msg ok';
      ['street', 'neighborhood'].forEach(k => f[k].classList.remove('bad'));
      if (!f.number.value) f.number.focus();
      scheduleQuote(0);
    } catch (e) {
      msg.innerHTML = e.status === 404 ? 'CEP não encontrado. Preencha o endereço abaixo. <a href="https://buscacepinter.correios.com.br/app/endereco/index.php" target="_blank" rel="noopener">Consultar nos Correios</a>' : 'Não foi possível buscar o CEP agora. Preencha o endereço abaixo.';
      msg.className = 'cep-msg warn';
    }
  }
  function quoteKey() { const d = readForm(); return JSON.stringify([d.address.cep.replace(/\D/g, ''), d.address.street, d.address.number, d.address.neighborhood, d.phone.replace(/\D/g, ''), Math.round(itemsTotal())]); }
  function scheduleQuote(ms = 700) { clearTimeout(S.quoteTimer); S.quoteTimer = setTimeout(fetchQuote, ms); }
  async function fetchQuote() {
    if (!S.apiOk || !delivering()) return;
    const d = readForm(); const a = d.address;
    if (!a.neighborhood && a.cep.replace(/\D/g, '').length !== 8) { S.quote = null; renderSummary(); return; }
    const key = quoteKey(); if (key === S.quoteKey && S.quote) return;
    S.quoteKey = key; $('#feeMsg').textContent = 'Calculando a taxa de entrega…'; $('#feeMsg').className = 'fee-msg';
    try {
      const q = await api('store/delivery-quote', { method: 'POST', body: JSON.stringify({ address: a, phone: d.phone, subtotal: itemsTotal() }) });
      if (key === S.quoteKey) { S.quote = q; renderSummary(); }
    } catch (e) { S.quote = null; S.quoteKey = ''; renderSummary(); }
  }
  function quoteText(q) {
    if (q.method === 'distancia') {
      if (q.free_delivery) return ['ok', 'Entrega grátis para este pedido 🎉'];
      const km = n => Number(n).toLocaleString('pt-BR', { maximumFractionDigits: 1 });
      return ['ok', `Distância ${km(q.km)} km${q.round_trip ? ` · ida e volta ${km(q.km_total)} km` : ''} · ${brl(q.price_per_km)}/km${q.level ? ` (${q.level})` : ''} = <b>${brl(q.fee)}</b>${q.minutes ? ` · ~${q.minutes} min de trajeto` : ''}`];
    }
    if (q.method === 'area') return ['ok', `Entrega em ${esc(q.area.name)}: <b>${q.fee ? brl(q.fee) : 'grátis'}</b> · ${q.area.estimated_min}–${q.area.estimated_max} min${Number(q.area.minimum_order) ? ' · mínimo ' + brl(q.area.minimum_order) : ''}`];
    if (q.method === 'fora_do_raio' || q.method === 'recusado') return ['bad', esc(q.message)];
    return ['warn', esc(q.message || 'A taxa de entrega será confirmada pela loja.')];
  }
  function renderSummary() {
    if (!$('#checkout')) return;
    const sub = subtotal(); let fee = 0, feeTxt = '—';
    if (delivering() && S.apiOk && S.quote) {
      const [cls, html] = quoteText(S.quote);
      $('#feeMsg').innerHTML = html; $('#feeMsg').className = 'fee-msg ' + cls;
      if (['distancia', 'area'].includes(S.quote.method)) { fee = Number(S.quote.fee); feeTxt = fee ? brl(fee) : 'Grátis'; }
      else feeTxt = S.quote.pending ? 'a confirmar' : 'indisponível';
    } else if (delivering() && S.apiOk) {
      const typed = $('#checkout').neighborhood.value.trim() || $('#checkout').cep.value.trim();
      feeTxt = typed ? 'calculando…' : 'informe o CEP'; if (!typed) $('#feeMsg').textContent = '';
    } else if (delivering()) {
      const area = currentArea(); const typed = $('#checkout').neighborhood.value.trim();
      if (area) { fee = Number(area.delivery_fee); feeTxt = fee ? brl(fee) : 'Grátis'; $('#feeMsg').textContent = `Entrega em ${area.name}: ${feeTxt} · ${area.estimated_min}–${area.estimated_max} min${Number(area.minimum_order) ? ' · mínimo ' + brl(area.minimum_order) : ''}`; }
      else if (typed) { feeTxt = 'a confirmar'; $('#feeMsg').textContent = S.settings.delivery_unlisted === 'reject' ? 'Ainda não entregamos nesse bairro. Você pode retirar no local.' : 'A taxa de entrega do seu bairro será confirmada pela loja no WhatsApp.'; }
      else { feeTxt = 'informe o bairro'; $('#feeMsg').textContent = ''; }
    } else { feeTxt = 'Retirada'; }
    const cd = comboDiscount();
    $('#sum').innerHTML = `<div><span>Subtotal</span><span>${brl(sub)}</span></div>${cd.value ? `<div class="combo-line"><span>🔥 ${cd.n}x ${esc(cd.label)}</span><span>−${brl(cd.value)}</span></div>` : ''}<div><span>Entrega</span><span>${esc(feeTxt)}</span></div><div class="tot"><span>Total</span><b>${brl(sub - cd.value + fee)}</b></div>`;
  }

  /* ---------- Painel ---------- */
  function openPanel(view = 'cart') {
    if (view === 'cart') setTimeout(() => { S.quoteKey = ''; scheduleQuote(50); }, 0);
    $('#cartView').classList.toggle('hidden', view !== 'cart'); $('#doneView').classList.toggle('hidden', view === 'cart');
    $('#sheetTitle').textContent = view === 'cart' ? 'Seu pedido' : 'Acompanhar pedido';
    $('#panel').classList.add('open'); $('#panel').setAttribute('aria-hidden', 'false'); document.body.style.overflow = 'hidden';
  }
  function closePanel() { clearInterval(S.payPoll); $('#panel').classList.remove('open'); $('#panel').setAttribute('aria-hidden', 'true'); document.body.style.overflow = ''; clearInterval(S.pollTimer); }

  /* ---------- Checkout ---------- */
  function restoreForm() {
    const saved = store.get('customer', {}); const f = $('#checkout');
    ['name', 'phone', 'email', 'neighborhood', 'cep', 'street', 'number', 'complement', 'reference', 'city', 'state'].forEach(k => { if (saved[k]) f[k].value = saved[k]; });
    if (saved.cep) S.cepDone = String(saved.cep).replace(/\D/g, '');
  }
  function readForm() {
    const f = $('#checkout'); const v = k => f[k].value.trim();
    return { name: v('name'), phone: v('phone'), fulfillment: f.fulfillment.value, payment_method: (f.querySelector('[name=payment_method]:checked') || {}).value || '', email: v('email'), change_for: v('change_for'), coupon_code: v('coupon_code'), notes: v('notes'),
      address: { neighborhood: v('neighborhood'), cep: v('cep'), street: v('street'), number: v('number'), complement: v('complement'), reference: v('reference'), city: v('city'), state: v('state') } };
  }
  /* ---------- Campos do formulário (configurados no painel) ---------- */
  const FIELD_BOX = { email: '#emailBox', complement: '#fComplement', reference: '#fReference', notes: '#fNotes', coupon_code: '#fCoupon' };
  const fieldMode = k => (S.fields && S.fields[k]) || 'optional';
  function applyFields() {
    Object.entries(FIELD_BOX).forEach(([k, sel]) => {
      const box = $(sel); if (!box) return; const m = fieldMode(k);
      box.classList.toggle('hidden', m === 'hidden');
      const opt = box.querySelector('.opt'); if (opt) opt.textContent = m === 'required' ? '*' : '(opcional)';
    });
    updateEmailBox();
  }
  function updateEmailBox() {
    const m = (document.querySelector('[name=payment_method]:checked') || {}).value || '';
    const pix = m === 'mp_pix'; const mode = fieldMode('email');
    $('#emailBox').classList.toggle('hidden', mode === 'hidden' && !pix);
    $('#emailHint').textContent = pix ? '* (o Pix e o comprovante chegam por aqui)' : mode === 'required' ? '* (para acompanhar o pedido)' : '(opcional, para acompanhar o pedido)';
  }
  function validate(d) {
    $$('#checkout .bad').forEach(el => el.classList.remove('bad'));
    const f = $('#checkout'); const bad = [];
    if (!d.name) bad.push('name');
    if (d.phone.replace(/\D/g, '').length < 10) bad.push('phone');
    if (d.fulfillment === 'delivery') ['neighborhood', 'street', 'number'].forEach(k => { if (!d.address[k]) bad.push(k); });
    if (d.fulfillment === 'delivery') ['complement', 'reference'].forEach(k => { if (fieldMode(k) === 'required' && !d.address[k]) bad.push(k); });
    if ((fieldMode('email') === 'required' || d.payment_method === 'mp_pix') && !d.email) bad.push('email');
    if (d.email && !/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(d.email)) bad.push('email');
    if (fieldMode('notes') === 'required' && !d.notes) bad.push('notes');
    bad.forEach(k => f[k].classList.add('bad'));
    if (bad.length) { f[bad[0]].focus(); return bad[0] === 'phone' ? 'Informe seu WhatsApp com DDD.' : bad[0] === 'email' ? (d.email ? 'Confira seu e-mail.' : d.payment_method === 'mp_pix' ? 'Informe seu e-mail para receber o Pix.' : 'Informe seu e-mail para acompanhar o pedido.') : 'Preencha os campos destacados.'; }
    return '';
  }
  function utm() { const p = new URLSearchParams(location.search); const o = {}; ['utm_source', 'utm_medium', 'utm_campaign'].forEach(k => { if (p.get(k)) o[k.slice(4)] = p.get(k); }); return o; }

  async function submit(ev) {
    ev.preventDefault();
    const err = $('#err'); err.classList.add('hidden');
    if (!S.cart.length) return;
    const d = readForm();
    if (!d.payment_method) { err.textContent = 'Escolha a forma de pagamento.'; err.classList.remove('hidden'); return; }
    const msg = validate(d);
    if (msg) { err.textContent = msg; err.classList.remove('hidden'); return; }
    if (d.payment_method.startsWith('mp_') && d.fulfillment === 'delivery' && S.quote && S.quote.pending) { err.textContent = 'A taxa do seu endereço ainda precisa ser confirmada pela loja. Para pagar online, confira CEP e número; ou escolha pagar na entrega.'; err.classList.remove('hidden'); return; }
    store.set('customer', { name: d.name, phone: d.phone, email: d.email, ...d.address });
    const payload = { customer: { name: d.name, phone: d.phone, email: d.email }, fulfillment: d.fulfillment, address: d.fulfillment === 'delivery' ? d.address : undefined,
      payment_method: d.payment_method, change_for: d.payment_method === 'cash' ? d.change_for : '', coupon_code: d.coupon_code, notes: d.notes, utm: utm(),
      items: S.cart.map(l => ({ flavors: l.flavors, size: l.size, quantity: l.qty })) };
    const btn = $('#sendBtn'); btn.disabled = true; btn.textContent = 'Enviando…';
    try {
      if (!S.apiOk) throw Object.assign(new Error('offline'), { offline: true });
      const key = store.get('pending_key', null) || (Date.now().toString(36) + Math.random().toString(36).slice(2, 10));
      store.set('pending_key', key);
      const res = await api('store/checkout', { method: 'POST', headers: { 'Idempotency-Key': key }, body: JSON.stringify(payload) });
      store.set('pending_key', null);
      const order = { ...res, customer: d, lines: S.cart.map(l => ({ name: lineName(l), qty: l.qty, price: linePrice(l) })) };
      store.set('last_order', { code: res.code, id: res.id });
      S.cart = []; saveCart(); renderCart(); renderCatalog();
      showDone(order);
    } catch (e) {
      if (e.offline || !e.status || e.status >= 500) {
        sendWhatsApp(waText(null, d));
        err.textContent = 'Não conseguimos registrar online agora, então abrimos o WhatsApp da loja com o seu pedido.';
      } else { err.textContent = e.message; if (e.details?.field && $('#checkout')[e.details.field]) $('#checkout')[e.details.field].classList.add('bad'); }
      err.classList.remove('hidden');
    } finally { btn.disabled = !flag('store_open'); payMethodChanged(); }
  }

  const PAY = { pix: 'Pix na entrega', card: 'Cartão na entrega', cash: 'Dinheiro', mp_pix: 'Pix (Mercado Pago)', mp_card: 'Cartão online (Mercado Pago)' };
  function waText(order, d) {
    const lines = order ? order.items.map(i => `• ${i.quantity}x ${i.name} – ${brl(i.line_total)}`) : S.cart.map(l => { const [nm, sz] = lineName(l); return `• ${l.qty}x ${nm}${sz ? ' (' + sz + ')' : ''} – ${brl(linePrice(l) * l.qty)}`; });
    let m = `🍕 *PEDIDO${order ? ' #' + order.id + ' (código ' + order.code + ')' : ''} – ${(S.settings.store_name || 'PIZZA CATEDRAL').toUpperCase()}*\n\n${lines.join('\n')}\n`;
    if (order) { m += `\nSubtotal: ${brl(order.subtotal)}`; if (order.discount) m += `\nDesconto: -${brl(order.discount)}`; m += `\nEntrega: ${order.fulfillment === 'pickup' ? 'retirada' : order.fee_pending ? 'a confirmar' : brl(order.delivery_fee)}\n*Total: ${brl(order.total)}*`; }
    else { const cd = comboDiscount(); if (cd.value) m += `\n${cd.n}x ${cd.label}: -${brl(cd.value)}`; m += `\n*Total dos itens: ${brl(itemsTotal())}*`; }
    m += `\n\n👤 ${d.name} · ${d.phone}`;
    if (d.fulfillment === 'pickup') m += '\n🏠 Retirada no local';
    else { const a = d.address; m += `\n📍 ${a.street}, ${a.number}${a.complement ? ' – ' + a.complement : ''} – ${a.neighborhood}${a.reference ? ' (ref.: ' + a.reference + ')' : ''}`; }
    m += `\n💳 ${PAY[d.payment_method] || d.payment_method}${d.payment_method === 'cash' && d.change_for ? ' (troco p/ R$ ' + d.change_for + ')' : ''}${order && order.payment && order.payment.payment_status === 'paid' ? ' — PAGO ✔' : ''}`;
    if (d.notes) m += `\n📝 ${d.notes}`;
    return m;
  }
  function sendWhatsApp(text) { const wa = (S.settings.whatsapp || '5531982573496').replace(/\D/g, ''); window.open(`https://wa.me/${wa}?text=${encodeURIComponent(text)}`, '_blank', 'noopener'); }

  /* ---------- Pedido concluído / acompanhamento ---------- */
  function timeline(status, fulfillment) {
    if (status === 'cancelled') return '<p class="err">Este pedido foi cancelado. Fale com a loja pelo WhatsApp.</p>';
    const steps = STATUS.filter(([k]) => !(fulfillment === 'pickup' && k === 'out_for_delivery')).map(([k, l]) => [k, fulfillment === 'pickup' && k === 'ready' ? 'Pronto para retirar' : fulfillment === 'pickup' && k === 'delivered' ? 'Retirado' : l]);
    const idx = Math.max(0, steps.findIndex(([k]) => k === (status === 'new' ? 'received' : status)));
    return `<ul class="timeline">${steps.map(([, l], i) => `<li class="${i < idx ? 'ok' : i === idx ? 'ok now' : ''}">${esc(l)}</li>`).join('')}</ul>`;
  }
  function showDone(order) {
    $('#doneView').innerHTML = `<div class="done"><div class="big">🎉</div><h3>Pedido #${order.id} recebido!</h3><p>Guarde o código do seu pedido:</p><span class="code">${esc(order.code)}</span>
      <div id="payArea"></div>
      ${order.fee_pending ? '<p>A taxa de entrega do seu bairro será confirmada pela loja.</p>' : order.area ? `<p>Previsão: ${order.area.estimated_min}–${order.area.estimated_max} min</p>` : ''}
      <div id="trackBox">${timeline(order.status, order.fulfillment)}</div>
      <div class="items">${order.items.map(i => `<div><span>${i.quantity}x ${esc(i.name)}</span><span>${brl(i.line_total)}</span></div>`).join('')}
        ${order.discount ? `<div><span>${order.combos ? 'Desconto (combo' + (order.discount > order.combo_discount ? ' + cupom' : '') + ')' : 'Desconto'}</span><span>−${brl(order.discount)}</span></div>` : ''}
        <div><span>Entrega</span><span>${order.fulfillment === 'pickup' ? 'Retirada' : order.fee_pending ? 'a confirmar' : brl(order.delivery_fee)}</span></div>
        <div><b>Total</b><b>${brl(order.total)}</b></div></div>
      <a class="wa-btn" id="waDone" href="#"><i class="fa-brands fa-whatsapp" aria-hidden="true"></i> Enviar comprovante no WhatsApp</a>
      <button type="button" class="ghost-btn" data-close>Voltar ao cardápio</button></div>`;
    $('#waDone').onclick = e => { e.preventDefault(); sendWhatsApp(waText(order, order.customer)); };
    $('#trackLink').classList.remove('hidden');
    openPanel('done'); poll(order.code, order.fulfillment);
    S.lastOrder = order;
    renderPayment(order.code, order.payment || {}, order.total, order.customer && order.customer.email);
  }
  async function openTrack(code) {
    $('#doneView').innerHTML = '<p class="loading">Buscando seu pedido…</p>'; openPanel('done');
    try {
      const o = await api('store/track/' + encodeURIComponent(code));
      $('#doneView').innerHTML = `<div class="done"><h3>Pedido #${o.id}</h3><span class="code">${esc(o.code)}</span><div id="trackBox">${timeline(o.status, o.fulfillment)}</div>
        <div id="payArea"></div>
        <div class="items">${o.items.map(i => `<div><span>${i.quantity}x ${esc(i.name)}</span><span>${brl(i.line_total)}</span></div>`).join('')}<div><b>Total</b><b>${brl(o.total)}</b></div></div>
        <button type="button" class="ghost-btn" data-close>Voltar ao cardápio</button></div>`;
      poll(o.code, o.fulfillment);
      try { const pv = await api('store/payment/' + encodeURIComponent(o.code)); renderPayment(o.code, pv, o.total, (store.get('customer', {}) || {}).email); } catch (e) { /* sem pagamento */ }
    } catch (e) { $('#doneView').innerHTML = `<div class="done"><p class="err">${esc(e.message)}</p><button type="button" class="ghost-btn" data-close>Voltar</button></div>`; }
  }
  function poll(code, fulfillment) {
    clearInterval(S.pollTimer);
    S.pollTimer = setInterval(async () => {
      try { const o = await api('store/track/' + code); const box = $('#trackBox'); if (box) box.innerHTML = timeline(o.status, fulfillment); if (['delivered', 'cancelled'].includes(o.status)) clearInterval(S.pollTimer); } catch (e) { /* tenta de novo */ }
    }, 20000);
  }

  /* ---------- Formas de pagamento ---------- */
  const PAY_UI = {
    mp_pix: ['fa-brands fa-pix', 'Pix', 'aprovado na hora'], mp_card: ['fa-regular fa-credit-card', 'Cartão', 'crédito ou débito'],
    cash: ['fa-solid fa-money-bill-wave', 'Dinheiro', 'troco se precisar'], card: ['fa-regular fa-credit-card', 'Cartão', 'na maquininha'], pix: ['fa-brands fa-pix', 'Pix', 'na entrega']
  };
  function renderPayOptions() {
    const p = S.payments; const prev = (document.querySelector('[name=payment_method]:checked') || {}).value;
    const opt = m => `<label class="pay-opt"><input type="radio" name="payment_method" value="${m}"><span><i class="${PAY_UI[m][0]}" aria-hidden="true"></i><b>${PAY_UI[m][1]}</b><small>${PAY_UI[m][2]}</small></span></label>`;
    const online = ['mp_pix', 'mp_card'].filter(m => S.apiOk && p.online[m === 'mp_pix' ? 'pix' : 'card']);
    const delivery = ['cash', 'card', 'pix'].filter(m => p.delivery[m]);
    $('#payOnline').classList.toggle('hidden', !online.length);
    $('#payOnlineOpts').innerHTML = online.map(opt).join('');
    $('#payDeliveryOpts').innerHTML = delivery.map(opt).join('');
    S.payLists = { online, delivery };
    const sw = $('#payOnDelivery');
    // Sem Mercado Pago ativo: só existe pagamento na entrega (caixa marcada e travada)
    $('#paySwitch').classList.toggle('hidden', !online.length || !delivery.length);
    if (!online.length) sw.checked = true; else if (!delivery.length) sw.checked = false;
    else if (prev) sw.checked = delivery.includes(prev);
    applyPayMode(prev);
  }
  // Caixa "Pagar na entrega": marcada → escolhe dinheiro/maquininha/Pix na entrega; desmarcada → Mercado Pago
  function applyPayMode(prev) {
    const { online = [], delivery = [] } = S.payLists || {};
    const onDelivery = $('#payOnDelivery').checked || !online.length;
    $('#payOnline').classList.toggle('hidden', onDelivery || !online.length);
    $('#payDelivery').classList.toggle('hidden', !onDelivery);
    const list = onDelivery ? delivery : online;
    const cur = prev || (document.querySelector('[name=payment_method]:checked') || {}).value;
    document.querySelectorAll('[name=payment_method]').forEach(r => { r.checked = false; });
    const pick = list.includes(cur) ? cur : list[0];
    const el = pick && document.querySelector(`[name=payment_method][value="${pick}"]`); if (el) el.checked = true;
    payMethodChanged();
  }
  function payMethodChanged() {
    const m = (document.querySelector('[name=payment_method]:checked') || {}).value || '';
    $('#changeBox').classList.toggle('hidden', m !== 'cash');
    updateEmailBox();
    $('#sendBtn').textContent = !flag('store_open') ? 'Loja fechada no momento' : m === 'mp_pix' ? 'Fazer pedido e gerar Pix' : m === 'mp_card' ? 'Fazer pedido e pagar com cartão' : 'Fazer pedido';
  }

  /* ---------- Pagamento depois do pedido ---------- */
  function payStatusBox(st, label) {
    if (st === 'paid') return `<p class="pay-status ok"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> Pagamento aprovado! Obrigado.</p>`;
    if (st === 'on_delivery') return `<p class="pay-status info"><i class="fa-solid fa-motorcycle" aria-hidden="true"></i> Pagamento na entrega: <b>${esc(label || '')}</b></p>`;
    if (st === 'refunded') return `<p class="pay-status warn">Pagamento estornado.</p>`;
    return '';
  }
  function renderPayment(code, pv, total, email) {
    const area = $('#payArea'); if (!area) return;
    clearInterval(S.payPoll);
    if (S.brick) { try { S.brick.unmount(); } catch (e) { /* ok */ } S.brick = null; }
    const st = pv.payment_status; const m = pv.payment_method;
    const alt = (exclude) => { const d = S.payments.delivery; const opts = ['cash', 'card', 'pix'].filter(x => d[x]);
      return `<div class="alt-pay">${exclude !== 'mp_pix' && S.payments.online.pix ? '<button type="button" class="ghost-btn sm" data-alt="mp_pix"><i class="fa-brands fa-pix"></i> Pagar com Pix</button>' : ''}${exclude !== 'mp_card' && S.payments.online.card ? '<button type="button" class="ghost-btn sm" data-alt="mp_card"><i class="fa-regular fa-credit-card"></i> Pagar com cartão</button>' : ''}${opts.length ? `<details><summary>Prefiro pagar na entrega</summary><div class="alt-row">${opts.map(x => `<button type="button" class="ghost-btn sm" data-alt="${x}">${esc(PAY[x])}</button>`).join('')}</div></details>` : ''}</div>`; };
    if (st === 'paid' || st === 'on_delivery' || st === 'refunded') { area.innerHTML = payStatusBox(st, pv.payment_label || PAY[m]); return; }
    if (pv.error) { area.innerHTML = `<div class="pay-card"><p class="err">${esc(pv.error)}</p>${alt('')}</div>`; bindAlt(code, total, email); return; }
    if (m === 'mp_pix' && pv.pix && pv.pix.qr_code) {
      area.innerHTML = `<div class="pay-card pix"><h4><i class="fa-brands fa-pix" aria-hidden="true"></i> Pague com Pix</h4><p class="pay-amount">${brl(total)}</p>
        ${pv.pix.qr_code_base64 ? `<img class="qr" alt="QR Code do Pix" src="data:image/png;base64,${pv.pix.qr_code_base64}">` : ''}
        <label class="f">Pix copia e cola<textarea id="pixCode" readonly rows="3">${esc(pv.pix.qr_code)}</textarea></label>
        <button type="button" class="send" id="copyPix"><i class="fa-regular fa-copy"></i> Copiar código Pix</button>
        <p class="muted-s">No app do banco: Pix → <b>Pix copia e cola</b> (ou leia o QR Code). ${pv.expires_at ? 'Expira em <b id="pixTimer">--:--</b>.' : ''}</p>
        <p class="pay-status wait" id="payWait"><span class="spin"></span> Aguardando o pagamento…</p>${alt('mp_pix')}</div>`;
      $('#copyPix').onclick = async () => { try { await navigator.clipboard.writeText(pv.pix.qr_code); } catch (e) { $('#pixCode').select(); document.execCommand('copy'); } toast('Código Pix copiado!'); };
      if (pv.expires_at) { const end = new Date(pv.expires_at).getTime(); const tick = () => { const left = Math.max(0, end - Date.now()); const el = $('#pixTimer'); if (el) el.textContent = `${String(Math.floor(left / 60000)).padStart(2, '0')}:${String(Math.floor(left / 1000) % 60).padStart(2, '0')}`; }; tick(); S.pixTimer && clearInterval(S.pixTimer); S.pixTimer = setInterval(tick, 1000); }
      bindAlt(code, total, email); watchPayment(code, total, email); return;
    }
    if (m === 'mp_card' || pv.need_card) {
      area.innerHTML = `<div class="pay-card"><h4><i class="fa-regular fa-credit-card" aria-hidden="true"></i> Pagamento com cartão</h4><p class="pay-amount">${brl(total)}</p>
        ${st === 'failed' && pv.message ? `<p class="err">${esc(pv.message)}</p>` : ''}<div id="cardBrick"><p class="loading">Carregando pagamento seguro do Mercado Pago…</p></div><p class="err hidden" id="cardErr"></p>${alt('mp_card')}</div>`;
      bindAlt(code, total, email); mountCardBrick(code, total, email, pv.public_key || S.payments.online.public_key, pv.max_installments || S.payments.online.max_installments); return;
    }
    area.innerHTML = '';
  }
  function bindAlt(code, total, email) {
    $$('#payArea [data-alt]').forEach(b => b.onclick = async () => {
      const method = b.dataset.alt; let mail = email || $('#checkout').email.value.trim();
      if (method === 'mp_pix' && !/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(mail)) { mail = (prompt('Seu e-mail para receber o Pix:') || '').trim(); if (!mail) return; }
      b.disabled = true;
      try {
        if (method === 'mp_card') { renderPayment(code, { payment_method: 'mp_card', need_card: true, payment_status: 'pending' }, total, mail); return; }
        const r = await api('store/payment/' + code, { method: 'POST', body: JSON.stringify({ method, email: mail }) });
        renderPayment(code, r, total, mail);
      } catch (e) { toast(e.message); b.disabled = false; }
    });
  }
  function watchPayment(code, total, email) {
    clearInterval(S.payPoll); const started = Date.now();
    S.payPoll = setInterval(async () => {
      if (Date.now() - started > 40 * 60000) { clearInterval(S.payPoll); return; }
      try { const pv = await api('store/payment/' + code); if (pv.payment_status !== 'pending') { renderPayment(code, pv, total, email); if (pv.payment_status === 'paid') { toast('Pagamento aprovado! 🎉'); if (navigator.vibrate) navigator.vibrate([60, 40, 60]); } } } catch (e) { /* tenta de novo */ }
    }, 4000);
  }
  function loadMpSdk() {
    if (window.MercadoPago) return Promise.resolve();
    return new Promise((res, rej) => { const sc = document.createElement('script'); sc.src = 'https://sdk.mercadopago.com/js/v2'; sc.onload = res; sc.onerror = () => rej(new Error('Não foi possível carregar o Mercado Pago.')); document.head.appendChild(sc); });
  }
  async function mountCardBrick(code, total, email, publicKey, maxInst) {
    try {
      if (!publicKey) throw new Error('Pagamento com cartão indisponível.');
      await loadMpSdk();
      const mp = new window.MercadoPago(publicKey, { locale: 'pt-BR' });
      $('#cardBrick').innerHTML = '';
      S.brick = await mp.bricks().create('cardPayment', 'cardBrick', {
        initialization: { amount: Number(total), payer: email ? { email } : undefined },
        customization: { paymentMethods: { maxInstallments: Number(maxInst) || 1, types: { included: ['credit_card', 'debit_card'] } }, visual: { style: { theme: 'default', customVariables: { baseColor: '#8e1414' } } } },
        callbacks: {
          onReady: () => {},
          onError: e => { console.warn('[mp]', e); },
          onSubmit: formData => new Promise(async (resolve, reject) => {
            $('#cardErr').classList.add('hidden');
            try {
              const r = await api('store/payment/' + code, { method: 'POST', body: JSON.stringify({ method: 'mp_card', card: formData }) });
              if (r.payment_status === 'paid') { resolve(); renderPayment(code, r, total, email); toast('Pagamento aprovado! 🎉'); }
              else if (r.payment_status === 'pending') { resolve(); $('#payArea').insertAdjacentHTML('afterbegin', '<p class="pay-status wait"><span class="spin"></span> Pagamento em análise pelo Mercado Pago…</p>'); watchPayment(code, total, email); }
              else { $('#cardErr').textContent = r.message || 'Pagamento recusado.'; $('#cardErr').classList.remove('hidden'); reject(); }
            } catch (e) { $('#cardErr').textContent = e.message; $('#cardErr').classList.remove('hidden'); reject(); }
          })
        }
      });
    } catch (e) { $('#cardBrick').innerHTML = `<p class="err">${esc(e.message)}</p>`; }
  }

  /* ---------- Eventos ---------- */
  document.addEventListener('click', e => {
    const t = e.target.closest('button, a'); if (!t) return;
    if (t.matches('[data-size]') && t.classList.contains('size')) { S.size = t.dataset.size; store.set('size', S.size); renderSizes(); renderCatalog(); return; }
    if (t.matches('[data-mode]')) { setMode(t.dataset.mode); return; }
    if (t.matches('[data-tab]')) { S.tab = t.dataset.tab; renderCatalog(); const hero = $('.hero'); const y = hero.offsetTop + hero.offsetHeight - 60; if (window.scrollY > y) window.scrollTo({ top: y, behavior: 'smooth' }); return; }
    if (t.matches('[data-add]')) { onAdd(t); return; }
    if (t.matches('[data-flow-skip]')) { flowNext(t.dataset.flowSkip); return; }
    if (t.matches('[data-flow-done]')) { openPanel('cart'); return; }
    if (t.matches('[data-close]')) { closePanel(); return; }
    if (t.matches('#cartItems [data-d], #deskItems [data-d]')) { const l = S.cart[+t.dataset.i]; l.qty += +t.dataset.d; if (l.qty <= 0) S.cart.splice(+t.dataset.i, 1); saveCart(); renderCart(); renderCatalog(); }
  });
  $('#cartBtn').onclick = () => openPanel('cart');
  $('#cartTop').onclick = () => openPanel('cart');
  $('#deskGo').onclick = () => { openPanel('cart'); setTimeout(() => $('#checkout [name=name]').focus(), 300); };
  $('#trackLink').onclick = () => { const o = store.get('last_order', null); if (o) openTrack(o.code); };
  document.addEventListener('keydown', e => { if (e.key === 'Escape') closePanel(); });
  $('#checkout').addEventListener('submit', submit);
  $('#checkout').addEventListener('input', e => {
    e.target.classList.remove('bad');
    if (e.target.name === 'cep') { const dgt = e.target.value.replace(/\D/g, '').slice(0, 8); e.target.value = dgt.length > 5 ? dgt.slice(0, 5) + '-' + dgt.slice(5) : dgt; if (dgt.length === 8) lookupCep(); }
    if (['neighborhood', 'cep', 'street', 'number', 'phone'].includes(e.target.name)) { if (S.apiOk) scheduleQuote(); else renderSummary(); }
  });
  $('#cepBtn').addEventListener('click', () => lookupCep(true));
  $('#checkout').addEventListener('change', e => {
    if (e.target.name === 'fulfillment') { $('#addrBox').classList.toggle('hidden', e.target.value === 'pickup'); renderSummary(); if (e.target.value !== 'pickup') { S.quoteKey = ''; scheduleQuote(0); } }
    if (e.target.name === 'payment_method') payMethodChanged();
    if (e.target.id === 'payOnDelivery') applyPayMode();
  });
  $('#year').textContent = new Date().getFullYear();
  restoreForm();
  load();
})();
