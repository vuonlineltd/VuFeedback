/*
 * On-page feedback pins. Activates only when a review key is present:
 *   https://site/page.html?review=KEY   (key is remembered in this browser)
 *   ?review=off  forgets the key.
 * Everything renders inside a shadow root so site CSS and widget CSS never touch.
 */
(function () {
  'use strict';

  // WordPress passes its own route (admin-ajax.php, never cached by hosts) in
  // VUFB_API; a plain HTML site talks to feedback.php beside this script.
  var SCRIPT = document.currentScript && document.currentScript.src;
  var ENDPOINT = window.VUFB_API || (SCRIPT ? SCRIPT.replace(/feedback\.js.*$/, 'feedback.php') : 'feedback/feedback.php');
  var OP = window.VUFB_API ? 'op' : 'action';
  var REVIEW = window.VUFB_REVIEW || ENDPOINT.replace('feedback.php', 'review.html');
  // WordPress (VUFB_API) uses the four CRM status words; a plain HTML site keeps
  // open/progress/resolved. With the hub on (VUFB_HUB) the CRM owns the status,
  // so the status control is hidden and comments the CRM has can't be deleted.
  var IS_WP = !!window.VUFB_API, IS_HUB = !!window.VUFB_HUB;
  var STATUS_LABELS = {
    open: 'open', progress: 'in progress', resolved: 'resolved',
    with_the_team: 'with the team', needs_your_answer: 'needs your answer',
    done_please_check: 'done (please check)', wont_do: "won't do"
  };
  var WP_STATUS_OPTS = [['with_the_team', 'with the team'], ['needs_your_answer', 'needs your answer'], ['done_please_check', 'done (please check)'], ['wont_do', "won't do"]];
  var HTML_STATUS_OPTS = [['open', 'open'], ['progress', 'in progress'], ['resolved', 'resolved']];
  function statusClass(s) { return STATUS_LABELS[s] ? s : (IS_WP ? 'with_the_team' : s); }
  function statusLabel(s) { return STATUS_LABELS[s] || (IS_WP ? 'with the team' : s); }
  function isResolved(s) { return s === 'resolved' || s === 'done_please_check' || s === 'wont_do'; }
  // A unique value on every read, so no cache can answer one visitor with another's response.
  function url(op, extra) {
    return ENDPOINT + (ENDPOINT.indexOf('?') === -1 ? '?' : '&') + OP + '=' + op + (extra || '') + '&_=' + Date.now() + Math.random().toString(36).slice(2, 7);
  }
  var LS_KEY = 'fb_key', LS_NAME = 'fb_name';

  /* ---- gate ------------------------------------------------------------ */
  var qs = new URLSearchParams(location.search);
  var qk = qs.get('review');
  var key = null;
  try {
    if (qk === 'off') { localStorage.removeItem(LS_KEY); }
    else if (qk) { localStorage.setItem(LS_KEY, qk); }
    key = localStorage.getItem(LS_KEY);
  } catch (e) { key = qk && qk !== 'off' ? qk : null; }
  if (!key) return;

  var page = location.pathname;
  var pageLeaf = page.split('/').pop() || 'index.html';
  function samePage(p) { return p.page === page || p.page === pageLeaf; }
  var isAdmin = false, pins = [], pinMode = false, hideResolved = false, openId = null;
  var hash = location.hash.match(/^#fb-([a-z0-9-]+)$/i);

  /* ---- shadow host ------------------------------------------------------ */
  var host = document.createElement('div');
  host.id = 'fb-host';
  host.style.cssText = 'position:fixed;inset:0;width:auto;height:auto;overflow:visible;z-index:2147483000;pointer-events:none';
  var root = host.attachShadow({ mode: 'open' });
  root.innerHTML =
    '<style>' +
    ':host{all:initial}' +
    '*{box-sizing:border-box;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Inter,Roboto,sans-serif;font-size:13px;line-height:1.4;color:#1b263c}' +
    '.fixed{position:fixed;inset:0;pointer-events:none;z-index:5}' +
    '.fixed>*{pointer-events:auto}' +
    '.layer{position:absolute;inset:0;overflow:visible;z-index:2;pointer-events:none}' +
    '.hl{position:absolute;pointer-events:none;border:2px solid #19c6a8;background:rgba(25,198,168,.08);border-radius:3px;display:none;z-index:1}' +
    '.mask{position:fixed;inset:0;cursor:crosshair;z-index:4;display:none;pointer-events:auto}' +
    '.mask.on{display:block}' +
    '.fab{position:absolute;right:20px;bottom:20px;display:flex;gap:6px;align-items:center}' +
    '.btn{border:0;cursor:pointer;border-radius:999px;padding:10px 16px;font-weight:600;background:#1b263c;color:#fff;box-shadow:0 6px 20px rgba(0,0,0,.2);display:inline-flex;align-items:center;gap:8px;font-size:13px}' +
    '.btn *{color:inherit}.btn.on{background:#19c6a8;color:#06302a}' +
    '.btn.ghost{background:#fff;color:#1b263c;padding:10px 12px}' +
    '.btn .n{background:#19c6a8;color:#06302a;border-radius:999px;padding:1px 7px;font-size:11px;min-width:20px;text-align:center}' +
    '.hint{position:absolute;left:50%;top:16px;transform:translateX(-50%);background:#1b263c;color:#fff;padding:8px 14px;border-radius:999px;box-shadow:0 6px 20px rgba(0,0,0,.25);display:none}' +
    '.hint.on{display:block}' +
    '.pin{position:absolute;width:26px;height:26px;margin:-13px 0 0 -13px;border-radius:50% 50% 50% 0;transform:rotate(-45deg);background:#e5533d;color:#fff;border:2px solid #fff;box-shadow:0 3px 10px rgba(0,0,0,.3);cursor:pointer;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:11px;pointer-events:auto}' +
    '.pin span{transform:rotate(45deg)}' +
    '.pin.progress{background:#e69a17}.pin.resolved{background:#7a8aa3}.pin.approx{border-style:dashed}' +
    '.pin.with_the_team{background:#e5533d}.pin.needs_your_answer{background:#e69a17}.pin.done_please_check{background:#2fae8f}.pin.wont_do{background:#7a8aa3}' +
    '.pin.active{outline:3px solid #19c6a8;outline-offset:2px}' +
    '.pop{position:absolute;width:320px;background:#fff;border-radius:10px;box-shadow:0 12px 40px rgba(0,0,0,.28);padding:14px;margin-left:18px;margin-top:-10px;pointer-events:auto;z-index:5}' +
    '.pop.left{margin-left:-338px}' +
    '.pop h4{margin:0 0 8px;font-size:14px;display:flex;justify-content:space-between;align-items:center}' +
    '.pop .x{cursor:pointer;color:#7a8aa3;font-size:18px;line-height:1;padding:0 4px}' +
    '.pop label{display:block;font-size:11px;color:#5b6b85;margin:8px 0 3px;text-transform:uppercase;letter-spacing:.04em}' +
    '.pop input,.pop textarea,.pop select{width:100%;border:1px solid #d5dbe5;border-radius:6px;padding:7px 9px;font-size:13px;background:#fff;color:#1b263c}' +
    '.pop textarea{min-height:76px;resize:vertical}' +
    '.row{display:flex;gap:8px}.row>*{flex:1}' +
    '.act{display:flex;gap:8px;justify-content:flex-end;margin-top:12px;align-items:center}' +
    '.sm{border:0;cursor:pointer;border-radius:6px;padding:7px 12px;font-weight:600;font-size:12px;background:#1b263c;color:#fff}' +
    '.sm.ghost{background:#eef1f5;color:#1b263c}.sm.danger{background:#fbe4e0;color:#a3321f}' +
    '.meta{font-size:11px;color:#7a8aa3;margin-top:4px}' +
    '.txt{white-space:pre-wrap;margin:6px 0;font-size:13px}' +
    '.txt a{color:#0d6b58;word-break:break-all}' +
    '.loom{display:block;margin-top:6px;border:1px solid #eef1f5;border-radius:8px;overflow:hidden;text-decoration:none;color:inherit;background:#f7f9fb}' +
    '.loom img{display:block;width:100%;height:auto;background:#eef1f5}' +
    '.loom .lt{display:block;padding:6px 8px;font-size:12px;font-weight:600}' +
    '.tag{display:inline-block;font-size:10px;padding:2px 7px;border-radius:999px;background:#eef1f5;margin-right:4px;text-transform:uppercase;letter-spacing:.04em;font-weight:600}' +
    '.tag.bug{background:#fbe4e0;color:#a3321f}.tag.question{background:#e3f1ff;color:#1f5aa3}.tag.high{background:#fff0d6;color:#8a5a00}' +
    '.tag.open{background:#fbe4e0;color:#a3321f}.tag.progress{background:#fff0d6;color:#8a5a00}.tag.resolved{background:#e6f7f2;color:#0d6b58}' +
    '.tag.with_the_team{background:#fbe4e0;color:#a3321f}.tag.needs_your_answer{background:#fff0d6;color:#8a5a00}.tag.done_please_check{background:#e6f7f2;color:#0d6b58}.tag.wont_do{background:#eef1f5;color:#5b6b85}' +
    '.replies{border-top:1px solid #eef1f5;margin-top:10px;padding-top:8px;max-height:280px;overflow:auto}' +
    '.reply{margin-bottom:8px}.reply b{font-size:12px}' +
    '.panel{position:absolute;right:20px;bottom:70px;width:320px;max-height:70vh;overflow:auto;background:#fff;border-radius:10px;box-shadow:0 12px 40px rgba(0,0,0,.28);display:none}' +
    '.panel.on{display:block}' +
    '.panel .hd{padding:12px 14px;border-bottom:1px solid #eef1f5;display:flex;justify-content:space-between;align-items:center;font-weight:600;position:sticky;top:0;background:#fff}' +
    '.panel .hd a{font-size:12px;color:#0d6b58;text-decoration:none;font-weight:500}' +
    '.item{padding:10px 14px;border-bottom:1px solid #f3f5f8;cursor:pointer;display:flex;gap:10px}' +
    '.item:hover{background:#f7f9fb}' +
    '.item .num{width:22px;height:22px;border-radius:50%;background:#e5533d;color:#fff;font-size:11px;font-weight:700;display:flex;align-items:center;justify-content:center;flex:none}' +
    '.item .num.progress{background:#e69a17}.item .num.resolved{background:#7a8aa3}' +
    '.item .num.needs_your_answer{background:#e69a17}.item .num.done_please_check{background:#2fae8f}.item .num.wont_do{background:#7a8aa3}' +
    '.item .t{font-size:12px;overflow:hidden;text-overflow:ellipsis;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical}' +
    '.empty{padding:20px 14px;color:#7a8aa3;text-align:center}' +
    '.foot{padding:10px 14px;border-top:1px solid #eef1f5}.foot .sm{width:100%}' +
    '.toast{position:absolute;left:50%;bottom:80px;transform:translateX(-50%);background:#1b263c;color:#fff;padding:8px 14px;border-radius:8px;display:none}' +
    '.toast.on{display:block}' +
    '.files{margin-top:8px}.file{display:flex;align-items:center;gap:8px;padding:5px 0;border-top:1px solid #f3f5f8;font-size:12px}' +
    '.file img{width:36px;height:36px;object-fit:cover;border-radius:4px;background:#eef1f5}.file .ic{width:36px;height:36px;border-radius:4px;background:#eef1f5;display:flex;align-items:center;justify-content:center;font-size:9px;font-weight:700;color:#5b6b85;text-transform:uppercase}' +
    '.file a{color:#0d6b58;text-decoration:none;font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;flex:1}.file .rm{cursor:pointer;color:#a3321f;font-size:16px;padding:0 4px}' +
    '.attach{text-transform:none;letter-spacing:0;display:inline-flex;align-items:center;gap:6px;cursor:pointer;color:#0d6b58;font-weight:600;font-size:12px;margin-top:8px}.attach input{display:none}' +
    '.chips{display:flex;flex-wrap:wrap;gap:4px;margin-top:6px}.chip{background:#eef1f5;border-radius:999px;padding:2px 8px;font-size:11px;max-width:100%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}' +
    '@media (max-width:600px){.pop{width:calc(100vw - 32px);margin-left:0;left:16px!important}.panel{width:calc(100vw - 40px)}}' +
    '</style>' +
    '<div class="hl"></div>' +
    '<div class="mask"></div>' +
    '<div class="layer"></div>' +
    '<div class="fixed">' +
      '<div class="hint">Click anywhere on the page to leave a comment. Press Esc to cancel.</div>' +
      '<div class="panel"><div class="hd"><span>Comments on this page</span><a class="rev" target="_blank">Review all</a></div><div class="list"></div><div class="foot"></div></div>' +
      '<div class="toast"></div>' +
      '<div class="fab">' +
        '<button class="btn ghost list-btn" title="List comments">&#9776;</button>' +
        '<button class="btn ghost hide-btn" title="Hide resolved">&#10003;</button>' +
        '<button class="btn main"><span class="lbl">Feedback</span><span class="n">0</span></button>' +
      '</div>' +
    '</div>';

  var $ = function (s) { return root.querySelector(s); };
  var hl = $('.hl'), mask = $('.mask'), layer = $('.layer'), hint = $('.hint'), panel = $('.panel'),
      list = $('.list'), toast = $('.toast'), mainBtn = $('.btn.main'), countEl = $('.n');

  $('.rev').href = REVIEW + '?key=' + encodeURIComponent(key) + (window.VUFB_API ? '&api=' + encodeURIComponent(window.VUFB_API) : '');

  // WordPress: a control to tell the CRM a review pass on this page is done.
  if (IS_WP) {
    var fin = el('button', 'sm ghost', 'Finished reviewing');
    fin.onclick = function () {
      fin.disabled = true;
      api('round_finished', { page_url: location.href })
        .then(function () { say('Thanks \u2014 we\u2019ll take it from here.'); })
        .catch(function (e) { say('Failed: ' + e.message); })
        .then(function () { fin.disabled = false; });
    };
    $('.foot').appendChild(fin);
  }

  /* ---- helpers ---------------------------------------------------------- */
  function api(action, data) {
    return fetch(url(action), {
      cache: 'no-store',
      method: data ? 'POST' : 'GET',
      headers: { 'X-Feedback-Key': key, 'Content-Type': 'application/json' },
      body: data ? JSON.stringify(data) : undefined
    }).then(function (r) { return r.json().then(function (j) { if (!r.ok) throw new Error(j.error || r.status); return j; }); });
  }
  function say(msg) { toast.textContent = msg; toast.classList.add('on'); clearTimeout(say.t); say.t = setTimeout(function () { toast.classList.remove('on'); }, 2500); }
  function esc(s) { return String(s == null ? '' : s); }
  function el(tag, cls, text) { var e = document.createElement(tag); if (cls) e.className = cls; if (text != null) e.textContent = text; return e; }
  function fmt(iso) { var d = new Date(iso); return d.toLocaleDateString('en-GB', { day: 'numeric', month: 'short' }) + ' ' + d.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' }); }
  function getName() { try { return localStorage.getItem(LS_NAME) || ''; } catch (e) { return ''; } }
  function setName(n) { try { localStorage.setItem(LS_NAME, n); } catch (e) {} }

  function fileUrl(a, dl) { return url('file', '&f=' + encodeURIComponent(a.id) + '&key=' + encodeURIComponent(key) + (dl ? '&dl=1' : '')); }
  function fmtSize(b) { return b > 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB'; }
  function isImg(a) { return /\.(jpe?g|png|gif|webp)$/i.test(a.id); }
  function upload(pinId, author, files) {
    if (!files || !files.length) return Promise.resolve(null);
    var fd = new FormData(); fd.append('id', pinId); fd.append('author', author);
    for (var i = 0; i < files.length; i++) fd.append('files[]', files[i]);
    return fetch(url('upload'), { method: 'POST', cache: 'no-store', headers: { 'X-Feedback-Key': key }, body: fd })
      .then(function (r) { return r.json().then(function (j) { if (!r.ok) throw new Error(j.error || r.status); if (j.rejected && j.rejected.length) say('Not attached: ' + j.rejected.join(', ')); return j; }); });
  }
  function attachControl(label) {
    var wrap = el('label', 'attach'); wrap.appendChild(el('span', '', '\u{1F4CE} ' + (label || 'Attach images or documents')));
    var input = el('input'); input.type = 'file'; input.multiple = true; wrap.appendChild(input);
    var chips = el('div', 'chips');
    input.onchange = function () { chips.innerHTML = ''; for (var i = 0; i < input.files.length; i++) chips.appendChild(el('span', 'chip', input.files[i].name + ' · ' + fmtSize(input.files[i].size))); };
    var box = el('div'); box.appendChild(wrap); box.appendChild(chips); box.input = input;
    return box;
  }
  var loomCache = {};
  function safeHttpUrl(raw) {
    try {
      var u = new URL(raw);
      if (u.protocol !== 'http:' && u.protocol !== 'https:') return '';
      if (u.username || u.password) return '';
      return u.href;
    } catch (e) { return ''; }
  }
  function loomShareUrl(raw) {
    var href = safeHttpUrl(raw);
    if (!href) return '';
    var u = new URL(href);
    if (!/(^|\.)loom\.com$/i.test(u.hostname)) return '';
    var m = u.pathname.match(/^\/(share|embed|i)\/([A-Za-z0-9]+)/);
    return m ? 'https://www.loom.com/share/' + m[2] : '';
  }
  function fillReply(box, text) {
    var src = String(text == null ? '' : text);
    var re = /https?:\/\/[^\s<>"']+/gi;
    var last = 0, m, looms = [];
    while ((m = re.exec(src))) {
      if (m.index > last) box.appendChild(document.createTextNode(src.slice(last, m.index)));
      var raw = m[0].replace(/[),.;:!?]+$/, '');
      var trail = m[0].slice(raw.length);
      var href = safeHttpUrl(raw);
      if (href) {
        var a = el('a', '', raw);
        a.href = href; a.target = '_blank'; a.rel = 'noopener noreferrer';
        box.appendChild(a);
        var loom = loomShareUrl(href);
        if (loom && looms.indexOf(loom) < 0) looms.push(loom);
      } else {
        box.appendChild(document.createTextNode(m[0]));
        trail = '';
      }
      if (trail) box.appendChild(document.createTextNode(trail));
      last = m.index + m[0].length;
    }
    if (last < src.length) box.appendChild(document.createTextNode(src.slice(last)));
    looms.forEach(function (share) { box.appendChild(loomCard(share)); });
  }
  function loomCard(share) {
    var card = el('a', 'loom');
    card.href = share; card.target = '_blank'; card.rel = 'noopener noreferrer';
    var title = el('span', 'lt', 'Loom video');
    card.appendChild(title);
    function paint(meta) {
      if (!meta) return;
      if (meta.title) title.textContent = meta.title;
      if (meta.thumbnail && !card.querySelector('img')) {
        var im = el('img');
        im.alt = meta.title || 'Loom video';
        im.referrerPolicy = 'no-referrer';
        im.src = meta.thumbnail;
        card.insertBefore(im, title);
      }
    }
    if (loomCache[share]) { paint(loomCache[share]); return card; }
    fetch('https://www.loom.com/v1/oembed?url=' + encodeURIComponent(share), { credentials: 'omit' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (j) {
        if (!j) return;
        var thumb = typeof j.thumbnail_url === 'string' ? safeHttpUrl(j.thumbnail_url) : '';
        if (thumb) {
          var host = '';
          try { host = new URL(thumb).hostname; } catch (e) { host = ''; }
          if (!/(^|\.)loom\.com$/i.test(host)) thumb = '';
        }
        loomCache[share] = { title: typeof j.title === 'string' ? j.title : '', thumbnail: thumb };
        paint(loomCache[share]);
      })
      .catch(function () {});
    return card;
  }

  function fileList(p) {
    var box = el('div', 'files');
    (p.attachments || []).forEach(function (a) {
      var row = el('div', 'file');
      if (isImg(a)) { var im = el('img'); im.src = fileUrl(a); im.alt = ''; row.appendChild(im); }
      else row.appendChild(el('div', 'ic', a.id.split('.').pop()));
      var link = el('a', '', a.name); link.href = fileUrl(a, !isImg(a)); link.target = '_blank'; link.title = a.author + ' · ' + fmt(a.created); row.appendChild(link);
      row.appendChild(el('span', 'meta', fmtSize(a.size)));
      if (isAdmin) { var rm = el('span', 'rm', '×'); rm.title = 'Remove'; rm.onclick = function () { if (!confirm('Remove ' + a.name + '?')) return; api('unattach', { id: p.id, file: a.id }).then(function (j) { merge(j.pin); }); }; row.appendChild(rm); }
      box.appendChild(row);
    });
    return box;
  }

  function cssPath(node) {
    if (!(node instanceof Element)) return '';
    var parts = [];
    while (node && node.nodeType === 1 && node !== document.body) {
      var sel = node.tagName.toLowerCase();
      if (node.id && !/\d{3,}/.test(node.id)) { parts.unshift('#' + CSS.escape(node.id)); break; }
      var sib = node, n = 1;
      while ((sib = sib.previousElementSibling)) if (sib.tagName === node.tagName) n++;
      if (n > 1 || node.nextElementSibling) sel += ':nth-of-type(' + n + ')';
      parts.unshift(sel);
      node = node.parentElement;
    }
    return parts.join(' > ');
  }
  function resolve(pin) {
    var target = null;
    try { target = pin.selector ? document.querySelector(pin.selector) : null; } catch (e) {}
    if (target && target.getClientRects().length) {
      var r = target.getBoundingClientRect();
      return { x: r.left + r.width * pin.rx, y: r.top + r.height * pin.ry, approx: false };
    }
    return { x: pin.docX - window.scrollX, y: pin.docY - window.scrollY, approx: true };
  }
  function scrollPinIntoView(pin) {
    var pos = resolve(pin);
    window.scrollTo({ top: Math.max(0, window.scrollY + pos.y - window.innerHeight / 3), behavior: 'smooth' });
  }

  /* ---- render ----------------------------------------------------------- */
  function visible() { return pins.filter(function (p) { return samePage(p) && !(hideResolved && isResolved(p.status)); }); }
  function render() {
    var vis = visible();
    var draft = layer.querySelector('.pop.draft');
    if (draft) {
      vis.forEach(function (p) {
        var m = layer.querySelector('.pin[data-id="' + p.id + '"]');
        if (!m) return;
        var pos = resolve(p);
        m.style.left = pos.x + 'px'; m.style.top = pos.y + 'px';
      });
      var marker = layer.querySelector('.pin.draft');
      if (marker && marker._fbPos) {
        marker.style.left = (marker._fbPos.x - window.scrollX) + 'px';
        marker.style.top = (marker._fbPos.y - window.scrollY) + 'px';
        draft.style.left = marker.style.left;
        draft.style.top = marker.style.top;
      }
      countEl.textContent = pins.filter(function (p) { return samePage(p) && !isResolved(p.status); }).length;
      renderList(vis);
      return;
    }
    layer.innerHTML = '';
    vis.forEach(function (p, i) {
      var pos = resolve(p);
      var m = el('div', 'pin ' + statusClass(p.status) + (pos.approx ? ' approx' : '') + (openId === p.id ? ' active' : ''));
      m.style.left = pos.x + 'px'; m.style.top = pos.y + 'px';
      m.title = p.text; m.dataset.id = p.id;
      m.appendChild(el('span', '', i + 1));
      m.addEventListener('click', function (e) { e.stopPropagation(); openId = openId === p.id ? null : p.id; render(); });
      layer.appendChild(m);
      if (openId === p.id) layer.appendChild(popup(p, pos));
    });
    var pageCount = pins.filter(function (p) { return samePage(p) && !isResolved(p.status); }).length;
    countEl.textContent = pageCount;
    renderList(vis);
  }
  function placePop(pop, pos) {
    pop.style.left = pos.x + 'px'; pop.style.top = pos.y + 'px';
    if (pos.x + 350 > window.innerWidth) pop.classList.add('left');
  }
  function popup(p, pos) {
    var pop = el('div', 'pop'); placePop(pop, pos);
    var h = el('h4'); h.appendChild(el('span', '', p.author + ' · ' + fmt(p.created)));
    var x = el('span', 'x', '×'); x.onclick = function () { openId = null; render(); }; h.appendChild(x); pop.appendChild(h);
    var tags = el('div');
    tags.appendChild(el('span', 'tag ' + statusClass(p.status), statusLabel(p.status)));
    tags.appendChild(el('span', 'tag ' + p.type, p.type));
    if (p.priority === 'high') tags.appendChild(el('span', 'tag high', 'high priority'));
    pop.appendChild(tags);
    pop.appendChild(el('div', 'txt', p.text));
    if (p.snippet) pop.appendChild(el('div', 'meta', 'On: "' + p.snippet + '"'));
    if (pos.approx) pop.appendChild(el('div', 'meta', 'Element moved since this was pinned; position is approximate.'));
    if (p.replies && p.replies.length) {
      var rs = el('div', 'replies');
      p.replies.forEach(function (r) { var d = el('div', 'reply'); d.appendChild(el('b', '', r.author + ' · ' + fmt(r.created))); var t = el('div', 'txt'); fillReply(t, r.text); d.appendChild(t); rs.appendChild(d); });
      pop.appendChild(rs);
    }
    if (p.attachments && p.attachments.length) pop.appendChild(fileList(p));
    // When the CRM has marked a change done, invite the reviewer to confirm it.
    if (p.status === 'done_please_check') {
      pop.appendChild(el('div', 'meta', 'Vu has made this change: does it look right?'));
      var ok = el('button', 'sm', 'This looks right'); ok.style.marginTop = '8px';
      ok.onclick = function () {
        var name = getName() || prompt('Your name') || ''; if (!name) return; setName(name);
        ok.disabled = true;
        api('reply', { id: p.id, author: name, text: 'This looks right', confirming: true })
          .then(function (j) { merge(j.pin); say('Thanks!'); })
          .catch(function (e) { ok.disabled = false; say('Failed: ' + e.message); });
      };
      pop.appendChild(ok);
    }
    var ta = el('textarea'); ta.placeholder = 'Reply…'; ta.style.marginTop = '8px'; ta.style.minHeight = '44px'; pop.appendChild(ta);
    var att = attachControl('Attach files'); pop.appendChild(att);
    var act = el('div', 'act');
    if (isAdmin) {
      // The CRM owns the status when the hub is on, so the control is hidden.
      if (!IS_HUB) {
        var sel = el('select'); (IS_WP ? WP_STATUS_OPTS : HTML_STATUS_OPTS).forEach(function (o) { var op = el('option', '', o[1]); op.value = o[0]; if (o[0] === p.status) op.selected = true; sel.appendChild(op); });
        sel.onchange = function () { api('status', { id: p.id, status: sel.value }).then(function (j) { merge(j.pin); say('Status updated'); }).catch(function (e) { say('Failed: ' + e.message); }); };
        act.appendChild(sel);
      }
      // A comment the CRM already holds can't be deleted here.
      if (!(p.locked === true || p.deletable === false)) {
        var del = el('button', 'sm danger', 'Delete'); del.onclick = function () { if (!confirm('Delete this comment?')) return; api('delete', { id: p.id }).then(function () { pins = pins.filter(function (q) { return q.id !== p.id; }); openId = null; render(); }); }; act.appendChild(del);
      }
    }
    var rep = el('button', 'sm', 'Reply'); rep.onclick = function () {
      var name = getName() || prompt('Your name') || ''; if (!name) return; setName(name);
      var files = att.input.files, text = ta.value.trim();
      if (!text && !files.length) return;
      rep.disabled = true;
      var hubFiles = IS_HUB && files.length;
      var chain = (text || hubFiles) ? api('reply', { id: p.id, author: name, text: text, confirming: false, files_pending: hubFiles }) : Promise.resolve(null);
      chain.then(function () { return upload(p.id, name, files); })
        .then(function (j) { return j ? j : api('list').then(function (l) { return { pin: l.pins.find(function (q) { return q.id === p.id; }) }; }); })
        .then(function (j) { merge(j.pin); }).catch(function (e) {
          var release = IS_HUB ? api('hub_release', { id: p.id }).catch(function () {}) : Promise.resolve();
          release.then(function () { rep.disabled = false; say('Failed: ' + e.message); });
        });
    }; act.appendChild(rep);
    pop.appendChild(act);
    return pop;
  }
  function merge(pin) { var i = pins.findIndex(function (q) { return q.id === pin.id; }); if (i < 0) pins.push(pin); else pins[i] = pin; render(); }

  function renderList(vis) {
    list.innerHTML = '';
    if (!vis.length) { list.appendChild(el('div', 'empty', 'No comments on this page yet.')); return; }
    vis.forEach(function (p, i) {
      var it = el('div', 'item');
      it.appendChild(el('div', 'num ' + statusClass(p.status), i + 1));
      var t = el('div'); t.appendChild(el('div', 't', p.text)); t.appendChild(el('div', 'meta', p.author + ' · ' + fmt(p.created))); it.appendChild(t);
      it.onclick = function () { openId = p.id; render(); scrollPinIntoView(p); };
      list.appendChild(it);
    });
  }

  /* ---- element grab (hub only uses it; fail closed) --------------------- */
  var SHOT_MAX = 400000;
  function waitPaint() {
    return new Promise(function (resolve) {
      requestAnimationFrame(function () { requestAnimationFrame(resolve); });
    });
  }
  function hideChrome() {
    host.setAttribute('data-fb-prev-vis', host.style.visibility || '');
    host.style.visibility = 'hidden';
  }
  function showChrome() {
    host.style.visibility = host.getAttribute('data-fb-prev-vis') || '';
    host.removeAttribute('data-fb-prev-vis');
  }
  function inlineClone(src, dst) {
    if (!src || !dst || src.nodeType !== 1 || dst.nodeType !== 1) return;
    try {
      var cs = window.getComputedStyle(src);
      var css = '';
      for (var i = 0; i < cs.length; i++) {
        var prop = cs[i];
        css += prop + ':' + cs.getPropertyValue(prop) + ';';
      }
      dst.setAttribute('style', css);
    } catch (e) {}
    dst.removeAttribute('id');
    if (src.tagName === 'IMG') {
      try {
        var ic = document.createElement('canvas');
        ic.width = src.naturalWidth || src.width || 0;
        ic.height = src.naturalHeight || src.height || 0;
        if (ic.width && ic.height) {
          ic.getContext('2d').drawImage(src, 0, 0);
          dst.setAttribute('src', ic.toDataURL('image/png'));
        }
      } catch (e2) {
        dst.removeAttribute('src');
      }
    }
    if (src.tagName === 'CANVAS') {
      try {
        dst.style.backgroundImage = 'url(' + src.toDataURL('image/png') + ')';
        dst.style.backgroundSize = '100% 100%';
      } catch (e3) {}
    }
    var sc = src.children, dc = dst.children;
    var n = Math.min(sc.length, dc.length);
    for (var j = 0; j < n; j++) inlineClone(sc[j], dc[j]);
  }
  function colourAlpha(c) {
    if (!c || c === 'transparent') return 0;
    var m = String(c).match(/rgba?\(([^)]+)\)/i);
    if (!m) return 1;
    var p = m[1].split(/[,\s/]+/).filter(Boolean);
    return p.length > 3 ? parseFloat(p[3]) : 1;
  }
  function backdropColour(node) {
    var n = node;
    while (n && n.nodeType === 1) {
      try {
        var c = window.getComputedStyle(n).backgroundColor;
        if (colourAlpha(c) > 0) return c;
      } catch (e) {}
      n = n.parentElement;
    }
    return '#ffffff';
  }
  function paintAncestors(wrap, target, x1, y1) {
    var nodes = [], n = target.parentElement;
    while (n && n.nodeType === 1) { nodes.push(n); n = n.parentElement; }
    nodes.reverse();
    nodes.forEach(function (node) {
      var cs;
      try { cs = window.getComputedStyle(node); } catch (e) { return; }
      var hasImg = cs.backgroundImage && cs.backgroundImage !== 'none';
      if (!hasImg && colourAlpha(cs.backgroundColor) === 0) return;
      var r = node.getBoundingClientRect();
      var layer = document.createElement('div');
      layer.setAttribute('style',
        'position:absolute;margin:0;padding:0;pointer-events:none;' +
        'left:' + (r.left - x1) + 'px;top:' + (r.top - y1) + 'px;' +
        'width:' + Math.max(0, r.width) + 'px;height:' + Math.max(0, r.height) + 'px;' +
        'opacity:' + cs.opacity + ';' +
        'background-color:' + cs.backgroundColor + ';' +
        'background-image:' + cs.backgroundImage + ';' +
        'background-size:' + cs.backgroundSize + ';' +
        'background-position:' + cs.backgroundPosition + ';' +
        'background-repeat:' + cs.backgroundRepeat + ';' +
        'background-origin:' + cs.backgroundOrigin + ';' +
        'background-clip:' + cs.backgroundClip + ';'
      );
      wrap.appendChild(layer);
    });
  }
  function jpegUnderCap(canvas, fill) {
    var quality = 0.82, scale = 1, cur = canvas;
    var ground = fill || '#ffffff';
    function bytesOf(url) {
      var b64 = (url.split(',')[1] || '').replace(/\s+/g, '');
      return Math.floor(b64.length * 3 / 4);
    }
    function encode() {
      return cur.toDataURL('image/jpeg', quality);
    }
    var url = encode();
    var guard = 0;
    while (bytesOf(url) > SHOT_MAX && guard < 12) {
      guard++;
      if (quality > 0.45) {
        quality -= 0.12;
      } else {
        scale *= 0.75;
        var next = document.createElement('canvas');
        next.width = Math.max(1, Math.round(canvas.width * scale));
        next.height = Math.max(1, Math.round(canvas.height * scale));
        var ctx = next.getContext('2d');
        ctx.fillStyle = ground;
        ctx.fillRect(0, 0, next.width, next.height);
        ctx.drawImage(canvas, 0, 0, next.width, next.height);
        cur = next;
        quality = 0.72;
      }
      url = encode();
    }
    if (bytesOf(url) > SHOT_MAX) return '';
    if (url.indexOf('data:image/jpeg;base64,') !== 0) return '';
    return url;
  }
  function grabVisible(el) {
    var r = el.getBoundingClientRect();
    var x1 = Math.max(0, r.left), y1 = Math.max(0, r.top);
    var x2 = Math.min(window.innerWidth, r.right), y2 = Math.min(window.innerHeight, r.bottom);
    var visW = Math.round(x2 - x1), visH = Math.round(y2 - y1);
    if (visW < 2 || visH < 2) return Promise.resolve('');
    var elW = Math.max(1, Math.round(r.width)), elH = Math.max(1, Math.round(r.height));
    var ox = Math.round(x1 - r.left), oy = Math.round(y1 - r.top);
    var clone;
    try { clone = el.cloneNode(true); } catch (e) { return Promise.resolve(''); }
    inlineClone(el, clone);
    clone.style.margin = '0';
    clone.style.position = 'absolute';
    clone.style.left = (-ox) + 'px';
    clone.style.top = (-oy) + 'px';
    clone.style.width = elW + 'px';
    clone.style.height = elH + 'px';
    var ground = backdropColour(el);
    var wrap = document.createElement('div');
    wrap.setAttribute('xmlns', 'http://www.w3.org/1999/xhtml');
    wrap.setAttribute('style', 'width:' + visW + 'px;height:' + visH + 'px;overflow:hidden;position:relative;background:' + ground + ';margin:0;padding:0;');
    paintAncestors(wrap, el, x1, y1);
    wrap.appendChild(clone);
    var xhtml;
    try { xhtml = new XMLSerializer().serializeToString(wrap); } catch (e4) { return Promise.resolve(''); }
    var svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' + visW + '" height="' + visH + '"><foreignObject width="100%" height="100%">' + xhtml + '</foreignObject></svg>';
    return new Promise(function (resolve) {
      var img = new Image();
      var done = false;
      var timer = setTimeout(function () { if (!done) { done = true; resolve(''); } }, 4000);
      img.onload = function () {
        if (done) return;
        done = true;
        clearTimeout(timer);
        try {
          var canvas = document.createElement('canvas');
          canvas.width = visW;
          canvas.height = visH;
          var ctx = canvas.getContext('2d');
          ctx.fillStyle = ground;
          ctx.fillRect(0, 0, visW, visH);
          ctx.drawImage(img, 0, 0);
          resolve(jpegUnderCap(canvas, ground));
        } catch (e5) {
          resolve('');
        }
      };
      img.onerror = function () {
        if (done) return;
        done = true;
        clearTimeout(timer);
        resolve('');
      };
      img.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(svg);
    });
  }
  function captureElement(el) {
    hideChrome();
    return waitPaint().then(function () { return grabVisible(el); }).then(function (shot) {
      showChrome();
      return shot || '';
    }).catch(function () {
      showChrome();
      return '';
    });
  }

  /* ---- new pin form ----------------------------------------------------- */
  function newPinForm(target, pos, rx, ry, shot) {
    openId = null; render();
    var view = { x: pos.x - window.scrollX, y: pos.y - window.scrollY };
    var pop = el('div', 'pop draft'); placePop(pop, view);
    var h = el('h4'); h.appendChild(el('span', '', 'New comment'));
    var x = el('span', 'x', '×'); x.onclick = function () { pop.remove(); marker.remove(); }; h.appendChild(x); pop.appendChild(h);
    var marker = el('div', 'pin active draft'); marker._fbPos = pos; marker.style.left = view.x + 'px'; marker.style.top = view.y + 'px'; marker.appendChild(el('span', '', '+')); layer.appendChild(marker);

    pop.appendChild(el('label', '', 'Your name'));
    var name = el('input'); name.value = getName(); name.placeholder = 'Name'; pop.appendChild(name);
    pop.appendChild(el('label', '', 'Comment'));
    var ta = el('textarea'); ta.placeholder = 'What should change here?'; pop.appendChild(ta);
    var row = el('div', 'row');
    var typeW = el('div'); typeW.appendChild(el('label', '', 'Type'));
    var type = el('select'); [['change', 'Change'], ['bug', 'Bug'], ['question', 'Question']].forEach(function (o) { var e = el('option', '', o[1]); e.value = o[0]; type.appendChild(e); }); typeW.appendChild(type);
    var priW = el('div'); priW.appendChild(el('label', '', 'Priority'));
    var pri = el('select'); [['normal', 'Normal'], ['high', 'High'], ['low', 'Low']].forEach(function (o) { var e = el('option', '', o[1]); e.value = o[0]; pri.appendChild(e); }); priW.appendChild(pri);
    row.appendChild(typeW); row.appendChild(priW); pop.appendChild(row);
    var att = attachControl(); pop.appendChild(att);
    var act = el('div', 'act');
    var cancel = el('button', 'sm ghost', 'Cancel'); cancel.onclick = x.onclick; act.appendChild(cancel);
    var save = el('button', 'sm', 'Save comment'); act.appendChild(save); pop.appendChild(act);
    save.onclick = function () {
      if (!ta.value.trim()) { ta.focus(); return; }
      setName(name.value.trim());
      save.disabled = true; save.textContent = 'Saving…';
      var payload = { pin: {
        page: page, title: document.title, author: name.value.trim() || 'Anonymous', type: type.value, priority: pri.value, text: ta.value.trim(),
        selector: cssPath(target), rx: rx, ry: ry, docX: Math.round(pos.x), docY: Math.round(pos.y),
        snippet: (target.innerText || target.alt || target.tagName).trim().replace(/\s+/g, ' ').slice(0, 120),
        viewport: window.innerWidth + 'x' + window.innerHeight, ua: navigator.userAgent
      } };
      if (shot) payload.pin.screenshot = shot;
      if (IS_HUB && att.input.files.length) payload.files_pending = true;
      api('add', payload).then(function (j) {
        var files = att.input.files;
        if (files.length) {
          save.textContent = 'Uploading…';
          return upload(j.pin.id, j.pin.author, files).catch(function (e) {
            say('Comment saved but files failed: ' + e.message);
            return IS_HUB ? api('hub_release', { id: j.pin.id }).catch(function () { return j; }).then(function () { return j; }) : j;
          });
        }
        return j;
      }).then(function (j) { pop.remove(); marker.remove(); pins.push(j.pin); openId = j.pin.id; render(); say('Saved. Thanks!'); })
        .catch(function (e) { save.disabled = false; save.textContent = 'Save comment'; say('Failed: ' + e.message); });
    };
    layer.appendChild(pop);
    setTimeout(function () { ta.focus(); }, 50);
  }

  /* ---- pin mode ----------------------------------------------------------- */
  function setPinMode(on) {
    pinMode = on;
    mask.classList.toggle('on', on); hint.classList.toggle('on', on); mainBtn.classList.toggle('on', on);
    $('.lbl').textContent = on ? 'Cancel' : 'Feedback';
    if (!on) hl.style.display = 'none';
  }
  function under(e) {
    mask.style.display = 'none';
    var t = document.elementFromPoint(e.clientX, e.clientY);
    mask.style.display = '';
    if (!t || t === host || host.contains(t)) return null;
    return t;
  }
  mask.addEventListener('mousemove', function (e) {
    var t = under(e); if (!t) { hl.style.display = 'none'; return; }
    var r = t.getBoundingClientRect();
    hl.style.display = 'block'; hl.style.left = r.left + 'px'; hl.style.top = r.top + 'px'; hl.style.width = r.width + 'px'; hl.style.height = r.height + 'px';
  });
  mask.addEventListener('click', function (e) {
    var t = under(e); if (!t) return;
    var r = t.getBoundingClientRect();
    var rx = r.width ? (e.clientX - r.left) / r.width : .5, ry = r.height ? (e.clientY - r.top) / r.height : .5;
    setPinMode(false);
    captureElement(t).then(function (shot) {
      newPinForm(t, { x: e.clientX + window.scrollX, y: e.clientY + window.scrollY }, rx, ry, shot);
    });
  });
  mainBtn.addEventListener('click', function () { panel.classList.remove('on'); setPinMode(!pinMode); });
  $('.list-btn').addEventListener('click', function () { setPinMode(false); panel.classList.toggle('on'); });
  $('.hide-btn').addEventListener('click', function () { hideResolved = !hideResolved; this.classList.toggle('on', hideResolved); this.title = hideResolved ? 'Show resolved' : 'Hide resolved'; render(); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { setPinMode(false); if (openId) { openId = null; render(); } } });

  /* ---- reposition on layout change --------------------------------------- */
  var raf; function schedule() { cancelAnimationFrame(raf); raf = requestAnimationFrame(render); }
  window.addEventListener('resize', schedule);
  window.addEventListener('load', schedule);
  window.addEventListener('scroll', schedule, true);
  if (window.visualViewport) {
    visualViewport.addEventListener('scroll', schedule);
    visualViewport.addEventListener('resize', schedule);
  }
  if (window.ResizeObserver) new ResizeObserver(schedule).observe(document.documentElement);
  if (document.fonts && document.fonts.ready) document.fonts.ready.then(schedule);

  /* ---- boot --------------------------------------------------------------- */
  function boot() {
    document.documentElement.appendChild(host);
    api('list').then(function (j) {
      pins = j.pins || []; isAdmin = !!j.admin;
      if (hash) { openId = hash[1]; var p = pins.find(function (q) { return q.id === openId; }); if (p) setTimeout(function () { scrollPinIntoView(p); render(); }, 300); }
      render();
      setTimeout(schedule, 800);
    }).catch(function (e) {
      if (String(e.message) === 'forbidden') { try { localStorage.removeItem(LS_KEY); } catch (x) {} host.remove(); return; }
      say('Feedback: could not load (' + e.message + ')');
    });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot); else boot();
})();
