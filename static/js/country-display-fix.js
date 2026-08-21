/*
 * The imported production bundle stringifies getCountryFlag() inside the
 * lead-details summary, which renders the React element as "[object Object]".
 * Remove only that known artifact; keep the actual country text untouched.
 */
(function () {
  function cleanCountryArtifact(root) {
    var nodes = (root || document).querySelectorAll
      ? (root || document).querySelectorAll('span')
      : [];

    nodes.forEach(function (node) {
      if (!node.textContent || node.children.length || node.textContent.indexOf('[object Object]') !== 0) {
        return;
      }

      var value = node.textContent.replace(/^\[object Object\]\s*/, '');
      if (value) node.textContent = value;
    });
  }

  cleanCountryArtifact(document);
  new MutationObserver(function (mutations) {
    mutations.forEach(function (mutation) {
      mutation.addedNodes.forEach(function (node) {
        if (node.nodeType === 1) cleanCountryArtifact(node);
      });
    });
  }).observe(document.documentElement, { childList: true, subtree: true });
})();