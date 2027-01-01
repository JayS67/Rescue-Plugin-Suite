(function () {
  'use strict';
  // Measure the real widget chrome (title, filters, navigation and footer) rather
  // than imposing a single row on every screen. The saved row count is a ceiling.
  function fitGallery(root, grid, configuredRows, columns, hasBreed = true) {
    const desired = Math.max(1, Number(configuredRows) || 1);
    if (root.dataset.rpsFit !== 'true') return desired;
    const plainGrid = root.dataset.rpsView !== 'list' && root.dataset.rpsLayout !== 'blog';
    const shell = root.querySelector('.rps-widget-shell');
    if (!shell || !grid) return desired;
    const rootStyle = getComputedStyle(root);
    const numeric = v => parseFloat(v) || 0;
    const viewport = Math.min(window.innerHeight, numeric(rootStyle.maxBlockSize) || window.innerHeight);
    const edges = ['paddingTop','paddingBottom','borderTopWidth','borderBottomWidth'].reduce((sum, key) => sum + numeric(rootStyle[key]), 0);
    const chrome = Math.max(0, shell.getBoundingClientRect().height - grid.getBoundingClientRect().height) + edges;
    const safety = root.clientWidth <= 350 || viewport <= 480 ? 24 : 8;
    const available = Math.max(0, Math.floor(viewport - chrome - safety));
    const style = getComputedStyle(grid);
    const layoutWidth = grid.clientWidth || root.clientWidth;
    const gap = numeric(style.rowGap);
    const columnWidth = Math.max(1, (layoutWidth - (columns - 1) * numeric(style.columnGap)) / columns);
    // Leave enough space for a readable label, the photo and an optional breed.
    // List and blog options retain their richer content and use a taller minimum.
    const minRow = plainGrid ? (hasBreed ? (layoutWidth >= 768 ? 205 : 158) : (root.clientWidth <= 350 ? 120 : 132)) : root.dataset.rpsView === 'list' ? 160 : 250;
    const rows = Math.max(1, Math.min(desired, Math.floor((available + gap) / (minRow + gap))));
    if (plainGrid) {
      const rowBudget = Math.floor((available - gap * (rows - 1)) / rows);
      // Do not stretch a single row into a banner on a tall screen. A photo can
      // shrink before another row is removed, and the natural text remains readable.
      const device = root.clientWidth >= 1024 ? 'd' : root.clientWidth >= 768 ? 't' : 'm';
      const scale = numeric(rootStyle.getPropertyValue('--asm-scale-' + device)) || numeric(rootStyle.getPropertyValue('--plugin-scale-' + device)) || 1;
      root.style.setProperty('--rps-gallery-card-scale', String(Math.max(0.5, Math.min(1, scale))));
      const textHeight = hasBreed ? 90 : 62;
      const natural = Math.ceil(columnWidth * Math.min(1, scale) + textHeight - (device === 'm' ? 10 : 0));
      grid.style.setProperty('--rps-gallery-row-size', Math.max(minRow, Math.min(rowBudget, natural)) + 'px');
      root.dataset.rpsGalleryScaled = 'true';
    } else {
      grid.style.removeProperty('--rps-gallery-row-size');
      delete root.dataset.rpsGalleryScaled;
    }
    return rows;
  }
  window.RPSGalleryFit = fitGallery;

  // Recalculate the layout without detaching photos of unchanged cards. Mobile
  // browser chrome can resize the viewport repeatedly while the page scrolls.
  const galleryCardMarkup = new WeakMap();
  function syncGalleryCards(grid, cards) {
    let current = grid.firstElementChild;
    let template;
    for (const markup of cards) {
      const following = current && current.nextElementSibling;
      if (!current || galleryCardMarkup.get(current) !== markup) {
        template = template || document.createElement('template');
        template.innerHTML = markup;
        const card = template.content.firstElementChild;
        galleryCardMarkup.set(card, markup);
        if (current) current.replaceWith(card);
        else grid.append(card);
      }
      current = following;
    }
    while (current) {
      const following = current.nextElementSibling;
      current.remove();
      current = following;
    }
  }
  window.RPSGalleryCards = syncGalleryCards;

  // Preserve full-page tracks even when no animals match the current filter.
  const gallerySizes = new WeakMap();
  function reserveGallery(root, grid, rows) {
    if (!root || !grid) return;
    const count = Math.max(1, Math.floor(Number(rows) || 1));
    root.dataset.rpsStableGallery = 'true';
    const scaled = root.dataset.rpsFit === 'true' && root.dataset.rpsGalleryScaled === 'true';
    const key = [root.clientWidth, window.innerHeight, root.dataset.rpsView, root.dataset.rpsLayout, scaled, count].join(':');
    let size = gallerySizes.get(grid);
    if (!size || size.key !== key) {
      size = { key, count, floor: 0 };
      gallerySizes.set(grid, size);
    }
    const planned = scaled ? (parseFloat(grid.style.getPropertyValue('--rps-gallery-row-size')) || 150) : 0;
    const floor = Math.max(planned, size.floor);
    grid.style.gridTemplateRows = 'repeat(' + count + ', minmax(' + (floor ? floor + 'px' : 'auto') + ', 1fr))';
  }
  function finalizeGallery(root, grid) {
    const size = gallerySizes.get(grid);
    if (!size) return;
    if (grid.querySelector('.rps-animal-card')) {
      const tracks = getComputedStyle(grid).gridTemplateRows.split(/\s+/).map(parseFloat).filter(Number.isFinite);
      const actual = Math.ceil(Math.max(0, ...tracks));
      if (actual) size.floor = Math.max(size.floor, actual);
    }
    if (size.floor) grid.style.gridTemplateRows = 'repeat(' + size.count + ', minmax(' + size.floor + 'px, 1fr))';
  }
  window.RPSGalleryReserve = reserveGallery;
  window.RPSGalleryFinalize = finalizeGallery;

  function init(root) {
    if (root.dataset.rpsViewSwitch !== 'true' || root.dataset.rpsViewReady === 'true') return;
    const group = root.querySelector('.rps-view-switch');
    const grid = root.querySelector('#asm-grid, #asm-plugin-grid');
    if (!group || !grid) return;
    root.dataset.rpsViewReady = 'true';
    const buttons = Array.from(group.querySelectorAll('[data-rps-select-view]'));
    const storageKey = 'rps-animal-view:' + location.pathname + ':' + root.id;
    function apply(view, save) {
      if (view !== 'grid' && view !== 'list') return;
      const changed = root.dataset.rpsView !== view;
      root.dataset.rpsView = view;
      buttons.forEach(button => {
        button.setAttribute('aria-pressed', button.dataset.rpsSelectView === view ? 'true' : 'false');
        button.setAttribute('aria-controls', grid.id);
      });
      // Compact galleries repaginate when the visitor switches layouts.
      if (changed) root.dispatchEvent(new CustomEvent('rps:view-change'));
      if (save) { try { sessionStorage.setItem(storageKey, view); } catch (ignored) {} }
    }
    let saved;
    try { saved = sessionStorage.getItem(storageKey); } catch (ignored) {}
    apply(saved || root.dataset.rpsView || 'grid', false);
    buttons.forEach((button, index) => {
      button.addEventListener('click', () => apply(button.dataset.rpsSelectView, true));
      button.addEventListener('keydown', event => {
        if (!['ArrowLeft','ArrowRight','Home','End'].includes(event.key)) return;
        event.preventDefault();
        const target = event.key === 'Home' ? 0 : event.key === 'End' ? buttons.length - 1 : (index + (event.key === 'ArrowLeft' ? -1 : 1) + buttons.length) % buttons.length;
        buttons[target].focus(); apply(buttons[target].dataset.rpsSelectView, true);
      });
    });
  }
  function start() { document.querySelectorAll('[data-rps-ui][data-rps-view-switch]').forEach(init); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
