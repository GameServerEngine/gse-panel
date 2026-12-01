// Game catalog search and filter (serverlist.php). Without this script every card is still shown.
// A card is shown when its name contains the search text and, for "Available now", when it can be ordered.
(function () {
  'use strict';

  var search = document.getElementById('catalog-search');
  var filter = document.getElementById('catalog-filter');
  var grid = document.getElementById('catalog-grid');
  var empty = document.getElementById('catalog-empty');
  if (!search || !filter || !grid) {
    return;
  }

  function cardMatches(card, text, onlyAvailable) {
    var nameOk = card.getAttribute('data-name').indexOf(text) !== -1;
    var availableOk = !onlyAvailable || card.getAttribute('data-available') === '1';
    return nameOk && availableOk;
  }

  function applyFilter() {
    var text = search.value.trim().toLowerCase();
    var onlyAvailable = filter.value === 'available';
    var shown = 0;
    var cards = grid.querySelectorAll('.gsw-catalog-card');
    for (var i = 0; i < cards.length; i++) {
      var visible = cardMatches(cards[i], text, onlyAvailable);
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
