// Game catalog search and filter (serverlist.php). Without this script every card is still shown.
// Filter boxes: within one group (locations, collections) a game must match ANY ticked box; across groups it must
// match both. Nothing ticked in a group means that group does not restrict anything.
(function () {
  'use strict';

  var search = document.getElementById('catalog-search');
  var grid = document.getElementById('catalog-grid');
  var empty = document.getElementById('catalog-empty');
  var boxes = document.querySelectorAll('.catalog-filter-box');
  if (!search || !grid) {
    return;
  }

  function ticked(group) {
    var out = [];
    for (var i = 0; i < boxes.length; i++) {
      if (boxes[i].checked && boxes[i].getAttribute('data-group') === group) {
        out.push(boxes[i].value);
      }
    }
    return out;
  }

  function anyOf(wanted, have) {
    if (!wanted.length) { return true; }
    for (var i = 0; i < wanted.length; i++) {
      if (have.indexOf(wanted[i]) !== -1) { return true; }
    }
    return false;
  }

  function applyFilter() {
    var text = search.value.trim().toLowerCase();
    var regions = ticked('region');
    var collections = ticked('collection');
    var shown = 0;
    var cards = grid.querySelectorAll('.gsw-catalog-card');
    var links = document.querySelectorAll('[data-order-link]');
    for (var j = 0; j < links.length; j++) {
      var url = new URL(links[j].href, window.location.href);
      url.searchParams.delete('region');
      if (regions.length === 1) {
        url.searchParams.set('region', regions[0]);
      }
      links[j].href = url.toString();
    }
    for (var i = 0; i < cards.length; i++) {
      var card = cards[i];
      var nameOk = card.getAttribute('data-name').indexOf(text) !== -1;
      var regionOk = anyOf(regions, (card.getAttribute('data-regions') || '').split('|'));
      var colOk = anyOf(collections, (card.getAttribute('data-collections') || '').split('|'));
      var visible = nameOk && regionOk && colOk;
      card.hidden = !visible;
      if (visible) { shown++; }
    }
    if (empty) { empty.hidden = shown !== 0; }
  }

  search.addEventListener('input', applyFilter);
  for (var b = 0; b < boxes.length; b++) {
    boxes[b].addEventListener('change', applyFilter);
  }
})();
