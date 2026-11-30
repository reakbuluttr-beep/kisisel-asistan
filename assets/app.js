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
  if ('serviceWorker' in navigator && (location.protocol === 'https:' || location.hostname === 'localhost' || location.hostname === '127.0.0.1')) {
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
  const TITLES = { chat: 'Sohbet', plan: 'Plan', habits: 'Alışkanlıklar', insta: 'Instagram', memory: 'Hafıza', settings: 'Ayarlar' };
  let current = new URLSearchParams(location.search).get('tab') || store.get('tab', 'chat');
  if (location.search) history.replaceState(null, '', location.pathname);
  if (!TITLES[current]) current = 'chat';

  function show(tab) {
    if (tab === 'settings') settingsSec = null; // sekmeye dokununca ayar menüsüne dön
    current = tab;
    store.set('tab', tab);
    $('#view-title').textContent = TITLES[tab];
    $$('.tabbar button').forEach((b) => b.classList.toggle('active', b.dataset.tab === tab));
    closeSheet();
    $('#toast').hidden = true;
    view.scrollTop = 0;
    view.innerHTML = '';
    ({ chat: renderChat, plan: renderPlan, habits: renderHabits, insta: renderInsta, memory: renderMemory, settings: renderSettings })[tab]();
  }
  $$('.tabbar button').forEach((b) => b.addEventListener('click', () => show(b.dataset.tab)));

  // ================= SOHBET =================
  const QUICK = ['Bugün ne yapayım?', 'İşten geldim', 'Sigara isteği geldi', 'Günü kapatalım', 'Yarını planlayalım', 'Programımı hazırla'];
  const QUICK_ONBOARD = ['Tanışalım', 'Programımı hazırla'];
  // Bu mesajlar birden fazla yapay zekâ varsa otomatik tartışılır.
  const AUTO_DEBATE = ['Programımı hazırla'];
  const WAIT_LIMIT_MS = 6 * 60 * 1000; // bu süreden sonra cevap gelmemiş sayılır

  // Sekme değişse de korunan sohbet durumu. Asıl kaynak sunucudaki geçmiş.
  const chat = {
    inFlight: false,   // bu sayfadan gönderilmiş, cevabı beklenen istek var mı
    debate: false,     // bekleyen istek tartışma mı
    aiCount: 0,
    onboarding: 'devam',
    draft: store.get('draft', ''),
    pollTimer: null,
    pollUntil: 0,
  };

  async function renderChat() {
    view.innerHTML = `
      <div class="chat-view">
        <div class="chat-list" id="chat-list"><div class="empty">Yükleniyor…</div></div>
      </div>
      <div class="composer">
        <div class="debate-hint" id="debate-hint" hidden>Tartışma açık: soru bütün yapay zekâlara gidecek</div>
        <form id="chat-form">
          <button class="btn debate-btn" type="button" id="debate-btn" aria-pressed="false" title="Tartıştır" hidden>
            <svg viewBox="0 0 24 24"><path d="M3 5h11v7H7l-4 3zM10 15v2h7l4 3V10h-4"/></svg>
          </button>
          <textarea id="chat-input" rows="1" placeholder="Vexa'ya yaz…" enterkeyhint="send"></textarea>
          <button class="btn primary" type="submit" aria-label="Gönder"><svg viewBox="0 0 24 24"><path d="M5 12h14M13 6l6 6-6 6"/></svg></button>
        </form>
      </div>`;
    const input = $('#chat-input');
    const form = $('#chat-form');
    const debateBtn = $('#debate-btn');
    let debateOn = false;

    const setDebate = (on) => {
      debateOn = on;
      debateBtn.classList.toggle('on', on);
      debateBtn.setAttribute('aria-pressed', String(on));
      $('#debate-hint').hidden = !on;
      input.placeholder = on ? 'Tüm yapay zekâlara sor…' : "Vexa'ya yaz…";
    };
    debateBtn.onclick = () => setDebate(!debateOn);

    const autosize = () => { input.style.height = 'auto'; input.style.height = Math.min(input.scrollHeight, 140) + 'px'; };
    input.value = chat.draft;
    autosize();
    input.addEventListener('input', () => { chat.draft = input.value; store.set('draft', chat.draft); autosize(); });
    input.addEventListener('keydown', (e) => {
      if (e.key === 'Enter' && !e.shiftKey && matchMedia('(pointer:fine)').matches) { e.preventDefault(); form.requestSubmit(); }
    });
    form.addEventListener('submit', (e) => {
      e.preventDefault();
      const text = input.value.trim();
      if (!text) return;
      if (isWaiting()) { toast('Vexa önceki mesajına cevap yazıyor. Cevap gelince gönderebilirsin, yazdığın burada kalıyor.'); return; }
      const debate = debateOn;
      setDebate(false);
      input.value = '';
      chat.draft = '';
      store.set('draft', '');
      autosize();
      sendChat(text, debate);
    });

    await loadChat();
    debateBtn.hidden = chat.aiCount < 2;
  }

  let lastMessages = [];
  const isWaiting = () => chat.inFlight || waitingOnServer(lastMessages);

  /** Son mesaj cevapsız bir kullanıcı mesajıysa ve yeni gönderildiyse sunucu hâlâ çalışıyordur. */
  function waitingOnServer(msgs) {
    const last = msgs[msgs.length - 1];
    return !!last && last.role === 'user' && Date.now() - new Date(last.at).getTime() < WAIT_LIMIT_MS;
  }

  /** Geçmişi sunucudan alıp çizer; cevap bekleniyorsa takip eder. */
  async function loadChat() {
    let h;
    try { h = await api('chat.history'); }
    catch (e) { const l = $('#chat-list'); if (l && current === 'chat') l.innerHTML = `<div class="msg error">${esc(e.message)}</div>`; return; }
    chat.aiCount = h.ai_count;
    chat.onboarding = h.onboarding;
    lastMessages = h.messages;
    drawChat();
  }

  function drawChat() {
    const list = $('#chat-list');
    if (!list || current !== 'chat') return;
    const msgs = lastMessages;
    let html;
    if (!msgs.length) {
      const intro = chat.aiCount === 0
        ? `Selam ${ownerName}! Ben Vexa. Konuşabilmem için önce **Ayarlar > Yapay zekâ** bölümünden en az bir yapay zekâ ekle.`
        : chat.onboarding !== 'bitti'
          ? `Selam ${ownerName}! Ben Vexa. Seni her alanda geliştirmek için buradayım: iş, uyku, spor, okuma, projelerin… Önce seni biraz tanımak istiyorum. Hazırsan "Tanışalım" de.`
          : `Selam ${ownerName}! Ne yapalım?`;
      html = bubble({ role: 'assistant', content: intro });
    } else {
      html = msgs.map(bubble).join('');
    }
    const last = msgs[msgs.length - 1];
    const waiting = isWaiting();
    if (waiting) {
      html += `<div class="typing">${chat.debate || (last && last.debate) ? chat.aiCount + ' yapay zekâ tartışıyor' : 'Vexa yazıyor'}</div>`;
    } else if (last && (last.error || last.role === 'user')) {
      html += `<div class="retry-row"><span>${last.error ? 'Cevap alınamadı.' : 'Bu mesaja cevap gelmedi.'}</span><button class="btn small" id="retry">Tekrar dene</button></div>`;
    } else {
      const chips = chat.onboarding !== 'bitti' ? QUICK_ONBOARD : QUICK;
      html += `<div class="quick">${chips.map((q) => `<button type="button">${esc(q)}</button>`).join('')}</div>`;
    }
    list.innerHTML = html;
    $$('.quick button', list).forEach((b) => b.addEventListener('click', () => {
      if (isWaiting()) return;
      sendChat(b.textContent, false);
    }));
    const retry = $('#retry', list);
    if (retry) retry.onclick = () => sendChat(null, false);
    // Sunucu bu sayfanın bilmediği bir cevabı hâlâ yazıyorsa ara ara kontrol et.
    if (waiting && !chat.inFlight) startPolling(); else stopPolling();
    toBottom();
  }

  /** Mesaj gönderir. text null ise son mesaj tekrar denenir. */
  async function sendChat(text, debate) {
    if (isWaiting()) return;
    if (text !== null && !debate && chat.aiCount >= 2 && AUTO_DEBATE.includes(text)) debate = true;
    if (chat.aiCount < 2) debate = false;
    chat.inFlight = true;
    chat.debate = debate;
    if (text !== null) {
      // Ekranda hemen göster; sunucu da mesajı ilk iş olarak kaydediyor.
      lastMessages = lastMessages.concat([{ id: 'tmp', role: 'user', content: text, debate, at: new Date().toISOString() }]);
    } else {
      lastMessages = lastMessages.filter((m, i) => !(i === lastMessages.length - 1 && m.error));
    }
    drawChat();
    try {
      await api('chat.send', text === null ? { retry: true, debate } : { text, debate });
    } catch (e) {
      // Bağlantı koptuysa (uygulama arka plana alındıysa) sunucu yine de cevabı yazıyor olabilir.
      if (current === 'chat') toast(e.message, true);
    } finally {
      chat.inFlight = false;
      chat.debate = false;
    }
    if (current === 'chat') await loadChat();
  }

  function startPolling() {
    if (chat.pollTimer) return;
    chat.pollUntil = Date.now() + WAIT_LIMIT_MS;
    chat.pollTimer = setInterval(async () => {
      if (current !== 'chat' || document.hidden || chat.inFlight) return;
      if (Date.now() > chat.pollUntil) { stopPolling(); return; }
      const before = lastMessages.length;
      await loadChat();
      if (lastMessages.length !== before || !waitingOnServer(lastMessages)) stopPolling();
    }, 3000);
  }
  function stopPolling() { clearInterval(chat.pollTimer); chat.pollTimer = null; }

  // Uygulamaya geri dönünce sohbeti tazele (arkadayken gelen cevap görünsün).
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden && current === 'chat' && !chat.inFlight) loadChat();
  });

  function bubble(m) {
    if (m.role === 'user') {
      return `<div class="msg user">${m.debate ? '<div class="tag">Tartıştırıldı</div>' : ''}${md(m.content)}</div>`;
    }
    if (m.error) {
      return `<div class="msg error">${md(m.content)}</div>`;
    }
    const acts = (m.actions || []).length
      ? `<div class="actions">${m.actions.map((a) => `<span class="chip">✓ ${esc(a)}</span>`).join('')}</div>` : '';
    const ops = (m.opinions || []).length
      ? `<details class="opinions"><summary>${m.opinions.length} yapay zekânın görüşü</summary>${m.opinions.map((o) => `
          <div class="opinion"><div class="who">${esc(o.ad)} <span>${esc(o.model)}</span></div>
          ${o.error ? `<div class="err">${esc(o.error)}</div>` : md(o.text)}</div>`).join('')}</details>` : '';
    const notes = (m.notes || []).map((n) => `<div class="note">${esc(n)}</div>`).join('');
    const meta = m.provider ? `<div class="meta-line">${esc(m.provider)}</div>` : '';
    return `<div class="msg assistant">${md(m.content)}${acts}${ops}${notes}${meta}</div>`;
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
        <div class="row" style="justify-content:center;margin-bottom:6px">
          ${d.date !== d.today ? '<button class="btn small ghost" id="today">Bugüne dön</button>' : ''}
          <button class="btn small ghost" id="week">Haftalık program</button>
        </div>
        ${d.overdue.length ? `<div class="section-title">Sonucu bildirilmemiş</div><div class="stack">${d.overdue.map((i) => itemRow(i, true)).join('')}</div>` : ''}
        ${d.program.length ? `<div class="section-title">Program</div><div class="stack">${d.program.map(blockRow).join('')}</div>` : ''}
        <div class="section-title">${{ Bugün: 'Bugünün planı', Yarın: 'Yarının planı', Dün: 'Dünün planı' }[rel] || 'Günün planı'}</div>
        <div class="stack">${d.items.length ? d.items.map((i) => itemRow(i)).join('') : '<div class="empty">Bu gün için plan yok.</div>'}</div>
        ${d.undated.length ? `<div class="section-title">Tarihsiz işler</div><div class="stack">${d.undated.map((i) => itemRow(i)).join('')}</div>` : ''}
      </div>
      <button class="fab" id="add-item" aria-label="Ekle">+</button>`;
    const all = [...d.overdue, ...d.items, ...d.undated];
    $('#prev').onclick = () => { planDate = addDays(d.date, -1); renderPlan(); };
    $('#next').onclick = () => { planDate = addDays(d.date, 1); renderPlan(); };
    if ($('#today')) $('#today').onclick = () => { planDate = null; renderPlan(); };
    $('#week').onclick = () => weekSheet();
    $('#add-item').onclick = () => itemSheet({ tarih: d.date });
    $$('.item[data-id]').forEach((el) => {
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
    $$('.item[data-block]').forEach((el) => {
      const b = d.program.find((x) => x.id === el.dataset.block);
      el.addEventListener('click', (e) => {
        if (e.target.closest('.status-dot')) return;
        blockSheet(b, d.date);
      });
      $('.status-dot', el).addEventListener('click', () => busy(null, async () => {
        await api('program.mark', { id: b.id, date: d.date, durum: b.durum === 'tamam' ? 'acik' : 'tamam' });
        renderPlan();
      }));
    });
  }

  const daysLabel = (g) => {
    const j = g.join(',');
    if (j === '1,2,3,4,5,6,7') return 'Her gün';
    if (j === '1,2,3,4,5') return 'Hafta içi';
    if (j === '6,7') return 'Hafta sonu';
    return g.map((x) => DAY_SHORT[x]).join(', ');
  };
  const DAY_SHORT = { 1: 'Pzt', 2: 'Sal', 3: 'Çar', 4: 'Per', 5: 'Cum', 6: 'Cmt', 7: 'Paz' };

  function blockRow(b) {
    const meta = [b.sure_dk ? b.sure_dk + ' dk' : '', b.durum === 'kismen' || b.durum === 'yapilmadi' ? STATUS[b.durum] : '', b.not]
      .filter(Boolean).map(esc).join(' · ');
    return `<div class="item block ${b.durum}" data-block="${esc(b.id)}">
      <button class="status-dot ${b.durum}" aria-label="Tamamlandı olarak işaretle">${STATUS_MARK[b.durum]}</button>
      <div class="time">${esc(b.saat || '')}</div>
      <div class="body"><div class="title">${esc(b.baslik)}<span class="badge alan">${esc(b.alan)}</span></div>
      ${meta ? `<div class="meta">${meta}</div>` : ''}</div>
    </div>`;
  }

  /** Bir program bloğu: o günkü sonucu ve bloğun kendisini düzenleme. */
  function blockSheet(b, date) {
    const isNew = !b.id;
    const v = Object.assign({ baslik: '', alan: 'genel', gunler: [], saat: '', sure_dk: '', not: '', durum: 'acik' }, b);
    openSheet(`
      <h2>${isNew ? 'Programa blok ekle' : esc(v.baslik)}</h2>
      ${!isNew && date ? `
        <div class="section-title" style="margin-top:0">${esc(longDate(date))} sonucu</div>
        <div class="seg" data-name="durum" id="mark-seg">${Object.entries(STATUS).map(([k, l]) => `<button type="button" data-v="${k}" class="${v.durum === k ? 'on' : ''}">${l}</button>`).join('')}</div>
        <div class="section-title">Bloğu düzenle</div>` : ''}
      <form class="form" id="block-form">
        <label>Başlık<input type="text" name="baslik" value="${esc(v.baslik)}" maxlength="120" placeholder="Ör: Koşu, Kitap (20 sayfa), Uygulama geliştirme" required></label>
        <div class="days-pick" id="days">${[1, 2, 3, 4, 5, 6, 7].map((n) => `<button type="button" data-d="${n}" class="${v.gunler.includes(n) ? 'on' : ''}">${DAY_SHORT[n]}</button>`).join('')}</div>
        <div class="row">
          <label class="grow">Saat<input type="time" name="saat" value="${esc(v.saat || '')}"></label>
          <label class="grow">Süre (dk)<input type="number" name="sure_dk" min="0" max="1440" inputmode="numeric" value="${esc(v.sure_dk ?? '')}"></label>
        </div>
        <label>Alan<input type="text" name="alan" maxlength="30" value="${esc(v.alan)}" placeholder="spor, kitap, proje, uyku…"></label>
        <label>Not<input type="text" name="not" maxlength="300" value="${esc(v.not)}"></label>
        <div class="row">
          ${isNew ? '' : '<button type="button" class="btn danger" id="del">Kaldır</button>'}
          <button type="button" class="btn ghost grow" id="cancel">Vazgeç</button>
          <button type="submit" class="btn primary grow">Kaydet</button>
        </div>
      </form>`, (body) => {
      $$('#days button', body).forEach((x) => { x.onclick = () => x.classList.toggle('on'); });
      const seg = $('#mark-seg', body);
      if (seg) {
        bindSegs(body);
        seg.addEventListener('change', () => busy(null, async () => {
          await api('program.mark', { id: b.id, date, durum: segVal(body, 'durum') });
          closeSheet(); if (current === 'plan') renderPlan();
        }));
      }
      $('#cancel', body).onclick = closeSheet;
      $('#block-form', body).addEventListener('submit', (e) => {
        e.preventDefault();
        const f = e.target;
        const data = { baslik: f.baslik.value, alan: f.alan.value, saat: f.saat.value, sure_dk: f.sure_dk.value, not: f.not.value,
          gunler: $$('#days button.on', body).map((x) => Number(x.dataset.d)) };
        if (!isNew) data.id = b.id;
        busy($('button[type=submit]', f), async () => {
          await api('program.save', data);
          closeSheet(); if (current === 'plan') renderPlan();
        });
      });
      if (!isNew) $('#del', body).onclick = (e) => {
        if (!confirm(`"${b.baslik}" programdan kaldırılsın mı?`)) return;
        busy(e.target, async () => { await api('program.delete', { id: b.id }); closeSheet(); if (current === 'plan') renderPlan(); });
      };
    });
  }

  /** Haftanın tamamı, gün gün. */
  async function weekSheet() {
    let p;
    try { p = (await api('program')).program; } catch (e) { toast(e.message, true); return; }
    const days = [1, 2, 3, 4, 5, 6, 7].map((n) => ({ n, list: p.filter((b) => b.gunler.includes(n)) }));
    const names = { 1: 'Pazartesi', 2: 'Salı', 3: 'Çarşamba', 4: 'Perşembe', 5: 'Cuma', 6: 'Cumartesi', 7: 'Pazar' };
    openSheet(`
      <h2>Haftalık program</h2>
      ${p.length ? days.map((d) => `<div class="week-day"><h3>${names[d.n]}</h3>${d.list.length
        ? `<div class="stack">${d.list.map((b) => `<div class="item block" data-wb="${esc(b.id)}"><div class="time">${esc(b.saat || '')}</div>
            <div class="body"><div class="title">${esc(b.baslik)}<span class="badge alan">${esc(b.alan)}</span></div>
            <div class="meta">${esc([b.sure_dk ? b.sure_dk + ' dk' : '', daysLabel(b.gunler)].filter(Boolean).join(' · '))}</div></div></div>`).join('')}</div>`
        : '<div class="muted small">Boş</div>'}</div>`).join('')
        : '<p class="muted">Henüz program yok. Sohbette "Programımı hazırla" de, Vexa senin için hazırlasın. Ya da kendin ekle.</p>'}
      <div class="row" style="margin-top:16px">
        <button type="button" class="btn ghost grow" id="close">Kapat</button>
        <button type="button" class="btn primary grow" id="add-block">+ Blok ekle</button>
      </div>`, (body) => {
      $('#close', body).onclick = closeSheet;
      $('#add-block', body).onclick = () => blockSheet({});
      $$('[data-wb]', body).forEach((el) => { el.onclick = () => blockSheet(p.find((b) => b.id === el.dataset.wb), null); });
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

  // ================= INSTAGRAM =================
  const IG_TABS = [
    ['lost', 'Bırakanlar'], ['not_back', 'Geri takip etmeyen'], ['gained', 'Yeni gelenler'],
    ['fans', 'Hayranlar'], ['pending', 'Gönderilen istek'], ['received', 'Gelen istek'],
  ];
  let igTab = 'lost';

  async function renderInsta() {
    view.innerHTML = '<div class="empty">Yükleniyor…</div>';
    try {
      const d = await api('instagram');
      if (current === 'insta') drawInsta(d);
    } catch (e) { view.innerHTML = `<div class="empty">${esc(e.message)}</div>`; }
  }

  /** Dosyadan ne okunduğunu ve şüpheli durumları gösterir. */
  function igDiag(d) {
    const g = d.diag;
    if (!g) return '';
    const day = (ts) => { const x = new Date(ts * 1000); return x.getDate() + ' ' + MONTHS[x.getMonth()] + ' ' + x.getFullYear(); };
    const row = (k, label) => g[k] ? `<li>${label}: <b>${g[k].kayit - g[k].atlanan}</b> kişi${g[k].en_eski ? ', en eskisi ' + day(g[k].en_eski) : ''}${g[k].atlanan ? ` <span class="warn-text">(${g[k].atlanan} kayıt okunamadı)</span>` : ''}</li>` : `<li>${label}: <span class="warn-text">dosyada yok</span></li>`;
    const warns = [];
    const f = g.followers, w = g.following;
    if (f && w && f.en_eski && w.en_eski && f.en_eski - w.en_eski > 180 * 86400) {
      warns.push(`Takipçi listesi ${day(f.en_eski)} tarihinden başlıyor ama takip listen ${day(w.en_eski)} tarihine kadar gidiyor. Dosya büyük ihtimalle kısıtlı bir tarih aralığıyla indirildi.`);
    }
    if (d.counts.following && d.lists.not_back.length > d.counts.following * 0.6) {
      warns.push(`Geri takip etmeyen sayısı çok yüksek görünüyor. Instagram profilinde kaç takipçin yazıyor? ${d.counts.followers} kişiden çok fazlaysa dosya eksik indirilmiş demektir.`);
    }
    return `<details class="card howto"${warns.length ? ' open' : ''}>
      <summary>${warns.length ? '⚠️ Sonuç eksik olabilir' : 'Dosyadan okunanlar'}</summary>
      <ul class="diag">${row('followers', 'Takipçiler')}${row('following', 'Takip ettiklerin')}</ul>
      ${warns.map((x) => `<p class="warn-text">${esc(x)}</p>`).join('')}
      ${warns.length ? '<p class="muted small">Çözüm: Instagram\'dan veriyi tekrar iste ve <b>Tarih aralığı: Tüm zamanlar</b>, <b>Biçim: JSON</b> seç. Gelen yeni dosyayı buraya yükle.</p>' : ''}
    </details>`;
  }

  function drawInsta(d) {
    const fmt = (iso) => { const x = new Date(iso); return x.getDate() + ' ' + MONTHS[x.getMonth()] + ' ' + String(x.getHours()).padStart(2, '0') + ':' + String(x.getMinutes()).padStart(2, '0'); };
    const upload = `
      <form class="card form" id="ig-form">
        <div class="muted small">Instagram veri dosyası (.zip veya .json)</div>
        <div class="file-pick">
          <span class="btn">Dosya seç</span>
          <span class="file-name" id="ig-name">Seçilmedi</span>
          <input type="file" id="ig-file" aria-label="Instagram veri dosyası seç">
        </div>
        ${d.has ? '<label class="check"><input type="checkbox" name="replace"> Eski yüklemeleri sil, sadece bu dosyayı kullan</label>' : ''}
        <button class="btn primary" type="submit">Yükle ve karşılaştır</button>
      </form>`;
    const uploads = (d.uploads || []).length ? `
      <div class="card">
        <div class="row" style="justify-content:space-between"><div class="sub-title">Yüklemeler</div><button type="button" class="btn small danger" id="ig-reset">Tümünü sil</button></div>
        <div class="ig-uploads">${d.uploads.map((u, i) => `
          <div class="ig-up"><span class="grow"><b>${esc(fmt(u.at))}</b>${i === 0 ? ' <span class="badge">son</span>' : ''}<small>${u.followers} takipçi · ${u.following} takip${u.partial ? ' · tek liste' : ''}</small></span>
          <button type="button" class="btn small" data-del-at="${esc(u.at)}" aria-label="Bu yüklemeyi sil">Sil</button></div>`).join('')}</div>
        <p class="muted small" style="margin:8px 0 0">"Bırakanlar" son iki yükleme karşılaştırılarak bulunur. Eksik ya da hatalı bir yüklemeyi silersen karşılaştırma kalanlara göre yeniden yapılır.</p>
      </div>` : '';
    const howto = `
      <details class="card howto"${d.has ? '' : ' open'}>
        <summary>Instagram verisini nasıl indiririm?</summary>
        <ol>
          <li>Instagram'da profil → ☰ menü → <strong>Hesaplar Merkezi</strong>.</li>
          <li><strong>Bilgilerin ve izinlerin</strong> → <strong>Bilgilerini indir</strong>.</li>
          <li><strong>Bilgileri indir veya aktar</strong> → hesabını seç → <strong>Bazı bilgilerin</strong>.</li>
          <li>Listeden sadece <strong>Takipçiler ve takip edilenler</strong>'i işaretle.</li>
          <li><strong>Cihaza indir</strong> → tarih aralığı <strong>Tüm zamanlar</strong>, biçim <strong>JSON</strong> → <strong>Dosyaları oluştur</strong>.</li>
          <li>Instagram hazır olunca bildirim gönderir (birkaç dakika ile birkaç saat). Zip'i indir, <strong>Dosyalar</strong>'a kaydet ve buradan yükle.</li>
        </ol>
        <p class="muted small">Vexa Instagram'a bağlanmaz ve şifreni istemez. Sadece senin indirdiğin dosyayı okur. "Bırakanlar" listesi için ikinci yüklemeden itibaren karşılaştırma yapılır; haftada bir yüklemen yeterli.</p>
      </details>`;

    if (!d.has) {
      view.innerHTML = `<div class="stack">${howto}${upload}</div>`;
    } else {
      const L = d.lists;
      const count = (k) => (L[k] === null ? '–' : L[k].length);
      if (L[igTab] === null) igTab = 'not_back';
      view.innerHTML = `<div class="stack">
        <div class="card">
          <div class="ig-stats">
            <div><b>${d.counts.followers}</b><span>Takipçi</span></div>
            <div><b>${d.counts.following}</b><span>Takip</span></div>
            <div><b>${count('lost')}</b><span>Bıraktı</span></div>
            <div><b>${count('not_back')}</b><span>Geri takip etmiyor</span></div>
          </div>
          <p class="muted small" style="margin:10px 0 0">Son yükleme: ${esc(fmt(d.at))}${d.prev_at ? ' · Karşılaştırılan: ' + esc(fmt(d.prev_at)) : ' · İlk yükleme, "Bırakanlar" bir sonraki yüklemede çıkar'}${d.partial ? ' · Dosyada tek liste vardı, eksik liste önceki yüklemeden alındı' : ''}</p>
        </div>
        ${igDiag(d)}
        <div class="ig-tabs">${IG_TABS.map(([k, l]) => `<button data-k="${k}" class="${k === igTab ? 'on' : ''}">${l} <small>${count(k)}</small></button>`).join('')}</div>
        <div class="card ig-list" id="ig-list"></div>
        ${upload}
        ${uploads}
        ${howto}
      </div>`;
      const drawList = () => {
        const list = L[igTab];
        $('#ig-list').innerHTML = list === null
          ? '<div class="empty">Bu liste için iki yükleme gerekiyor. Birkaç gün sonra yeni veriyi yükle.</div>'
          : list.length
            ? list.map((u) => `<a class="ig-user" href="https://www.instagram.com/${encodeURIComponent(u)}/" target="_blank" rel="noopener">@${esc(u)}<span>Profili aç ›</span></a>`).join('')
            : '<div class="empty">Bu listede kimse yok.</div>';
      };
      $$('.ig-tabs button').forEach((b) => { b.onclick = () => { igTab = b.dataset.k; $$('.ig-tabs button').forEach((x) => x.classList.toggle('on', x === b)); drawList(); }; });
      drawList();
    }

    $$('[data-del-at]').forEach((b) => { b.onclick = () => {
      if (!confirm('Bu yükleme silinsin mi?')) return;
      busy(b, async () => { const nd = await api('instagram.delete', { at: b.dataset.delAt }); toast('Yükleme silindi.'); drawInsta(nd); });
    }; });
    if ($('#ig-reset')) $('#ig-reset').onclick = (e) => {
      if (!confirm('Bütün Instagram yüklemeleri silinsin mi? Baştan başlarsın.')) return;
      busy(e.target, async () => { const nd = await api('instagram.reset'); toast('Bütün yüklemeler silindi.'); drawInsta(nd); });
    };
    const fi = $('#ig-file');
    fi.addEventListener('change', () => { $('#ig-name').textContent = fi.files[0] ? fi.files[0].name : 'Seçilmedi'; });
    $('#ig-form').addEventListener('submit', (e) => {
      e.preventDefault();
      const f = fi.files[0];
      if (!f) { toast('Önce Instagram dosyasını seç.', true); return; }
      const fd = new FormData();
      fd.append('file', f);
      const rep = e.target.replace;
      if (rep && rep.checked) {
        if (!confirm('Eski yüklemeler silinsin ve sadece bu dosya kullanılsın mı?')) return;
        fd.append('replace', '1');
      }
      busy($('button[type=submit]', e.target), async () => {
        const nd = await api('instagram.import', fd);
        toast('Yüklendi ve karşılaştırıldı.');
        igTab = nd.lists && nd.lists.lost !== null ? 'lost' : 'not_back';
        drawInsta(nd);
      });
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
  let settingsSec = null; // açık ayar bölümü (null = menü)

  async function renderSettings() {
    view.innerHTML = '<div class="empty">Yükleniyor…</div>';
    try {
      const s = await api('settings');
      if (current === 'settings') drawSettings(s);
    } catch (e) { view.innerHTML = `<div class="empty">${esc(e.message)}</div>`; }
  }

  function drawSettings(s) {
    const ago = (iso) => { const m = Math.round((Date.now() - new Date(iso).getTime()) / 60000); return m < 1 ? 'az önce' : m < 60 ? m + ' dk önce' : m < 1440 ? Math.round(m / 60) + ' saat önce' : Math.round(m / 1440) + ' gün önce'; };
    const cronAgeMin = s.cron.last_url_run ? (Date.now() - new Date(s.cron.last_url_run).getTime()) / 60000 : null;
    const cronClass = cronAgeMin === null ? 'warn' : cronAgeMin > 30 ? 'bad' : 'ok';
    const cronText = cronAgeMin === null
      ? 'Cron henüz kurulmadı: sunucu bu linki hiç çağırmadı.'
      : (cronAgeMin > 30 ? '✕ Cron ' : '✓ Cron çalışıyor. ') + 'Sunucu en son ' + ago(s.cron.last_url_run) + ' çağırdı' + (s.cron.last_result ? ' (' + s.cron.last_result + ')' : '') + '.';
    const cronCmd = 'curl -s "' + s.cron.url + '" > /dev/null 2>&1';
    const cronCmdWget = 'wget -q -O /dev/null "' + s.cron.url + '"';
    const byId = (id) => s.providers.find((x) => x.id === id);
    const chain = s.chain.filter((id) => byId(id));
    let selected = chain[0] || 'gemini';
    const devCount = s.push.devices.length;
    const cronOk = cronClass === 'ok';
    const MENU = [
      ['ai', 'Yapay zekâ', chain.length ? chain.map((id) => byId(id).ad).join(' → ') : 'Henüz eklenmedi', chain.length ? 'ok' : 'bad',
        '<path d="M12 3v3M12 18v3M3 12h3M18 12h3"/><rect x="7" y="7" width="10" height="10" rx="2"/>'],
      ['bildirim', 'Bildirimler ve cron', `${devCount ? devCount + ' cihazda açık' : 'Bildirim kapalı'} · Cron ${cronOk ? 'çalışıyor' : cronClass === 'bad' ? 'durdu' : 'kurulmadı'}`,
        devCount && cronOk ? 'ok' : cronClass === 'bad' ? 'bad' : 'warn',
        '<path d="M6 16V11a6 6 0 0 1 12 0v5l2 2H4zM10 20a2 2 0 0 0 4 0"/>'],
      ['ofis', 'Sanal Ofis', s.ofis.key_set ? 'Bağlı (anahtar kayıtlı)' : 'Bağlanmadı', s.ofis.key_set ? 'ok' : 'off',
        '<path d="M3 21V8l9-5 9 5v13M9 21v-6h6v6"/>'],
      ['profil', 'Profil ve güvenlik', `${s.owner_name} · ${s.timezone}`, 'off',
        '<circle cx="12" cy="8" r="4"/><path d="M4 21c1-4 4-6 8-6s7 2 8 6"/>'],
      ['guncelleme', 'Güncelleme', `Sürüm ${s.version}` + (s.backups ? ` · ${s.backups} yedek` : ''), 'off',
        '<path d="M12 4v11M7 10l5 5 5-5M5 20h14"/>'],
      ['diger', 'Diğer', 'Tanışma, sohbet geçmişi', 'off',
        '<circle cx="5" cy="12" r="1.5"/><circle cx="12" cy="12" r="1.5"/><circle cx="19" cy="12" r="1.5"/>'],
    ];
    const sec = (id, body) => `<section class="set-sec" data-sec="${id}" hidden>
        <button type="button" class="set-back" data-back>‹ Ayarlar</button>${body}</section>`;

    view.innerHTML = `<div>
      <nav class="set-menu" id="set-menu">
        <div class="card set-list">${MENU.map(([id, title, sub, dot, icon]) => `
          <button type="button" class="set-row" data-open="${id}">
            <svg viewBox="0 0 24 24">${icon}</svg>
            <span class="grow"><b>${title}</b><small><i class="dot ${dot}"></i>${esc(sub)}</small></span>
            <span class="chev">›</span>
          </button>`).join('')}
        </div>
        <button class="btn danger block" id="logout" style="margin-top:14px">Çıkış yap</button>
        <p class="muted small" style="text-align:center;margin-top:18px">Vexa Asistan ${esc(s.version)}</p>
      </nav>

      ${sec('ai', `
      <div class="card stack">
        <div class="sub-title">Kullanılan yapay zekâlar</div>
        <p class="muted small" style="margin:0">Vexa önce 1. sıradakini kullanır. O hata verirse ya da hakkı biterse sıradakine geçer. İki veya daha fazlası varsa sohbette "Tartıştır" düğmesi çıkar.</p>
        <div class="chain">${chain.length ? chain.map((id, i) => `
          <div class="chain-row" data-id="${id}">
            <span class="n">${i + 1}</span>
            <span class="grow">${esc(byId(id).ad)} <small>${esc(byId(id).model || 'model seçilmedi')}</small></span>
            ${i > 0 ? '<button class="btn small" data-up aria-label="Yukarı taşı">↑</button>' : ''}
            <button class="btn small" data-rm aria-label="Listeden çıkar">✕</button>
          </div>`).join('') : '<div class="muted small">Henüz yapay zekâ eklenmedi. Aşağıdan ekle.</div>'}</div>
      </div>
      <div class="card form" id="ai-card" style="margin-top:12px">
        <div class="sub-title">Ekle / düzenle</div>
        <label>Sağlayıcı
          <select name="provider">${s.providers.map((p) => `<option value="${p.id}">${esc(p.ad)}${chain.includes(p.id) ? ' (listede)' : p.key_set ? ' ✓' : ''}</option>`).join('')}</select>
        </label>
        <div id="ai-fields"></div>
      </div>`)}

      ${sec('bildirim', `
      <div class="card form" id="cron-card">
        <div class="sub-title">Cron durumu</div>
        <div class="cron-state ${cronClass}">${cronText}</div>
        <div class="row">
          <button type="button" class="btn primary grow" id="cron-check">Cron çalışıyor mu? Kontrol et</button>
          <button type="button" class="btn grow" id="cron-test">Linki şimdi test et</button>
        </div>
        <p class="muted small" style="margin:0"><b>Kontrol et:</b> sunucunun cron'u linki en son ne zaman çağırdı, onu gösterir. <b>Linki test et:</b> linki şimdi senin yerine çağırır, link ve hatırlatmalar çalışıyor mu görürsün.</p>
        <pre class="cron-out" id="cron-out" hidden></pre>
      </div>

      <div class="card form" style="margin-top:12px">
        <div class="sub-title">Cron kurulumu (DirectAdmin)</div>
        <ol class="steps">
          <li>Aşağıdaki komutu <b>Kopyala</b>.</li>
          <li>DirectAdmin → <b>Gelişmiş Özellikler → Cron Jobs</b>.</li>
          <li>Dakika <code>*/5</code>, Saat <code>*</code>, Gün <code>*</code>, Ay <code>*</code>, Haftanın günü <code>*</code>.</li>
          <li>Komut alanına yapıştır, <b>Ekle</b>.</li>
          <li>5–10 dk sonra buraya dönüp <b>Kontrol et</b>'e bas.</li>
        </ol>
        <label>Cron komutu
          <div class="row"><input class="grow" type="text" readonly value="${esc(cronCmd)}" id="cron-cmd"><button type="button" class="btn small" data-copy="cron-cmd">Kopyala</button></div>
        </label>
        <label>curl çalışmazsa bu komut
          <div class="row"><input class="grow" type="text" readonly value="${esc(cronCmdWget)}" id="cron-cmd2"><button type="button" class="btn small" data-copy="cron-cmd2">Kopyala</button></div>
        </label>
        <label>Sadece link
          <div class="row"><input class="grow" type="text" readonly value="${esc(s.cron.url)}" id="cron-url"><button type="button" class="btn small" data-copy="cron-url">Kopyala</button></div>
        </label>
        <button type="button" class="btn ghost small" id="cron-regen">Linki yenile (eskisi çalışmaz olur)</button>
      </div>

      <div class="card form" id="push-card" style="margin-top:12px">
        <div class="sub-title">Bu cihaz</div>
        <div id="push-device" class="muted small">Kontrol ediliyor…</div>
        <div class="row">
          <button type="button" class="btn primary grow" id="push-on" hidden>Bildirimleri aç</button>
          <button type="button" class="btn grow" id="push-off" hidden>Bu cihazda kapat</button>
          <button type="button" class="btn grow" id="push-test">Test bildirimi gönder</button>
        </div>
        <div class="muted small">Bildirim açık cihazlar: ${devCount ? s.push.devices.map((d) => esc(d.cihaz)).join(', ') : 'yok'}</div>
      </div>

      <form class="card form" id="notify-form" style="margin-top:12px">
        <div class="sub-title">Hatırlatma ayarları</div>
        <div class="row">
          <label class="grow">Saatli işleri hatırlat
            <select name="once_dk">${s.leads.map((m) => `<option value="${m}"${m === s.bildirim.once_dk ? ' selected' : ''}>${m === 0 ? 'Tam saatinde' : m + ' dk önce'}</option>`).join('')}</select>
          </label>
          <label class="grow">Akşam kontrolü<input type="time" name="aksam" value="${esc(s.bildirim.aksam)}"></label>
        </div>
        <p class="muted small" style="margin:0">Akşam kontrolü: o saatte sonucu bildirilmemiş iş varsa "Günü kapatalım mı?" bildirimi gelir. Kapatmak için saati sil.</p>
        <button class="btn" type="submit">Kaydet</button>
      </form>`)}

      ${sec('ofis', `
      <form class="card form" id="ofis-form">
        <p class="muted small" style="margin:0">Vexa'nın ajanlarını Sanal Ofis'te göstermek için ofisin verdiği okuma anahtarını gir. Anahtar sunucuda public_html dışında, bu projeye özel bir dosyada saklanır.</p>
        <label>Sanal Ofis okuma anahtarı<input type="password" name="key" autocomplete="off" placeholder="${s.ofis.key_set ? 'Kayıtlı ✓ (değiştirmek için yenisini yaz)' : 'ofis_…'}"></label>
        <button class="btn primary" type="submit">Anahtarı kaydet</button>
        <div class="muted small">Ofiste Ayarlar → Bağlantı'daki proje kartına bu adresi yaz:</div>
        <div class="row"><input class="grow" type="text" readonly value="${esc(s.ofis.url)}" id="ofis-url"><button type="button" class="btn small" id="copy-url">Kopyala</button></div>
        ${s.ofis.key_set ? '<button type="button" class="btn ghost small" id="ofis-del">Anahtarı sil (bağlantıyı kes)</button>' : '<p class="muted small" style="margin:0">Adres, anahtar kaydedilince çalışmaya başlar.</p>'}
      </form>`)}

      ${sec('profil', `
      <form class="card form" id="profile-form">
        <div class="sub-title">Profil</div>
        <label>Sana nasıl hitap etsin?<input type="text" name="owner_name" maxlength="40" value="${esc(s.owner_name)}"></label>
        <label>Saat dilimi<select name="timezone">${s.timezones.map((z) => `<option${z === s.timezone ? ' selected' : ''}>${esc(z)}</option>`).join('')}</select></label>
        <button class="btn primary" type="submit">Kaydet</button>
      </form>
      <form class="card form" id="pw-form" style="margin-top:12px">
        <div class="sub-title">Şifre</div>
        <label>Mevcut şifre<input type="password" name="current" autocomplete="current-password" required></label>
        <label>Yeni şifre<input type="password" name="new" minlength="6" autocomplete="new-password" required></label>
        <button class="btn" type="submit">Şifreyi değiştir</button>
      </form>`)}

      ${sec('guncelleme', `
      <form class="card form" id="update-form">
        <div>Kurulu sürüm: <strong>${esc(s.version)}</strong></div>
        ${s.zip ? `
          <div class="muted small">Güncelleme dosyası (.zip)</div>
          <div class="file-pick">
            <span class="btn">Dosya seç</span>
            <span class="file-name" id="file-name">Seçilmedi</span>
            <input type="file" name="file" id="upd-file" aria-label="Güncelleme dosyası seç">
          </div>
          <label>Şifren<input type="password" name="password" autocomplete="current-password" required></label>
          <p class="muted small">Güncellemeden önce otomatik yedek alınır. Verilerin (data klasörü) değişmez. Sunucunun yükleme sınırı: ${esc(s.upload_limit)}.</p>
          <button class="btn primary" type="submit">Güncellemeyi yükle</button>
          ${s.backups ? '<button class="btn" type="button" id="rollback">Son yedeğe geri dön</button>' : ''}`
        : '<p class="error">Sunucuda PHP zip eklentisi kapalı. Hosting panelinden açılırsa uygulama içinden güncelleme yapılabilir.</p>'}
      </form>`)}

      ${sec('diger', `
      <div class="card stack">
        <button class="btn" id="restart-onboarding">Tanışmayı yeniden başlat</button>
        <button class="btn" id="clear-chat">Sohbet geçmişini temizle</button>
      </div>`)}
    </div>`;

    // Menü ↔ bölüm geçişi
    const openSec = (id) => {
      settingsSec = id;
      $('#set-menu').hidden = !!id;
      $$('.set-sec').forEach((x) => { x.hidden = x.dataset.sec !== id; });
      $('#view-title').textContent = id ? MENU.find((m) => m[0] === id)[1] : 'Ayarlar';
      view.scrollTop = 0;
    };
    $$('[data-open]').forEach((b) => { b.onclick = () => openSec(b.dataset.open); });
    $$('[data-back]').forEach((b) => { b.onclick = () => openSec(null); });
    openSec(settingsSec && MENU.some((m) => m[0] === settingsSec) ? settingsSec : null);

    // Sıralama: yukarı taşı / listeden çıkar
    const saveChain = (ids) => busy(null, async () => { Object.assign(s, await api('ai.chain', { chain: ids })); drawSettings(s); });
    $$('.chain-row').forEach((row) => {
      const id = row.dataset.id;
      const i = chain.indexOf(id);
      const up = $('[data-up]', row);
      if (up) up.onclick = () => { const c = chain.slice(); [c[i - 1], c[i]] = [c[i], c[i - 1]]; saveChain(c); };
      $('[data-rm]', row).onclick = () => saveChain(chain.filter((x) => x !== id));
    });

    const providerSel = $('select[name=provider]');
    providerSel.value = selected;
    const drawAi = () => {
      selected = providerSel.value;
      const p = byId(selected);
      const inChain = chain.includes(selected);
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
            <button type="button" class="btn primary grow" id="save-ai">${inChain ? 'Kaydet' : 'Kaydet ve listeye ekle'}</button>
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
      const save = async (use = false) => { const ns = await api('settings.save', Object.assign(collect(), use ? { use: 1 } : {})); Object.assign(s, ns); };
      $('#save-ai').onclick = (e) => busy(e.target, async () => {
        await save(true);
        if (!byId(selected).key_set) { toast('Kaydedildi, ama listeye eklemek için API anahtarı gerekiyor.', true); return; }
        toast(inChain ? 'Kaydedildi.' : p.ad + ' listeye eklendi.');
        drawSettings(s);
      });
      $('#test-ai').onclick = (e) => busy(e.target, async () => {
        await save();
        e.target.textContent = 'Test ediliyor…';
        try {
          const r = await api('ai.test', { provider: selected });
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

    // ---------- Bildirimler ----------
    const pushSupported = 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
    const standalone = matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
    const isIOS = /iPhone|iPad|iPod/.test(navigator.userAgent);
    const devEl = $('#push-device');
    const b64ToBytes = (b64) => {
      const pad = '='.repeat((4 - (b64.length % 4)) % 4);
      const raw = atob((b64 + pad).replace(/-/g, '+').replace(/_/g, '/'));
      return Uint8Array.from(raw, (c) => c.charCodeAt(0));
    };
    const refreshPush = async () => {
      if (!s.push.supported) { devEl.textContent = 'Sunucudaki PHP bildirim şifrelemesini desteklemiyor.'; return; }
      if (!pushSupported) {
        devEl.innerHTML = isIOS && !standalone
          ? 'iPhone\'da bildirim için Vexa\'yı <strong>ana ekrandaki simgesinden</strong> açmalısın (iOS 16.4 veya üstü).'
          : 'Bu tarayıcı bildirimleri desteklemiyor.';
        return;
      }
      if (location.protocol !== 'https:' && location.hostname !== 'localhost' && location.hostname !== '127.0.0.1') {
        devEl.textContent = 'Bildirimler için site HTTPS ile açılmalı.'; return;
      }
      const reg = await navigator.serviceWorker.ready;
      const sub = await reg.pushManager.getSubscription();
      if (Notification.permission === 'denied') {
        devEl.innerHTML = 'Bu cihazda bildirim izni <strong>reddedilmiş</strong>. iPhone: Ayarlar → Bildirimler → Vexa → İzin ver.';
      } else {
        devEl.innerHTML = sub ? 'Bu cihazda bildirimler <strong>açık ✓</strong>' : 'Bu cihazda bildirimler kapalı.';
      }
      $('#push-on').hidden = !!sub || Notification.permission === 'denied';
      $('#push-off').hidden = !sub;
    };
    refreshPush().catch((e) => { devEl.textContent = e.message; });

    $('#push-on').onclick = (e) => busy(e.target, async () => {
      // İzin isteği doğrudan dokunuşla yapılmalı (iPhone şartı).
      const perm = await Notification.requestPermission();
      if (perm !== 'granted') { toast('Bildirim izni verilmedi.', true); await refreshPush(); return; }
      const { public: key } = await api('push.key');
      const reg = await navigator.serviceWorker.ready;
      const sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: b64ToBytes(key) });
      await api('push.subscribe', { sub: sub.toJSON(), app_url: location.origin + location.pathname });
      toast('Bildirimler açıldı. Şimdi "Test bildirimi gönder"i dene.');
      Object.assign(s, await api('settings'));
      drawSettings(s);
    });
    $('#push-off').onclick = (e) => busy(e.target, async () => {
      const reg = await navigator.serviceWorker.ready;
      const sub = await reg.pushManager.getSubscription();
      if (sub) { await api('push.unsubscribe', { endpoint: sub.endpoint }); await sub.unsubscribe(); }
      toast('Bu cihazda bildirimler kapatıldı.');
      Object.assign(s, await api('settings'));
      drawSettings(s);
    });
    $('#push-test').onclick = (e) => busy(e.target, async () => {
      const r = await api('push.test');
      toast(r.sent ? `Gönderildi (${r.sent} cihaz). Birkaç saniye içinde gelmeli.` : 'Gönderilemedi: ' + (r.errors.join(' · ') || 'süresi dolmuş abonelik silindi, bildirimleri tekrar aç.'), !r.sent);
    });
    $('#notify-form').addEventListener('submit', (e) => {
      e.preventDefault();
      busy($('button', e.target), async () => {
        Object.assign(s, await api('notify.save', { once_dk: e.target.once_dk.value, aksam: e.target.aksam.value }));
        toast('Bildirim ayarları kaydedildi.');
      });
    });

    // ---------- Cron ----------
    $$('[data-copy]').forEach((b) => {
      b.onclick = async () => {
        const inp = $('#' + b.dataset.copy);
        try { await navigator.clipboard.writeText(inp.value); toast('Kopyalandı.'); }
        catch { inp.select(); toast('Seçtim, kopyalayabilirsin.'); }
      };
    });
    $('#cron-check').onclick = (e) => busy(e.target, async () => {
      Object.assign(s, await api('settings'));
      const st = s.cron;
      const out = $('#cron-out');
      out.hidden = false;
      if (!st.last_url_run) {
        out.textContent = '✕ Sunucunun cron\'u bu linki henüz hiç çağırmadı.\n\nDirectAdmin\'de cron eklediysen 5–10 dakika bekleyip tekrar kontrol et. Hâlâ böyleyse komutun ve "*/5" ayarının doğru girildiğini kontrol et ya da "curl çalışmazsa bu komut" satırını dene.';
      } else {
        const min = Math.round((Date.now() - new Date(st.last_url_run).getTime()) / 60000);
        out.textContent = (min <= 10 ? '✓ Cron çalışıyor.' : min <= 30 ? '! Cron gecikiyor.' : '✕ Cron durmuş görünüyor.')
          + `\nSunucu linki en son ${min < 1 ? 'az önce' : min + ' dakika önce'} çağırdı.`
          + (st.last_result ? `\nO çalışmada: ${st.last_result}.` : '')
          + (min > 10 ? '\n\n5 dakikada bir çağrılması gerekiyor. DirectAdmin\'deki cron ayarını kontrol et.' : '');
      }
      const box = $('.cron-state');
      const age = s.cron.last_url_run ? (Date.now() - new Date(s.cron.last_url_run).getTime()) / 60000 : null;
      box.className = 'cron-state ' + (age === null ? 'warn' : age > 30 ? 'bad' : 'ok');
      box.textContent = age === null ? 'Cron henüz kurulmadı: sunucu bu linki hiç çağırmadı.'
        : (age > 30 ? '✕ Cron ' : '✓ Cron çalışıyor. ') + 'Sunucu en son ' + ago(s.cron.last_url_run) + ' çağırdı' + (s.cron.last_result ? ' (' + s.cron.last_result + ')' : '') + '.';
    });
    $('#cron-test').onclick = (e) => busy(e.target, async () => {
      const out = $('#cron-out');
      let res, json;
      try {
        res = await fetch(s.cron.url + '&kaynak=test', { credentials: 'omit', cache: 'no-store' });
        json = await res.json();
      } catch {
        throw new Error('Cron linkine ulaşılamadı.');
      }
      out.hidden = false;
      if (!res.ok || !json.ok) { out.textContent = 'Hata: ' + (json.hata || res.status); return; }
      const lines = [`✓ Link çalışıyor (${json.zaman})`, `Bildirim açık cihaz: ${json.cihaz}`,
        `Gönderilen hatırlatma: ${json.hatirlatma.length}` + (json.hatirlatma.length ? ' (' + json.hatirlatma.map((h) => h.saat + ' ' + h.baslik).join(', ') + ')' : ''),
        `Akşam kontrolü: ${json.aksam || 'zamanı değil'}`];
      if (json.ozet) lines.push('Günlük özet: ' + json.ozet);
      if (json.not) lines.push(json.not);
      if (json.hatalar && json.hatalar.length) lines.push('Hatalar: ' + json.hatalar.join(' · '));
      lines.push('\nNot: Bu test elle yapıldı, "Cron durumu" kutusunu değiştirmez. Sunucunun cron\'u çalışıyor mu görmek için "Kontrol et"e bas.');
      out.textContent = lines.filter(Boolean).join('\n');
    });
    $('#cron-regen').onclick = (e) => {
      if (!confirm('Cron linki yenilensin mi? DirectAdmin\'deki komutu da yenisiyle değiştirmen gerekir.')) return;
      busy(e.target, async () => { Object.assign(s, await api('cron.regen')); drawSettings(s); toast('Yeni link oluşturuldu.'); });
    };

    $('#ofis-form').addEventListener('submit', (e) => {
      e.preventDefault();
      const key = e.target.key.value.trim();
      if (!key) { toast('Anahtarı yapıştır.', true); return; }
      busy($('button[type=submit]', e.target), async () => { Object.assign(s, await api('ofis.key.save', { key })); toast('Anahtar kaydedildi. Adresi ofise yazabilirsin.'); drawSettings(s); });
    });
    if ($('#copy-url')) $('#copy-url').onclick = async () => {
      const inp = $('#ofis-url');
      try { await navigator.clipboard.writeText(inp.value); toast('Adres kopyalandı.'); }
      catch { inp.select(); toast('Adresi seçtim, kopyalayabilirsin.'); }
    };
    if ($('#ofis-del')) $('#ofis-del').onclick = (e) => {
      if (!confirm('Sanal Ofis anahtarı silinsin mi? Ofis artık Vexa\'yı okuyamaz.')) return;
      busy(e.target, async () => { Object.assign(s, await api('ofis.key.delete')); drawSettings(s); });
    };

    $('#restart-onboarding').onclick = (e) => {
      if (!confirm('Vexa seni tekrar tanımak için sorular sorsun mu? Hafızadaki bilgiler silinmez.')) return;
      busy(e.target, async () => { await api('onboarding.restart'); toast('Tamam. Sohbete geçip "Tanışalım" de.'); });
    };

    $('#profile-form').addEventListener('submit', (e) => {
      e.preventDefault();
      busy($('button', e.target), async () => {
        Object.assign(s, await api('settings.save', { owner_name: e.target.owner_name.value, timezone: e.target.timezone.value }));
        app.dataset.name = s.owner_name;
        toast('Profil kaydedildi.');
      });
    });

    const uf = $('#update-form');
    const fileInput = $('#upd-file');
    if (fileInput) fileInput.addEventListener('change', () => {
      const f = fileInput.files[0];
      $('#file-name').textContent = f ? f.name : 'Seçilmedi';
    });
    uf.addEventListener('submit', (e) => {
      e.preventDefault();
      if (!fileInput) return;
      const f = fileInput.files[0];
      if (!f) { toast('Önce güncelleme dosyasını seç.', true); return; }
      if (!/\.zip$/i.test(f.name)) { toast('Seçilen dosya .zip değil: ' + f.name, true); return; }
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
