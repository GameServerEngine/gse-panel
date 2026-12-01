/*
 * Scroll motion for the storefront home page.
 *
 * Each section has a data-anim value (zoom, parallax, reveal, layered or none). The script looks at
 * where the section is on screen right now and moves its picture to match. Because the position is
 * read again on every scroll, moving back up reverses the motion by itself.
 *
 * It only changes transform and opacity, and it only works on sections that are on screen
 * (IntersectionObserver). It does nothing when:
 *   - the visitor asks for reduced motion (their device setting always wins),
 *   - animations are off for the site (data-gsw-motion="0" on <body>),
 *   - the screen is small and animations are not allowed on small screens (data-gsw-mobile="0").
 * Without JavaScript the page is static and every word and picture is still shown.
 */
(function () {
  'use strict';

  // Ranges from the storefront design: picture scale 1.0 to 1.18, movement 40 to 140 px, reveal 20 to 70 px.
  var ZOOM_MAX = 0.18;
  var PARALLAX_MIN = 40;
  var PARALLAX_MAX = 140;
  var REVEAL_MIN = 20;
  var REVEAL_MAX = 70;
  // The administrator's intensity setting multiplies the movement. Zoom never goes past the maximum.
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
  var items = [];
  var pending = false;

  function clamp(value, low, high) {
    return Math.min(high, Math.max(low, value));
  }

  // The movement size for a range, scaled by the intensity and kept inside the range.
  function amount(low, high) {
    return clamp(((low + high) / 2) * strength, low, high);
  }

  // Works out what a section needs. Sections with no picture or text block are left alone.
  function makeItem(section) {
    var anim = section.getAttribute('data-anim');
    var media = section.querySelector('.gsw-story-media, .gsw-hero-media');
    var image = section.querySelector('img');
    if (anim === 'none' || !image) {
      return null;
    }
    if ((anim === 'parallax' || anim === 'reveal' || anim === 'layered') && !media) {
      return null;
    }
    return {
      section: section,
      anim: anim,
      media: media,
      image: image,
      text: section.querySelector('.gsw-story-text'),
      fromLeft: section.getAttribute('data-align') === 'left',
      visible: false
    };
  }

  // 0 when the section has just reached the bottom of the screen, 1 when it has left the top.
  function passProgress(section) {
    var rect = section.getBoundingClientRect();
    var height = window.innerHeight;
    return clamp((height - rect.top) / (height + rect.height), 0, 1);
  }

  // 0 while the section is still below the screen, 1 once its top is 60 percent of the way up.
  function enterProgress(section) {
    var rect = section.getBoundingClientRect();
    return clamp((window.innerHeight - rect.top) / (window.innerHeight * 0.6), 0, 1);
  }

  function setTransform(element, value) {
    element.style.transform = value;
  }

  // Parallax offset in pixels: positive (lower) at the start, negative (higher) at the end.
  function parallaxOffset(progress) {
    return (0.5 - progress) * 2 * amount(PARALLAX_MIN, PARALLAX_MAX);
  }

  function applyItem(item) {
    var progress = passProgress(item.section);
    if (item.anim === 'zoom') {
      setTransform(item.image, 'scale(' + (1 + Math.min(ZOOM_MAX, ZOOM_MAX * strength) * progress) + ')');
    } else if (item.anim === 'parallax') {
      setTransform(item.media, 'translate3d(0,' + parallaxOffset(progress).toFixed(1) + 'px,0)');
    } else if (item.anim === 'reveal') {
      var enter = enterProgress(item.section);
      var sideways = (item.fromLeft ? -1 : 1) * amount(REVEAL_MIN, REVEAL_MAX) * (1 - enter);
      setTransform(item.media, 'translate3d(' + sideways.toFixed(1) + 'px,0,0)');
      item.media.style.opacity = String(0.2 + 0.8 * enter);
    } else if (item.anim === 'layered') {
      var offset = parallaxOffset(progress) * 0.5;
      setTransform(item.media, 'translate3d(0,' + offset.toFixed(1) + 'px,0)');
      if (item.text) {
        setTransform(item.text, 'translate3d(0,' + (-offset).toFixed(1) + 'px,0)');
      }
    }
  }

  // Many scroll events can come in one frame. Work is done once per frame, and only for visible sections.
  function requestUpdate() {
    if (pending) {
      return;
    }
    pending = true;
    window.requestAnimationFrame(function () {
      pending = false;
      items.forEach(function (item) {
        if (item.visible) {
          applyItem(item);
        }
      });
    });
  }

  function start() {
    var sections = document.querySelectorAll('[data-anim]');
    var observer = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        items.forEach(function (item) {
          if (item.section === entry.target) {
            item.visible = entry.isIntersecting;
          }
        });
      });
      requestUpdate();
    });
    Array.prototype.forEach.call(sections, function (section) {
      var item = makeItem(section);
      if (item) {
        items.push(item);
        observer.observe(section);
      }
    });
    if (items.length === 0) {
      return;
    }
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
