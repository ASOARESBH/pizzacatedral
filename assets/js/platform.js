/* Painel da plataforma: cria e gerencia as lojas (tenants). */
(() => {
  'use strict';
  const API = '../api/v1/index.php?route=platform/';
  let csrf = '', tenants = [];
  const $ = s => document.querySelector(s);
  const esc = v => String(v ?? '').replace(/[&<>'"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#39;', '"': '&quot;' }[c]));
  const money = v => Number(v || 0).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
  const notify = (m, t = 'success') => { const el = $('#toast'); el.textContent = m; el.className = `toast visible ${t}`; setTimeout(() => el.className = 'toast', 3500); };
  async function api(route, opts = {}) {
    const o = { credentials: 'include', ...opts, headers: { 'Content-Type': 'application/json', ...(opts.headers || {}) } };
    if (o.method && o.method !== 'GET') o.headers['X-CSRF-Token'] = csrf;
    const r = await fetch(API + route, o); const b = await r.json().catch(() => ({}));
    if (!r.ok || b.success === false) throw new Error(b.error?.message || `Falha HTTP ${r.status}`);
    return b.data;
  }
  const modal = $('#modal');
  const openModal = html => { $('#modal-body').innerHTML = html; modal.classList.remove('hidden'); };
  const closeModal = () => modal.classList.add('hidden');
  document.addEventListener('click', e => { if (e.target.matches('[data-modal-close]') || e.target === modal) closeModal(); });

  async function boot() {
    try { const d = await api('me'); csrf = d.csrf_token; if (d.user) return show(d.user); } catch (e) { /* sem sessão */ }
    $('#login-form').onsubmit = async e => {
      e.preventDefault(); const f = e.currentTarget;
      try { const d = await api('login', { method: 'POST', body: JSON.stringify({ email: f.email.value, password: f.password.value }) }); csrf = d.csrf_token; show(d.user); }
      catch (err) { $('#login-error').textContent = err.message; }
    };
  }
  function show(user) {
    $('#login-view').classList.add('hidden'); $('#app-view').classList.remove('hidden'); $('#user-name').textContent = user.name;
    const out = async () => { await api('logout', { method: 'POST' }).catch(() => {}); location.reload(); };
    $('#logout').onclick = out; $('#logout-top').onclick = out; $('#new-tenant').onclick = tenantForm;
    load();
  }
  async function load() {
    tenants = await api('tenants');
    $('#count').textContent = tenants.length;
    const active = tenants.filter(t => t.status === 'active').length;
    const m = (l, v, c) => `<article class="metric-card ${c}"><span>${l}</span><strong>${v}</strong><small>últimos 30 dias quando indicado</small></article>`;
    $('#metrics').innerHTML = m('Lojas ativas', active, 'green') + m('Lojas suspensas', tenants.length - active, 'orange') + m('Pedidos (30 dias)', tenants.reduce((a, t) => a + Number(t.orders_30d), 0), 'blue') + m('Faturamento (30 dias)', money(tenants.reduce((a, t) => a + Number(t.revenue_30d), 0)), 'red');
    $('#tenants').innerHTML = tenants.length ? `<div class="table-wrap"><table><thead><tr><th>Loja</th><th>Domínios</th><th>Status</th><th>Produtos</th><th>Pedidos 30d</th><th>Faturamento 30d</th><th>Ações</th></tr></thead><tbody>${tenants.map(t => `<tr>
      <td><strong>${esc(t.name)}</strong><small>${esc(t.slug)} · ${esc(t.plan)} · ${esc((t.admins || []).join(', '))}</small></td>
      <td>${t.domains.map(d => `<a href="https://${esc(d)}" target="_blank" rel="noopener">${esc(d)}</a>`).join('<br>') || '<span class="muted">—</span>'}</td>
      <td><span class="status ${t.status === 'active' ? 'ready' : 'cancelled'}">${t.status === 'active' ? 'Ativa' : 'Suspensa'}</span></td>
      <td>${esc(t.products)}</td><td>${esc(t.orders_30d)}</td><td>${money(t.revenue_30d)}</td>
      <td><div class="action-row"><button class="icon-button" data-edit="${t.id}">Editar</button><button class="icon-button" data-toggle="${t.id}">${t.status === 'active' ? 'Suspender' : 'Ativar'}</button><button class="icon-button" data-keys="${t.id}">Credenciais</button><button class="icon-button" data-reset="${t.id}">Nova senha</button></div></td></tr>`).join('')}</tbody></table></div>`
      : '<div class="empty-state"><h3>Nenhuma loja</h3><p>Clique em "Nova loja" para começar.</p></div>';
    document.querySelectorAll('[data-edit]').forEach(b => b.onclick = () => tenantForm(tenants.find(t => t.id == b.dataset.edit)));
    document.querySelectorAll('[data-toggle]').forEach(b => b.onclick = async () => { const t = tenants.find(x => x.id == b.dataset.toggle); const to = t.status === 'active' ? 'suspended' : 'active'; if (to === 'suspended' && !confirm(`Suspender "${t.name}"? A vitrine sai do ar até ser reativada.`)) return; try { await api(`tenants/${t.id}`, { method: 'PUT', body: JSON.stringify({ status: to }) }); notify(to === 'active' ? 'Loja reativada.' : 'Loja suspensa.'); load(); } catch (e) { notify(e.message, 'error'); } });
    document.querySelectorAll('[data-keys]').forEach(b => b.onclick = async () => { if (!confirm('Gerar novas credenciais de API para esta loja? As atuais deixam de funcionar.')) return; try { const k = await api(`tenants/${b.dataset.keys}/rotate-keys`, { method: 'POST' }); secrets('Novas credenciais', k); } catch (e) { notify(e.message, 'error'); } });
    document.querySelectorAll('[data-reset]').forEach(b => b.onclick = async () => { const t = tenants.find(x => x.id == b.dataset.reset); const email = prompt('E-mail do usuário da loja:', (t.admins || [])[0] || ''); if (!email) return; try { const r = await api(`tenants/${t.id}/reset-password`, { method: 'POST', body: JSON.stringify({ email }) }); secrets('Nova senha gerada', { email: r.email, senha: r.password }); } catch (e) { notify(e.message, 'error'); } });
  }
  function secrets(title, obj) {
    openModal(`<p class="eyebrow">GUARDE AGORA</p><h3 class="modal-title">${esc(title)}</h3><div class="secret-box"><p><b>Estas informações não serão exibidas novamente.</b></p>${Object.entries(obj).filter(([, v]) => v).map(([k, v]) => `<p>${esc(k.replace(/_/g, ' '))}<code>${esc(Array.isArray(v) ? v.join(', ') : v)}</code></p>`).join('')}</div>`);
  }
  function tenantForm(t) {
    const edit = t && t.id;
    openModal(`<p class="eyebrow">${edit ? 'EDITAR LOJA' : 'NOVA LOJA'}</p><h3 class="modal-title">${edit ? esc(t.name) : 'Criar loja'}</h3>
      <form id="tenant-form" class="stack-form compact">
        <label>Nome da loja<input name="name" required value="${esc(t?.name || '')}"></label>
        ${edit ? '' : '<label>Identificador (opcional)<input name="slug" placeholder="gerado a partir do nome"></label>'}
        <label>Domínios (um por linha; o 1º é o principal)<textarea name="domains" rows="3" placeholder="minhapizzaria.com.br&#10;www.minhapizzaria.com.br">${esc((t?.domains || []).join('\n'))}</textarea></label>
        ${edit ? `<label>Plano<input name="plan" value="${esc(t.plan || '')}"></label><label>Observações<textarea name="notes" rows="2">${esc(t.notes || '')}</textarea></label>` : `
        <div class="two"><label>E-mail do administrador da loja<input name="admin_email" type="email" required></label><label>Senha (vazio = gerar)<input name="admin_password" type="text" minlength="8"></label></div>
        <div class="checks"><label><input type="checkbox" name="template_menu" checked> Começar com o cardápio modelo de pizzaria (9 sabores, P/M/G)</label></div>`}
        <button class="button primary" type="submit">${edit ? 'Salvar' : 'Criar loja'}</button></form>
      <p class="muted small">Aponte o DNS de cada domínio para este servidor (mesmo IP/hospedagem) e ative o SSL dele no cPanel.</p>`);
    $('#tenant-form').onsubmit = async e => {
      e.preventDefault(); const f = e.currentTarget;
      const body = { name: f.name.value, domains: f.domains.value };
      try {
        if (edit) { body.plan = f.plan.value; body.notes = f.notes.value; await api(`tenants/${t.id}`, { method: 'PUT', body: JSON.stringify(body) }); closeModal(); notify('Loja atualizada.'); }
        else {
          Object.assign(body, { slug: f.slug.value, admin_email: f.admin_email.value, admin_password: f.admin_password.value, template_menu: f.template_menu.checked });
          const r = await api('tenants', { method: 'POST', body: JSON.stringify(body) });
          secrets('Loja criada', { dominios: r.domains, painel: r.domains[0] ? `https://${r.domains[0]}/painel/` : '/painel/', email_do_admin: r.admin_email, senha: r.admin_password || '(a que você definiu)', api_key: r.api_key, token_do_site: r.site_token, segredo_do_webhook: r.webhook_secret });
        }
        load();
      } catch (err) { notify(err.message, 'error'); }
    };
  }
  boot();
})();
