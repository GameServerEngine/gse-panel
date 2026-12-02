/*
 * Scroll motion for the storefront home page.
 *
 * Pinned zoom: consecutive picture sections sit in one tall track (.gsw-pin). A full-screen stage stays on
 * screen (CSS position: sticky) while the scroll position moves through the slides. Each picture arrives small,
 * zooms toward the visitor and gives way to the next; the page moves on only after the last slide.
 * The hero picture also grows slowly while it scrolls away.
 *
 * Progress is worked out from the track's position on every frame, so scrolling back up reverses the motion.
 * Only transform and opacity change, and only for tracks that are on screen. The script does nothing when:
 *   - the visitor asks for reduced motion (their device setting always wins),
 *   - animations are off for the site (data-gsw-motion="0" on <body>),
 *   - the screen is small and animations are not allowed on small screens (data-gsw-mobile="0").
 * Without the script the slides are an ordinary list and every word and picture is shown.
 */
(function () {
  'use strict';

  var ZOOM_MAX = 0.18;      // hero picture: scale 1.0 to 1.18
  var START_SCALE = 0.6;    // a slide's picture arrives at 60 percent size
  var ZOOM = 0.25;          // and grows by this much while it holds
  var EXIT_SCALE = 1.75;    // and flies past at this size as it leaves
  var ENTER = 0.35;         // share of a slide's turn spent arriving
  var LEAVE = 0.35;         // share spent leaving
  var HOLD = 0.6;           // extra turn the last slide holds before the page moves on
  // The administrator's intensity setting scales the zoom. Slides always arrive at the same size.
  var INTENSITY = { low: 0.5, normal: 1, high: 1.25 };

  var body = document.body;
  if (!body || body.getAttribute('data-gsw-motion') !== '1') {
    return;
  }
  if (!('IntersectionObserver' in window) || !window.requestAnimationFrame) {
    return;
  }
  if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
    return;
  }
  if (window.matchMedia('(max-width: 760px)').matches && body.getAttribute('data-gsw-mobile') !== '1') {
    return;
  }

  var strength = INTENSITY[body.getAttribute('data-gsw-intensity')] || 1;
  var pins = [];
  var heroes = [];
  var pending = false;

  function clamp(value, low, high) {
    return Math.min(high, Math.max(low, value));
  }

  function ease(k) {
    return k * k * (3 - 2 * k);
  }

  // One slide at position x (0 is the start of its turn, 1 the end). Out of its turn it is hidden.
  function drawSlide(slide, x, isFirst, isLast) {
    var enter = isFirst ? 1 : ease(clamp(x / ENTER, 0, 1));
    var leave = isLast ? 0 : ease(clamp((x - (1 - LEAVE)) / LEAVE, 0, 1));
    var scale = START_SCALE + (1 - START_SCALE) * enter;
    scale += ZOOM * strength * clamp(x, 0, 1);
    if (leave > 0) {
      scale += (EXIT_SCALE - scale) * leave;
    }
    var opacity = clamp(enter * (1 - leave), 0, 1);
    slide.item.style.opacity = opacity.toFixed(3);
    slide.item.style.visibility = opacity > 0 ? 'visible' : 'hidden';
    slide.media.style.transform = 'scale(' + scale.toFixed(3) + ')';
    slide.text.style.opacity = clamp(enter * (1 - clamp(leave * 3, 0, 1)), 0, 1).toFixed(3);
  }

  function drawPin(pin) {
    var rect = pin.root.getBoundingClientRect();
    var pinnedAt = parseFloat(window.getComputedStyle(pin.stage).top) || 0;   // where the stage sticks, below the header
    var travel = Math.max(1, rect.height - pin.stage.offsetHeight);
    var progress = clamp((pinnedAt - rect.top) / travel, 0, 1);
    var last = pin.slides.length - 1;
    var position = progress * (last + HOLD);
    pin.slides.forEach(function (slide, index) {
      drawSlide(slide, position - index, index === 0, index === last);
    });
    pin.counter.textContent = String(clamp(Math.round(position), 0, last) + 1);
  }

  function drawHero(hero) {
    var rect = hero.root.getBoundingClientRect();
    var progress = clamp((window.innerHeight - rect.top) / (window.innerHeight + rect.height), 0, 1);
    hero.image.style.transform = 'scale(' + (1 + Math.min(ZOOM_MAX, ZOOM_MAX * strength) * progress).toFixed(3) + ')';
  }

  // Many scroll events can come in one frame. Work is done once per frame, and only for what is on screen.
  function requestUpdate() {
    if (pending) {
      return;
    }
    pending = true;
    window.requestAnimationFrame(function () {
      pending = false;
      pins.forEach(function (pin) {
        if (pin.visible) {
          drawPin(pin);
        }
      });
      heroes.forEach(function (hero) {
        if (hero.visible) {
          drawHero(hero);
        }
      });
    });
  }

  function makePin(root) {
    var stage = root.querySelector('.gsw-pin-stage');
    var slides = Array.prototype.map.call(root.querySelectorAll('.gsw-pin-slide'), function (item) {
      return { item: item, media: item.querySelector('.gsw-pin-media'), text: item.querySelector('.gsw-pin-text') };
    });
    if (!stage || slides.length === 0) {
      return null;
    }
    var counter = document.createElement('span');
    counter.className = 'gsw-pin-now';
    counter.textContent = '1';
    var count = document.createElement('p');
    count.className = 'gsw-pin-count';
    count.setAttribute('aria-hidden', 'true');
    count.appendChild(counter);
    count.appendChild(document.createTextNode(' / ' + slides.length));
    stage.appendChild(count);
    return { root: root, stage: stage, slides: slides, counter: counter, visible: false };
  }

  function start() {
    var observer = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        pins.concat(heroes).forEach(function (one) {
          if (one.root === entry.target) {
            one.visible = entry.isIntersecting;
          }
        });
      });
      requestUpdate();
    });
    Array.prototype.forEach.call(document.querySelectorAll('[data-pin]'), function (root) {
      var pin = makePin(root);
      if (pin) {
        pins.push(pin);
        observer.observe(root);
      }
    });
    Array.prototype.forEach.call(document.querySelectorAll('.gsw-hero-cinematic[data-anim="zoom"]'), function (root) {
      var image = root.querySelector('img');
      if (image) {
        heroes.push({ root: root, image: image, visible: false });
        observer.observe(root);
      }
    });
    if (pins.length === 0 && heroes.length === 0) {
      return;
    }
    // The stacked list turns into the pinned stage only now that the script is running.
    document.documentElement.classList.add('gsw-pin-on');
    window.addEventListener('scroll', requestUpdate, { passive: true });
    window.addEventListener('resize', requestUpdate);
    requestUpdate();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
  } else {
    start();
  }
})();
