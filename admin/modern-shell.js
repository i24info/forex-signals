/* BETS admin navigation and accessibility shell. No requests, no stored credentials. */
(() => {
  'use strict';
  // Admin sections (NBFS-46, 2026-12-03: Vitibet / Forebet forecasts removed; sport pages wait for the per-sport calibration).
  const items = [
    {path:'/admin/operations.php', label:'Огляд', icon:'overview', group:'main'},
    {path:'/admin/predictions.php', label:'Прогнози', icon:'document', group:'main'},
    {path:'/admin/football.php', label:'Футбол', icon:'document', group:'main'},
    {path:'/admin/predictz.php', label:'PredictZ', icon:'document', group:'main'},
    
    {path:'/admin/bets.php', label:'Навчання', title:'Навчання', icon:'chart', group:'main'},
    {path:'/admin/livesport_import.php', label:'Моніторинг імпорту', title:'Моніторинг імпорту', icon:'import', group:'main'},
    // Forex: daily paper-trading simulation of Forex signals (admin only).
    {path:'/admin/forex.php', label:'Forex', title:'Forex · симуляція сигналів', icon:'chart', group:'main'},
    {path:'/admin/tennis.php', label:'Теніс', title:'Теніс', icon:'tennis', group:'forecast'},
    {path:'/admin/basketball.php', label:'Баскетбол', title:'Баскетбол', icon:'basketball', group:'forecast'},
    {path:'/admin/handball.php', label:'Гандбол', title:'Гандбол', icon:'handball', group:'forecast'},
    {path:'/admin/volleyball.php', label:'Волейбол', title:'Волейбол', icon:'volleyball', group:'forecast'},
    // NBFS-57 (t268u): football / ice hockey / cricket pages
    {path:'/admin/soccer.php', label:'Футбол', title:'Футбол', icon:'soccer', group:'forecast'},
    {path:'/admin/ice_hockey.php', label:'Хокей', title:'Хокей', icon:'hockey', group:'forecast'},
    {path:'/admin/cricket.php', label:'Крикет', title:'Крикет', icon:'cricket', group:'forecast'},
    {path:'/admin/mma.php', label:'ММА', title:'ММА', icon:'shield', group:'forecast'},
  ];
  const icons = {
    overview:'<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
    database:'<ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v14c0 1.7 3.6 3 8 3s8-1.3 8-3V5M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3"/>',
    calendar:'<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4M17 3v4M3 10h18M8 15h3"/>',
    chart:'<path d="M4 20h16M4 20V4M7 15l4-4 3 2 5-7"/>',
    document:'<path d="M7 3h7l5 5v13H5V3h2zM14 3v6h5M8 13h8M8 17h8"/>',
    shield:'<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10zM9 12l2 2 4-4"/>',
    tune:'<path d="M4 6h16M4 12h16M4 18h16"/><circle cx="9" cy="6" r="2" fill="#fff"/><circle cx="16" cy="12" r="2" fill="#fff"/><circle cx="8" cy="18" r="2" fill="#fff"/>',
    flask:'<path d="M9 3h6M10 3v7l-6 9a2 2 0 0 0 2 3h12a2 2 0 0 0 2-3l-6-9V3M7 16h10"/>',
    check:'<path d="M20 12a8 8 0 1 1-4-7M9 12l2 2 8-8"/>',
    menu:'<path d="M4 6h16M4 12h16M4 18h16"/>',
    reload:'<path d="M20 11a8 8 0 1 0-2.3 5.7M20 4v7h-7"/>',
    send:'<path d="M21 3 10 14M21 3l-7 18-4-7-7-4 18-7z"/>',
    spark:'<path d="M12 3v4M12 17v4M3 12h4M17 12h4M6 6l2.5 2.5M15.5 15.5 18 18M6 18l2.5-2.5M15.5 8.5 18 6"/>',
    users:'<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.8-3.6 3.4-5.5 6.5-5.5s5.7 1.9 6.5 5.5M16 4.8a3.3 3.3 0 0 1 0 6.4M18 14.8c1.8.7 3 2.4 3.5 5.2"/>',
    search:'<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>',
    ball:'<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3v18M5.6 5.6c3.4 3 3.4 9.8 0 12.8M18.4 5.6c-3.4 3-3.4 9.8 0 12.8"/>',
    tennis:'<circle cx="12" cy="12" r="9"/><path d="M5.7 5.6c3.3 3.5 3.3 9.3 0 12.8M18.3 5.6c-3.3 3.5-3.3 9.3 0 12.8"/>',
    basketball:'<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3v18M5.6 5.6c3.4 3 3.4 9.8 0 12.8M18.4 5.6c-3.4 3-3.4 9.8 0 12.8"/>',
    handball:'<circle cx="14" cy="12" r="7.5"/><path d="M7.2 9.2c2.6.9 4.9.9 6.8 0s4.2-.9 6.8 0M7.2 14.8c2.6-.9 4.9-.9 6.8 0s4.2.9 6.8 0M2 8.5h2.5M1.5 12h3M2 15.5h2.5"/>',
    volleyball:'<circle cx="12" cy="12" r="9"/><path d="M11.2 7.4a15 15 0 0 1 9.8 3.6M12 12a11.4 11.4 0 0 1-7.8 4.5M16.3 13.4a15 15 0 0 1-8.1 6.8M19.6 16.5a11.5 11.5 0 0 0-7.6-4.5 12 12 0 0 1 0-9M6.7 4.4a15 15 0 0 0 1.7 10.3"/>',
    soccer:'<circle cx="12" cy="12" r="9"/><path d="M12 7.5l4 2.9-1.5 4.7h-5L8 10.4z"/><path d="M12 3v4.5M16 10.4l4.3-1.4M14.5 15.1l2.7 3.7M9.5 15.1l-2.7 3.7M8 10.4 3.7 9"/>',
    hockey:'<path d="M14 3 8.5 17.5a2 2 0 0 1-1.9 1.3H3.5v-2.3H6L11.5 3"/><ellipse cx="17" cy="18.5" rx="3.5" ry="1.6"/><path d="M13.5 18.5v1c0 .9 1.6 1.6 3.5 1.6s3.5-.7 3.5-1.6v-1"/>',
    cricket:'<path d="M17.5 3.5l3 3-9.5 9.5-3-3z"/><path d="M8 13l-4.5 4.5 3 3L11 16"/><circle cx="17.5" cy="17.5" r="2.5"/>',
    bell:'<path d="M6 16V11a6 6 0 1 1 12 0v5l2 2H4l2-2zM10 21h4"/>',
    import:'<path d="M12 3v12M7 10l5 5 5-5"/><path d="M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2"/>',
  };
  const svg = (name) => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="19" height="19" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'+(icons[name]||icons.document)+'</svg>';
  function boot() {
    const body = document.body;
    const path = (body?.dataset.adminPage || window.location.pathname).replace(/\/+$/, '') || '/admin/operations.php';
    const alias = path;
    const current = items.find(item=>item.path===path);
    const currentLabel = current ? (current.title || current.label) : 'Адмінпанель';
    const main = document.querySelector('main');
    if (!body || !main || body.classList.contains('bets-shell-ready')) return;
    main.id = main.id || 'bets-main-content';
    main.setAttribute('tabindex','-1');
    for (const table of main.querySelectorAll('table')) {
      if (table.closest('.t4-table-wrap,.table-scroll,.ops-table-scroll,.q12-scroll,.v14-scroll,.v15-scroll,.bets-admin-table-wrap')) continue;
      const wrapper = document.createElement('div');wrapper.className='bets-admin-table-wrap';
      table.before(wrapper);wrapper.append(table);
    }
    const skip = document.createElement('a');
    skip.className='bets-admin-skip';skip.href='#'+main.id;skip.textContent='Перейти до вмісту';
    const side = document.createElement('aside');
    side.id='bets-admin-sidebar';side.className='bets-admin-sidebar';side.setAttribute('aria-label','Меню Time4Bets');
    const brand = document.createElement('a');brand.className='bets-admin-brand';brand.href='/admin/operations.php';
    brand.innerHTML='<span class="bets-admin-logo" aria-hidden="true"><svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="#fff" stroke-width="1.7" aria-hidden="true" focusable="false"><path d="M4.5 7.5c3 1.6 4.6 4.5 4.6 8.9M19.5 16.5c-3-1.6-4.6-4.5-4.6-8.9"/></svg></span><span class="bets-admin-wordmark"><span class="bets-admin-wordmark-name">Time<b>4</b>Bets</span><svg class="bets-admin-swoosh" viewBox="0 0 120 10" width="104" height="9" aria-hidden="true" focusable="false"><path d="M2 8C40 1 82 0 118 3" fill="none" stroke="#f57200" stroke-width="2.6" stroke-linecap="round"/></svg><small>Адмінпанель прогнозів</small></span>';
    brand.setAttribute('aria-label','Time4Bets — адмінпанель, огляд');
    side.append(brand);
    const nav = document.createElement('nav');nav.className='bets-admin-nav';nav.setAttribute('aria-label','Розділи адмінпанелі');
    function group(title, groupName) {
      const label=document.createElement('p');label.className='bets-admin-nav-group';label.textContent=title;
      nav.append(label);
      for(const item of items.filter(i=>i.group===groupName)) {
        const link=document.createElement('a');
        link.className='bets-admin-nav-link';
        link.href=item.path;link.title=item.title||item.label;
        const active=item.path===alias;
        if(active) {link.classList.add('is-current');link.setAttribute('aria-current','page');}
        const icon=document.createElement('span');icon.className='bets-admin-nav-icon';icon.innerHTML=svg(item.icon);
        const name=document.createElement('span');name.textContent=item.label;name.className='bets-admin-nav-name';
        if(item.sub){const sub=document.createElement('small');sub.className='bets-admin-nav-sub';sub.textContent=item.sub;name.append(sub);}
        link.append(icon,name);
        nav.append(link);
      }
    }
    group('ГОЛОВНЕ','main');
    side.append(nav);
    const foot=document.createElement('div');foot.className='bets-admin-sidebar-foot';
    const loginInfo=document.createElement('div');loginInfo.className='bets-admin-operator';
    loginInfo.innerHTML='<span class="bets-admin-operator-icon" aria-hidden="true">●</span><span>Адміністратор<small>Захищений сеанс</small></span>';
    foot.append(loginInfo);
    const originalLogout=document.querySelector('header.topbar form[action$="logout.php"],header.ops-header form[action$="logout.php"]');
    if (originalLogout) {originalLogout.classList.add('bets-admin-logout');foot.append(originalLogout);}
    side.append(foot);
    const bar=document.createElement('div');bar.className='bets-admin-topbar';
    const toggle=document.createElement('button');toggle.type='button';toggle.id='bets-admin-menu-toggle';toggle.className='bets-admin-menu-toggle';
    toggle.setAttribute('aria-controls',side.id);toggle.setAttribute('aria-expanded','false');toggle.setAttribute('aria-label','Відкрити меню');toggle.innerHTML=svg('menu');
    const context=document.createElement('div');context.className='bets-admin-context';
    const crumb=document.createElement('span');crumb.className='bets-admin-context-prefix';crumb.textContent='TIME4BETS / АДМІНПАНЕЛЬ';
    const page=document.createElement('strong');page.textContent=currentLabel;
    context.append(crumb,page);
    const actions=document.createElement('div');actions.className='bets-admin-top-actions';
    const refresh=document.createElement('button');refresh.type='button';refresh.className='bets-admin-reload';
    refresh.title='Оновити сторінку';refresh.setAttribute('aria-label','Оновити сторінку');refresh.innerHTML=svg('reload');
    refresh.addEventListener('click',()=>window.location.reload());
    // NBFS-46: no forecast search any more (forecasts removed until the per-sport calibration).
    const bell=document.createElement('a');bell.className='bets-admin-bell';bell.href='/admin/operations.php#ops-banner';
    bell.title='Повідомлення, що потребують уваги (Огляд)';bell.setAttribute('aria-label','Повідомлення, що потребують уваги');bell.innerHTML=svg('bell');
    actions.append(bell,refresh);bar.append(toggle,context,actions);
    const veil=document.createElement('button');veil.type='button';veil.className='bets-admin-veil';veil.hidden=true;
    veil.setAttribute('aria-label','Закрити меню');
    function openMenu() {body.classList.add('bets-nav-open');toggle.setAttribute('aria-expanded','true');toggle.setAttribute('aria-label','Закрити меню');veil.hidden=false;side.querySelector('.bets-admin-nav-link')?.focus();}
    function closeMenu(restoreFocus) {body.classList.remove('bets-nav-open');toggle.setAttribute('aria-expanded','false');toggle.setAttribute('aria-label','Відкрити меню');veil.hidden=true;if(restoreFocus)toggle.focus();}
    toggle.addEventListener('click',()=>body.classList.contains('bets-nav-open')?closeMenu(true):openMenu());
    veil.addEventListener('click',()=>closeMenu(true));
    document.addEventListener('keydown',event=>{
      if(!body.classList.contains('bets-nav-open'))return;
      if(event.key==='Escape'){event.preventDefault();closeMenu(true);return;}
      if(event.key==='Tab'){
        const focusable=[...side.querySelectorAll('a[href],button:not([disabled]),input:not([disabled])')].filter(el=>el.getClientRects().length>0);
        if(!focusable.length)return;
        const first=focusable[0],last=focusable[focusable.length-1];
        if(event.shiftKey&&document.activeElement===first){event.preventDefault();last.focus();}
        else if(!event.shiftKey&&document.activeElement===last){event.preventDefault();first.focus();}
      }
    });
    for(const link of nav.querySelectorAll('a'))link.addEventListener('click',()=>closeMenu(false));
    window.addEventListener('resize',()=>{if(window.innerWidth>920&&body.classList.contains('bets-nav-open'))closeMenu(false);});
    const oldHeader=document.querySelector('body > header.topbar, body > header.ops-header');
    if(oldHeader)oldHeader.setAttribute('aria-hidden','true');
    body.prepend(skip,side,bar,veil);
    body.classList.add('bets-shell-ready');
  }
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',boot,{once:true});
  else boot();
})();
