/**
 * Withdrawal Limits panel — injected when the "Withdrawals" tab is active
 * in the admin CRM. Works with tab-based navigation (no URL changes).
 * Auth: Bearer token from localStorage("chainiq_admin_token").
 *
 * UX model:
 *   1. Search & select a client.
 *   2. Pick an asset from the dropdown (USD · BTC · ETH · USDT · CARD).
 *   3. A detail card shows current limits + live usage bars + "Set by" info.
 *   4. Edit / remove limits inline within the card.
 *   5. A compact summary strip at the bottom shows all 5 assets at a glance.
 */
(function () {
  'use strict';

  var PANEL_ID   = 'wl-limits-panel';
  var STYLE_ID   = 'wl-limits-style';
  var ASSETS     = ['USD', 'BTC', 'ETH', 'USDT', 'CARD', 'SOL', 'BNB', 'DOGE', 'TRX', 'USDC', 'BCH', 'LINK'];
  var ASSET_ICON = { USD: '💵', BTC: '₿', ETH: 'Ξ', USDT: '₮', CARD: '💳', SOL: '◎', BNB: '⬡', DOGE: 'Ð', TRX: '⚡', USDC: 'Ⓤ', BCH: 'Ƀ', LINK: '🔗' };
  var DECIMALS   = { USD: 2, BTC: 8, ETH: 9, USDT: 2, CARD: 2, SOL: 9, BNB: 8, DOGE: 8, TRX: 6, USDC: 6, BCH: 8, LINK: 9 };
  var MULTIPLIER = { USD: 100, BTC: 1e8, ETH: 1e9, USDT: 100, CARD: 100, SOL: 1e9, BNB: 1e8, DOGE: 1e8, TRX: 1e6, USDC: 1e6, BCH: 1e8, LINK: 1e9 };

  var selectedUser     = null;
  var limitsMap        = {};
  var usageMap         = {};
  var activeAsset      = null;   // asset shown in detail card
  var isEditing        = false;  // whether the edit form is open
  var confirmingDelete = false;  // whether the inline delete confirm is shown
  var searchTimer      = null;
  var toastTimer       = null;
  var injecting        = false;
  var retries          = 0;

  /* ─── Auth ─────────────────────────────────────────────────────────────── */
  function authHdrs() {
    var t = localStorage.getItem('chainiq_admin_token');
    var h = { 'Content-Type': 'application/json' };
    if (t) h['Authorization'] = 'Bearer ' + t;
    return h;
  }
  function apiGet(url) {
    return fetch(url, { headers: authHdrs() }).then(function (r) {
      if (!r.ok) return r.json().then(function (e) { throw new Error((e.error && e.error.message) || ('HTTP ' + r.status)); });
      return r.json();
    });
  }
  function apiPut(url, body) {
    return fetch(url, { method: 'PUT', headers: authHdrs(), body: JSON.stringify(body) }).then(function (r) {
      if (!r.ok) return r.json().then(function (e) { throw new Error((e.error && e.error.message) || ('HTTP ' + r.status)); });
      return r.json();
    });
  }
  function apiDelete(url) {
    return fetch(url, { method: 'DELETE', headers: authHdrs() }).then(function (r) {
      if (!r.ok) return r.json().then(function (e) { throw new Error((e.error && e.error.message) || ('HTTP ' + r.status)); });
      return r.json();
    });
  }

  /* ─── Unit helpers ──────────────────────────────────────────────────────── */
  function toMinor(val, asset) {
    if (val === null || val === '' || val === undefined) return null;
    var n = parseFloat(val);
    if (isNaN(n) || n <= 0) return null;
    return Math.round(n * MULTIPLIER[asset]);
  }
  function toDisplay(minor, asset) {
    if (minor === null || minor === undefined) return null;
    return Number(minor) / MULTIPLIER[asset];
  }
  function fmt(minor, asset) {
    if (minor === null || minor === undefined) return '—';
    return toDisplay(minor, asset).toFixed(DECIMALS[asset]) + ' ' + asset;
  }
  function fmtRelTime(isoStr) {
    if (!isoStr) return '';
    try {
      var diff = Math.floor((Date.now() - new Date(isoStr).getTime()) / 1000);
      if (diff < 60)         return 'just now';
      if (diff < 3600)       return Math.floor(diff / 60) + 'm ago';
      if (diff < 86400)      return Math.floor(diff / 3600) + 'h ago';
      if (diff < 86400 * 30) return Math.floor(diff / 86400) + 'd ago';
      return new Date(isoStr).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });
    } catch (_) { return ''; }
  }
  function initials(name) {
    return (name || '?').trim().split(/\s+/).slice(0, 2).map(function (w) { return w[0] || ''; }).join('').toUpperCase() || '?';
  }
  function esc(s) {
    return String(s || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  }

  /* ─── Progress bar ───────────────────────────────────────────────────────── */
  function usageBar(usedMinor, limitMinor, asset, label) {
    if (limitMinor === null || limitMinor === undefined || limitMinor === 0) return '';
    var pct = Math.min(100, Math.round((usedMinor / limitMinor) * 100));
    var cls = pct >= 90 ? 'wl-bar-red' : pct >= 70 ? 'wl-bar-amber' : 'wl-bar-green';
    return [
      '<div class="wl-usage-row">',
        '<span class="wl-usage-lbl">' + label + '</span>',
        '<span class="wl-usage-val">' + fmt(usedMinor, asset) + ' of ' + fmt(limitMinor, asset) + '</span>',
        '<span class="wl-usage-pct ' + (pct >= 90 ? 'wl-pct-red' : pct >= 70 ? 'wl-pct-amber' : '') + '">' + pct + '%</span>',
      '</div>',
      '<div class="wl-bar-wrap" title="' + pct + '% used">',
        '<div class="wl-bar-fill ' + cls + '" style="width:' + pct + '%"></div>',
      '</div>',
    ].join('');
  }

  /* ─── Tab detection ─────────────────────────────────────────────────────── */
  function isWithdrawalsActive() {
    var btns = document.querySelectorAll('.aax-super-admin-tab-btn.aax-active, .aax-tab-btn.aax-active');
    for (var i = 0; i < btns.length; i++) {
      if (btns[i].textContent.replace(/[0-9+]/g, '').trim() === 'Withdrawals') return true;
    }
    return false;
  }
  function findContainer() {
    return document.querySelector('.aax-super-admin-content') ||
           document.querySelector('.aax-main-content') ||
           document.querySelector('.main-content');
  }

  /* ─── CSS ───────────────────────────────────────────────────────────────── */
  function injectStyle() {
    if (document.getElementById(STYLE_ID)) return;
    var s = document.createElement('style');
    s.id  = STYLE_ID;
    s.textContent = [
      /* Panel shell */
      '#'+PANEL_ID+'{background:var(--ui-surface,#1e2026);border:1px solid var(--ui-border,#2b3139);border-radius:12px;padding:20px;margin-bottom:20px;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;box-sizing:border-box;}',
      '#'+PANEL_ID+' *{box-sizing:border-box;}',
      /* Header */
      '#'+PANEL_ID+' .wl-hdr{display:flex;align-items:center;gap:10px;margin-bottom:16px;}',
      '#'+PANEL_ID+' .wl-icon{width:28px;height:28px;background:rgba(240,185,11,.12);border-radius:8px;display:flex;align-items:center;justify-content:center;color:#f0b90b;font-size:13px;flex-shrink:0;}',
      '#'+PANEL_ID+' .wl-ttl{font-size:15px;font-weight:600;color:var(--ui-text-on-surface,#eaecef);}',
      '#'+PANEL_ID+' .wl-sub{font-size:12px;color:var(--ui-text-muted,#707a8a);margin-left:auto;}',
      /* Client search */
      '#'+PANEL_ID+' .wl-sw{position:relative;margin-bottom:12px;}',
      '#'+PANEL_ID+' .wl-si-icon{position:absolute;left:11px;top:50%;transform:translateY(-50%);color:var(--ui-text-muted,#707a8a);font-size:12px;pointer-events:none;}',
      '#'+PANEL_ID+' .wl-inp{width:100%;background:var(--ui-input-bg,#1e2329);border:1px solid var(--ui-border,#2b3139);border-radius:8px;color:var(--ui-text-on-surface,#eaecef);font-size:14px;padding:9px 12px 9px 34px;outline:none;transition:border-color .15s,box-shadow .15s;}',
      '#'+PANEL_ID+' .wl-inp:focus{border-color:#f0b90b;box-shadow:0 0 0 3px rgba(240,185,11,.25);}',
      '#'+PANEL_ID+' .wl-inp::placeholder{color:var(--ui-text-muted,#707a8a);}',
      /* Search dropdown */
      '#'+PANEL_ID+' .wl-dd{position:absolute;top:calc(100% + 4px);left:0;right:0;background:var(--ui-surface-hover,#2b3139);border:1px solid var(--ui-border-strong,#3a434f);border-radius:8px;z-index:9999;max-height:260px;overflow-y:auto;box-shadow:0 8px 24px rgba(0,0,0,.5);}',
      '#'+PANEL_ID+' .wl-dd-item{display:flex;align-items:center;gap:10px;padding:9px 12px;cursor:pointer;transition:background .1s;}',
      '#'+PANEL_ID+' .wl-dd-item:hover,#'+PANEL_ID+' .wl-dd-item:focus{background:rgba(255,255,255,.06);outline:none;}',
      '#'+PANEL_ID+' .wl-av{width:30px;height:30px;border-radius:50%;background:#f0b90b;color:#0b0e11;display:flex;align-items:center;justify-content:center;font-size:11px;font-weight:700;flex-shrink:0;}',
      '#'+PANEL_ID+' .wl-dn{font-size:13px;font-weight:500;color:var(--ui-text-on-surface,#eaecef);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}',
      '#'+PANEL_ID+' .wl-de{font-size:11px;color:var(--ui-text-soft,#848e9c);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}',
      '#'+PANEL_ID+' .wl-dd-empty{padding:14px;text-align:center;color:var(--ui-text-muted,#707a8a);font-size:13px;}',
      /* Selected client badge */
      '#'+PANEL_ID+' .wl-sel{display:flex;align-items:center;gap:10px;padding:10px 12px;background:rgba(240,185,11,.07);border:1px solid rgba(240,185,11,.4);border-radius:8px;margin-bottom:14px;}',
      '#'+PANEL_ID+' .wl-sel-info{flex:1;min-width:0;}',
      '#'+PANEL_ID+' .wl-sel-name{font-size:13px;font-weight:500;color:var(--ui-text-on-surface,#eaecef);}',
      '#'+PANEL_ID+' .wl-sel-email{font-size:11px;color:var(--ui-text-soft,#848e9c);}',
      '#'+PANEL_ID+' .wl-x{background:none;border:none;color:var(--ui-text-muted,#707a8a);cursor:pointer;font-size:15px;padding:2px 4px;border-radius:4px;line-height:1;transition:color .12s;}',
      '#'+PANEL_ID+' .wl-x:hover{color:#f6465d;}',
      /* Asset picker row */
      '#'+PANEL_ID+' .wl-picker{display:flex;align-items:center;gap:10px;margin-bottom:14px;}',
      '#'+PANEL_ID+' .wl-picker-lbl{font-size:12px;font-weight:600;color:var(--ui-text-muted,#707a8a);text-transform:uppercase;letter-spacing:.4px;white-space:nowrap;}',
      '#'+PANEL_ID+' .wl-asset-sel{flex:1;background:var(--ui-input-bg,#1e2329);border:1px solid var(--ui-border,#2b3139);border-radius:8px;color:var(--ui-text-on-surface,#eaecef);font-size:14px;padding:9px 12px;outline:none;transition:border-color .15s;cursor:pointer;appearance:none;-webkit-appearance:none;background-image:url("data:image/svg+xml,%3Csvg xmlns=\'http://www.w3.org/2000/svg\' width=\'12\' height=\'8\' fill=\'none\'%3E%3Cpath d=\'M1 1l5 5 5-5\' stroke=\'%23707a8a\' stroke-width=\'1.5\' stroke-linecap=\'round\' stroke-linejoin=\'round\'/%3E%3C/svg%3E");background-repeat:no-repeat;background-position:right 12px center;}',
      '#'+PANEL_ID+' .wl-asset-sel:focus{border-color:#f0b90b;box-shadow:0 0 0 3px rgba(240,185,11,.25);}',
      /* Detail card */
      '#'+PANEL_ID+' .wl-card{background:var(--ui-input-bg,#1e2329);border:1px solid var(--ui-border,#2b3139);border-radius:10px;padding:16px;margin-bottom:14px;}',
      '#'+PANEL_ID+' .wl-card-hdr{display:flex;align-items:center;gap:10px;margin-bottom:14px;}',
      '#'+PANEL_ID+' .wl-asset-badge{width:36px;height:36px;border-radius:9px;background:rgba(240,185,11,.12);border:1px solid rgba(240,185,11,.25);display:flex;align-items:center;justify-content:center;font-size:16px;flex-shrink:0;}',
      '#'+PANEL_ID+' .wl-asset-name{font-size:15px;font-weight:600;color:var(--ui-text-on-surface,#eaecef);}',
      '#'+PANEL_ID+' .wl-asset-status{margin-left:auto;font-size:11px;padding:3px 8px;border-radius:4px;font-weight:600;}',
      '#'+PANEL_ID+' .wl-status-on{background:rgba(14,203,129,.12);color:#0ecb81;border:1px solid rgba(14,203,129,.2);}',
      '#'+PANEL_ID+' .wl-status-off{background:var(--ui-surface-hover,#2b3139);color:var(--ui-text-muted,#707a8a);border:1px solid var(--ui-border,#2b3139);}',
      '#'+PANEL_ID+' .wl-caps{display:grid;grid-template-columns:1fr 1fr;gap:14px;margin-bottom:12px;}',
      '#'+PANEL_ID+' .wl-cap-block{background:var(--ui-surface,#1e2026);border:1px solid var(--ui-border,#2b3139);border-radius:8px;padding:12px;}',
      '#'+PANEL_ID+' .wl-cap-lbl{font-size:10px;font-weight:600;text-transform:uppercase;letter-spacing:.5px;color:var(--ui-text-muted,#707a8a);margin-bottom:4px;}',
      '#'+PANEL_ID+' .wl-cap-val{font-size:15px;font-weight:600;color:var(--ui-text-on-surface,#eaecef);margin-bottom:8px;}',
      '#'+PANEL_ID+' .wl-cap-nl{font-size:13px;color:var(--ui-text-muted,#707a8a);font-style:italic;}',
      /* Usage bars */
      '#'+PANEL_ID+' .wl-usage-row{display:flex;align-items:center;gap:6px;margin-bottom:3px;}',
      '#'+PANEL_ID+' .wl-usage-lbl{font-size:10px;color:var(--ui-text-muted,#707a8a);white-space:nowrap;}',
      '#'+PANEL_ID+' .wl-usage-val{font-size:11px;color:var(--ui-text-soft,#848e9c);flex:1;text-align:right;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}',
      '#'+PANEL_ID+' .wl-usage-pct{font-size:10px;font-weight:700;color:var(--ui-text-soft,#848e9c);white-space:nowrap;}',
      '#'+PANEL_ID+' .wl-pct-amber{color:#f0b90b;}',
      '#'+PANEL_ID+' .wl-pct-red{color:#f6465d;}',
      '#'+PANEL_ID+' .wl-bar-wrap{height:4px;background:var(--ui-border,#2b3139);border-radius:3px;overflow:hidden;margin-bottom:6px;}',
      '#'+PANEL_ID+' .wl-bar-fill{height:100%;border-radius:3px;transition:width .3s;}',
      '#'+PANEL_ID+' .wl-bar-green{background:#0ecb81;}',
      '#'+PANEL_ID+' .wl-bar-amber{background:#f0b90b;}',
      '#'+PANEL_ID+' .wl-bar-red{background:#f6465d;}',
      /* Attribution */
      '#'+PANEL_ID+' .wl-attr{font-size:10px;color:var(--ui-text-muted,#707a8a);padding-top:4px;border-top:1px solid var(--ui-border,#2b3139);margin-top:4px;}',
      '#'+PANEL_ID+' .wl-attr-name{font-weight:600;color:var(--ui-text-soft,#848e9c);}',
      /* Card action bar */
      '#'+PANEL_ID+' .wl-card-acts{display:flex;gap:7px;flex-wrap:wrap;}',
      /* Buttons */
      '#'+PANEL_ID+' .wl-btn{display:inline-flex;align-items:center;gap:5px;padding:7px 13px;border-radius:7px;font-size:12px;font-weight:500;cursor:pointer;border:1px solid transparent;transition:background .12s,opacity .12s;white-space:nowrap;}',
      '#'+PANEL_ID+' .wl-btn:disabled{opacity:.45;cursor:not-allowed;}',
      '#'+PANEL_ID+' .wl-be{background:var(--ui-surface-hover,#2b3139);color:var(--ui-text-on-surface,#eaecef);border-color:var(--ui-border,#2b3139);}',
      '#'+PANEL_ID+' .wl-be:hover:not(:disabled){background:var(--ui-border-strong,#3a434f);}',
      '#'+PANEL_ID+' .wl-bd{background:transparent;color:#f6465d;border-color:rgba(246,70,93,.3);}',
      '#'+PANEL_ID+' .wl-bd:hover:not(:disabled){background:rgba(246,70,93,.08);}',
      '#'+PANEL_ID+' .wl-bs{background:#f0b90b;color:#0b0e11;border-color:#f0b90b;}',
      '#'+PANEL_ID+' .wl-bs:hover:not(:disabled){background:#fcd535;}',
      '#'+PANEL_ID+' .wl-bc{background:transparent;color:var(--ui-text-soft,#848e9c);border-color:var(--ui-border,#2b3139);}',
      '#'+PANEL_ID+' .wl-bc:hover:not(:disabled){background:var(--ui-surface-hover,#2b3139);}',
      /* Inline delete confirm */
      '#'+PANEL_ID+' .wl-del-confirm{margin-top:10px;padding:12px;background:rgba(246,70,93,.06);border:1px solid rgba(246,70,93,.2);border-radius:8px;}',
      '#'+PANEL_ID+' .wl-del-confirm p{margin:0 0 10px;font-size:12px;color:var(--ui-text-on-surface,#eaecef);line-height:1.5;}',
      '#'+PANEL_ID+' .wl-del-confirm .wl-del-btns{display:flex;gap:6px;}',
      /* Edit form */
      '#'+PANEL_ID+' .wl-edit-form{margin-top:12px;padding:14px;background:var(--ui-surface,#1e2026);border:1px solid var(--ui-border,#2b3139);border-radius:8px;}',
      '#'+PANEL_ID+' .wl-form-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:12px;}',
      '#'+PANEL_ID+' .wl-field{display:flex;flex-direction:column;gap:4px;}',
      '#'+PANEL_ID+' .wl-lbl{font-size:10px;font-weight:600;color:var(--ui-text-muted,#707a8a);text-transform:uppercase;letter-spacing:.4px;}',
      '#'+PANEL_ID+' .wl-finp{background:var(--ui-input-bg,#1e2329);border:1px solid var(--ui-border,#2b3139);border-radius:6px;color:var(--ui-text-on-surface,#eaecef);font-size:13px;padding:8px 10px;outline:none;transition:border-color .15s;width:100%;}',
      '#'+PANEL_ID+' .wl-finp:focus{border-color:#f0b90b;box-shadow:0 0 0 2px rgba(240,185,11,.2);}',
      '#'+PANEL_ID+' .wl-finp.wl-err{border-color:#f6465d !important;box-shadow:0 0 0 2px rgba(246,70,93,.18) !important;}',
      '#'+PANEL_ID+' .wl-finp::placeholder{color:var(--ui-text-muted,#707a8a);}',
      '#'+PANEL_ID+' .wl-hint{font-size:10px;color:#f6465d;min-height:12px;margin-top:1px;}',
      '#'+PANEL_ID+' .wl-form-acts{display:flex;gap:7px;}',
      /* Summary strip */
      '#'+PANEL_ID+' .wl-summary{margin-top:6px;}',
      '#'+PANEL_ID+' .wl-summary-ttl{font-size:10px;font-weight:600;text-transform:uppercase;letter-spacing:.5px;color:var(--ui-text-muted,#707a8a);margin-bottom:8px;}',
      '#'+PANEL_ID+' .wl-summary-grid{display:grid;grid-template-columns:repeat(5,1fr);gap:6px;}',
      '@media(max-width:600px){#'+PANEL_ID+' .wl-summary-grid{grid-template-columns:repeat(3,1fr);} #'+PANEL_ID+' .wl-caps{grid-template-columns:1fr;} #'+PANEL_ID+' .wl-form-grid{grid-template-columns:1fr;}}',
      '#'+PANEL_ID+' .wl-sm-tile{padding:8px 10px;background:var(--ui-input-bg,#1e2329);border:1px solid var(--ui-border,#2b3139);border-radius:8px;cursor:pointer;transition:border-color .15s,background .15s;text-align:center;}',
      '#'+PANEL_ID+' .wl-sm-tile:hover{border-color:rgba(240,185,11,.4);background:rgba(240,185,11,.04);}',
      '#'+PANEL_ID+' .wl-sm-tile.wl-sm-active{border-color:#f0b90b;background:rgba(240,185,11,.07);}',
      '#'+PANEL_ID+' .wl-sm-asset{font-size:12px;font-weight:700;color:var(--ui-text-on-surface,#eaecef);margin-bottom:2px;}',
      '#'+PANEL_ID+' .wl-sm-dot{display:inline-block;width:6px;height:6px;border-radius:50%;margin-right:4px;}',
      '#'+PANEL_ID+' .wl-sm-dot-on{background:#0ecb81;}',
      '#'+PANEL_ID+' .wl-sm-dot-off{background:var(--ui-border,#2b3139);}',
      '#'+PANEL_ID+' .wl-sm-info{font-size:9px;color:var(--ui-text-muted,#707a8a);}',
      /* Misc */
      '#'+PANEL_ID+' .wl-div{height:1px;background:var(--ui-border,#2b3139);margin:14px 0;}',
      '#'+PANEL_ID+' .wl-load{display:flex;align-items:center;gap:8px;padding:12px;color:var(--ui-text-soft,#848e9c);font-size:13px;}',
      '#'+PANEL_ID+' .wl-spin{width:13px;height:13px;border:2px solid var(--ui-border,#2b3139);border-top-color:#f0b90b;border-radius:50%;animation:wlsp .65s linear infinite;display:inline-block;vertical-align:middle;}',
      '@keyframes wlsp{to{transform:rotate(360deg)}}',
      '#'+PANEL_ID+' .wl-toast{margin-top:10px;padding:8px 12px;border-radius:7px;font-size:12px;display:flex;align-items:center;gap:6px;}',
      '#'+PANEL_ID+' .wl-tok{background:rgba(14,203,129,.1);color:#0ecb81;border:1px solid rgba(14,203,129,.2);}',
      '#'+PANEL_ID+' .wl-ter{background:rgba(246,70,93,.09);color:#f6465d;border:1px solid rgba(246,70,93,.2);}',
      '#'+PANEL_ID+' .wl-no-client{padding:20px;text-align:center;color:var(--ui-text-muted,#707a8a);font-size:13px;}',
    ].join('');
    document.head.appendChild(s);
  }

  /* ─── Build panel skeleton ───────────────────────────────────────────────── */
  function buildPanel() {
    var el = document.createElement('div');
    el.id  = PANEL_ID;
    el.innerHTML = [
      '<div class="wl-hdr">',
        '<div class="wl-icon"><i class="fa-solid fa-gauge-high"></i></div>',
        '<div class="wl-ttl">Withdrawal Limits</div>',
        '<div class="wl-sub">Per-client daily &amp; monthly caps</div>',
      '</div>',
      '<div class="wl-sw">',
        '<i class="fa-solid fa-magnifying-glass wl-si-icon"></i>',
        '<input id="wl-si" class="wl-inp" type="text" placeholder="Search client by name or email…" autocomplete="off">',
        '<div id="wl-dd" class="wl-dd" style="display:none;"></div>',
      '</div>',
      '<div id="wl-body"></div>',
    ].join('');
    return el;
  }

  /* ─── Render summary strip ──────────────────────────────────────────────── */
  function renderSummary() {
    var tiles = ASSETS.map(function (a) {
      var lim = limitsMap[a];
      var hasD = lim && lim.daily_minor !== null;
      var hasM = lim && lim.monthly_minor !== null;
      var hasCap = hasD || hasM;
      var isActive = activeAsset === a;
      return [
        '<div class="wl-sm-tile' + (isActive ? ' wl-sm-active' : '') + '" onclick="wlPickAsset(\'' + a + '\')" title="' + a + (hasCap ? ' — limits set' : ' — no limits') + '">',
          '<div class="wl-sm-asset">',
            '<span class="wl-sm-dot ' + (hasCap ? 'wl-sm-dot-on' : 'wl-sm-dot-off') + '"></span>',
            a,
          '</div>',
          '<div class="wl-sm-info">' + (hasCap ? 'Limits set' : 'No limit') + '</div>',
        '</div>',
      ].join('');
    }).join('');
    return [
      '<div class="wl-summary">',
        '<div class="wl-summary-ttl">All assets at a glance — click to configure</div>',
        '<div class="wl-summary-grid">' + tiles + '</div>',
      '</div>',
    ].join('');
  }

  /* ─── Render detail card for activeAsset ────────────────────────────────── */
  function renderCard() {
    if (!activeAsset) return '';
    var a   = activeAsset;
    var lim = limitsMap[a];
    var use = usageMap[a] || { today_minor: 0, month_minor: 0 };
    var hasD = lim && lim.daily_minor !== null;
    var hasM = lim && lim.monthly_minor !== null;
    var hasCap = hasD || hasM;

    /* Daily block */
    var dailyContent = hasD ? [
      '<div class="wl-cap-val">' + fmt(lim.daily_minor, a) + '</div>',
      usageBar(use.today_minor, lim.daily_minor, a, 'Today'),
    ].join('') : '<div class="wl-cap-nl">No limit set</div>';

    /* Monthly block */
    var monthContent = hasM ? [
      '<div class="wl-cap-val">' + fmt(lim.monthly_minor, a) + '</div>',
      usageBar(use.month_minor, lim.monthly_minor, a, 'This month'),
    ].join('') : '<div class="wl-cap-nl">No limit set</div>';

    /* Attribution */
    var attr = (lim && lim.updated_by_name) ? [
      '<div class="wl-attr">',
        'Set by <span class="wl-attr-name">' + esc(lim.updated_by_name) + '</span>',
        lim.updated_at ? ' · ' + fmtRelTime(lim.updated_at) : '',
      '</div>',
    ].join('') : '';

    /* Action bar (hidden when edit form is open) */
    var actBar = isEditing ? '' : [
      '<div class="wl-card-acts">',
        '<button class="wl-btn wl-be" onclick="wlEdit()">',
          '<i class="fa-solid fa-' + (hasCap ? 'pen-to-square' : 'plus') + '"></i> ',
          hasCap ? 'Edit limits' : 'Set limits',
        '</button>',
        hasCap ? '<button class="wl-btn wl-bd" onclick="wlDelConfirm()"><i class="fa-solid fa-trash-can"></i> Remove</button>' : '',
      '</div>',
    ].join('');

    /* Inline delete confirm */
    var delConfirm = (confirmingDelete && !isEditing) ? [
      '<div class="wl-del-confirm">',
        '<p>Remove all <strong>' + a + '</strong> withdrawal caps for <strong>' + esc(selectedUser.name) + '</strong>?<br>They will be able to withdraw any amount of ' + a + '.</p>',
        '<div class="wl-del-btns">',
          '<button class="wl-btn wl-bd" onclick="wlDelExecute()"><i class="fa-solid fa-trash-can"></i> Yes, remove</button>',
          '<button class="wl-btn wl-bc" onclick="wlDelCancel()">Cancel</button>',
        '</div>',
      '</div>',
    ].join('') : '';

    /* Edit form */
    var step = a === 'BTC' ? '0.00000001' : a === 'ETH' ? '0.000000001' : '0.01';
    var dVal = hasD ? toDisplay(lim.daily_minor, a) : '';
    var mVal = hasM ? toDisplay(lim.monthly_minor, a) : '';
    var editForm = isEditing ? [
      '<div class="wl-edit-form">',
        '<div class="wl-form-grid">',
          '<div class="wl-field">',
            '<label class="wl-lbl">Daily cap (' + a + ')</label>',
            '<input id="wl-d" class="wl-finp" type="number" min="0" step="' + step + '" placeholder="Leave blank = no limit" value="' + (dVal !== '' ? dVal : '') + '" oninput="wlValidate()">',
            '<div class="wl-hint" id="wl-hint"></div>',
          '</div>',
          '<div class="wl-field">',
            '<label class="wl-lbl">Monthly cap (' + a + ')</label>',
            '<input id="wl-m" class="wl-finp" type="number" min="0" step="' + step + '" placeholder="Leave blank = no limit" value="' + (mVal !== '' ? mVal : '') + '" oninput="wlValidate()">',
          '</div>',
        '</div>',
        '<div class="wl-form-acts">',
          '<button id="wl-sv" class="wl-btn wl-bs" onclick="wlSave()"><i class="fa-solid fa-check"></i> Save</button>',
          '<button class="wl-btn wl-bc" onclick="wlCancelEdit()">Cancel</button>',
        '</div>',
      '</div>',
    ].join('') : '';

    return [
      '<div class="wl-card">',
        '<div class="wl-card-hdr">',
          '<div class="wl-asset-badge">' + (ASSET_ICON[a] || a[0]) + '</div>',
          '<div>',
            '<div class="wl-asset-name">' + a + ' Limits</div>',
          '</div>',
          '<span class="wl-asset-status ' + (hasCap ? 'wl-status-on' : 'wl-status-off') + '">' + (hasCap ? 'Caps active' : 'No caps') + '</span>',
        '</div>',
        '<div class="wl-caps">',
          '<div class="wl-cap-block"><div class="wl-cap-lbl">Daily cap</div>' + dailyContent + '</div>',
          '<div class="wl-cap-block"><div class="wl-cap-lbl">Monthly cap</div>' + monthContent + '</div>',
        '</div>',
        attr,
        actBar,
        delConfirm,
        editForm,
      '</div>',
    ].join('');
  }

  /* ─── Render asset picker + card + summary ───────────────────────────────── */
  function renderBody() {
    var body = document.getElementById('wl-body');
    if (!body) return;
    if (!selectedUser) { body.innerHTML = ''; return; }

    var pickerOptions = [
      '<option value="">— Select an asset —</option>',
    ].concat(ASSETS.map(function (a) {
      var lim    = limitsMap[a];
      var hasCap = lim && (lim.daily_minor !== null || lim.monthly_minor !== null);
      return '<option value="' + a + '"' + (activeAsset === a ? ' selected' : '') + '>' +
             (ASSET_ICON[a] || '') + ' ' + a + (hasCap ? ' ✓' : '') +
             '</option>';
    })).join('');

    body.innerHTML = [
      '<div class="wl-sel">',
        '<div class="wl-av">' + initials(selectedUser.name) + '</div>',
        '<div class="wl-sel-info">',
          '<div class="wl-sel-name">' + esc(selectedUser.name) + '</div>',
          '<div class="wl-sel-email">' + esc(selectedUser.email) + '</div>',
        '</div>',
        '<button class="wl-x" onclick="wlClear()" title="Clear selection">✕</button>',
      '</div>',

      /* Asset picker */
      '<div class="wl-picker">',
        '<span class="wl-picker-lbl">Asset</span>',
        '<select id="wl-asset-sel" class="wl-asset-sel" onchange="wlPickAsset(this.value)">',
          pickerOptions,
        '</select>',
      '</div>',

      /* Detail card for selected asset */
      activeAsset ? renderCard() : '<div class="wl-no-client"><i class="fa-solid fa-hand-pointer" style="margin-right:6px;opacity:.4;"></i>Select an asset above to view or set limits</div>',

      /* Divider + summary strip */
      '<div class="wl-div"></div>',
      renderSummary(),

      '<div id="wl-toast" style="display:none;"></div>',
    ].join('');

    if (isEditing) {
      setTimeout(function () {
        var el = document.getElementById('wl-d');
        if (el) el.focus();
      }, 40);
    }
  }

  /* ─── Toast ─────────────────────────────────────────────────────────────── */
  function toast(msg, ok) {
    var el = document.getElementById('wl-toast');
    if (!el) return;
    el.className = 'wl-toast ' + (ok ? 'wl-tok' : 'wl-ter');
    el.innerHTML = (ok ? '✓ ' : '✕ ') + esc(msg);
    el.style.display = 'flex';
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { el.style.display = 'none'; }, 4500);
  }

  /* ─── Global actions ────────────────────────────────────────────────────── */
  window.wlPickAsset = function (asset) {
    if (!asset) { activeAsset = null; isEditing = false; confirmingDelete = false; renderBody(); return; }
    activeAsset = asset;
    isEditing = false;
    confirmingDelete = false;
    renderBody();
    // Sync the <select> if called from a summary tile
    var sel = document.getElementById('wl-asset-sel');
    if (sel && sel.value !== asset) sel.value = asset;
  };

  window.wlEdit = function () { isEditing = true; confirmingDelete = false; renderBody(); };
  window.wlCancelEdit = function () { isEditing = false; renderBody(); };

  window.wlClear = function () {
    selectedUser = null; limitsMap = {}; usageMap = {};
    activeAsset = null; isEditing = false; confirmingDelete = false;
    renderBody();
    var inp = document.getElementById('wl-si');
    if (inp) { inp.value = ''; inp.focus(); }
  };

  /* ─── Inline validation ─────────────────────────────────────────────────── */
  window.wlValidate = function () {
    var dInp  = document.getElementById('wl-d');
    var mInp  = document.getElementById('wl-m');
    var hint  = document.getElementById('wl-hint');
    var svBtn = document.getElementById('wl-sv');
    if (!dInp || !mInp || !activeAsset) return;

    var dMin = toMinor(dInp.value, activeAsset);
    var mMin = toMinor(mInp.value, activeAsset);
    var err  = '';

    if (dInp.value.trim() !== '' && dMin === null)          err = 'Daily cap must be a positive number.';
    else if (mInp.value.trim() !== '' && mMin === null)     err = 'Monthly cap must be a positive number.';
    else if (dMin !== null && mMin !== null && dMin > mMin) err = 'Daily cap cannot exceed the monthly cap.';

    if (hint) hint.textContent = err;
    dInp.classList.toggle('wl-err', !!err);
    if (svBtn) svBtn.disabled = !!err;
  };

  /* ─── Save ───────────────────────────────────────────────────────────────── */
  window.wlSave = function () {
    var dInp = document.getElementById('wl-d');
    var mInp = document.getElementById('wl-m');
    var btn  = document.getElementById('wl-sv');
    if (!dInp || !mInp || !activeAsset) return;

    var dMin = toMinor(dInp.value, activeAsset);
    var mMin = toMinor(mInp.value, activeAsset);

    if (dInp.value.trim() !== '' && dMin === null) { toast('Daily cap must be a positive number.', false); return; }
    if (mInp.value.trim() !== '' && mMin === null) { toast('Monthly cap must be a positive number.', false); return; }
    if (dMin !== null && mMin !== null && dMin > mMin) { toast('Daily cap cannot exceed monthly cap.', false); return; }

    btn.disabled = true;
    btn.innerHTML = '<span class="wl-spin"></span>';

    apiPut('/api/admin/users/' + selectedUser.id + '/withdrawal-limits', {
      asset: activeAsset, daily_minor: dMin, monthly_minor: mMin,
    }).then(function () {
      return refreshLimits();
    }).then(function () {
      isEditing = false; renderBody(); toast('Limits for ' + activeAsset + ' saved.', true);
    }).catch(function (e) {
      if (btn) { btn.disabled = false; btn.innerHTML = '<i class="fa-solid fa-check"></i> Save'; }
      toast(e.message || 'Failed to save.', false);
    });
  };

  /* ─── Inline delete ─────────────────────────────────────────────────────── */
  window.wlDelConfirm  = function () { confirmingDelete = true;  isEditing = false; renderBody(); };
  window.wlDelCancel   = function () { confirmingDelete = false; renderBody(); };
  window.wlDelExecute  = function () {
    confirmingDelete = false;
    apiDelete('/api/admin/users/' + selectedUser.id + '/withdrawal-limits/' + activeAsset)
      .then(function () { return refreshLimits(); })
      .then(function () { isEditing = false; renderBody(); toast('Limits for ' + activeAsset + ' removed.', true); })
      .catch(function (e) { toast(e.message || 'Failed to remove.', false); });
  };

  /* ─── Refresh from server ───────────────────────────────────────────────── */
  function refreshLimits() {
    if (!selectedUser) return Promise.resolve();
    return apiGet('/api/admin/users/' + selectedUser.id + '/withdrawal-limits').then(function (data) {
      limitsMap = {};
      (data.limits || []).forEach(function (l) { limitsMap[l.asset] = l; });
      usageMap = data.usage || {};
    });
  }

  /* ─── Search dropdown ───────────────────────────────────────────────────── */
  function runSearch(q) {
    var dd = document.getElementById('wl-dd');
    if (!dd) return;
    if (!q || q.length < 2) { dd.style.display = 'none'; return; }
    dd.style.display = 'block';
    dd.innerHTML = '<div class="wl-dd-empty"><span class="wl-spin"></span></div>';

    apiGet('/api/admin/users?search=' + encodeURIComponent(q) + '&limit=8').then(function (data) {
      var users = data.users || [];
      if (!users.length) { dd.innerHTML = '<div class="wl-dd-empty">No clients found</div>'; return; }
      dd.innerHTML = users.map(function (u) {
        return [
          '<div class="wl-dd-item" tabindex="0"',
              ' data-id="' + esc(u.id) + '"',
              ' data-name="' + esc(u.name) + '"',
              ' data-email="' + esc(u.email) + '">',
            '<div class="wl-av">' + initials(u.name) + '</div>',
            '<div><div class="wl-dn">' + esc(u.name) + '</div><div class="wl-de">' + esc(u.email) + '</div></div>',
          '</div>',
        ].join('');
      }).join('');

      dd.querySelectorAll('.wl-dd-item').forEach(function (item) {
        function pick() {
          selectedUser = { id: item.dataset.id, name: item.dataset.name, email: item.dataset.email };
          activeAsset = null; isEditing = false; confirmingDelete = false;
          dd.style.display = 'none';
          var inp = document.getElementById('wl-si');
          if (inp) inp.value = '';
          var body = document.getElementById('wl-body');
          if (body) body.innerHTML = '<div class="wl-load"><span class="wl-spin"></span> Loading…</div>';
          refreshLimits().then(function () { renderBody(); }).catch(function (e) { toast(e.message, false); });
        }
        item.addEventListener('click', pick);
        item.addEventListener('keydown', function (e) {
          if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); pick(); }
        });
      });
    }).catch(function () {
      dd.innerHTML = '<div class="wl-dd-empty">Search failed — check your session</div>';
    });
  }

  /* ─── Bind search input ─────────────────────────────────────────────────── */
  function bindSearch(panel) {
    var inp = panel.querySelector('#wl-si');
    var dd  = panel.querySelector('#wl-dd');
    if (!inp || !dd) return;

    inp.addEventListener('input', function () {
      clearTimeout(searchTimer);
      searchTimer = setTimeout(function () { runSearch(inp.value.trim()); }, 280);
    });
    inp.addEventListener('focus', function () {
      if (inp.value.trim().length >= 2) dd.style.display = 'block';
    });
    inp.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowDown') { e.preventDefault(); var fi = dd.querySelector('.wl-dd-item'); if (fi) fi.focus(); }
      if (e.key === 'Escape')    { dd.style.display = 'none'; }
    });
    dd.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowDown') { e.preventDefault(); var nx = e.target.nextElementSibling; if (nx) nx.focus(); }
      if (e.key === 'ArrowUp')   { e.preventDefault(); var pv = e.target.previousElementSibling; if (pv) pv.focus(); else inp.focus(); }
      if (e.key === 'Escape')    { dd.style.display = 'none'; inp.focus(); }
    });
    document.addEventListener('click', function (e) {
      var wrap = document.querySelector('#' + PANEL_ID + ' .wl-sw');
      if (wrap && !wrap.contains(e.target)) dd.style.display = 'none';
    }, true);
  }

  /* ─── Inject / remove panel ─────────────────────────────────────────────── */
  function removePanel() {
    var el = document.getElementById(PANEL_ID);
    if (el) el.remove();
  }

  function tryInject() {
    if (!isWithdrawalsActive()) return;
    if (document.getElementById(PANEL_ID)) return;
    if (injecting) return;

    var tabRow   = document.querySelector('.aax-tab-row');
    var fallback = findContainer();
    if (!tabRow && !fallback) {
      retries++;
      if (retries < 30) setTimeout(tryInject, 150);
      return;
    }

    retries = 0;
    injecting = true;
    injectStyle();
    var panel = buildPanel();

    if (tabRow) {
      tabRow.parentElement.insertBefore(panel, tabRow.nextSibling);
    } else {
      fallback.insertBefore(panel, fallback.firstChild);
    }

    bindSearch(panel);
    renderBody();
    setTimeout(function () { injecting = false; }, 300);
  }

  /* ─── Watch for tab activation ──────────────────────────────────────────── */
  var moActive = false;
  var mo = new MutationObserver(function () {
    if (moActive) return;
    moActive = true;
    requestAnimationFrame(function () {
      moActive = false;
      if (isWithdrawalsActive()) {
        if (!document.getElementById(PANEL_ID) && !injecting) { retries = 0; tryInject(); }
      } else {
        if (document.getElementById(PANEL_ID)) removePanel();
      }
    });
  });
  mo.observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['class'] });

  window.addEventListener('admin:goto-tab', function () {
    setTimeout(function () {
      if (isWithdrawalsActive()) {
        if (!document.getElementById(PANEL_ID)) { retries = 0; tryInject(); }
      } else { removePanel(); }
    }, 100);
  });

  setTimeout(tryInject, 800);
  setTimeout(tryInject, 1800);

})();
