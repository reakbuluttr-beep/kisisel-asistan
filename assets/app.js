(() => {
  'use strict';

  const $ = (s, el = document) => el.querySelector(s);
  const $$ = (s, el = document) => Array.from(el.querySelectorAll(s));
  const csrf = (document.querySelector('meta[name=csrf]') || {}).content || '';

  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

  const store = {
    get(k, d) { try { const v = localStorage.getItem('vexa_' + k); return v === null ? d : v; } catch { return d; } },
    set(k, v) { try { localStorage.setItem('vexa_' + k, v); } catch { /* yok say */ } },
  };

  async function api(action, data = {}) {
    const opts = { method: 'POST', headers: { 'X-CSRF': csrf }, credentials: 'same-origin' };
    if (data instanceof FormData) {
      opts.body = data;
    } else {
      opts.headers['Content-Type'] = 'application/json';
      opts.body = JSON.stringify(data);
    }
    let res;
    try {
      res = await fetch('index.php?api=' + encodeURIComponent(action), opts);
    } catch {
      throw new Error('İnternet bağlantısı yok gibi görünüyor.');
    }
    let json;
    try { json = await res.json(); } catch { throw new Error('Sunucudan geçersiz yanıt geldi (HTTP ' + res.status + ').'); }
    if (json.reload) setTimeout(() => location.reload(), 900);
    if (!res.ok || json.error) throw new Error(json.error || 'HTTP ' + res.status);
    return json;
  }

  // ---------- Service worker (PWA) ----------
  if ('serviceWorker' in navigator && (location.protocol === 'https:' || location.hostname === 'localhost')) {
    navigator.serviceWorker.register('sw.js').catch(() => {});
    let reloaded = false;
    navigator.serviceWorker.addEventListener('controllerchange', () => {
      if (!reloaded && navigator.serviceWorker.controller) { reloaded = true; location.reload(); }
    });
  }

  // ---------- Giriş sayfası ----------
  const loginForm = $('#login-form');
  if (loginForm) {
    loginForm.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      const btn = $('button', loginForm);
      btn.disabled = true;
      $('#login-error').textContent = '';
      try {
        await api('login', { password: loginForm.password.value });
        location.reload();
      } catch (e) {
        $('#login-error').textContent = e.message;
        btn.disabled = false;
      }
    });
    return;
  }

  const app = $('#app');
  if (!app) return;
  const view = $('#view');
  const ownerName = app.dataset.name || 'Sahip';

  // ---------- Yardımcılar ----------
  let toastTimer;
  function toast(msg, isErr = false) {
    const t = $('#toast');
    t.textContent = msg;
    t.className = 'toast' + (isErr ? ' err' : '');
    t.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => { t.hidden = true; }, isErr ? 4500 : 2200);
  }

  function openSheet(html, mount) {
    const sheet = $('#sheet');
    const body = $('.sheet-body', sheet);
    body.innerHTML = html;
    sheet.hidden = false;
    sheet.onclick = (e) => { if (e.target === sheet) closeSheet(); };
    if (mount) mount(body);
    const first = $('input:not([type=hidden]), textarea', body);
    if (first && matchMedia('(pointer:fine)').matches) first.focus();
  }
  function closeSheet() { $('#sheet').hidden = true; }

  async function busy(btn, fn) {
    if (btn) btn.disabled = true;
    try { return await fn(); }
    catch (e) { toast(e.message, true); }
    finally { if (btn) btn.disabled = false; }
  }

  /** Basit ve güvenli biçimlendirme: **kalın**, satır sonları, "- " listeleri. */
  function md(text) {
    const lines = esc(text).split('\n');
    let html = '', list = false, para = [];
    const flush = () => { if (para.length) { html += '<p>' + para.join('<br>') + '</p>'; para = []; } };
    for (const raw of lines) {
      const line = raw.replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>');
      const m = line.match(/^\s*(?:[-*•]|\d+[.)])\s+(.*)$/);
      if (m) {
        flush();
        if (!list) { html += '<ul>'; list = true; }
        html += '<li>' + m[1] + '</li>';
      } else {
        if (list) { html += '</ul>'; list = false; }
        if (line.trim() === '') flush(); else para.push(line);
      }
    }
    flush();
    if (list) html += '</ul>';
    return html;
  }

  const MONTHS = ['Ocak', 'Şubat', 'Mart', 'Nisan', 'Mayıs', 'Haziran', 'Temmuz', 'Ağustos', 'Eylül', 'Ekim', 'Kasım', 'Aralık'];
  const DAYS = ['Pazar', 'Pazartesi', 'Salı', 'Çarşamba', 'Perşembe', 'Cuma', 'Cumartesi'];
  const parseDate = (s) => { const [y, m, d] = s.split('-').map(Number); return new Date(y, m - 1, d); };
  const fmtDate = (dt) => dt.getFullYear() + '-' + String(dt.getMonth() + 1).padStart(2, '0') + '-' + String(dt.getDate()).padStart(2, '0');
  const addDays = (s, n) => { const d = parseDate(s); d.setDate(d.getDate() + n); return fmtDate(d); };
  const longDate = (s) => { const d = parseDate(s); return d.getDate() + ' ' + MONTHS[d.getMonth()] + ' ' + DAYS[d.getDay()]; };
  const num = (v) => (v === null || v === undefined) ? '–' : String(Math.round(v * 100) / 100).replace('.', ',');

  // ---------- Sekmeler ----------
  const TITLES = { chat: 'Sohbet', plan: 'Plan', habits: 'Alışkanlıklar', memory: 'Hafıza', settings: 'Ayarlar' };
  let current = store.get('tab', 'chat');
  if (!TITLES[current]) current = 'chat';

  function show(tab) {
    current = tab;
    store.set('tab', tab);
    $('#view-title').textContent = TITLES[tab];
    $$('.tabbar button').forEach((b) => b.classList.toggle('active', b.dataset.tab === tab));
    closeSheet();
    $('#toast').hidden = true;
    view.scrollTop = 0;
    view.innerHTML = '';
    ({ chat: renderChat, plan: renderPlan, habits: renderHabits, memory: renderMemory, settings: renderSettings })[tab]();
  }
  $$('.tabbar button').forEach((b) => b.addEventListener('click', () => show(b.dataset.tab)));

  // ================= SOHBET =================
  const QUICK = ['Bugün ne yapayım?', 'İşten geldim', 'Sigara isteği geldi', 'Günü kapatalım', 'Yarını planlayalım'];

  async function renderChat() {
    view.innerHTML = `
      <div class="chat-view">
        <div class="chat-list" id="chat-list"></div>
      </div>
      <div class="composer">
        <form id="chat-form">
          <textarea id="chat-input" rows="1" placeholder="Vexa'ya yaz…" enterkeyhint="send"></textarea>
          <button class="btn primary" type="submit" aria-label="Gönder"><svg viewBox="0 0 24 24"><path d="M5 12h14M13 6l6 6-6 6"/></svg></button>
        </form>
      </div>`;
    const list = $('#chat-list');
    const input = $('#chat-input');
    const form = $('#chat-form');

    const autosize = () => { input.style.height = 'auto'; input.style.height = Math.min(input.scrollHeight, 140) + 'px'; };
    input.addEventListener('input', autosize);
    input.addEventListener('keydown', (e) => {
      if (e.key === 'Enter' && !e.shiftKey && matchMedia('(pointer:fine)').matches) { e.preventDefault(); form.requestSubmit(); }
    });
    form.addEventListener('submit', (e) => { e.preventDefault(); send(input.value); });

    let sending = false;
    async function send(text) {
      text = text.trim();
      if (!text || sending) return;
      sending = true;
      $('.quick', list)?.remove();
      input.value = '';
      autosize();
      list.insertAdjacentHTML('beforeend', bubble({ role: 'user', content: text }));
      const typing = document.createElement('div');
      typing.className = 'typing';
      typing.textContent = 'Vexa yazıyor';
      list.appendChild(typing);
      toBottom();
      try {
        const res = await api('chat.send', { text });
        typing.remove();
        const reply = res.messages.find((m) => m.role === 'assistant');
        list.insertAdjacentHTML('beforeend', bubble(reply));
      } catch (e) {
        typing.remove();
        list.lastElementChild?.remove(); // gönderilemeyen mesajı geri al
        list.insertAdjacentHTML('beforeend', `<div class="msg error">${esc(e.message)}</div>`);
        input.value = text;
        autosize();
      } finally {
        sending = false;
        toBottom();
      }
    }

    try {
      const { messages } = await api('chat.history');
      if (!messages.length) {
        list.innerHTML = bubble({ role: 'assistant', content: `Selam ${ownerName}! Ben Vexa. Gününü toparlamak, planlarını ve alışkanlıklarını takip etmek için buradayım. Ne yapalım?` });
      } else {
        list.innerHTML = messages.map(bubble).join('');
      }
      list.insertAdjacentHTML('beforeend', `<div class="quick">${QUICK.map((q) => `<button type="button">${esc(q)}</button>`).join('')}</div>`);
      $$('.quick button', list).forEach((b) => b.addEventListener('click', () => send(b.textContent)));
      toBottom();
    } catch (e) {
      list.innerHTML = `<div class="msg error">${esc(e.message)}</div>`;
    }
  }

  function bubble(m) {
    const acts = (m.actions || []).length
      ? `<div class="actions">${m.actions.map((a) => `<span class="chip">✓ ${esc(a)}</span>`).join('')}</div>` : '';
    return `<div class="msg ${m.role === 'user' ? 'user' : 'assistant'}">${m.role === 'user' ? md(m.content) : md(m.content) + acts}</div>`;
  }

  function toBottom() { requestAnimationFrame(() => { view.scrollTop = view.scrollHeight; }); }

  // ================= PLAN =================
  const STATUS = { acik: 'Açık', tamam: 'Tamam', kismen: 'Kısmen', yapilmadi: 'Yapılmadı' };
  const STATUS_MARK = { acik: '', tamam: '✓', kismen: '½', yapilmadi: '✕' };
  const TYPES = { gorev: 'Görev', randevu: 'Randevu', ayak_isi: 'Ayak işi' };
  let planDate = null;

  async function renderPlan() {
    view.innerHTML = '<div class="empty">Yükleniyor…</div>';
    let d;
    try { d = await api('plan', planDate ? { date: planDate } : {}); }
    catch (e) { view.innerHTML = `<div class="empty">${esc(e.message)}</div>`; return; }
    if (current !== 'plan') return;
    planDate = d.date;
    const rel = d.date === d.today ? 'Bugün' : d.date === addDays(d.today, 1) ? 'Yarın' : d.date === addDays(d.today, -1) ? 'Dün' : '';
    view.innerHTML = `
      <div>
        <div class="date-nav">
          <button class="btn small" id="prev" aria-label="Önceki gün">‹</button>
          <div class="label"><strong>${rel || esc(longDate(d.date))}</strong><span>${rel ? esc(longDate(d.date)) : ''}</span></div>
          <button class="btn small" id="next" aria-label="Sonraki gün">›</button>
        </div>
        ${d.date !== d.today ? '<div class="row" style="justify-content:center;margin-bottom:10px"><button class="btn small ghost" id="today">Bugüne dön</button></div>' : ''}
        ${d.overdue.length ? `<div class="section-title">Sonucu bildirilmemiş</div><div class="stack">${d.overdue.map((i) => itemRow(i, true)).join('')}</div>` : ''}
        <div class="section-title">${{ Bugün: 'Bugünün planı', Yarın: 'Yarının planı', Dün: 'Dünün planı' }[rel] || 'Günün planı'}</div>
        <div class="stack">${d.items.length ? d.items.map((i) => itemRow(i)).join('') : '<div class="empty">Bu gün için plan yok.</div>'}</div>
        ${d.undated.length ? `<div class="section-title">Tarihsiz işler</div><div class="stack">${d.undated.map((i) => itemRow(i)).join('')}</div>` : ''}
      </div>
      <button class="fab" id="add-item" aria-label="Ekle">+</button>`;
    const all = [...d.overdue, ...d.items, ...d.undated];
    $('#prev').onclick = () => { planDate = addDays(d.date, -1); renderPlan(); };
    $('#next').onclick = () => { planDate = addDays(d.date, 1); renderPlan(); };
    if ($('#today')) $('#today').onclick = () => { planDate = null; renderPlan(); };
    $('#add-item').onclick = () => itemSheet({ tarih: d.date });
    $$('.item').forEach((el) => {
      const it = all.find((x) => x.id === el.dataset.id);
      el.addEventListener('click', (e) => {
        if (e.target.closest('.status-dot')) return;
        itemSheet(it);
      });
      $('.status-dot', el).addEventListener('click', () => busy(null, async () => {
        await api('item.save', { id: it.id, durum: it.durum === 'tamam' ? 'acik' : 'tamam' });
        renderPlan();
      }));
    });
  }

  function itemRow(i, withDate = false) {
    const meta = [withDate && i.tarih ? longDate(i.tarih) : '', i.sure_dk ? i.sure_dk + ' dk' : '', i.durum !== 'acik' && i.durum !== 'tamam' ? STATUS[i.durum] : '', i.not]
      .filter(Boolean).map(esc).join(' · ');
    return `<div class="item ${i.durum}" data-id="${esc(i.id)}">
      <button class="status-dot ${i.durum}" aria-label="Tamamlandı olarak işaretle">${STATUS_MARK[i.durum]}</button>
      <div class="time">${esc(i.saat || '')}</div>
      <div class="body"><div class="title">${esc(i.baslik)}${i.tur !== 'gorev' ? `<span class="badge ${i.tur}">${TYPES[i.tur]}</span>` : ''}</div>
      ${meta ? `<div class="meta">${meta}</div>` : ''}</div>
    </div>`;
  }

  function itemSheet(it) {
    const isNew = !it.id;
    const v = Object.assign({ baslik: '', tur: 'gorev', tarih: '', saat: '', sure_dk: '', not: '', durum: 'acik' }, it);
    openSheet(`
      <h2>${isNew ? 'Plana ekle' : 'Plan öğesi'}</h2>
      <form class="form" id="item-form">
        <label>Başlık<input type="text" name="baslik" value="${esc(v.baslik)}" maxlength="200" required></label>
        <div class="seg" data-name="tur">${Object.entries(TYPES).map(([k, l]) => `<button type="button" data-v="${k}" class="${v.tur === k ? 'on' : ''}">${l}</button>`).join('')}</div>
        <div class="row">
          <label class="grow">Tarih<input type="date" name="tarih" value="${esc(v.tarih || '')}"></label>
          <label class="grow">Saat<input type="time" name="saat" value="${esc(v.saat || '')}"></label>
        </div>
        <label>Süre (dakika)<input type="number" name="sure_dk" min="0" max="1440" inputmode="numeric" value="${esc(v.sure_dk ?? '')}"></label>
        <label>Not<textarea name="not" maxlength="1000">${esc(v.not)}</textarea></label>
        ${isNew ? '' : `<div class="seg" data-name="durum">${Object.entries(STATUS).map(([k, l]) => `<button type="button" data-v="${k}" class="${v.durum === k ? 'on' : ''}">${l}</button>`).join('')}</div>`}
        <p class="muted small">Tarihi boş bırakırsan "tarihsiz işler" listesine girer.</p>
        <div class="row">
          ${isNew ? '' : '<button type="button" class="btn danger" id="del">Sil</button>'}
          <button type="button" class="btn ghost grow" id="cancel">Vazgeç</button>
          <button type="submit" class="btn primary grow">Kaydet</button>
        </div>
      </form>`, (body) => {
      bindSegs(body);
      $('#cancel', body).onclick = closeSheet;
      $('#item-form', body).addEventListener('submit', (e) => {
        e.preventDefault();
        const f = e.target;
        const data = { baslik: f.baslik.value, tarih: f.tarih.value, saat: f.saat.value, sure_dk: f.sure_dk.value, not: f.not.value, tur: segVal(body, 'tur') };
        if (!isNew) { data.id = it.id; data.durum = segVal(body, 'durum'); }
        busy($('button[type=submit]', f), async () => { await api('item.save', data); closeSheet(); renderPlan(); });
      });
      if (!isNew) $('#del', body).onclick = (e) => {
        if (!confirm('Bu öğe silinsin mi?')) return;
        busy(e.target, async () => { await api('item.delete', { id: it.id }); closeSheet(); renderPlan(); });
      };
    });
  }

  function bindSegs(root) {
    $$('.seg', root).forEach((seg) => seg.addEventListener('click', (e) => {
      const b = e.target.closest('button');
      if (!b) return;
      $$('button', seg).forEach((x) => x.classList.toggle('on', x === b));
      seg.dispatchEvent(new Event('change'));
    }));
  }
  const segVal = (root, name) => $(`.seg[data-name="${name}"] .on`, root)?.dataset.v;

  // ================= ALIŞKANLIKLAR =================
  const HTYPES = { en_fazla: 'Az olsun', en_az: 'Çok olsun', evet_hayir: 'Yaptım / yapmadım' };

  async function renderHabits() {
    view.innerHTML = '<div class="empty">Yükleniyor…</div>';
    let d;
    try { d = await api('habits'); } catch (e) { view.innerHTML = `<div class="empty">${esc(e.message)}</div>`; return; }
    if (current === 'habits') drawHabits(d);
  }

  function goalText(h) {
    const u = h.birim ? ' ' + h.birim : '';
    if (h.tur === 'evet_hayir') return 'Her gün yaptın mı?';
    if (h.hedef === null) return 'Hedef belirlenmedi';
    return (h.tur === 'en_fazla' ? 'Günde en fazla ' : 'Günde en az ') + num(h.hedef) + u;
  }
  function dayClass(h, v) {
    if (v === null) return 'none';
    if (h.tur === 'evet_hayir') return v > 0 ? 'good' : 'bad';
    if (h.hedef === null) return '';
    if (h.tur === 'en_fazla') return v <= h.hedef ? 'good' : 'bad';
    return v >= h.hedef ? 'good' : (v > 0 ? '' : 'bad');
  }

  function drawHabits(d) {
    view.innerHTML = `<div>
      <div class="stack">${d.habits.length ? d.habits.map((h) => `
        <div class="card habit" data-id="${esc(h.id)}">
          <div class="habit-head">
            <div><button class="name">${esc(h.ad)}</button><div class="goal">${esc(goalText(h))}</div></div>
            ${h.tur === 'evet_hayir'
              ? `<div class="row"><button class="btn small ${h.today === 0 ? 'danger' : ''}" data-set="0">Yapmadım</button><button class="btn small ${h.today > 0 ? 'primary' : ''}" data-set="1">Yaptım</button></div>`
              : `<div class="counter"><button class="btn" data-add="-1" aria-label="Azalt">−</button><button class="val" title="Değeri yaz">${num(h.today ?? 0)}</button><button class="btn" data-add="1" aria-label="Artır">+</button></div>`}
          </div>
          <div class="days">${h.days.map((x, i) => `<div class="day">${i === 6 ? 'Bugün' : DAYS[parseDate(x.date).getDay()].slice(0, 3)}<b class="${dayClass(h, x.value)}">${h.tur === 'evet_hayir' ? (x.value === null ? '–' : x.value > 0 ? '✓' : '✕') : num(x.value)}</b></div>`).join('')}</div>
        </div>`).join('') : '<div class="empty">Henüz takip ettiğin bir alışkanlık yok.<br>Buradan ekleyebilir ya da sohbette Vexa\'ya söyleyebilirsin.</div>'}
      </div>
      <div style="margin-top:14px"><button class="btn block" id="add-habit">+ Alışkanlık ekle</button></div>
    </div>`;
    $('#add-habit').onclick = () => habitSheet({});
    $$('.habit').forEach((card) => {
      const h = d.habits.find((x) => x.id === card.dataset.id);
      $('.name', card).onclick = () => habitSheet(h);
      $$('[data-add]', card).forEach((b) => b.onclick = () => busy(b, async () => {
        drawHabits(await api('habit.log', { id: h.id, value: Number(b.dataset.add), mode: 'ekle' }));
      }));
      $$('[data-set]', card).forEach((b) => b.onclick = () => busy(b, async () => {
        drawHabits(await api('habit.log', { id: h.id, value: Number(b.dataset.set), mode: 'ayarla' }));
      }));
      const val = $('.val', card);
      if (val) val.onclick = () => {
        const s = prompt(`${h.ad} — bugünkü değer:`, h.today ?? '');
        if (s === null) return;
        const n = Number(String(s).replace(',', '.'));
        if (!isFinite(n) || n < 0) { toast('Geçerli bir sayı yaz.', true); return; }
        busy(null, async () => drawHabits(await api('habit.log', { id: h.id, value: n, mode: 'ayarla' })));
      };
    });
  }

  function habitSheet(h) {
    const isNew = !h.id;
    const v = Object.assign({ ad: '', tur: 'en_fazla', hedef: '', birim: '' }, h);
    openSheet(`
      <h2>${isNew ? 'Yeni alışkanlık' : esc(v.ad)}</h2>
      <form class="form" id="habit-form">
        <label>Ad<input type="text" name="ad" value="${esc(v.ad)}" maxlength="60" placeholder="Ör: Sigara, Kitap, Spor" required></label>
        ${isNew ? `<div class="seg" data-name="tur">${Object.entries(HTYPES).map(([k, l]) => `<button type="button" data-v="${k}" class="${v.tur === k ? 'on' : ''}">${l}</button>`).join('')}</div>` : ''}
        <div class="row" id="goal-row">
          <label class="grow">Günlük hedef<input type="number" name="hedef" step="any" min="0" inputmode="decimal" value="${esc(v.hedef ?? '')}"></label>
          <label class="grow">Birim<input type="text" name="birim" maxlength="20" value="${esc(v.birim)}" placeholder="adet, sayfa, dk"></label>
        </div>
        <p class="muted small">"Az olsun": sigara gibi azaltmak istediklerin. "Çok olsun": kitap sayfası gibi artırmak istediklerin.</p>
        <div class="row">
          ${isNew ? '' : '<button type="button" class="btn danger" id="stop">Takibi bırak</button>'}
          <button type="button" class="btn ghost grow" id="cancel">Vazgeç</button>
          <button type="submit" class="btn primary grow">Kaydet</button>
        </div>
      </form>`, (body) => {
      bindSegs(body);
      const goalRow = $('#goal-row', body);
      const syncGoal = () => { goalRow.hidden = (isNew ? segVal(body, 'tur') : v.tur) === 'evet_hayir'; };
      $('.seg', body)?.addEventListener('change', syncGoal);
      syncGoal();
      $('#cancel', body).onclick = closeSheet;
      $('#habit-form', body).addEventListener('submit', (e) => {
        e.preventDefault();
        const f = e.target;
        const data = { ad: f.ad.value, hedef: f.hedef.value, birim: f.birim.value };
        if (isNew) data.tur = segVal(body, 'tur'); else data.id = h.id;
        busy($('button[type=submit]', f), async () => { drawHabits(await api('habit.save', data)); closeSheet(); });
      });
      if (!isNew) $('#stop', body).onclick = (e) => {
        if (!confirm(`"${h.ad}" takibi bırakılsın mı? Eski kayıtlar silinmez.`)) return;
        busy(e.target, async () => { drawHabits(await api('habit.save', { id: h.id, aktif: false })); closeSheet(); });
      };
    });
  }

  // ================= HAFIZA =================
  async function renderMemory() {
    view.innerHTML = '<div class="empty">Yükleniyor…</div>';
    try {
      const d = await api('memory');
      if (current === 'memory') drawMemory(d.memory);
    } catch (e) { view.innerHTML = `<div class="empty">${esc(e.message)}</div>`; }
  }

  function drawMemory(list) {
    view.innerHTML = `<div>
      <p class="muted small" style="margin-top:0">Vexa sohbette öğrendiği kalıcı bilgileri buraya kendisi yazar. Yanlış olanı düzeltebilir veya silebilirsin.</p>
      <div class="stack">${list.length ? list.map((m) => `
        <div class="card mem" data-id="${esc(m.id)}"><div><div class="cat">${esc(m.kategori)}</div><div>${esc(m.metin)}</div></div></div>`).join('')
        : '<div class="empty">Vexa henüz seninle ilgili bir şey kaydetmedi.</div>'}</div>
      <div style="margin-top:14px"><button class="btn block" id="add-mem">+ Bilgi ekle</button></div>
    </div>`;
    $('#add-mem').onclick = () => memSheet({});
    $$('.mem').forEach((el) => { el.onclick = () => memSheet(list.find((m) => m.id === el.dataset.id)); });
  }

  function memSheet(m) {
    const isNew = !m.id;
    openSheet(`
      <h2>${isNew ? 'Yeni bilgi' : 'Bilgiyi düzenle'}</h2>
      <form class="form" id="mem-form">
        <label>Bilgi<textarea name="metin" maxlength="500" required placeholder="Ör: Hafta içi 09:00–18:00 çalışıyorum.">${esc(m.metin || '')}</textarea></label>
        <label>Kategori<input type="text" name="kategori" maxlength="30" value="${esc(m.kategori || 'genel')}" placeholder="rutin, yemek, kişiler, hedef…"></label>
        <div class="row">
          ${isNew ? '' : '<button type="button" class="btn danger" id="del">Sil</button>'}
          <button type="button" class="btn ghost grow" id="cancel">Vazgeç</button>
          <button type="submit" class="btn primary grow">Kaydet</button>
        </div>
      </form>`, (body) => {
      $('#cancel', body).onclick = closeSheet;
      $('#mem-form', body).addEventListener('submit', (e) => {
        e.preventDefault();
        const f = e.target;
        busy($('button[type=submit]', f), async () => {
          const d = await api('memory.save', { id: m.id || '', metin: f.metin.value, kategori: f.kategori.value });
          closeSheet(); drawMemory(d.memory);
        });
      });
      if (!isNew) $('#del', body).onclick = (e) => {
        if (!confirm('Bu bilgi silinsin mi?')) return;
        busy(e.target, async () => { const d = await api('memory.delete', { id: m.id }); closeSheet(); drawMemory(d.memory); });
      };
    });
  }

  // ================= AYARLAR =================
  async function renderSettings() {
    view.innerHTML = '<div class="empty">Yükleniyor…</div>';
    try {
      const s = await api('settings');
      if (current === 'settings') drawSettings(s);
    } catch (e) { view.innerHTML = `<div class="empty">${esc(e.message)}</div>`; }
  }

  function drawSettings(s) {
    let selected = s.provider || s.providers[0].id;
    view.innerHTML = `<div>
      <div class="section-title" style="margin-top:0">Yapay zekâ</div>
      <div class="card form" id="ai-card">
        <label>Sağlayıcı
          <select name="provider">${s.providers.map((p) => `<option value="${p.id}">${esc(p.ad)}${p.key_set ? ' ✓' : ''}</option>`).join('')}</select>
        </label>
        <div id="ai-fields"></div>
      </div>

      <div class="section-title">Profil</div>
      <form class="card form" id="profile-form">
        <label>Sana nasıl hitap etsin?<input type="text" name="owner_name" maxlength="40" value="${esc(s.owner_name)}"></label>
        <label>Saat dilimi<select name="timezone">${s.timezones.map((z) => `<option${z === s.timezone ? ' selected' : ''}>${esc(z)}</option>`).join('')}</select></label>
        <button class="btn primary" type="submit">Kaydet</button>
      </form>

      <div class="section-title">Güncelleme</div>
      <form class="card form" id="update-form">
        <div>Kurulu sürüm: <strong>${esc(s.version)}</strong></div>
        ${s.zip ? `
          <label>Güncelleme dosyası (.zip)<input type="file" name="file" accept=".zip,application/zip" required></label>
          <label>Şifren<input type="password" name="password" autocomplete="current-password" required></label>
          <p class="muted small">Güncellemeden önce otomatik yedek alınır. Verilerin (data klasörü) değişmez. Sunucunun yükleme sınırı: ${esc(s.upload_limit)}.</p>
          <button class="btn primary" type="submit">Güncellemeyi yükle</button>
          ${s.backups ? '<button class="btn" type="button" id="rollback">Son yedeğe geri dön</button>' : ''}`
        : '<p class="error">Sunucuda PHP zip eklentisi kapalı. Hosting panelinden açılırsa uygulama içinden güncelleme yapılabilir.</p>'}
      </form>

      <div class="section-title">Güvenlik</div>
      <form class="card form" id="pw-form">
        <label>Mevcut şifre<input type="password" name="current" autocomplete="current-password" required></label>
        <label>Yeni şifre<input type="password" name="new" minlength="6" autocomplete="new-password" required></label>
        <button class="btn" type="submit">Şifreyi değiştir</button>
      </form>

      <div class="section-title">Diğer</div>
      <div class="card stack">
        <button class="btn" id="clear-chat">Sohbet geçmişini temizle</button>
        <button class="btn danger" id="logout">Çıkış yap</button>
      </div>
      <p class="muted small" style="text-align:center;margin-top:18px">Vexa Asistan ${esc(s.version)}</p>
    </div>`;

    const providerSel = $('select[name=provider]');
    providerSel.value = selected;
    const drawAi = () => {
      selected = providerSel.value;
      const p = s.providers.find((x) => x.id === selected);
      $('#ai-fields').innerHTML = `
        <div class="form">
          ${selected === 'custom' ? `<label>API adresi<input type="url" name="custom_base" placeholder="https://…/v1" value="${esc(s.custom_base)}"></label>` : ''}
          <label>API anahtarı<input type="password" name="key" autocomplete="off" placeholder="${p.key_set ? 'Kayıtlı ✓ (değiştirmek için yeni anahtarı yaz)' : 'Anahtarı yapıştır'}"></label>
          ${p.anahtar_adresi ? `<p class="muted small" style="margin:-4px 0 0">Anahtarı <strong>${esc(p.anahtar_adresi)}</strong> adresinden alabilirsin.</p>` : ''}
          <label>Model
            <div class="row"><input class="grow" type="text" name="model" list="model-list" value="${esc(p.model)}" placeholder="Model adı" autocapitalize="off" autocorrect="off" spellcheck="false">
            <button type="button" class="btn small" id="fetch-models">Modelleri getir</button></div>
            <datalist id="model-list"></datalist>
          </label>
          <div class="row">
            <button type="button" class="btn primary grow" id="save-ai">Kaydet ve kullan</button>
            <button type="button" class="btn grow" id="test-ai">Bağlantıyı test et</button>
          </div>
          ${p.key_set ? '<button type="button" class="btn ghost small" id="del-key">Bu sağlayıcının anahtarını sil</button>' : ''}
        </div>`;
      const card = $('#ai-card');
      const collect = () => {
        const d = { provider: selected, model: $('input[name=model]', card).value.trim() };
        const key = $('input[name=key]', card).value.trim();
        if (key) d.key = key;
        const base = $('input[name=custom_base]', card);
        if (base) d.custom_base = base.value.trim();
        return d;
      };
      const save = async () => { const ns = await api('settings.save', collect()); Object.assign(s, ns); };
      $('#save-ai').onclick = (e) => busy(e.target, async () => { await save(); toast('Kaydedildi. Vexa artık ' + p.ad + ' kullanıyor.'); drawSettings(s); });
      $('#test-ai').onclick = (e) => busy(e.target, async () => {
        await save();
        e.target.textContent = 'Test ediliyor…';
        try {
          const r = await api('ai.test');
          toast('Bağlantı çalışıyor ✓ Yanıt: ' + r.reply);
        } finally { e.target.textContent = 'Bağlantıyı test et'; }
      });
      $('#fetch-models').onclick = (e) => busy(e.target, async () => {
        const key = $('input[name=key]', card).value.trim();
        if (key || selected === 'custom') await save();
        const r = await api('ai.models', { provider: selected });
        $('#model-list').innerHTML = r.models.map((m) => `<option value="${esc(m)}">`).join('');
        toast(r.models.length + ' model bulundu. Model kutusuna dokunup seçebilirsin.');
        $('input[name=model]', card).focus();
      });
      if ($('#del-key')) $('#del-key').onclick = (e) => {
        if (!confirm(p.ad + ' anahtarı silinsin mi?')) return;
        busy(e.target, async () => { Object.assign(s, await api('settings.save', { provider: selected, key_delete: 1 })); drawSettings(s); });
      };
    };
    providerSel.onchange = drawAi;
    drawAi();

    $('#profile-form').addEventListener('submit', (e) => {
      e.preventDefault();
      busy($('button', e.target), async () => {
        Object.assign(s, await api('settings.save', { owner_name: e.target.owner_name.value, timezone: e.target.timezone.value }));
        app.dataset.name = s.owner_name;
        toast('Profil kaydedildi.');
      });
    });

    const uf = $('#update-form');
    uf.addEventListener('submit', (e) => {
      e.preventDefault();
      if (!uf.file) return;
      const fd = new FormData();
      fd.append('file', uf.file.files[0]);
      fd.append('password', uf.password.value);
      busy($('button[type=submit]', uf), async () => {
        const r = await api('update.upload', fd);
        toast('Güncellendi: sürüm ' + r.version + '. Uygulama yenileniyor…');
        await refreshApp();
      });
    });
    if ($('#rollback')) $('#rollback').onclick = (e) => {
      const pw = uf.password.value || prompt('Şifren:');
      if (!pw || !confirm('Son yedeğe geri dönülsün mü?')) return;
      busy(e.target, async () => {
        const r = await api('update.rollback', { password: pw });
        toast('Geri dönüldü: sürüm ' + r.version + '. Yenileniyor…');
        await refreshApp();
      });
    };

    $('#pw-form').addEventListener('submit', (e) => {
      e.preventDefault();
      busy($('button', e.target), async () => {
        await api('password.change', { current: e.target.current.value, new: e.target.new.value });
        e.target.reset();
        toast('Şifre değişti. Diğer cihazlarda tekrar giriş yapman gerekecek.');
      });
    });
    $('#clear-chat').onclick = (e) => {
      if (!confirm('Sohbet geçmişi silinsin mi? Hafıza, plan ve alışkanlıklar silinmez.')) return;
      busy(e.target, async () => { await api('chat.clear'); toast('Sohbet temizlendi.'); });
    };
    $('#logout').onclick = (e) => busy(e.target, async () => { await api('logout'); location.reload(); });
  }

  /** Güncellemeden sonra eski önbelleği temizleyip sayfayı yeniler. */
  async function refreshApp() {
    try {
      const reg = await navigator.serviceWorker?.getRegistration();
      if (reg) await reg.update();
      if (window.caches) for (const k of await caches.keys()) await caches.delete(k);
    } catch { /* yok say */ }
    setTimeout(() => location.reload(), 1200);
  }

  show(current);
})();
