// Game catalog search and filter (serverlist.php). Without this script every card is still shown.
// A card remains visible for every location view; unavailable variants are explained on the order page.
(function () {
  'use strict';

  var search = document.getElementById('catalog-search');
  var filter = document.getElementById('catalog-filter');
  var grid = document.getElementById('catalog-grid');
  var empty = document.getElementById('catalog-empty');
  if (!search || !filter || !grid) {
    return;
  }

  function cardMatches(card, text, region) {
    var nameOk = card.getAttribute('data-name').indexOf(text) !== -1;
    var regions = (card.getAttribute('data-regions') || '').split('|');
    var regionOk = region === 'all' || regions.indexOf(region.replace(/^region-/, '')) !== -1;
    return nameOk && regionOk;
  }

  function applyFilter() {
    var text = search.value.trim().toLowerCase();
    var region = filter.value;
    var shown = 0;
    var cards = grid.querySelectorAll('.gsw-catalog-card');
    var links = document.querySelectorAll('[data-order-link]');
    for (var j = 0; j < links.length; j++) {
      var url = new URL(links[j].href, window.location.href);
      url.searchParams.delete('region');
      if (region !== 'all') {
        url.searchParams.set('region', region.replace(/^region-/, ''));
      }
      links[j].href = url.toString();
    }
    for (var i = 0; i < cards.length; i++) {
      var visible = cardMatches(cards[i], text, region);
      cards[i].hidden = !visible;
      if (visible) {
        shown++;
      }
    }
    empty.hidden = shown !== 0;
  }

  search.addEventListener('input', applyFilter);
  filter.addEventListener('change', applyFilter);
})();
