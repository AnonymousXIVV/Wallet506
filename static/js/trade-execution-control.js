/*
 * Adds the classroom execution selector to the existing compiled trades page.
 * The selector only augments the existing POST /api/client/trades payload;
 * live quote, chart, order book, and balance rendering remain unchanged.
 */
(function () {
  'use strict';

  var selected = { result: 'market', bps: 0 };
  var originalFetch = window.fetch;

  window.fetch = function (input, init) {
    var url = typeof input === 'string' ? input : (input && input.url) || '';
    if (url.indexOf('/api/client/trades') !== -1 && init && typeof init.body === 'string') {
      try {
        var body = JSON.parse(init.body);
        body.execution_result = selected.result;
        body.pnl_bps = selected.bps;
        init = Object.assign({}, init, { body: JSON.stringify(body) });
      } catch (_) {}
    }
    return originalFetch.call(this, input, init);
  };

  function addControl() {
    if (location.pathname.indexOf('/dashboard/trades') !== 0) return;
    if (document.querySelector('[data-trade-execution-control]')) return;

    var buttons = Array.prototype.slice.call(document.querySelectorAll('button'));
    var tradeButton = buttons.find(function (button) {
      var text = (button.textContent || '').trim();
      return text.indexOf('Buy / Long') === 0 || text.indexOf('Sell / Short') === 0;
    });
    if (!tradeButton) return;

    var panel = document.createElement('div');
    panel.setAttribute('data-trade-execution-control', 'true');
    panel.style.cssText = 'display:flex;align-items:center;gap:8px;margin:10px 0;padding:8px 10px;border:1px solid rgba(132,142,156,.25);border-radius:6px;background:rgba(24,26,32,.7);font-size:12px;color:#848E9C;';
    panel.innerHTML = '<span>Execution</span><select aria-label="Trade execution result" style="background:#181A20;color:#EAECEF;border:1px solid #3A3F4B;border-radius:4px;padding:5px 8px;font-size:12px"><option value="market">Market</option><option value="profit">Profit +5%</option><option value="loss">Loss -5%</option></select>';
    var select = panel.querySelector('select');
    select.addEventListener('change', function () {
      selected.result = select.value;
      selected.bps = select.value === 'profit' ? 500 : (select.value === 'loss' ? -500 : 0);
    });
    tradeButton.parentNode.insertBefore(panel, tradeButton);
  }

  addControl();
  new MutationObserver(addControl).observe(document.documentElement, { childList: true, subtree: true });
})();