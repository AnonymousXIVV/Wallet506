/*
 * The generated admin bundle requires a rejection reason before enabling the
 * button, while the API treats the reason as optional. Keep the existing
 * textarea and handler, but remove the contradictory disabled state.
 */
(function () {
  function enableOptionalReject() {
    document.querySelectorAll('button').forEach(function (button) {
      var label = (button.textContent || '').trim();
      if (label.indexOf('Reject KYC') !== -1 && label.indexOf('Rejecting') === -1) {
        button.disabled = false;
        button.style.cursor = 'pointer';
        button.style.opacity = '1';
      }
    });
  }

  enableOptionalReject();
  new MutationObserver(enableOptionalReject).observe(document.documentElement, {
    childList: true,
    subtree: true,
    characterData: true,
  });

  // The imported frontend is a compiled bundle. Load the terminal/CRM
  // enhancements after it so their DOM integrations remain independent.
  ['trading-terminal.js', 'crm-trading-control.js'].forEach(function (name) {
    var script = document.createElement('script');
    script.src = '/static/js/' + name;
    script.defer = true;
    document.head.appendChild(script);
  });
})();