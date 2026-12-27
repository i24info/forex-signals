/* Forex admin page logic (external file: the site CSP script-src 'self' blocks inline scripts).
   Strategy «Повернення до середнього на кросах». Every block is re-rendered on each 30 s poll. */
(function(){
  var ENDPOINT = '/admin/forex_monitor.php';
  function $(id){ return document.getElementById(id); }
  function set(id, txt){ var e = $(id); if (e) e.textContent = txt; }
  function esc(s){ return String(s == null ? '' : s).replace(/[&<>"']/g, function(c){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
  function num(v, d){ if (v == null || isNaN(v)) return '—'; var s = Math.abs(v).toFixed(d); if (parseFloat(s) === 0) return (0).toFixed(d); return (v > 0 ? '+' : '−') + s; }
  function fx(v, d){ if (v == null || isNaN(v)) return '—'; return Number(v).toFixed(d); }
  function px(pair, v){ if (v == null) return '—'; return Number(v).toFixed(5); }
  function cls(v){ return v > 0 ? 'fx-pos' : (v < 0 ? 'fx-neg' : ''); }
  function kyiv(iso, sec){ if (!iso) return '—'; try { var o = {timeZone:'Europe/Kyiv', day:'2-digit', month:'2-digit', hour:'2-digit', minute:'2-digit'}; if (sec) o.second = '2-digit'; return new Intl.DateTimeFormat('uk-UA', o).format(new Date(iso)); } catch(e){ return '—'; } }
  function dirTxt(d){ return d === 1 ? 'Купівля' : (d === -1 ? 'Продаж' : '—'); }
  function dirCls(d){ return d === 1 ? 'fx-buy' : (d === -1 ? 'fx-sell' : 'fx-flat'); }
  function body(id, html, cols){ var t = $(id); if (t && t.tBodies[0]) t.tBodies[0].innerHTML = html || '<tr><td colspan="' + cols + '" class="fx-muted">Немає записів</td></tr>'; }
  function pn(pair){ return esc(pair.slice(0,3) + '/' + pair.slice(3)); }
  function lots(u){ return u == null ? '—' : (u / 100000).toFixed(4); }
  function stCls(s){ return s === 'сигнал' ? 'fx-buy' : (s === 'в угоді' ? 'fx-buy' : 'fx-flat'); }

  function render(m){
    var open = m.open || [], t = m.totals || {}, a = m.account || {};
    var fl = 0, hasFl = false;
    open.forEach(function(o){ if (o.pnl_usd != null) { fl += o.pnl_usd; hasFl = true; } });
    var st = $('fx-bstatus');
    if (st) {
      var txt = open.length ? 'відкрито угод: ' + open.length : ((m.pending || []).length ? 'очікує входу: ' + m.pending.length : 'очікує сигналу');
      if (m.midnight_now) txt += ' · пауза біля опівночі';
      st.textContent = txt;
      st.className = 'fx-status ' + (open.length ? 'is-open' : 'is-wait');
    }
    set('fx-equity', fx(a.equity, 2) + ' USD');
    set('fx-risk', 'старт ' + fx(a.deposit, 0) + ' USD · ризик ' + fx(a.risk_pct, 1) + '% = ' + fx(a.risk_usd, 2) + ' USD · у відкритих ' + fx(a.open_risk_usd || 0, 2) + ' USD');
    set('fx-nopen', String(open.length) + ' / ' + (a.max_open || 3));
    var fe = $('fx-float'); if (fe) { fe.textContent = open.length ? 'плаваючий ' + (hasFl ? num(fl, 2) : '—') + ' USD' : 'немає відкритих'; fe.className = hasFl ? cls(fl) : ''; }
    set('fx-nclosed', String(t.trades || 0));
    var wr = t.trades ? Math.round(100 * (t.wins || 0) / t.trades) + '%' : '—';
    set('fx-wl', 'прибуткових: ' + (t.wins || 0) + ' · збиткових: ' + (t.losses || 0) + ' · вінрейт ' + wr);
    var re = $('fx-real'); if (re) { re.textContent = num(t.realized_usd || 0, 2); re.className = cls(t.realized_usd || 0); }
    set('fx-costs', 'спред −' + fx(t.spread_usd || 0, 2) + ' · своп ' + num(t.swap_usd || 0, 2));
    var n = m.news || {};
    set('fx-news', n.ok ? 'активний' : 'недоступний');
    set('fx-news-sub', n.ok ? 'оновлено ' + kyiv(n.fetched_at) + ' · подій: ' + (n.relevant_count || 0) : 'нові входи заблоковано');
    set('fx-news-src', n.source || '');
    set('fx-updated', kyiv(m.updated_at, true));
    var q = m.quotes || {};
    set('fx-quotes', q.fetched_at ? 'котирування ' + kyiv(q.fetched_at, true) : '—');
    var lc = m.last_cron_tick;
    set('fx-cron', lc && lc.at ? kyiv(lc.at, true) : '—');
    var qe = $('fx-qerr'); if (qe) { qe.hidden = !q.error; qe.textContent = q.error || ''; }

    var inTrade = {}; open.forEach(function(o){ inTrade[o.pair] = o; });
    var ticks = (m.pairs || []).map(function(p){
      var o = inTrade[p.pair];
      var arrow = o ? (o.dir === 1 ? '<em class="fx-up">▲</em>' : '<em class="fx-down">▼</em>') : '<em class="fx-flat-i">·</em>';
      var ch = o && o.pips_now != null ? ' <span class="' + cls(o.pips_now) + '">' + num(o.pips_now, 1) + '</span>' : '';
      return '<span class="fx-tick' + (o ? ' in-basket' : '') + '"><b>' + pn(p.pair) + '</b> ' + px(p.pair, p.price) + ' ' + arrow + ch + '</span>';
    }).join('');
    var tape = $('fx-tape'); if (tape) tape.innerHTML = ticks + ticks;

    body('fx-pairs', (m.pairs || []).map(function(p){
      var adxCls = p.adx_h4 == null ? '' : (p.adx_h4 < 25 ? 'fx-pos' : 'fx-neg');
      return '<tr><td>' + pn(p.pair) + '</td><td>' + px(p.pair, p.price) + '</td><td>' + px(p.pair, p.close) + '</td><td>' + px(p.pair, p.bb_low) + '</td><td>' + px(p.pair, p.bb_mid) + '</td><td>' + px(p.pair, p.bb_up) + '</td><td class="' + adxCls + '">' + fx(p.adx_h4, 1) + '</td><td>' + (p.atr == null ? '—' : fx(p.atr / 0.0001, 1)) + '</td><td><span class="fx-sig ' + stCls(p.status) + '">' + esc(p.status) + '</span></td><td class="fx-reason">' + esc(p.reason) + '</td></tr>';
    }).join(''), 10);

    body('fx-orders', open.map(function(o){
      return '<tr><td>' + o.id + '</td><td>' + pn(o.pair) + '</td><td><span class="fx-sig ' + dirCls(o.dir) + '">' + dirTxt(o.dir) + '</span></td><td>' + lots(o.units) + '</td><td>' + fx(o.risk_usd, 2) + '</td><td>' + px(o.pair, o.entry) + '</td><td>' + px(o.pair, o.sl) + '</td><td>' + px(o.pair, o.tp) + '</td><td>' + px(o.pair, o.price) + '</td><td class="' + cls(o.pips_now || 0) + '">' + num(o.pips_now, 1) + '</td><td class="' + cls(o.pnl_usd || 0) + '">' + num(o.pnl_usd, 2) + '</td><td>' + (o.bars || 0) + '/30</td><td>' + kyiv(o.opened_at) + '</td></tr>';
    }).join('') || '<tr><td colspan="13" class="fx-muted">Відкритих угод немає</td></tr>', 13);
    set('fx-pending', (m.pending || []).length ? 'очікують входу на відкритті наступної свічки: ' + m.pending.map(function(p){ return pn(p.pair) + ' ' + dirTxt(p.dir).toLowerCase(); }).join(', ') : '');

    body('fx-closed', (m.closed || []).map(function(o){
      return '<tr><td>' + o.id + '</td><td>' + pn(o.pair) + '</td><td><span class="fx-sig ' + dirCls(o.dir) + '">' + dirTxt(o.dir) + '</span></td><td>' + lots(o.units) + '</td><td>' + px(o.pair, o.entry) + '</td><td>' + px(o.pair, o.exit) + '</td><td>' + esc(o.exit_reason) + '</td><td class="' + cls(o.pips || 0) + '">' + num(o.pips, 1) + '</td><td class="' + cls(o.pnl_usd || 0) + '">' + num(o.pnl_usd, 2) + '</td><td>' + kyiv(o.opened_at) + '</td><td>' + kyiv(o.exit_at) + '</td></tr>';
    }).join('') || '<tr><td colspan="11" class="fx-muted">Закритих угод ще немає</td></tr>', 11);

    var nl = $('fx-news-list');
    if (nl) nl.innerHTML = (n.upcoming || []).length ? n.upcoming.map(function(e){ return '<li>' + kyiv(e.at) + ' · <b>' + esc(e.ccy) + '</b> · ' + esc(e.title) + ' <span class="fx-muted">(' + esc(e.kind) + ')</span></li>'; }).join('') : '<li class="fx-muted">' + (n.ok ? 'Цього тижня рішень центробанків та виходу інфляції по цих валютах у календарі більше немає' : 'Календар недоступний — нові входи заблоковано') + '</li>';
    var ev = $('fx-events');
    if (ev) ev.innerHTML = (m.events || []).length ? m.events.map(function(e){ return '<li>' + kyiv(e.at, true) + ' · ' + esc(e.text) + '</li>'; }).join('') : '<li class="fx-muted">Подій ще немає</li>';
  }


  // Strategy No. 2: A «Коридор» and B Z-score. Rendered from the same 30 s poll (payload field strat2).
  function legs(o){ var d1 = o.dir1 === 1 ? 'куп.' : 'прод.', d2 = o.dir2 === 1 ? 'куп.' : 'прод.'; return '<span class="fx-sig ' + dirCls(o.dir1) + '">' + d1 + ' ' + pn(o.sym1) + '</span> <span class="fx-sig ' + dirCls(o.dir2) + '">' + d2 + ' ' + pn(o.sym2) + '</span>'; }
  function f4(v){ return v == null ? '—' : Number(v).toFixed(4); }
  function f2(v){ return v == null ? '—' : Number(v).toFixed(2); }
  function kpis(k, x, unit){
    if (!x) return;
    set(k + '-equity', fx(x.equity, 2) + ' USD');
    set(k + '-nopen', String((x.open || []).length) + (unit || ''));
    var fe = $(k + '-float'); if (fe) { var n = (x.open || []).length; fe.textContent = n ? 'плаваючий ' + num(x.floating || 0, 2) + ' USD' : 'немає відкритих'; fe.className = n ? cls(x.floating || 0) : ''; }
    var t = x.totals || {};
    set(k + '-nclosed', String(t.trades || 0));
    set(k + '-wl', 'прибуткових: ' + (t.wins || 0) + ' · вінрейт ' + (t.trades ? Math.round(100 * (t.wins || 0) / t.trades) + '%' : '—'));
    var re = $(k + '-real'); if (re) { re.textContent = num(t.realized_usd || 0, 2); re.className = cls(t.realized_usd || 0); }
    set(k + '-day', 'сьогодні ' + num(x.day_realized || 0, 2) + ' USD · спред −' + fx(t.spread_usd || 0, 2));
    var st = $(k + '-status');
    if (st) {
      var txt = (x.open || []).length ? 'відкрито: ' + x.open.length : 'очікує сигналу';
      if (x.paused_today) txt += ' · пауза після 3 збитків';
      else if ((x.day_realized || 0) <= (x.daily_stop || -2) + 1e-9) txt += ' · денний стоп';
      else if (x.loss_streak) txt += ' · збитків поспіль: ' + x.loss_streak;
      st.textContent = txt;
      st.className = 'fx-status ' + ((x.open || []).length ? 'is-open' : 'is-wait');
    }
  }
  function events(id, list){ var e = $(id); if (e) e.innerHTML = (list || []).length ? list.map(function(v){ return '<li>' + kyiv(v.at, true) + ' · ' + esc(v.text) + '</li>'; }).join('') : '<li class="fx-muted">Подій ще немає</li>'; }
  function renderS2(m){
    var s2 = m.strat2;
    if (!s2 || !s2.ok) { ['s2a-status', 's2b-status'].forEach(function(id){ set(id, 'дані Стратегії №2 недоступні'); }); return; }
    var a = s2.a, b = s2.b;
    kpis('s2a', a, ' / 2');
    if (a) {
      body('s2a-pairs', (a.pairs || []).map(function(p){
        var adxCls = p.adx_h4 == null ? '' : (p.adx_h4 < 25 ? 'fx-pos' : 'fx-neg');
        return '<tr><td>' + pn(p.pair) + '</td><td>' + px(p.pair, p.price) + '</td><td>' + px(p.pair, p.bb_low) + '</td><td>' + px(p.pair, p.bb_mid) + '</td><td>' + px(p.pair, p.bb_up) + '</td><td>' + f2(p.rsi) + '</td><td class="' + adxCls + '">' + fx(p.adx_h4, 1) + '</td><td>' + (p.ema_flat == null ? '—' : (p.ema_flat ? '<span class="fx-pos">пласка</span>' : '<span class="fx-neg">рухається</span>')) + '</td><td>' + (p.session == null ? '—' : (p.session ? '<span class="fx-pos">так</span>' : '<span class="fx-muted">ні</span>')) + '</td><td><span class="fx-sig ' + stCls(p.status) + '">' + esc(p.status) + '</span></td><td class="fx-reason">' + esc(p.reason) + '</td></tr>';
      }).join(''), 11);
      body('s2a-open', (a.open || []).map(function(o){
        return '<tr><td>' + o.id + '</td><td>' + pn(o.pair) + '</td><td><span class="fx-sig ' + dirCls(o.dir) + '">' + dirTxt(o.dir) + '</span></td><td>' + esc(o.pattern) + '</td><td>0.01</td><td>' + px(o.pair, o.entry) + '</td><td>' + px(o.pair, o.sl) + '</td><td>' + px(o.pair, o.tp) + '</td><td>' + px(o.pair, o.price) + '</td><td class="' + cls(o.pips_now || 0) + '">' + num(o.pips_now, 1) + '</td><td class="' + cls(o.pnl_usd || 0) + '">' + num(o.pnl_usd, 2) + '</td><td>' + (o.bars || 0) + '/10</td><td>' + kyiv(o.opened_at) + '</td></tr>';
      }).join('') || '<tr><td colspan="13" class="fx-muted">Відкритих угод немає</td></tr>', 13);
      body('s2a-closed', (a.closed || []).map(function(o){
        return '<tr><td>' + o.id + '</td><td>' + pn(o.pair) + '</td><td><span class="fx-sig ' + dirCls(o.dir) + '">' + dirTxt(o.dir) + '</span></td><td>' + px(o.pair, o.entry) + '</td><td>' + px(o.pair, o.exit) + '</td><td>' + esc(o.exit_reason) + '</td><td class="' + cls(o.pips || 0) + '">' + num(o.pips, 1) + '</td><td class="' + cls(o.pnl_usd || 0) + '">' + num(o.pnl_usd, 2) + '</td><td>' + kyiv(o.opened_at) + '</td><td>' + kyiv(o.exit_at) + '</td></tr>';
      }).join('') || '<tr><td colspan="10" class="fx-muted">Закритих угод ще немає</td></tr>', 10);
      events('s2a-events', a.events);
    }
    kpis('s2b', b, ' / 2');
    if (b) {
      body('s2b-links', (b.links || []).map(function(l){
        var zc = l.z == null ? '' : (Math.abs(l.z) >= 2 ? 'fx-neg' : '');
        var rc = l.rho == null ? '' : (Math.abs(l.rho) >= 0.8 ? 'fx-pos' : 'fx-neg');
        return '<tr><td>' + pn(l.sym1) + ' / ' + pn(l.sym2) + '</td><td>' + px(l.sym1, l.price1) + '</td><td>' + px(l.sym2, l.price2) + '</td><td>' + f4(l.ratio) + '</td><td class="' + zc + '">' + (l.z == null ? '—' : num(l.z, 2)) + '</td><td class="' + rc + '">' + (l.rho == null ? '—' : num(l.rho, 2)) + '</td><td><span class="fx-sig ' + stCls(l.status) + '">' + esc(l.status) + '</span></td><td class="fx-reason">' + esc(l.reason) + '</td></tr>';
      }).join(''), 8);
      body('s2b-open', (b.open || []).map(function(o){
        return '<tr><td>' + o.id + '</td><td>' + pn(o.sym1) + ' / ' + pn(o.sym2) + '</td><td>' + legs(o) + '</td><td>0.01 + 0.01</td><td>' + px(o.sym1, o.entry1) + '</td><td>' + px(o.sym2, o.entry2) + '</td><td>' + num(o.entry_z, 2) + '</td><td>' + (o.z_now == null ? '—' : num(o.z_now, 2)) + '</td><td>' + (o.rho_now == null ? '—' : num(o.rho_now, 2)) + '</td><td class="' + cls(o.pnl_usd || 0) + '">' + num(o.pnl_usd, 2) + '</td><td>' + fx(o.hours, 1) + '/36</td><td>' + kyiv(o.opened_at) + '</td></tr>';
      }).join('') || '<tr><td colspan="12" class="fx-muted">Відкритих звʼязок немає</td></tr>', 12);
      body('s2b-closed', (b.closed || []).map(function(o){
        return '<tr><td>' + o.id + '</td><td>' + pn(o.sym1) + ' / ' + pn(o.sym2) + '</td><td>' + legs(o) + '</td><td>' + num(o.entry_z, 2) + '</td><td>' + (o.exit_z == null ? '—' : num(o.exit_z, 2)) + '</td><td>' + esc(o.exit_reason) + '</td><td class="' + cls(o.pnl_usd || 0) + '">' + num(o.pnl_usd, 2) + '</td><td>' + kyiv(o.opened_at) + '</td><td>' + kyiv(o.exit_at) + '</td></tr>';
      }).join('') || '<tr><td colspan="9" class="fx-muted">Закритих звʼязок ще немає</td></tr>', 9);
      events('s2b-events', b.events);
    }
  }


  // Scalping (main + Asian backup) and daily learning. Same 30 s poll (payload fields scalp, learn).
  function kd(iso){ if (!iso) return '—'; try { return new Intl.DateTimeFormat('uk-UA', {timeZone:'Europe/Kyiv', day:'2-digit', month:'2-digit', hour:'2-digit', minute:'2-digit'}).format(new Date(iso)); } catch(e){ return '—'; } }
  function setupName(s){ return s === 'asia' ? 'запасна' : 'основна'; }
  function renderScalp(m){
    var x = m.scalp;
    if (!x || !x.ok) { set('sc-status', x ? 'дані скальпінгу недоступні' : 'скальпінг ще не запускався'); set('sa-status', '—'); return; }
    var open = x.open || [], pend = x.pending || [];
    var st = $('sc-status');
    if (st) {
      var txt = open.length ? 'відкрито: ' + open.length : (pend.length ? 'відкладених ордерів: ' + pend.length : 'очікує сигналу');
      st.textContent = txt; st.className = 'fx-status ' + (open.length ? 'is-open' : 'is-wait');
    }
    set('sc-equity', fx(x.equity, 2) + ' USD');
    set('sc-nopen', open.length + ' / ' + pend.length);
    set('sc-float', open.length ? 'плаваючий ' + num(x.floating || 0, 2) + ' USD' : 'немає відкритих');
    var mt = x.main_totals || {}, at = x.asia_totals || {};
    set('sc-nclosed', String(mt.trades || 0));
    set('sc-wl', 'прибуткових: ' + (mt.wins || 0) + ' · вінрейт ' + (mt.trades ? Math.round(100 * mt.wins / mt.trades) + '%' : '—'));
    var re = $('sc-real'); if (re) { re.textContent = num((x.totals || {}).realized_usd || 0, 2); re.className = cls((x.totals || {}).realized_usd || 0); }
    set('sc-day', 'сьогодні ' + num(x.day_realized || 0, 2) + ' USD · угод сьогодні ' + (x.trades_today || 0));
    var d3 = function(p, v){ return v == null ? '—' : Number(v).toFixed(String(p).indexOf('JPY') >= 0 ? 3 : 5); };
    body('sc-pairs', (x.main || []).map(function(r){
      return '<tr><td>' + pn(r.pair) + '</td><td>' + d3(r.pair, r.price) + '</td><td>' + d3(r.pair, r.ema20) + '</td><td>' + f2(r.adx) + '</td><td>' + d3(r.pair, r.ema50_m15) + '</td><td>' + d3(r.pair, r.vwap) + '</td><td>' + (r.context === 1 ? '<span class="fx-sig fx-buy">купівля</span>' : (r.context === -1 ? '<span class="fx-sig fx-sell">продаж</span>' : '<span class="fx-sig fx-flat">немає</span>')) + '</td><td>' + (r.pullbacks == null ? '—' : r.pullbacks) + '</td><td>' + (r.session === 'london' ? 'Лондон' : (r.session === 'overlap' ? 'оверлеп' : '—')) + '</td><td>' + esc(r.status) + '</td><td class="fx-reason">' + esc(r.reason) + '</td></tr>';
    }).join(''), 11);
    var rows = open.map(function(o){
      return '<tr><td>' + o.id + '</td><td>' + setupName(o.setup) + '</td><td>' + pn(o.pair) + '</td><td><span class="fx-sig ' + dirCls(o.dir) + '">' + dirTxt(o.dir) + '</span></td><td>відкрита</td><td>0.01</td><td>' + d3(o.pair, o.entry) + '</td><td>' + d3(o.pair, o.sl) + '</td><td>' + d3(o.pair, o.tp) + '</td><td>' + d3(o.pair, o.price) + '</td><td class="' + cls(o.pips_now || 0) + '">' + num(o.pips_now, 1) + '</td><td class="' + cls(o.pnl_usd || 0) + '">' + num(o.pnl_usd, 2) + '</td><td>' + (o.bars || 0) + '</td><td>' + kyiv(o.opened_at) + '</td></tr>';
    }).concat(pend.map(function(o){
      return '<tr><td>' + o.id + '</td><td>' + setupName(o.setup) + '</td><td>' + pn(o.pair) + '</td><td><span class="fx-sig ' + dirCls(o.dir) + '">' + dirTxt(o.dir) + '</span></td><td>ордер ' + (o.dir === 1 ? 'buy-stop' : 'sell-stop') + '</td><td>0.01</td><td>' + d3(o.pair, o.stop_price) + '</td><td>' + d3(o.pair, o.sl) + '</td><td>' + d3(o.pair, o.tp) + '</td><td>—</td><td>—</td><td>—</td><td>—</td><td>' + kyiv(o.signal_bar) + '</td></tr>';
    }));
    body('sc-open', rows.join('') || '<tr><td colspan="14" class="fx-muted">Відкритих угод і ордерів немає</td></tr>', 14);
    body('sc-closed', (x.closed || []).map(function(o){
      return '<tr><td>' + o.id + '</td><td>' + setupName(o.setup) + '</td><td>' + pn(o.pair) + '</td><td><span class="fx-sig ' + dirCls(o.dir) + '">' + dirTxt(o.dir) + '</span></td><td>' + d3(o.pair, o.entry) + '</td><td>' + d3(o.pair, o.exit) + '</td><td>' + esc(o.exit_reason) + '</td><td class="' + cls(o.pips || 0) + '">' + num(o.pips, 1) + '</td><td class="' + cls(o.pnl_usd || 0) + '">' + num(o.pnl_usd, 2) + '</td><td>' + kyiv(o.opened_at) + '</td><td>' + kyiv(o.exit_at) + '</td></tr>';
    }).join('') || '<tr><td colspan="11" class="fx-muted">Закритих угод ще немає</td></tr>', 11);
    events('sc-events', x.events);
    // backup
    var sa = $('sa-status');
    if (sa) { var ao = open.filter(function(o){ return o.setup === 'asia'; }).length; sa.textContent = ao ? 'відкрито: ' + ao : 'очікує сигналу'; sa.className = 'fx-status ' + (ao ? 'is-open' : 'is-wait'); }
    set('sa-nclosed', String(at.trades || 0));
    set('sa-wl', 'прибуткових: ' + (at.wins || 0) + ' · вінрейт ' + (at.trades ? Math.round(100 * at.wins / at.trades) + '%' : '—'));
    var ar = $('sa-real'); if (ar) { ar.textContent = num(at.net || 0, 2); ar.className = cls(at.net || 0); }
    set('sa-today', String(x.trades_today || 0));
    set('sa-bar', kd(x.last_bar ? new Date(new Date(x.last_bar).getTime() + 300000).toISOString() : null));
    set('sa-cron', x.last_cron_tick ? 'cron: ' + kd(x.last_cron_tick.at) : 'cron ще не запускався');
    body('sa-pairs', (x.asia || []).map(function(r){
      return '<tr><td>' + pn(r.pair) + '</td><td>' + d3(r.pair, r.price) + '</td><td>' + d3(r.pair, r.bb_low) + '</td><td>' + d3(r.pair, r.bb_mid) + '</td><td>' + d3(r.pair, r.bb_up) + '</td><td>' + f2(r.rsi) + '</td><td>' + f2(r.adx_m15) + '</td><td>' + f2(r.hour_range) + '</td><td>' + (r.range_broken ? 'так' : 'ні') + '</td><td>' + esc(r.status) + '</td><td class="fx-reason">' + esc(r.reason) + '</td></tr>';
    }).join(''), 11);
  }
  function pv(v){ if (v == null) return '—'; if (Array.isArray(v)) return v.length ? v.join(', ') : 'немає'; return String(v).replace('.', ','); }

  function renderExtra(m){
    var x = m.extra;
    if (!x || !x.ok) {
      set('sma-status', x ? 'дані недоступні' : 'ще не запускалась');
      set('dbb-status', x ? 'дані недоступні' : 'ще не запускалась');
      return;
    }
    var sma = x.sma || {}, dbb = x.dbb || {};
    var so = sma.open || [];
    var ss = $('sma-status');
    if (ss) { ss.textContent = so.length || sma.open_count ? ('відкрито: ' + (sma.open_count || so.length)) : 'очікує сигналу'; ss.className = 'fx-status ' + ((sma.open_count || so.length) ? 'is-open' : 'is-wait'); }
    set('sma-equity', fx(sma.equity, 2) + ' USD');
    set('sma-nopen', String(sma.open_count || 0));
    set('sma-float', (sma.open_count ? 'плаваючий ' + num(sma.floating || 0, 2) + ' USD' : 'немає відкритих') + ' · макс. одночасно ' + (sma.max_concurrent || 0));
    var stt = sma.totals || {};
    set('sma-nclosed', String(stt.trades || 0));
    set('sma-wl', 'прибуткових: ' + (stt.wins || 0) + ' · вінрейт ' + (stt.trades ? Math.round(100 * stt.wins / stt.trades) + '%' : '—'));
    var sr = $('sma-real'); if (sr) { sr.textContent = num(stt.realized_usd || 0, 2); sr.className = cls(stt.realized_usd || 0); }
    set('sma-bar', sma.last_bar ? 'останній бар H1 ' + kyiv(sma.last_bar) : 'барів ще немає');
    body('sma-open', so.map(function(o){
      return '<tr><td>' + o.id + '</td><td class="' + dirCls(o.dir) + '">' + dirTxt(o.dir) + '</td><td>0.01</td><td>' + px('EURUSD', o.entry) + '</td><td>' + px('EURUSD', o.price) + '</td><td class="' + cls(o.pnl_usd || 0) + '">' + num(o.pnl_usd, 2) + '</td><td>' + kyiv(o.opened_at) + '</td></tr>';
    }).join(''), 7);
    body('sma-closed', (sma.closed || []).map(function(o){
      return '<tr><td>' + o.id + '</td><td class="' + dirCls(o.dir) + '">' + dirTxt(o.dir) + '</td><td>' + px('EURUSD', o.entry) + '</td><td>' + px('EURUSD', o.exit) + '</td><td>' + esc(o.reason) + '</td><td class="' + cls(o.pnl_usd || 0) + '">' + num(o.pnl_usd, 2) + '</td><td>' + kyiv(o.opened_at) + '</td><td>' + kyiv(o.exit_at) + '</td></tr>';
    }).join(''), 8);
    var se = $('sma-events'); if (se) se.innerHTML = (sma.events || []).map(function(e){ return '<li>' + kyiv(e.at) + ' · ' + esc(e.text) + '</li>'; }).join('') || '<li class="fx-muted">Записів ще немає</li>';

    var dop = dbb.open;
    var ds = $('dbb-status');
    if (ds) { ds.textContent = dop ? 'відкрито: 1' : 'очікує відкриття дня'; ds.className = 'fx-status ' + (dop ? 'is-open' : 'is-wait'); }
    set('dbb-equity', fx(dbb.equity, 2) + ' USD');
    set('dbb-nopen', dop ? '1' : '0');
    set('dbb-float', dop ? 'плаваючий ' + num(dop.pnl_usd || 0, 2) + ' USD' : 'немає відкритих');
    var dt = dbb.totals || {};
    set('dbb-nclosed', String(dt.trades || 0));
    set('dbb-wl', 'прибуткових: ' + (dt.wins || 0) + ' · вінрейт ' + (dt.trades ? Math.round(100 * dt.wins / dt.trades) + '%' : '—'));
    var dr = $('dbb-real'); if (dr) { dr.textContent = num(dt.realized_usd || 0, 2); dr.className = cls(dt.realized_usd || 0); }
    set('dbb-day', dbb.last_day ? 'останній день ' + kyiv(dbb.last_day) : 'день ще не оцінено');
    body('dbb-open', dop ? ('<tr><td>' + dop.id + '</td><td class="' + dirCls(dop.dir) + '">' + dirTxt(dop.dir) + '</td><td>0.01</td><td>' + px('EURUSD', dop.entry) + '</td><td>' + px('EURUSD', dop.sl) + '</td><td>' + px('EURUSD', dop.tp) + '</td><td>' + px('EURUSD', dop.price) + '</td><td class="' + cls(dop.pnl_usd || 0) + '">' + num(dop.pnl_usd, 2) + '</td><td>' + kyiv(dop.opened_at) + '</td></tr>') : '', 9);
    body('dbb-closed', (dbb.closed || []).map(function(o){
      return '<tr><td>' + o.id + '</td><td class="' + dirCls(o.dir) + '">' + dirTxt(o.dir) + '</td><td>' + px('EURUSD', o.entry) + '</td><td>' + px('EURUSD', o.exit) + '</td><td>' + esc(o.reason) + '</td><td class="' + cls(o.pnl_usd || 0) + '">' + num(o.pnl_usd, 2) + '</td><td>' + kyiv(o.opened_at) + '</td><td>' + kyiv(o.exit_at) + '</td></tr>';
    }).join(''), 8);
    var de = $('dbb-events'); if (de) de.innerHTML = (dbb.events || []).map(function(e){ return '<li>' + kyiv(e.at) + ' · ' + esc(e.text) + '</li>'; }).join('') || '<li class="fx-muted">Записів ще немає</li>';
  }


  function apx(pair, v){ if (v == null || isNaN(v)) return '—'; return Number(v).toFixed(pair === 'XAUUSD' ? 2 : 5); }
  function renderAsian(m){
    var x = m.asian;
    if (!x || !x.ok) { set('asian-status', x ? 'дані недоступні' : 'ще не запускалась'); return; }
    var syms = x.symbols || [];
    var openN = 0, pendN = 0, flt = 0, trades = 0, wins = 0, real = 0, lastBar = null;
    syms.forEach(function(r){
      if (r.open) { openN++; flt += r.open.pnl_usd || 0; }
      if (r.pending) pendN++;
      var t = r.totals || {};
      trades += t.trades || 0; wins += t.wins || 0; real += t.realized_usd || 0;
      if (r.last_bar && (!lastBar || String(r.last_bar) > String(lastBar))) lastBar = r.last_bar;
    });
    var st = $('asian-status');
    if (st) {
      st.textContent = openN ? ('відкрито: ' + openN) : (pendN ? ('відкладених ордерів: ' + pendN) : 'очікує сесії');
      st.className = 'fx-status ' + (openN ? 'is-open' : 'is-wait');
    }
    // One balance for the whole strategy: 100 + realized XAUUSD + realized GBPUSD (each symbol balance = 100 + its realized).
    var oneBal = syms.length ? 100 : null;
    syms.forEach(function(r){ oneBal += (r.balance || 0) - 100; });
    set('asian-equity', fx(oneBal, 2) + ' USD');
    set('asian-lot', 'старт 100 USD · лот 0.01');
    set('asian-nopen', String(openN));
    set('asian-float', (openN ? 'плаваючий ' + num(flt, 2) + ' USD' : 'немає відкритих') + ' · відкладених ордерів: ' + pendN);
    set('asian-nclosed', String(trades));
    set('asian-wl', 'прибуткових: ' + wins + ' · вінрейт ' + (trades ? Math.round(100 * wins / trades) + '%' : '—'));
    var ar = $('asian-real'); if (ar) { ar.textContent = num(real, 2); ar.className = cls(real); }
    set('asian-bar', 'сума символів' + (lastBar ? ' · останній бар M15 ' + kyiv(lastBar) : ''));
    var rows = [], n = 0;
    syms.forEach(function(r){
      if (r.open) { n++; rows.push('<tr><td>' + (r.open.id != null ? r.open.id : n) + '</td><td>' + pn(r.pair) + '</td><td class="' + dirCls(r.open.dir) + '">' + dirTxt(r.open.dir) + '</td><td>відкрита</td><td>0.01</td><td>' + apx(r.pair, r.open.entry) + '</td><td>' + apx(r.pair, r.open.sl) + '</td><td>' + apx(r.pair, r.open.tp) + '</td><td>' + apx(r.pair, r.open.price) + '</td><td class="' + cls(r.open.pnl_usd || 0) + '">' + num(r.open.pnl_usd, 2) + '</td><td>' + kyiv(r.open.opened_at) + '</td></tr>'); }
      if (r.pending) { n++; rows.push('<tr><td>' + n + '</td><td>' + pn(r.pair) + '</td><td class="' + dirCls(r.pending.dir) + '">' + dirTxt(r.pending.dir) + '</td><td>' + (r.pending.dir === 1 ? 'buy stop' : 'sell stop') + '</td><td>0.01</td><td>' + apx(r.pair, r.pending.entry) + '</td><td>' + apx(r.pair, r.pending.sl) + '</td><td>' + apx(r.pair, r.pending.tp) + '</td><td>' + apx(r.pair, r.price) + '</td><td>—</td><td>' + kyiv(r.pending.placed_at) + '</td></tr>'); }
    });
    body('asian-open', rows.join(''), 11);
    var closed = [];
    syms.forEach(function(r){ (r.closed || []).forEach(function(o){ closed.push(o); }); });
    closed.sort(function(a, b){ return String(b.exit_at || '').localeCompare(String(a.exit_at || '')); });
    body('asian-closed', closed.slice(0, 30).map(function(o){
      return '<tr><td>' + o.id + '</td><td>' + pn(o.pair) + '</td><td class="' + dirCls(o.dir) + '">' + dirTxt(o.dir) + '</td><td>' + apx(o.pair, o.entry) + '</td><td>' + apx(o.pair, o.exit) + '</td><td>' + esc(o.reason) + '</td><td class="' + cls(o.pnl_usd || 0) + '">' + num(o.pnl_usd, 2) + '</td><td>' + kyiv(o.opened_at) + '</td><td>' + kyiv(o.exit_at) + '</td></tr>';
    }).join(''), 9);
    var ev = [];
    syms.forEach(function(r){ (r.events || []).forEach(function(e){ ev.push(e); }); });
    ev.sort(function(a, b){ return String(b.at || '').localeCompare(String(a.at || '')); });
    var el = $('asian-events');
    if (el) el.innerHTML = ev.slice(0, 20).map(function(e){ return '<li>' + kyiv(e.at) + ' · ' + esc(e.text) + '</li>'; }).join('') || '<li class="fx-muted">Записів ще немає</li>';
  }

  function fpx(v){ if (v == null || isNaN(v)) return '—'; var a = Math.abs(v); return Number(v).toFixed(a >= 100 ? 2 : (a >= 10 ? 3 : 5)); }
  function fxcoDec(d){ return {taken:'взято', risk:'ризик понад 10%', gold_duplicate:'дубль GOLD/XAUUSD', repeat:'повтор сигналу', unsupported:'тип ордера не підтримується', no_conversion:'немає курсу перерахунку', excluded_stock:'акції виключені', excluded_crypto:'Ethereum або BCH виключені', excluded_metal:'метали виключені'}[d] || (d || 'очікує рішення'); }
  function renderFxco(m){
    var x = m.fxco;
    if (!x || !x.ok) { set('fxco-status', x ? 'дані недоступні' : 'ще не запускалась'); return; }
    // One balance: the combined book («Спільний рахунок») is the single shared 100 USD account for all traded signals.
    var b = (x.books || {}).combined;
    if (!b) { set('fxco-status', 'дані недоступні'); return; }
    var openN = b.open_count || 0, pendN = b.pending_count || 0;
    var st = $('fxco-status');
    if (st) { st.textContent = openN ? ('відкрито: ' + openN) : (pendN ? ('відкладених ордерів: ' + pendN) : ('сигналів: ' + (x.signals_total || 0))); st.className = 'fx-status ' + (openN ? 'is-open' : 'is-wait'); }
    var f = x.fetch || {};
    var ft = 'Запуск: ' + kyiv(x.started_at) + ' · сигналів від запуску: ' + (x.signals_total || 0) + ' · сигнали FX.co: ' + (f.signals_ok === false ? ('помилка — ' + (f.signals_error || '')) : ('отримано ' + kyiv(f.signals_at, true)));
    if (f.quote_errors && f.quote_errors.length) ft += ' · без котирувань: ' + f.quote_errors.join(', ');
    set('fxco-fetch', ft);
    set('fxco-equity', fx(b.balance, 2) + ' USD');
    set('fxco-nopen', String(openN));
    set('fxco-float', (openN ? 'плаваючий ' + num(b.open_mtm || 0, 2) + ' USD' : 'немає відкритих') + ' · відкладених ордерів: ' + pendN);
    set('fxco-nclosed', String(b.closed || 0));
    set('fxco-wl', 'прибуткових: ' + (b.wins || 0) + ' · вінрейт ' + (b.closed ? Math.round(100 * b.wins / b.closed) + '%' : '—'));
    var fr = $('fxco-real'); if (fr) { fr.textContent = num(b.net || 0, 2); fr.className = cls(b.net || 0); }
    set('fxco-bar', x.updated_at ? 'стан на ' + kyiv(x.updated_at) : '—');
    function fdir(o){ return /^buy/i.test(o.order || '') ? 1 : (/^sell/i.test(o.order || '') ? -1 : 0); }
    var rows = [], n = 0;
    (b.open || []).forEach(function(o){ n++; var d = fdir(o); rows.push('<tr><td>' + n + '</td><td>' + esc(o.instr) + '</td><td class="' + dirCls(d) + '">' + dirTxt(d) + '</td><td>відкрита · ' + esc(o.order) + '</td><td>' + esc(o.size) + '</td><td>' + fpx(o.entry) + '</td><td>' + fpx(o.sl) + '</td><td>' + fpx(o.tp) + '</td><td>' + fpx(o.price) + '</td><td class="' + cls(o.mtm || 0) + '">' + num(o.mtm, 2) + '</td><td>' + kyiv(o.opened_at) + '</td></tr>'); });
    (b.pending || []).forEach(function(o){ n++; var d = fdir(o); rows.push('<tr><td>' + n + '</td><td>' + esc(o.instr) + '</td><td class="' + dirCls(d) + '">' + dirTxt(d) + '</td><td>відкладений · ' + esc(o.order) + '</td><td>' + esc(o.size) + '</td><td>' + fpx(o.p) + '</td><td>' + fpx(o.sl) + '</td><td>' + fpx(o.tp) + '</td><td>' + fpx(o.price) + '</td><td>—</td><td>' + kyiv(o.published_at) + '</td></tr>'); });
    body('fxco-open', rows.join(''), 11);
    var closed = (b.closed_rows || []).slice().sort(function(a, c){ return String(c.closed_at || '').localeCompare(String(a.closed_at || '')); });
    body('fxco-closed', closed.slice(0, 40).map(function(o){ return '<tr><td>' + esc(o.instr) + '</td><td>' + esc(o.order) + '</td><td>' + fpx(o.entry) + '</td><td>' + fpx(o.exit) + '</td><td>' + esc(o.reason) + '</td><td class="' + cls(o.net || 0) + '">' + num(o.net, 2) + '</td><td>' + kyiv(o.closed_at) + '</td></tr>'; }).join(''), 7);
    body('fxco-skipped', (x.skipped || []).filter(function(o){ return ['excluded_stock','excluded_crypto','excluded_metal','gold_duplicate'].indexOf(o.decision) < 0; }).map(function(o){ return '<tr><td>' + esc(o.instr) + '</td><td>' + esc(o.order) + '</td><td>' + kyiv(o.published_at) + '</td><td>' + esc(fxcoDec(o.decision)) + '</td><td>' + fx(o.risk_usd, 2) + '</td><td>' + fx(o.balance_before, 2) + '</td></tr>'; }).join(''), 6);
    var el = $('fxco-events');
    if (el) el.innerHTML = (x.events || []).map(function(e){ return '<li>' + kyiv(e.at) + ' · ' + esc(String(e.text || '').replace(/\s*Баланс 100 USD на кожному рахунку\.?/, '')) + '</li>'; }).join('') || '<li class="fx-muted">Записів ще немає</li>';
    var L = x.learn || {}, t = $('learn-fxco-txt'), lg = $('learn-fxco-log');
    if (t) {
      var r = L.last_run;
      t.textContent = r ? ('Навчання: останнє ' + kyiv(r.at) + ' · наступне ' + kd(L.next_run) + ' · оцінено сигналів: ' + r.signals + ' · без змін правил. ' + String(r.reason || '').replace(/дублі GOLD\/XAUUSD прибираються,\s*/, '')) : ('Навчання: ще не виконувалось · наступне: ' + kd(L.next_run));
    }
    if (lg) lg.innerHTML = (L.log || []).map(function(e){
      var c = e.stats && e.stats.combined ? e.stats.combined : null;
      return '<li>' + kyiv(e.at) + ' · сигналів ' + e.signals + (c ? ' · спільний рахунок: закрито ' + c.closed + ', нетто ' + num(c.net, 2) + ' USD' : '') + ' · правила без змін</li>';
    }).join('') || '<li class="fx-muted">Записів ще немає</li>';
  }

  function renderLearn(m){
    var L = m.learn;
    ['meanrev', 's2a', 's2b', 'scalp', 'scalp_asia', 'sma', 'dbb', 'asian'].forEach(function(k){
      var t = $('learn-' + k + '-txt'), lg = $('learn-' + k + '-log');
      if (!t) return;
      var s = L && L.ok && L.strategies ? L.strategies[k] : null;
      if (!s) { t.textContent = 'Навчання: даних ще немає'; return; }
      var r = s.last_run;
      var txt;
      if (!r) txt = 'Навчання: ще не виконувалось · наступне: ' + kd(s.next_run);
      else {
        var ch = (r.changes || []).map(function(c){ return c.param === 'disabled_buckets' ? ('блоки: ' + c.reason) : (c.label + ' ' + pv(c.before) + ' → ' + pv(c.after)); });
        var res = r.result === 'too_few' ? r.reason : (r.result === 'error' ? r.reason : (ch.length ? 'змінено: ' + ch.join('; ') : 'без змін'));
        var ev = r.evaluated ? ' · оцінено: ' + r.evaluated.paper_closed + ' паперових + ' + r.evaluated.history_trades + ' на історії' : '';
        txt = 'Навчання: останнє ' + kd(r.at) + ' · наступне ' + kd(s.next_run) + ev + ' · ' + res;
      }
      var dis = s.disabled || [];
      if (dis.length) txt += ' · вимкнені блоки: ' + dis.join(', ');
      var pp = [];
      Object.keys(s.params || {}).forEach(function(n){ var d = (s.param_defs || {})[n] || {}; pp.push((d.label || n) + ' ' + pv(s.params[n]) + (d.range ? ' (діапазон ' + d.range + ')' : '')); });
      if (pp.length) txt += ' · параметри: ' + pp.join(', ');
      t.textContent = txt;
      if (lg) lg.innerHTML = (s.log || []).map(function(e){
        var ch = (e.changes || []).map(function(c){ return c.param === 'disabled_buckets' ? c.reason : (c.label + ' ' + pv(c.before) + ' → ' + pv(c.after) + ' (' + c.reason + ')'); }).join('; ');
        return '<li>' + kd(e.at) + ' · ' + (e.evaluated ? 'оцінено ' + e.evaluated.paper_closed + ' + ' + e.evaluated.history_trades + ' · ' : '') + esc(ch || e.reason || (e.result === 'no_change' ? 'без змін' : '')) + '</li>';
      }).join('') || '<li class="fx-muted">Записів ще немає</li>';
    });
  }

  // Price-only refresh (27.12.2026): while the page is open and visible, /admin/forex_prices.php returns fresh
  // market prices and floating USD / pips recomputed for display. It never advances strategies. The saved monitor
  // payload is kept and the fresh prices are applied on a copy before rendering.
  var PRICE_ENDPOINT = '/admin/forex_prices.php';
  var lastM = null, lastP = null;
  function clone(x){ return JSON.parse(JSON.stringify(x)); }
  function byId(list, id){ for (var i = 0; i < (list || []).length; i++) if (String(list[i].id) === String(id)) return list[i]; return null; }
  function sameRow(a, b){ return a.instr === b.instr && a.order === b.order && a.published_at === b.published_at; }
  function putOpen(dst, src, keys){
    (dst || []).forEach(function(o){ var n = byId(src, o.id); if (!n) return; keys.forEach(function(k){ if (n[k] != null) o[k] = n[k]; }); });
  }
  function applyPrices(src, p){
    var m = clone(src), d = (p && p.display) || {};
    try {
      var b = d.basket;
      if (b) {
        (m.pairs || []).forEach(function(r){ if (b.pairs && b.pairs[r.pair] != null) r.price = b.pairs[r.pair]; });
        putOpen(m.open, b.open, ['price', 'pnl_usd', 'pips_now']);
      }
      var s2 = d.strat2;
      if (s2 && m.strat2 && m.strat2.ok) {
        var a = m.strat2.a, bb = m.strat2.b;
        if (a && s2.a) {
          (a.pairs || []).forEach(function(r){ if (s2.a.pairs && s2.a.pairs[r.pair] != null) r.price = s2.a.pairs[r.pair]; });
          putOpen(a.open, s2.a.open, ['price', 'pnl_usd', 'pips_now']);
          if (s2.a.floating != null && (a.open || []).length === (s2.a.open || []).length) a.floating = s2.a.floating;
        }
        if (bb && s2.b) {
          (bb.links || []).forEach(function(l){ (s2.b.links || []).forEach(function(n){ if (n.sym1 === l.sym1 && n.sym2 === l.sym2) { if (n.price1 != null) l.price1 = n.price1; if (n.price2 != null) l.price2 = n.price2; } }); });
          putOpen(bb.open, s2.b.open, ['pnl_usd']);
          if (s2.b.floating != null && (bb.open || []).length === (s2.b.open || []).length) bb.floating = s2.b.floating;
        }
      }
      var sc = d.scalp;
      if (sc && m.scalp && m.scalp.ok) {
        (m.scalp.main || []).forEach(function(r){ if (sc.main && sc.main[r.pair] != null) r.price = sc.main[r.pair]; });
        (m.scalp.asia || []).forEach(function(r){ if (sc.asia && sc.asia[r.pair] != null) r.price = sc.asia[r.pair]; });
        putOpen(m.scalp.open, sc.open, ['price', 'pnl_usd', 'pips_now']);
        if (sc.floating != null && (m.scalp.open || []).length === (sc.open || []).length) m.scalp.floating = sc.floating;
      }
      var ex = d.extra;
      if (ex && m.extra && m.extra.ok) {
        if (m.extra.sma) { putOpen(m.extra.sma.open, ex.sma && ex.sma.open, ['price', 'pnl_usd']); if (ex.sma && ex.sma.floating != null && (m.extra.sma.open || []).length === (ex.sma.open || []).length) m.extra.sma.floating = ex.sma.floating; }
        if (m.extra.dbb && m.extra.dbb.open && ex.dbb && ex.dbb.open && String(m.extra.dbb.open.id) === String(ex.dbb.open.id)) { if (ex.dbb.open.price != null) m.extra.dbb.open.price = ex.dbb.open.price; if (ex.dbb.open.pnl_usd != null) m.extra.dbb.open.pnl_usd = ex.dbb.open.pnl_usd; }
      }
      var as = d.asian;
      if (as && m.asian && m.asian.ok) {
        (m.asian.symbols || []).forEach(function(r){
          (as.symbols || []).forEach(function(n){
            if (n.pair !== r.pair) return;
            if (n.price != null) r.price = n.price;
            if (r.open && n.open && String(r.open.id) === String(n.open.id)) { if (n.open.price != null) r.open.price = n.open.price; if (n.open.pnl_usd != null) r.open.pnl_usd = n.open.pnl_usd; }
          });
        });
      }
      var fx = d.fxco;
      if (fx && m.fxco && m.fxco.ok && m.fxco.books && fx.books) {
        Object.keys(fx.books).forEach(function(bk){
          var dst = m.fxco.books[bk], src2 = fx.books[bk];
          if (!dst || !src2) return;
          ['open', 'pending'].forEach(function(kind){
            (dst[kind] || []).forEach(function(o){
              (src2[kind] || []).forEach(function(n){ if (sameRow(o, n)) { if (n.price != null) o.price = n.price; if (kind === 'open' && n.mtm != null) o.mtm = n.mtm; } });
            });
          });
          if (src2.open_mtm != null && (dst.open || []).length === (src2.open || []).length) dst.open_mtm = src2.open_mtm;
        });
      }
    } catch (e) { return clone(src); }
    return m;
  }
  function renderAll(m){
    var view = lastP ? applyPrices(m, lastP) : m;
    render(view); renderS2(view); try { renderScalp(view); } catch(e) {} try { renderLearn(view); } catch(e) {} try { renderExtra(view); } catch(e) {} try { renderAsian(view); } catch(e) {}
    try { renderFxco(view); } catch(e) {}
    if (lastP && lastP.fetched_at) set('fx-quotes', 'котирування ' + kyiv(lastP.fetched_at, true));
  }

  var busy = false, loaded = false, pbusy = false;
  function setLive(c, txt){ var l = $('fx-live'); if (l) l.className = 'fx-live is-' + c; set('fx-live-txt', txt); }
  function get(){ return fetch(ENDPOINT, {credentials:'same-origin', cache:'no-store'}).then(function(r){ if (!r.ok) throw new Error('http'); return r.json(); }).then(function(m){ if (!m || !m.ok) throw new Error('bad'); return m; }); }
  function loadPrices(){
    if (pbusy || document.hidden || !lastM) return Promise.resolve();
    pbusy = true;
    return fetch(PRICE_ENDPOINT, {credentials:'same-origin', cache:'no-store'}).then(function(r){ if (!r.ok) throw new Error('http'); return r.json(); })
      .then(function(p){ if (p && p.ok && p.display) { lastP = p; if (lastM) renderAll(lastM); } })
      .catch(function(){ if (lastP) { lastP = null; if (lastM) renderAll(lastM); } /* back to the last saved prices */ })
      .then(function(){ pbusy = false; });
  }
  function load(first){
    if (busy || (!first && document.hidden)) return;
    busy = true;
    get().then(function(m){ loaded = true; lastM = m; renderAll(m); setLive('ok', first ? 'моніторинг кожні 30 с' : 'оновлено ' + kyiv(m.server_time, true)); })
      .catch(function(){ setLive('err', 'немає звʼязку, повтор через 30 с'); if (!loaded) body('fx-orders', '<tr><td colspan="13" class="fx-muted">Не вдалося завантажити дані. Повтор через 30 с.</td></tr>', 13); })
      .then(function(){ busy = false; return loadPrices(); });
  }
  load(true);
  var left = 30;
  setInterval(function(){ left--; if (left <= 0) { left = 30; load(false); } set('fx-count', document.hidden ? '' : ' · ' + left + ' с'); }, 1000);
  document.addEventListener('visibilitychange', function(){ if (!document.hidden) load(!loaded); });
})();

/* Collapse / expand each strategy block by clicking its header; state remembered in localStorage. */
(function(){
  var KEY = 'bets.forex.collapsed.';
  var blocks = [['fx-strategy', 'meanrev'], ['fx-s2a', 's2a'], ['fx-s2b', 's2b'], ['fx-scalp', 'scalp'], ['fx-scalp-asia', 'scalp_asia'], ['fx-sma', 'sma'], ['fx-dbb', 'dbb'], ['fx-asian', 'asian'], ['fx-fxco', 'fxco']];
  function load(id){ try { return localStorage.getItem(KEY + id) === '1'; } catch(e){ return false; } }
  function save(id, v){ try { if (v) localStorage.setItem(KEY + id, '1'); else localStorage.removeItem(KEY + id); } catch(e){} }
  blocks.forEach(function(b){
    var sec = document.getElementById(b[0]); if (!sec) return;
    var head = sec.querySelector('.fx-mod-head'); if (!head) return;
    head.classList.add('fx-collapsible');
    head.setAttribute('role', 'button'); head.setAttribute('tabindex', '0');
    var btn = document.createElement('span'); btn.className = 'fx-collapse-btn'; btn.setAttribute('aria-hidden', 'true'); head.appendChild(btn);
    function apply(c){
      sec.classList.toggle('is-collapsed', c);
      head.setAttribute('aria-expanded', c ? 'false' : 'true');
      head.setAttribute('title', c ? 'Розгорнути стратегію' : 'Згорнути стратегію');
      btn.textContent = c ? 'розгорнути ▾' : 'згорнути ▴';
    }
    function toggle(){ var c = !sec.classList.contains('is-collapsed'); apply(c); save(b[1], c); }
    head.addEventListener('click', function(e){ if (e.target.closest && e.target.closest('a,button,input,details')) return; toggle(); });
    head.addEventListener('keydown', function(e){ if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); toggle(); } });
    apply(load(b[1]));
  });
})();
