(function () {
  'use strict';

  var allowed = false;
  var rolePromise = null;
  var panel = null;
  var leadContent = null;
  var tradingTab = null;
  var selectedClient = null;
  var tradingData = { orders: [], positions: [] };
  var clients = [];
  var requestInFlight = false;
  var tradingActive = false;

  function escapeHtml(value) {
    return String(value == null ? '' : value).replace(/[&<>"']/g, function (c) {
      return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' })[c];
    });
  }

  function api(url, options) {
    options = options || {};
    var token = null;
    try { token = localStorage.getItem('chainiq_admin_token'); } catch (_) {}
    options.headers = Object.assign({ Accept: 'application/json' }, options.headers || {});
    if (token) options.headers.Authorization = 'Bearer ' + token;
    return fetch(url, options).then(function (response) {
      return response.json().catch(function () { return {}; }).then(function (data) {
        if (!response.ok) throw new Error(data.message || data.error || 'Request failed.');
        return data;
      });
    });
  }

  function setStatus(message, kind) {
    if (!panel) return;
    var status = panel.querySelector('[data-trading-status]');
    if (!status) return;
    status.textContent = message;
    status.style.color = kind === 'error' ? '#FF6B6B' : (kind === 'success' ? '#30D158' : '#848E9C');
    var dot = status.previousElementSibling;
    if (dot) dot.style.background = kind === 'error' ? '#FF6B6B' : (kind === 'success' ? '#30D158' : '#848E9C');
  }

  function setBusy(busy) {
    requestInFlight = busy;
    if (!panel) return;
    panel.querySelectorAll('[data-trading-action], [data-trading-submit]').forEach(function (button) {
      button.disabled = busy;
      button.style.opacity = busy ? '.55' : '1';
      button.style.cursor = busy ? 'wait' : 'pointer';
    });
  }

  function formatQty(value) {
    return Number(value || 0).toLocaleString();
  }

  function clientLabel(client) {
    return (client.name || client.email || client.id) + (client.email && client.name ? ' · ' + client.email : '');
  }

  function renderClientResults() {
    var results = panel && panel.querySelector('[data-client-results]');
    if (!results) return;
    results.innerHTML = clients.length ? clients.map(function (client) {
      return '<button type="button" data-client-id="' + escapeHtml(client.id) + '">' + escapeHtml(clientLabel(client)) + '<span>' + escapeHtml(client.status || 'Active') + '</span></button>';
    }).join('') : '<div style="padding:12px;color:#848E9C">No clients found.</div>';
    results.querySelectorAll('[data-client-id]').forEach(function (button) {
      button.onclick = function () {
        var client = clients.find(function (item) { return item.id === button.dataset.clientId; });
        selectClient(client);
      };
    });
  }

  function searchClients(query) {
    if (!panel) return;
    var results = panel.querySelector('[data-client-results]');
    if (!query) {
      results.style.display = 'none';
      clients = [];
      return;
    }
    results.style.display = 'block';
    results.innerHTML = '<div style="padding:12px;color:#848E9C">Searching clients…</div>';
    api('/api/admin/users?limit=200&search=' + encodeURIComponent(query)).then(function (data) {
      clients = data.users || [];
      renderClientResults();
      results.style.display = 'block';
    }).catch(function (error) {
      clients = [];
      renderClientResults();
      setStatus(error.message, 'error');
    });
  }

  function renderRecords() {
    if (!panel) return;
    var orderRows = tradingData.orders.length ? tradingData.orders.map(function (order) {
      var action = order.status === 'Open'
        ? '<button class="trading-mini danger" data-trading-action="cancel_order" data-record-id="' + escapeHtml(order.id) + '">Cancel</button>'
        : '';
      return '<tr><td><strong>' + escapeHtml(order.asset || order.symbol) + '</strong><small>' + escapeHtml(order.id) + '</small></td><td>' + escapeHtml(order.side) + ' ' + escapeHtml(order.order_type) + '</td><td>' + formatQty(order.quantity_minor) + '</td><td>' + (order.limit_price_usd ? '$' + escapeHtml(order.limit_price_usd) : '—') + '</td><td><span class="trading-status ' + escapeHtml(String(order.status || '').toLowerCase()) + '">' + escapeHtml(order.status) + '</span></td><td>' + action + '</td></tr>';
    }).join('') : '<tr><td colspan="6" class="trading-empty">No orders for this client.</td></tr>';
    var positionRows = tradingData.positions.length ? tradingData.positions.map(function (position) {
      var action = position.status === 'Open'
        ? '<button class="trading-mini danger" data-trading-action="close_position" data-record-id="' + escapeHtml(position.id) + '">Close</button>'
        : '';
      return '<tr><td><strong>' + escapeHtml(position.asset || position.symbol) + '</strong><small>' + escapeHtml(position.id) + '</small></td><td>' + escapeHtml(position.side) + '</td><td>' + formatQty(position.quantity_minor) + '</td><td>' + (position.entry_price_usd ? '$' + escapeHtml(position.entry_price_usd) : '—') + '</td><td><span class="trading-status ' + escapeHtml(String(position.status || '').toLowerCase()) + '">' + escapeHtml(position.status) + '</span></td><td>' + action + '</td></tr>';
    }).join('') : '<tr><td colspan="6" class="trading-empty">No positions for this client.</td></tr>';
    panel.querySelector('[data-orders-table]').innerHTML = orderRows;
    panel.querySelector('[data-positions-table]').innerHTML = positionRows;
    panel.querySelector('[data-orders-count]').textContent = tradingData.orders.filter(function (item) { return item.status === 'Open'; }).length;
    panel.querySelector('[data-positions-count]').textContent = tradingData.positions.filter(function (item) { return item.status === 'Open'; }).length;
    panel.querySelectorAll('[data-trading-action]').forEach(function (button) {
      button.onclick = function () {
        var action = button.dataset.tradingAction;
        var label = action === 'cancel_order' ? 'Cancel this open order?' : 'Close this open position?';
        if (window.confirm(label + '\n\nThis action cannot be undone.')) runAction(action, button.dataset.recordId);
      };
    });
  }

  function loadTrading(client) {
    selectedClient = client;
    if (!client) return;
    setStatus('Loading trading records…');
    api('/api/admin/trading-control?user_id=' + encodeURIComponent(client.id)).then(function (data) {
      tradingData = data;
      panel.querySelector('[data-selected-client]').textContent = clientLabel(data.client || client);
      panel.querySelector('[data-client-results]').style.display = 'none';
      renderRecords();
      setStatus('Trading records loaded.', 'success');
    }).catch(function (error) {
      tradingData = { orders: [], positions: [] };
      renderRecords();
      setStatus(error.message, 'error');
    });
  }

  function selectClient(client) {
    if (!client) return;
    loadTrading(client);
    var search = panel.querySelector('[data-client-search]');
    search.value = clientLabel(client);
  }

  function runAction(action, recordId, extra) {
    if (!selectedClient || requestInFlight) return;
    setBusy(true);
    setStatus('Saving change…');
    var body = Object.assign({ action: action, user_id: selectedClient.id }, extra || {});
    if (action === 'cancel_order') body.order_id = recordId;
    if (action === 'close_position') body.position_id = recordId;
    api('/api/admin/trading-control', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body)
    }).then(function (data) {
      var message = action === 'reset_terminal'
        ? 'Cleared ' + (data.orders_deleted || 0) + ' orders and ' + (data.positions_deleted || 0) + ' positions.'
        : 'Trading action completed.';
      setStatus(message, 'success');
      return loadTrading(selectedClient);
    }).catch(function (error) {
      setStatus(error.message, 'error');
    }).finally(function () {
      setBusy(false);
    });
  }

  function createOrder() {
    if (!selectedClient || requestInFlight) {
      setStatus('Select a client first.', 'error');
      return;
    }
    var asset = panel.querySelector('[data-order-asset]').value.trim().toUpperCase();
    var side = panel.querySelector('[data-order-side]').value;
    var type = panel.querySelector('[data-order-type]').value;
    var quantity = Number(panel.querySelector('[data-order-quantity]').value);
    var price = Number(panel.querySelector('[data-order-price]').value);
    if (!asset || !Number.isFinite(quantity) || quantity <= 0 || (type === 'Limit' && (!Number.isFinite(price) || price <= 0))) {
      setStatus('Enter a valid asset, quantity, and limit price.', 'error');
      return;
    }
    runAction('create_order', null, {
      asset: asset,
      side: side,
      order_type: type,
      quantity_minor: Math.round(quantity),
      limit_price_usd: type === 'Limit' ? price : null
    });
  }

  function resetTerminal() {
    if (!selectedClient || requestInFlight) {
      setStatus('Select a client first.', 'error');
      return;
    }
    if (window.confirm('Clear ALL orders and positions for ' + clientLabel(selectedClient) + '?\n\nThis permanently deletes the client’s trading records and cannot be undone.')) {
      runAction('reset_terminal');
    }
  }

  function buildPanel() {
    panel = document.createElement('section');
    panel.setAttribute('data-crm-trading-control', 'true');
    panel.innerHTML = '<style>.crm-trading-panel{box-sizing:border-box;width:100%;color:#EAECEF;font:12px Inter,system-ui,sans-serif}.crm-trading-panel *{box-sizing:border-box}.trading-header{display:flex;justify-content:space-between;gap:16px;padding-bottom:18px;border-bottom:1px solid #2B3139}.trading-kicker{color:#5E6673;font-size:11px;text-transform:uppercase;letter-spacing:.7px}.trading-fields{display:grid;grid-template-columns:minmax(220px,1fr) minmax(160px,1fr) minmax(140px,1fr) auto;gap:10px;align-items:end;margin-top:18px}.trading-label{display:block;color:#A3ADC0;font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:.45px}.trading-input,.trading-select{display:block;width:100%;margin-top:7px;padding:10px 11px;background:#15171C;color:#EAECEF;border:1px solid #3A414C;border-radius:4px;font:12px Inter,system-ui,sans-serif}.trading-button{min-height:38px;padding:9px 13px;background:#F0B90B;color:#1A1D23;border:1px solid #F0B90B;border-radius:4px;font:700 12px Inter,system-ui,sans-serif;cursor:pointer}.trading-button.secondary{background:#252A33;color:#EAECEF;border-color:#3A414C}.trading-button.danger{background:#2A2024;color:#FF8A8A;border-color:#70404A}.trading-results{display:none;position:absolute;z-index:3;width:100%;margin-top:4px;background:#252A33;border:1px solid #3A414C;border-radius:4px;box-shadow:0 10px 24px #0006}.trading-results button{display:flex;justify-content:space-between;width:100%;padding:10px 12px;background:transparent;color:#EAECEF;border:0;text-align:left;cursor:pointer}.trading-results button:hover{background:#303641}.trading-results span{color:#848E9C}.trading-selected{margin-top:18px;padding:10px 12px;background:#15171C;border:1px solid #2B3139;border-radius:4px;color:#EAECEF}.trading-section{margin-top:20px;padding-top:18px;border-top:1px solid #2B3139}.trading-section-head{display:flex;justify-content:space-between;align-items:center;margin-bottom:10px}.trading-section h3{margin:0;color:#A3ADC0;font-size:11px;text-transform:uppercase;letter-spacing:.45px}.trading-count{color:#F0B90B}.trading-table-wrap{overflow:auto;border:1px solid #2B3139;border-radius:4px}.trading-table{width:100%;border-collapse:collapse;min-width:700px}.trading-table th{padding:9px 10px;background:#252A33;color:#848E9C;font-size:10px;text-align:left;text-transform:uppercase;letter-spacing:.4px}.trading-table td{padding:10px;border-top:1px solid #2B3139;color:#EAECEF;vertical-align:middle}.trading-table td small{display:block;margin-top:3px;color:#5E6673;font-size:10px}.trading-status{color:#848E9C}.trading-status.open{color:#F0B90B}.trading-status.filled{color:#30D158}.trading-status.canceled,.trading-status.closed{color:#848E9C}.trading-mini{padding:5px 9px;background:#252A33;color:#EAECEF;border:1px solid #3A414C;border-radius:3px;cursor:pointer;font-size:11px}.trading-mini.danger{color:#FF8A8A;border-color:#70404A;background:#2A2024}.trading-empty{text-align:center;color:#848E9C!important;padding:20px!important}.trading-status-bar{display:flex;align-items:center;gap:8px;margin-top:18px;padding:10px 12px;background:#15171C;border:1px solid #2B3139;border-radius:4px;color:#848E9C}.trading-status-dot{width:6px;height:6px;border-radius:50%;background:#848E9C}@media(max-width:800px){.trading-fields{grid-template-columns:1fr 1fr}.trading-fields .client-picker{grid-column:1/-1}}@media(max-width:520px){.trading-fields{grid-template-columns:1fr}}</style><div class="crm-trading-panel aax-super-admin-card"><div class="trading-header"><div><div style="display:flex;align-items:center;gap:9px"><span style="width:8px;height:8px;border-radius:50%;background:#F0B90B;box-shadow:0 0 0 3px #F0B90B22"></span><h2 style="margin:0;font-size:16px;font-weight:600">Trading controls</h2></div><p style="margin:8px 0 0;color:#848E9C">Select a client to review activity or perform a controlled action.</p></div><span class="trading-kicker">Operations</span></div><div class="trading-fields"><div class="client-picker" style="position:relative"><label class="trading-label">Find client<input class="trading-input" data-client-search placeholder="Search by name or email" autocomplete="off"></label><div class="trading-results" data-client-results></div></div><label class="trading-label">Asset<input class="trading-input" data-order-asset placeholder="BTC"></label><label class="trading-label">Side<select class="trading-select" data-order-side><option>Buy</option><option>Sell</option></select></label><button class="trading-button aax-super-admin-btn" data-trading-submit type="button">Add order</button></div><div class="trading-fields" style="grid-template-columns:repeat(3,minmax(140px,1fr));margin-top:10px"><label class="trading-label">Order type<select class="trading-select" data-order-type><option>Limit</option><option>Market</option></select></label><label class="trading-label">Quantity<input class="trading-input" data-order-quantity type="number" min="1" step="1" placeholder="1"></label><label class="trading-label">Limit price (USD)<input class="trading-input" data-order-price type="number" min="0.01" step="0.01" placeholder="Required for Limit"></label></div><div class="trading-selected" data-selected-client>No client selected</div><div class="trading-section"><div class="trading-section-head"><h3>Open orders <span class="trading-count" data-orders-count>0</span></h3><button class="trading-button secondary aax-super-admin-btn" data-refresh type="button">Refresh</button></div><div class="trading-table-wrap"><table class="trading-table aax-table"><thead><tr><th>Asset</th><th>Direction</th><th>Quantity</th><th>Limit price</th><th>Status</th><th></th></tr></thead><tbody data-orders-table><tr><td colspan="6" class="trading-empty">Select a client to load orders.</td></tr></tbody></table></div></div><div class="trading-section"><div class="trading-section-head"><h3>Open positions <span class="trading-count" data-positions-count>0</span></h3></div><div class="trading-table-wrap"><table class="trading-table"><thead><tr><th>Asset</th><th>Side</th><th>Quantity</th><th>Entry price</th><th>Status</th><th></th></tr></thead><tbody data-positions-table><tr><td colspan="6" class="trading-empty">Select a client to load positions.</td></tr></tbody></table></div></div><div class="trading-section" style="display:flex;justify-content:flex-end"><button class="trading-button danger" data-reset type="button">Clear all trading activity</button></div><div class="trading-status-bar"><span class="trading-status-dot"></span><span data-trading-status>Select a client to begin.</span></div></div>';
    leadContent.appendChild(panel);
    panel.querySelector('[data-client-search]').oninput = function () {
      searchClients(this.value.trim());
    };
    panel.querySelector('[data-client-search]').onfocus = function () {
      searchClients(this.value.trim());
    };
    panel.querySelector('[data-trading-submit]').onclick = createOrder;
    panel.querySelector('[data-refresh]').onclick = function () { if (selectedClient) loadTrading(selectedClient); };
    panel.querySelector('[data-reset]').onclick = resetTerminal;
    panel.onclick = function (event) {
      if (!event.target.closest('.client-picker')) {
        panel.querySelector('[data-client-results]').style.display = 'none';
      }
    };
  }

  function restoreLeadContent() {
    if (!leadContent || !tradingTab) return;
    tradingActive = false;
    tradingTab.classList.remove('aax-active');
    if (panel && panel.parentNode) panel.remove();
    panel = null;
    Array.prototype.forEach.call(leadContent.children, function (child) { child.style.display = ''; });
  }

  function openTrading() {
    if (!leadContent) return;
    tradingActive = true;
    tradingTab.classList.add('aax-active');
    syncTradingHighlight();
    Array.prototype.forEach.call(leadContent.children, function (child) {
      child.style.display = child.classList.contains('aax-tab-row') ? '' : 'none';
    });
    buildPanel();
  }

  function syncTradingHighlight() {
    if (!tradingActive || !tradingTab) return;
    var row = tradingTab.parentNode;
    if (!row) return;
    row.querySelectorAll('button').forEach(function (button) {
      button.classList.toggle('aax-active', button === tradingTab);
    });
  }

  function installTab(tabRow) {
    if (tabRow.querySelector('[data-crm-trading-tab]')) return;
    var upload = Array.prototype.find.call(tabRow.querySelectorAll('button'), function (button) {
      return (button.textContent || '').trim() === 'Lead Upload';
    });
    if (!upload) return;
    tradingTab = document.createElement('button');
    tradingTab.type = 'button';
    tradingTab.className = upload.className;
    tradingTab.setAttribute('data-crm-trading-tab', 'true');
    tradingTab.textContent = 'Trading';
    upload.parentNode.insertBefore(tradingTab, upload.nextSibling);
    leadContent = tabRow.closest('.leads-content');
    if (!leadContent) return;
    tradingTab.onclick = openTrading;
    tabRow.querySelectorAll('button').forEach(function (button) {
      if (button !== tradingTab) button.addEventListener('click', restoreLeadContent);
    });
  }

  function checkRoleAndMount() {
    if (location.pathname.indexOf('/admin') !== 0) return;
    var token = null;
    try { token = localStorage.getItem('chainiq_admin_token'); } catch (_) {}
    if (!token) {
      rolePromise = null;
      return;
    }
    if (!rolePromise) {
      rolePromise = api('/api/admin/me').then(function (data) {
        allowed = ['Super Admin', 'Office Manager'].indexOf(data.admin && data.admin.role) !== -1;
        return allowed;
      }).catch(function () { return false; });
    }
    rolePromise.then(function (canUse) {
      if (!canUse) return;
      document.querySelectorAll('.aax-tab-row').forEach(installTab);
      syncTradingHighlight();
    });
  }

  checkRoleAndMount();
  new MutationObserver(checkRoleAndMount).observe(document.documentElement, { childList: true, subtree: true });
})();