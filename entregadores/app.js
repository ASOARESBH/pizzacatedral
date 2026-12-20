(() => {
  const API = '../api/v1/index.php?route=';
  const $ = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => [...root.querySelectorAll(sel)];
  const esc = v => String(v ?? '').replace(/[&<>'"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#039;', '"': '&quot;' }[c]));
  const money = v => Number(v || 0).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
  const digits = v => String(v || '').replace(/\D/g, '');
  const screens = ['welcome', 'register', 'start', 'code', 'pending', 'home'];
  let state = null, phone = '', pollTimer = null, tickTimer = null, resendTimer = null, skew = 0, known = new Set(), firstLoad = true;

  function toast(msg, type = 'success') { const t = $('#toast'); t.textContent = msg; t.className = `toast visible ${type}`; clearTimeout(toast.h); toast.h = setTimeout(() => t.className = 'toast', 3800); }
  function show(name) { screens.forEach(s => $(`#v-${s}`).classList.toggle('hidden', s !== name)); window.scrollTo(0, 0); const f = $(`#v-${name} input`); if (f && name !== 'home') setTimeout(() => f.focus(), 50); }

  async function api(route, body) {
    const opts = { credentials: 'include', headers: { 'Content-Type': 'application/json', 'X-Driver-App': '1' } };
    if (body !== undefined) { opts.method = 'POST'; opts.body = JSON.stringify(body); }
    const r = await fetch(API + route, opts);
    const b = await r.json().catch(() => ({}));
    if (!r.ok || b.success === false) { const e = new Error(b.error?.message || 'Sem conexão. Tente de novo.'); e.status = r.status; e.details = b.error?.details || {}; throw e; }
    return b.data;
  }

  /* ---------- Máscaras ---------- */
  const maskPhone = v => { const d = digits(v).slice(0, 11); if (d.length <= 2) return d; if (d.length <= 6) return `(${d.slice(0, 2)}) ${d.slice(2)}`; if (d.length <= 10) return `(${d.slice(0, 2)}) ${d.slice(2, 6)}-${d.slice(6)}`; return `(${d.slice(0, 2)}) ${d.slice(2, 7)}-${d.slice(7)}`; };
  const maskCpf = v => { const d = digits(v).slice(0, 11); return d.replace(/(\d{3})(\d)/, '$1.$2').replace(/(\d{3})(\d)/, '$1.$2').replace(/(\d{3})(\d{1,2})$/, '$1-$2'); };
  $$('input[name=phone]').forEach(i => i.addEventListener('input', () => { i.value = maskPhone(i.value); }));
  $$('input[name=cpf]').forEach(i => i.addEventListener('input', () => { i.value = maskCpf(i.value); }));
  $('input[name=code]').addEventListener('input', e => { e.target.value = digits(e.target.value).slice(0, 6); if (e.target.value.length === 6) $('#f-code').requestSubmit(); });

  function brand(data) {
    if (!data?.store) return;
    $$('[data-logo]').forEach(i => { i.src = '../' + (data.store.logo_url || 'assets/images/loja-padrao.svg'); });
    $$('[data-store]').forEach(e => { e.textContent = data.store.name; });
    document.title = `Entregadores · ${data.store.name}`;
    $$('[data-shift]').forEach(e => { e.textContent = data.shift?.label || ''; e.classList.toggle('warn', data.shift && !data.shift.login_allowed); });
  }
  function formError(form, err) { const box = $('[data-error]', form); box.textContent = err ? err.message : ''; $$('input', form).forEach(i => i.classList.toggle('invalid', !!err && err.details?.field === i.name)); }
  async function busy(btn, fn) { const label = btn.innerHTML; btn.disabled = true; btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Aguarde…'; try { await fn(); } finally { btn.disabled = false; btn.innerHTML = label; } }

  /* ---------- Entrada ---------- */
  $$('[data-go]').forEach(b => b.addEventListener('click', () => show(b.dataset.go)));
  function toCode(data) {
    phone = data.phone || phone; $('[data-email]').textContent = data.email; $('#f-code').reset(); formError($('#f-code')); show('code');
    let left = 60; const btn = $('#resend'); btn.disabled = true; clearInterval(resendTimer);
    resendTimer = setInterval(() => { left--; btn.textContent = left > 0 ? `Reenviar código (${left}s)` : 'Reenviar código'; if (left <= 0) { btn.disabled = false; clearInterval(resendTimer); } }, 1000);
  }
  $('#f-register').addEventListener('submit', e => {
    e.preventDefault(); const f = e.currentTarget; formError(f);
    busy($('button[type=submit]', f), async () => {
      try {
        const d = await api('driver/register', { name: f.name.value.trim(), cpf: f.cpf.value, phone: f.phone.value, email: f.email.value.trim() });
        phone = digits(f.phone.value);
        if (d.step === 'pending') { $('[data-pending-msg]').textContent = d.message; show('pending'); } else toCode(d);
      } catch (err) { formError(f, err); }
    });
  });
  $('#f-start').addEventListener('submit', e => {
    e.preventDefault(); const f = e.currentTarget; formError(f);
    busy($('button[type=submit]', f), async () => { try { phone = digits(f.phone.value); toCode(await api('driver/start', { phone })); } catch (err) { formError(f, err); } });
  });
  $('#f-code').addEventListener('submit', e => {
    e.preventDefault(); const f = e.currentTarget; formError(f);
    if (f.code.value.length !== 6) { formError(f, { message: 'Digite os 6 números.', details: { field: 'code' } }); return; }
    busy($('button[type=submit]', f), async () => {
      try { const d = await api('driver/verify', { phone, code: f.code.value }); toast('Você está online!'); enterHome(d); }
      catch (err) { formError(f, err); f.code.select(); }
    });
  });
  $('#resend').addEventListener('click', () => busy($('#resend'), async () => { try { toCode(await api('driver/start', { phone })); toast('Novo código enviado.'); } catch (err) { toast(err.message, 'error'); } }));
  $('#logout').addEventListener('click', async () => {
    if (!confirm('Sair e ficar offline? Para voltar, você vai precisar de um novo código.')) return;
    try { await api('driver/logout', {}); leaveHome('Você saiu. Bom descanso!'); } catch (err) { toast(err.message, 'error'); }
  });

  /* ---------- Online ---------- */
  function enterHome(data) { firstLoad = true; known = new Set(); render(data); show('home'); clearInterval(pollTimer); pollTimer = setInterval(refresh, 15000); clearInterval(tickTimer); tickTimer = setInterval(tick, 1000); }
  function leaveHome(msg) { clearInterval(pollTimer); clearInterval(tickTimer); state = null; show('welcome'); if (msg) toast(msg); boot(true); }
  async function refresh() {
    try { render(await api('driver/deliveries')); }
    catch (err) { if (err.status === 401) leaveHome(err.message); }
  }
  document.addEventListener('visibilitychange', () => { if (!document.hidden && state?.driver) refresh(); });

  function fmtDur(sec) { sec = Math.max(0, Math.floor(sec)); const h = Math.floor(sec / 3600), m = Math.floor(sec % 3600 / 60), s = sec % 60; return (h ? `${h}:${String(m).padStart(2, '0')}` : String(m).padStart(2, '0')) + ':' + String(s).padStart(2, '0'); }
  function tick() { const now = Date.now() + skew; $$('[data-since]').forEach(el => { el.textContent = fmtDur((now - Date.parse(el.dataset.since)) / 1000); }); }
  function alertNew() { try { navigator.vibrate?.([300, 120, 300]); const c = new (window.AudioContext || window.webkitAudioContext)(); [0, .3].forEach(t => { const o = c.createOscillator(), g = c.createGain(); o.frequency.value = 880; o.connect(g); g.connect(c.destination); g.gain.setValueAtTime(.25, c.currentTime + t); o.start(c.currentTime + t); o.stop(c.currentTime + t + .2); }); } catch (e) { /* sem som */ } }

  function render(data) {
    state = data; brand(data);
    if (!data.driver) { leaveHome(); return; }
    skew = Date.parse(data.server_time) - Date.now();
    $('[data-name]').textContent = data.driver.name;
    $('[data-today-count]').textContent = data.today.count;
    $('[data-today-fees]').textContent = money(data.today.fees);
    $('[data-today-tma]').textContent = data.today.avg_tma_sec != null ? fmtDur(data.today.avg_tma_sec) : '—';
    const list = $('#list');
    const fresh = data.deliveries.filter(d => d.status === 'released' && !known.has(d.id));
    if (!firstLoad && fresh.length) { alertNew(); toast('Nova entrega liberada para você!'); }
    if (!data.deliveries.length) {
      list.innerHTML = `<div class="empty"><i class="fa-solid fa-motorcycle"></i><h3>Você está online</h3><p class="muted">Aguarde: as entregas vinculadas a você aparecem aqui, organizadas da mais perto para a mais longe.</p></div>`;
    } else {
      const o = data.origin;
      const intro = `<div class="route-intro"><div><i class="fa-solid fa-route"></i> <b>Rota sugerida:</b> da entrega mais perto para a mais longe.</div>${o ? `<small>Saída: ${esc(o.label)}</small>` : '<small>Endereço da loja não localizado: entregas na ordem em que chegaram.</small>'}${data.deliveries.length > 1 ? '<small>Você pode escolher qualquer entrega liberada; a ordem é só uma sugestão.</small>' : ''}</div>`;
      const routeBtn = data.route_url ? `<a class="btn gmaps big route-all" href="${esc(data.route_url)}" target="_blank" rel="noopener"><i class="fa-solid fa-map-location-dot"></i> Abrir rota completa no Google Maps</a>` : '';
      list.innerHTML = intro + routeBtn + data.deliveries.map(d => card(d, !firstLoad && !known.has(d.id) && d.status === 'released')).join('');
      $$('[data-accept]', list).forEach(b => b.addEventListener('click', () => act(b, `driver/deliveries/${b.dataset.accept}/accept`, 'Entrega aceita. Boa viagem!')));
      $$('[data-done]', list).forEach(b => b.addEventListener('click', () => { if (confirm('Confirmar que a entrega foi feita?')) act(b, `driver/deliveries/${b.dataset.done}/delivered`, 'Entrega finalizada!'); }));
    }
    known = new Set(data.deliveries.filter(d => d.status !== 'assigned').map(d => d.id)); firstLoad = false; tick();
  }
  async function act(btn, route, msg) { await busy(btn, async () => { try { render(await api(route, {})); toast(msg); } catch (err) { toast(err.message, 'error'); refresh(); } }); }

  function card(d, isNew) {
    const pay = d.collect
      ? `<div class="collect"><b>Receber do cliente: ${money(d.collect.amount)}</b><br>${esc(d.collect.method)}${d.collect.change_for ? ` · levar troco para ${money(d.collect.change_for)}` : ''}</div>`
      : `<div class="paid"><i class="fa-solid fa-circle-check"></i> Pago online. Não cobrar do cliente.</div>`;
    const tag = { accepted: ['go', 'Em rota'], released: ['wait', 'Liberada'], assigned: ['hold', 'Aguardando liberação'] }[d.status] || ['wait', d.status];
    const km = d.distance_km != null ? `${String(d.distance_km).replace('.', ',')} km da loja` : 'distância não calculada';
    const head = `<div class="card-head"><span class="suggest" title="Ordem sugerida"><b>${d.suggested}º</b> sugerido</span><span class="tag ${tag[0]}">${tag[1]}</span></div>
      <div class="order-line"><span class="order-no">Pedido #${d.order_id}</span><span class="dist"><i class="fa-solid fa-location-dot"></i> ${esc(d.neighborhood || 'Bairro não informado')} · ${km}</span></div>
      <div class="customer">${esc(d.customer_name)}</div>
      <div class="rows"><div class="row"><span>Taxa a receber</span><b class="fee">${money(d.driver_fee)}</b></div></div>${pay}`;
    if (d.status === 'assigned') {
      return `<article class="card held">${head}<div class="locked" style="margin-top:12px;margin-bottom:0"><i class="fa-solid fa-hourglass-half"></i> Vinculada a você. Aguardando a expedição liberar para poder aceitar.</div></article>`;
    }
    if (d.status !== 'accepted') {
      return `<article class="card ${isNew ? 'new' : ''}">${head}<div class="locked" style="margin-top:12px"><i class="fa-solid fa-lock"></i> O endereço aparece depois que você aceitar. O tempo de entrega (TMA) começa a contar no aceite.</div>
        <button class="btn green big" data-accept="${d.id}"><i class="fa-solid fa-check"></i> Aceitar entrega</button></article>`;
    }
    const a = d.address || {};
    const tel = d.customer_phone ? (d.customer_phone.length <= 11 ? '55' + d.customer_phone : d.customer_phone) : '';
    return `<article class="card route">
      <div class="timer"><span><i class="fa-solid fa-stopwatch"></i> Tempo de entrega</span><b data-since="${esc(d.accepted_at)}">00:00</b></div>
      ${head}
      <div class="address"><strong>${esc(a.line)}</strong>${a.complement ? `<small>${esc(a.complement)}</small>` : ''}<small>${esc(a.neighborhood)}${a.cep ? ' · CEP ' + esc(a.cep) : ''}</small>${a.reference ? `<small>Ref.: ${esc(a.reference)}</small>` : ''}${d.notes ? `<small>Obs.: ${esc(d.notes)}</small>` : ''}</div>
      <div class="nav-buttons"><a class="btn gmaps" href="${esc(a.google_maps)}" target="_blank" rel="noopener"><i class="fa-brands fa-google"></i> Google Maps</a><a class="btn waze" href="${esc(a.waze)}" target="_blank" rel="noopener"><i class="fa-brands fa-waze"></i> Waze</a></div>
      ${tel ? `<div class="contact"><a class="btn" href="tel:+${tel}"><i class="fa-solid fa-phone"></i> Ligar</a><a class="btn" href="https://wa.me/${tel}" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i> WhatsApp</a></div>` : ''}
      <button class="btn primary big" data-done="${d.id}"><i class="fa-solid fa-flag-checkered"></i> Confirmar entrega</button></article>`;
  }

  async function boot(quiet) {
    try { const d = await api('driver/me'); brand(d); if (d.driver) enterHome(d); else if (!quiet) show('welcome'); }
    catch (err) { if (!quiet) { show('welcome'); toast(err.message, 'error'); } }
  }
  boot();
})();
