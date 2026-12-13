(function () {
  'use strict';

  const animalId = animal => String(animal.ANIMALID ?? animal.AnimalID ?? animal.animalid ?? animal.ID ?? animal.Id ?? '').trim();
  const isCat = animal => Number(animal.SPECIESID ?? animal.SpeciesID ?? 0) === 2 || /\bcat(s)?\b/i.test(String(animal.SPECIESNAME ?? animal.SpeciesName ?? ''));
  const providedName = animal => String(animal.ANIMALNAME ?? animal.AnimalName ?? '').trim();
  const slugPart = value => String(value || '').toLowerCase().replace(/&/g, ' and ').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
  function modalSlug(animal) {
    const code = slugPart(animal.CODE ?? animal.SHELTERCODE ?? animal.ShelterCode);
    return code ? [slugPart(animal.ANIMALNAME ?? animal.AnimalName ?? animal.NAME) || 'cat', code].join('-') : animalId(animal);
  }

  // Only choose currently available, unique animals. Manual selections keep administrator order.
  function selectAnimals(data, config, random = Math.random) {
    const unique = new Map();
    for (const animal of Array.isArray(data) ? data : []) {
      if (!animal || typeof animal !== 'object' || !animalId(animal) || (config.catsOnly && !isCat(animal))) continue;
      if (!unique.has(animalId(animal))) unique.set(animalId(animal), animal);
    }
    const animals = Array.from(unique.values());
    if (config.mode === 'manual') {
      const ids = [...new Set(String(config.ids || '').split(',').filter(Boolean))].slice(0, 12);
      return ids.map(id => unique.get(id)).filter(Boolean);
    }
    const count = Math.max(1, Math.min(12, Math.floor(Number(config.count) || 1)));
    if (config.mode === 'longest') {
      // Only rank a known, non-negative day count. Missing data must not be
      // silently labelled as a long stay or treated as a genuine zero.
      return animals.map(animal => {
        const raw = animal.DAYSONSHELTER ?? animal.DaysOnShelter;
        const days = typeof raw === 'number' ? raw :
          typeof raw === 'string' && /^\d+(?:\.0+)?$/.test(raw.trim()) ? Number(raw) : NaN;
        return { animal, days };
      }).filter(row => Number.isSafeInteger(row.days) && row.days >= 0)
        .sort((a, b) => b.days - a.days)
        .slice(0, count).map(row => row.animal);
    }
    if (config.mode === 'newest') {
      const days = animal => {
        const v = animal.DAYSONSHELTER ?? animal.DaysOnShelter;
        return v !== undefined && v !== null && v !== '' && Number.isFinite(Number(v)) ? Number(v) : Infinity;
      };
      animals.sort((a, b) => days(a) - days(b));
    } else {
      for (let i = animals.length - 1; i > 0; i--) {
        const j = Math.floor(random() * (i + 1));
        [animals[i], animals[j]] = [animals[j], animals[i]];
      }
    }
    return animals.slice(0, count);
  }

  function init(root) {
    let config;
    try { config = JSON.parse(root.dataset.rpsFeatured); } catch (_) { return; }
    if (root.dataset.featuredReady) return;
    root.dataset.featuredReady = 'true';
    const track = root.querySelector('.rps-featured-track');
    const status = root.querySelector('.rps-featured-status');
    const nav = root.querySelector('.rps-featured-navigation');
    const prev = root.querySelector('[data-featured-prev]');
    const next = root.querySelector('[data-featured-next]');
    const page = root.querySelector('[data-featured-page]');
    if (!track || !status || !nav || !prev || !next || !page) return;

    function make(tag, className, text) {
      const node = document.createElement(tag);
      node.className = className;
      if (text !== undefined) node.textContent = text;
      return node;
    }
    function makeCard(animal) {
      const actualName = providedName(animal);
      const name = actualName || 'Animal';
      const card = make('article', 'rps-featured-card');
      const media = make('div', 'rps-featured-media');
      const photo = make('img', '');
      const imageUrl = new URL(config.imageEndpoint, location.href);
      imageUrl.searchParams.set('animalid', animalId(animal));
      imageUrl.searchParams.set('seq', '1');
      photo.src = imageUrl.href;
      photo.alt = name;
      photo.loading = 'lazy';
      photo.decoding = 'async';
      media.append(photo);
      const content = make('div', 'rps-featured-content');
      const title = make('h3', 'rps-featured-name', name);
      const meta = [animal.SEXNAME ?? animal.SexName ?? animal.SEX, animal.ANIMALAGE ?? animal.AnimalAge, animal.BREEDNAME ?? animal.BreedName ?? animal.BREEDNAME1].map(v => String(v ?? '').trim()).filter(Boolean).join(' • ');
      content.append(title);
      if (meta) content.append(make('p', 'rps-featured-meta', meta));
      // Do not produce a link back to a homepage with no animal directory.
      if (config.profileBase || config.pageUrl) {
        const template = String(config.button || 'Meet {name}');
        const hasNameToken = template.includes('{name}');
        const label = template.split('{name}').join(actualName || 'this animal');
        const link = make('a', 'rps-featured-link', label);
        const id = animalId(animal).replace(/\D+/g, '');
        if (config.profileBase && id) link.href = config.profileBase + encodeURIComponent(modalSlug(animal)) + '/';
        else {
          const href = new URL(config.pageUrl, location.href);
          href.searchParams.set('rps_cat', modalSlug(animal));
          link.href = href.href;
        }
        if (!hasNameToken) link.setAttribute('aria-label', label + ': ' + name);
        link.addEventListener('click', event => {
          const body = new URLSearchParams({ action: 'plugin_suite_track', event: 'featured_widget_click', nonce: config.nonce });
          fetch(config.trackUrl, { method: 'POST', credentials: 'same-origin', body, keepalive: true }).catch(() => {});
          if (!config.openModal || !config.pageUrl || !id || event.defaultPrevented ||
              event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
          const listing = new URL(config.pageUrl, location.href);
          if (listing.origin !== location.origin) return;
          listing.hash = '';
          listing.searchParams.set('rps_view_cat', id);
          // Keep the crawlable permalink as the real href. An ordinary click
          // starts on the actual gallery page, even with a page-builder layout.
          event.preventDefault();
          location.assign(listing.href);
        });
        content.append(link);
      }
      card.append(media, content);
      return card;
    }

    function updateNav() {
      const cards = Array.from(track.children);
      const overflow = track.scrollWidth > track.clientWidth + 2;
      nav.hidden = !overflow;
      if (!overflow) return;
      const bounds = track.getBoundingClientRect();
      const visible = cards.map((card, index) => ({ index, bounds: card.getBoundingClientRect() }))
        .filter(item => item.bounds.right > bounds.left + 2 && item.bounds.left < bounds.right - 2);
      prev.disabled = track.scrollLeft <= 2;
      next.disabled = track.scrollLeft + track.clientWidth >= track.scrollWidth - 2;
      if (visible.length) {
        const first = visible[0].index + 1;
        const last = visible[visible.length - 1].index + 1;
        const message = first === last ? first + ' of ' + cards.length : first + '–' + last + ' of ' + cards.length;
        if (page.textContent !== message) page.textContent = message;
      }
    }
    let restoreSnap = 0;
    function move(direction) {
      const cards = Array.from(track.children);
      if (cards.length < 2) return;
      const first = cards[0].getBoundingClientRect().left;
      const offsets = cards.map(card => card.getBoundingClientRect().left - first);
      const max = Math.max(0, track.scrollWidth - track.clientWidth);
      const position = Math.max(0, Math.min(max, track.scrollLeft));
      const target = direction > 0
        ? offsets.find(offset => offset > position + 2) ?? max
        : [...offsets].reverse().find(offset => offset < position - 2) ?? 0;
      // A relative scrolling request plus mandatory snapping can leap across
      // slides in WebKit. Set one exact adjacent card position, then restore
      // snapping for ordinary swipes and trackpad scrolling.
      if (restoreSnap) cancelAnimationFrame(restoreSnap);
      track.dataset.featuredStepping = 'true';
      track.scrollLeft = Math.min(max, target);
      updateNav();
      restoreSnap = requestAnimationFrame(() => {
        delete track.dataset.featuredStepping;
        restoreSnap = 0;
        updateNav();
      });
    }
    prev.addEventListener('click', () => move(-1));
    next.addEventListener('click', () => move(1));
    track.addEventListener('scroll', updateNav, { passive: true });
    if (typeof ResizeObserver !== 'undefined') new ResizeObserver(updateNav).observe(track);
    else window.addEventListener('resize', updateNav, { passive: true });

    fetch(config.endpoint, { credentials: 'same-origin' }).then(response => {
      if (!response.ok) throw new Error('Animal feed unavailable');
      return response.json();
    }).then(data => {
      const animals = selectAnimals(data, config);
      if (!animals.length) { status.textContent = 'No featured animals are currently available.'; return; }
      root.dataset.featuredSingle = animals.length === 1 ? 'true' : 'false';
      track.replaceChildren(...animals.map(makeCard));
      status.hidden = true;
      requestAnimationFrame(updateNav);
    }).catch(() => { status.textContent = 'Featured animals are temporarily unavailable. Please try again later.'; });
  }

  if (typeof module !== 'undefined' && module.exports) module.exports = { selectAnimals, modalSlug };
  if (typeof document !== 'undefined') {
    const start = () => document.querySelectorAll('[data-rps-featured]').forEach(init);
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
    else start();
  }
})();
