(function () {
  'use strict';

  function toNumber(value) {
    var number = parseFloat(value);
    return Number.isFinite(number) ? number : NaN;
  }

  function init(widget) {
    var media = widget.querySelector('[data-rps-campaign-embed-media]');
    if (media) initCampaignPhotos(media);
    var typeButtons = Array.prototype.slice.call(widget.querySelectorAll('[data-payment-type]'));
    var sections = Array.prototype.slice.call(widget.querySelectorAll('[data-payment-section]'));
    var impact = widget.querySelector('[data-payment-impact]');
    var error = widget.querySelector('[data-payment-error]');
    var continueButton = widget.querySelector('[data-payment-continue]');
    var feeRecovery = widget.querySelector('[data-payment-fee-recovery]');
    var total = widget.querySelector('[data-payment-total]');
    var giftAid = widget.querySelector('[data-payment-gift-aid]');
    var frequency = widget.querySelector('[data-payment-frequency]');
    var currentType = widget.dataset.defaultType || 'one_off';
    var submitting = false;
    var checkoutMessage = '';
    var selected = Object.create(null);
    if (!sectionFor(currentType) && sections.length) currentType = sections[0].dataset.paymentSection;

    function sectionFor(type) {
      return widget.querySelector('[data-payment-section="' + type + '"]');
    }

    function selectedState() {
      return selected[currentType] || { amount: '', source: '', description: '' };
    }

    function amountIsValid(type, amount) {
      var section = sectionFor(type);
      var value = toNumber(amount);
      var min = section ? toNumber(section.dataset.minAmount) : 0;
      var max = section ? toNumber(section.dataset.maxAmount) : Infinity;

      if (!Number.isFinite(value)) return false;
      if (value <= 0) return false;
      if (Number.isFinite(min) && value < min) return false;
      if (Number.isFinite(max) && value > max) return false;
      return true;
    }

    function formatType(type) {
      var section = sectionFor(type);
      if (section && section.dataset.paymentLabel) return section.dataset.paymentLabel;
      if (type !== 'recurring') return 'One-off';
      return frequency ? frequency.options[frequency.selectedIndex].text : 'Monthly';
    }

    function validationMessage(type, amount) {
      var section = sectionFor(type);
      var value = toNumber(amount);
      var min = section ? toNumber(section.dataset.minAmount) : 0;
      var max = section ? toNumber(section.dataset.maxAmount) : Infinity;

      if (!amount) return '';
      if (!Number.isFinite(value) || value <= 0) return 'Enter a valid amount.';
      if (Number.isFinite(min) && value < min) return 'Minimum ' + formatType(type).toLowerCase() + ' amount is ' + section.dataset.minLabel + '.';
      if (Number.isFinite(max) && value > max) return 'Maximum ' + formatType(type).toLowerCase() + ' amount is ' + section.dataset.maxLabel + '.';
      return '';
    }

    function amountWithFees(amount) {
      var value = toNumber(amount);
      var rate = toNumber(widget.dataset.feeRate || '0');
      var fixed = toNumber(widget.dataset.feeFixed || '0');
      if (!Number.isFinite(value)) return NaN;
      if (!feeRecovery || !feeRecovery.checked) return value;
      rate = Number.isFinite(rate) ? Math.max(0, Math.min(0.3, rate)) : 0;
      fixed = Number.isFinite(fixed) ? Math.max(0, fixed) : 0;
      return Math.round(((value + fixed) / (1 - rate)) * 100) / 100;
    }

    function formatMoney(amount) {
      try {
        return new Intl.NumberFormat(undefined, { style: 'currency', currency: widget.dataset.currency || 'GBP' }).format(amount);
      } catch (error) {
        return (widget.dataset.currency || '') + ' ' + amount.toFixed(2);
      }
    }

    function setActivePreset(section, activeButton) {
      Array.prototype.slice.call(section.querySelectorAll('[data-payment-amount]')).forEach(function (button) {
        var isActive = button === activeButton;
        button.classList.toggle('is-active', isActive);
        button.setAttribute('aria-pressed', isActive ? 'true' : 'false');
      });
    }

    function update() {
      typeButtons.forEach(function (button) {
        var active = button.dataset.paymentType === currentType;
        button.classList.toggle('is-active', active);
        button.setAttribute('aria-selected', active ? 'true' : 'false');
        button.setAttribute('tabindex', active ? '0' : '-1');
      });

      sections.forEach(function (section) {
        section.hidden = section.dataset.paymentSection !== currentType;
      });

      var state = selectedState();
      var message = validationMessage(currentType, state.amount);
      var valid = amountIsValid(currentType, state.amount);

      var activeSection = sectionFor(currentType);
      var interval = activeSection && activeSection.dataset.paymentInterval;
      if (!interval && frequency && currentType === 'recurring') interval = frequency.value;
      // Monthly impact claims should not be shown for a different cadence.
      var displayDescription = !interval || interval === 'month' || state.source === 'custom';
      if (impact) impact.textContent = displayDescription ? state.description || '' : '';
      if (error) error.textContent = checkoutMessage || message;
      if (continueButton) continueButton.disabled = submitting || !valid || !!(giftAid && giftAid.required && !giftAid.checked);
      var cadence = activeSection && activeSection.dataset.paymentCadence;
      if (!cadence && frequency && currentType === 'recurring') cadence = frequency.options[frequency.selectedIndex].dataset.cadence;
      if (cadence) cadence = ' ' + cadence;
      if (total) total.textContent = valid ? 'Total: ' + formatMoney(amountWithFees(state.amount)) + (cadence || '') : '';
    }

    function selectType(type) {
      if (!sectionFor(type)) return;
      currentType = type;
      if (!submitting) checkoutMessage = '';
      update();
    }

    typeButtons.forEach(function (button, index) {
      button.addEventListener('click', function () {
        selectType(button.dataset.paymentType);
      });

      button.addEventListener('keydown', function (event) {
        var nextIndex;
        if (event.key === 'ArrowRight' || event.key === 'ArrowDown') {
          event.preventDefault();
          nextIndex = (index + 1) % typeButtons.length;
          typeButtons[nextIndex].focus();
          selectType(typeButtons[nextIndex].dataset.paymentType);
        } else if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') {
          event.preventDefault();
          nextIndex = (index - 1 + typeButtons.length) % typeButtons.length;
          typeButtons[nextIndex].focus();
          selectType(typeButtons[nextIndex].dataset.paymentType);
        } else if (event.key === 'Home' || event.key === 'End') {
          event.preventDefault();
          nextIndex = event.key === 'Home' ? 0 : typeButtons.length - 1;
          typeButtons[nextIndex].focus();
          selectType(typeButtons[nextIndex].dataset.paymentType);
        }
      });
    });

    sections.forEach(function (section) {
      var type = section.dataset.paymentSection;
      var customInput = section.querySelector('[data-payment-custom]');

      Array.prototype.slice.call(section.querySelectorAll('[data-payment-amount]')).forEach(function (button) {
        button.addEventListener('click', function () {
          selected[type] = {
            amount: button.dataset.paymentAmount || '',
            source: 'preset',
            description: button.dataset.paymentDescription || ''
          };
          if (!submitting) checkoutMessage = '';
          setActivePreset(section, button);
          if (customInput) customInput.value = '';
          update();
        });
      });

      if (customInput) {
        customInput.addEventListener('input', function () {
          selected[type] = {
            amount: customInput.value,
            source: 'custom',
            description: customInput.value ? customInput.dataset.paymentDescription || '' : ''
          };
          if (!submitting) checkoutMessage = '';
          setActivePreset(section, null);
          update();
        });
      }
    });

    function updateOptions() {
      if (!submitting) checkoutMessage = '';
      update();
    }

    if (feeRecovery) feeRecovery.addEventListener('change', updateOptions);
    if (giftAid) giftAid.addEventListener('change', updateOptions);
    if (frequency) frequency.addEventListener('change', updateOptions);

    if (continueButton) {
      continueButton.addEventListener('click', function () {
        var state = selectedState();
        if (submitting) return;
        if (!amountIsValid(currentType, state.amount) || (giftAid && giftAid.required && !giftAid.checked)) {
          update();
          return;
        }

        if (!window.PluginPayments || !window.PluginPayments.ajaxUrl || !window.PluginPayments.nonce) {
          checkoutMessage = 'Checkout is temporarily unavailable. Refresh this page and try again.';
          update();
          return;
        }

        function checkoutFailed(message) {
          submitting = false;
          checkoutMessage = message;
          update();
        }

        submitting = true;
        checkoutMessage = 'Opening secure checkout…';
        update();
        var formData = new FormData();
        formData.append('action', 'plugin_payments_checkout');
        formData.append('nonce', window.PluginPayments.nonce);
        var activeSection = sectionFor(currentType);
        var chargeType = activeSection.dataset.paymentChargeType || currentType;
        var interval = activeSection.dataset.paymentInterval || (frequency && frequency.value);
        formData.append('type', chargeType);
        if (interval && chargeType === 'recurring') formData.append('recurring_interval', interval);
        formData.append('amount', state.amount);
        if (!widget.closest('.wp-admin, .ssp-payments-preview')) {
          var returnPage = new URL(window.location.href);
          returnPage.hash = '';
          returnPage.searchParams.delete('rps_donation_return');
          formData.append('return_page', returnPage.href);
          formData.append('return_widget', Array.prototype.indexOf.call(document.querySelectorAll('.plugin-payments-widget'), widget));
          if (widget.dataset.paymentReturnKey) formData.append('return_widget_key', widget.dataset.paymentReturnKey);
        }
        formData.append('campaign', widget.dataset.campaign || '');
        formData.append('gift_aid', widget.querySelector('[data-payment-gift-aid]') && widget.querySelector('[data-payment-gift-aid]').checked ? '1' : '0');
        formData.append('fee_recovery', feeRecovery && feeRecovery.checked ? '1' : '0');

        fetch(window.PluginPayments.ajaxUrl, {
          method: 'POST',
          credentials: 'same-origin',
          body: formData
        }).then(function (response) {
          if (response.status === 403) {
            return { success: false, data: { message: 'Checkout could not be started. Refresh this page and try again.' } };
          }
          return response.json();
        }).then(function (json) {
          if (json && json.success && json.data && json.data.url) {
            window.location.href = json.data.url;
            return;
          }
          checkoutFailed((json && json.data && json.data.message) ? json.data.message : 'Checkout could not be started. Please try again.');
        }).catch(function () {
          checkoutFailed('Checkout could not be started. Refresh this page and try again.');
        });
      });
    }

    update();
  }

  function setCampaignFilter(gallery, state, page, targetDialog) {
    var cards = Array.from(gallery.querySelectorAll('[data-rps-campaign-status]'));
    var matches = cards.filter(function (card) { return card.dataset.rpsCampaignStatus === state; });
    if (targetDialog) {
      var index = matches.findIndex(function (card) {
        var open = card.querySelector('[data-rps-campaign-open]');
        return open && open.getAttribute('aria-controls') === targetDialog.id;
      });
      if (index >= 0) page = Math.floor(index / 4);
    }
    var pages = Math.max(1, Math.ceil(matches.length / 4));
    page = Math.min(Math.max(Number(page) || 0, 0), pages - 1);
    gallery.dataset.rpsCampaignFilterState = state;
    gallery.dataset.rpsCampaignPage = String(page);
    var windowCards = matches.slice(page * 4, page * 4 + 4);
    cards.forEach(function (card) { card.hidden = !windowCards.includes(card); });
    gallery.querySelectorAll('[data-rps-campaign-filter]').forEach(function (button) {
      button.setAttribute('aria-pressed', button.dataset.rpsCampaignFilter === state ? 'true' : 'false');
    });
    gallery.querySelectorAll('[data-rps-campaign-empty]').forEach(function (empty) {
      empty.hidden = empty.dataset.rpsCampaignEmpty !== state || matches.length > 0;
    });
    var nav = gallery.querySelector('[data-rps-campaign-pagination]');
    if (nav) {
      nav.dataset.rpsCampaignPagerVisible = pages > 1 ? 'true' : 'false';
      nav.setAttribute('aria-hidden', pages > 1 ? 'false' : 'true');
      var label = nav.querySelector('[data-rps-campaign-page-label]');
      if (label) label.textContent = (page + 1) + ' / ' + pages;
      nav.querySelectorAll('[data-rps-campaign-page-change]').forEach(function (button) {
        var nextPage = page + Number(button.dataset.rpsCampaignPageChange);
        button.setAttribute('aria-disabled', nextPage < 0 || nextPage >= pages ? 'true' : 'false');
      });
    }
  }

  function openCampaignDialog(dialog) {
    if (!dialog || dialog.open || typeof dialog.showModal !== 'function') return;
    var gallery = dialog.closest('.rps-campaign-gallery');
    if (gallery && dialog.dataset.rpsDialogStatus) setCampaignFilter(gallery, dialog.dataset.rpsDialogStatus, 0, dialog);
    dialog.showModal();
  }

  function initCampaignPhotos(container) {
    var main = container.querySelector('[data-rps-campaign-main-photo]');
    var photos = container.querySelectorAll('[data-rps-campaign-photo]');
    if (main) photos.forEach(function (photo) {
      photo.addEventListener('click', function () {
        main.src = photo.dataset.rpsCampaignPhoto;
        main.alt = photo.dataset.photoAlt;
        photos.forEach(function (item) { item.setAttribute('aria-current', item === photo ? 'true' : 'false'); });
      });
    });
  }

  function initCampaignDialogMedia(dialog) {
    initCampaignPhotos(dialog);
    var share = dialog.querySelector('[data-rps-campaign-share]');
    if (!share) return;
    var fallback = dialog.querySelector('[data-rps-campaign-share-fallback]');
    var text = share.querySelector('[data-rps-campaign-share-text]');
    var status = dialog.querySelector('[data-rps-campaign-share-status]');
    var label = text.textContent;
    var timer;
    share.addEventListener('click', async function () {
      var copied = false;
      status.textContent = '';
      try {
        if (navigator.clipboard && navigator.clipboard.writeText) {
          await navigator.clipboard.writeText(share.dataset.rpsCampaignShare);
          copied = true;
        }
      } catch (error) { /* Try the dialog-local copy field below. */ }
      if (!copied) {
        fallback.hidden = false;
        fallback.select();
        try { copied = document.execCommand('copy'); } catch (error) { /* Leave a selectable URL open. */ }
      }
      if (copied) {
        fallback.hidden = true;
        text.textContent = share.dataset.copiedText;
        status.textContent = share.dataset.copiedText;
        share.focus({preventScroll: true});
        window.clearTimeout(timer);
        timer = window.setTimeout(function () {
          text.textContent = label;
          status.textContent = '';
        }, 2000);
      } else {
        fallback.focus({preventScroll: true});
        fallback.select();
      }
    });
    dialog.addEventListener('close', function () {
      fallback.hidden = true;
      window.clearTimeout(timer);
      text.textContent = label;
      status.textContent = '';
    });
  }

  function showCampaignLocation(link) {
    if (!link.matches('a[href]')) return;
    var page = new URL(window.location.href);
    var target = new URL(link.href, page);
    if (page.origin !== target.origin) return;
    page.pathname = target.pathname;
    ['rps_donation_campaign', 'rps_campaign_gallery'].forEach(function (key) {
      var value = target.searchParams.get(key);
      if (value) page.searchParams.set(key, value);
      else page.searchParams.delete(key);
    });
    try { window.history.replaceState(window.history.state, '', page.href); } catch (exception) { /* Modal is open. */ }
  }

  function clearCampaignLocation(gallery, dialog, link) {
    var page = new URL(window.location.href);
    var sameGallery = (page.searchParams.get('rps_campaign_gallery') || '1') === (gallery.dataset.rpsCampaignGallery || '1');
    var slug = page.searchParams.get('rps_donation_campaign');
    var galleryHome = gallery.dataset.rpsCampaignPageUrl;
    if (!sameGallery || !galleryHome) return;
    var home = new URL(galleryHome, page);
    var target = link.matches('a[href]') ? new URL(link.href, page) : null;
    var pathKey = function (url) { return url.pathname.replace(/\/$/, ''); };
    var isPrettyLink = !slug && target && pathKey(page) === pathKey(target) && pathKey(home) !== pathKey(target);
    if (home.origin !== page.origin || (slug !== dialog.dataset.rpsCampaignSlug && !isPrettyLink)) return;
    page.pathname = home.pathname;
    page.searchParams.delete('rps_donation_campaign');
    page.searchParams.delete('rps_campaign_gallery');
    try { window.history.replaceState(window.history.state, '', page.href); } catch (exception) { /* Modal is closed. */ }
  }

  function initCampaignGalleries() {
    document.querySelectorAll('.rps-campaign-gallery').forEach(function (gallery) {
      if (gallery.dataset.campaignInitialized) return;
      gallery.dataset.campaignInitialized = 'true';
      setCampaignFilter(gallery, 'active', 0);
      gallery.querySelectorAll('[data-rps-campaign-page-change]').forEach(function (button) {
        button.addEventListener('click', function () {
          if (button.getAttribute('aria-disabled') === 'true') return;
          setCampaignFilter(gallery, gallery.dataset.rpsCampaignFilterState,
            Number(gallery.dataset.rpsCampaignPage) + Number(button.dataset.rpsCampaignPageChange));
        });
      });
      gallery.querySelectorAll('[data-rps-campaign-filter]').forEach(function (button) {
        button.addEventListener('click', function () { setCampaignFilter(gallery, button.dataset.rpsCampaignFilter); });
      });

      gallery.querySelectorAll('[data-rps-campaign-open]').forEach(function (button) {
        var dialog = document.getElementById(button.getAttribute('aria-controls'));
        if (!dialog || !gallery.contains(dialog)) return;
        initCampaignDialogMedia(dialog);
        button.addEventListener('click', function (event) {
          if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey
              || typeof dialog.showModal !== 'function') return;
          event.preventDefault();
          openCampaignDialog(dialog);
          showCampaignLocation(button);
        });
        dialog.querySelector('[data-rps-campaign-close]').addEventListener('click', function () { dialog.close(); });
        dialog.addEventListener('close', function () {
          clearCampaignLocation(gallery, dialog, button);
          button.focus();
        });
        dialog.addEventListener('click', function (event) {
          if (event.target !== dialog) return;
          var panel = dialog.getBoundingClientRect();
          if (event.clientX < panel.left || event.clientX > panel.right || event.clientY < panel.top || event.clientY > panel.bottom) dialog.close();
        });
      });
    });
  }

  function openLinkedCampaign() {
    var page = new URL(window.location.href);
    if (/^[a-f0-9]{48}$/.test(page.searchParams.get('rps_donation_return') || '')) return;
    var galleries = Array.prototype.slice.call(document.querySelectorAll('.rps-campaign-gallery'));
    var slug = page.searchParams.get('rps_donation_campaign') || (galleries[0] && galleries[0].dataset.rpsLinkedCampaign) || '';
    if (!/^[a-z0-9_-]{1,200}$/.test(slug)) return;
    var sequence = page.searchParams.get('rps_campaign_gallery') || '';
    var targeted = galleries.find(function (gallery) { return gallery.dataset.rpsCampaignGallery === sequence; });
    var candidates = targeted ? [targeted].concat(galleries.filter(function (gallery) { return gallery !== targeted; })) : galleries;
    for (var gallery of candidates) {
      var match = Array.prototype.find.call(gallery.querySelectorAll('[data-rps-campaign-dialog]'), function (dialog) {
        return dialog.dataset.rpsCampaignSlug === slug;
      });
      if (match) { openCampaignDialog(match); return; }
    }
  }

  function updateCampaignProgress(slug, progress) {
    if (!slug || !progress || typeof progress.label !== 'string' || !Number.isInteger(progress.percent) ||
        progress.percent < 0 || progress.percent > 100) return;
    document.querySelectorAll('[data-rps-campaign-metrics-slug]').forEach(function (surface) {
      if (surface.dataset.rpsCampaignMetricsSlug !== slug) return;
      var gauge = surface.querySelector('.rps-campaign-thermometer-gauge');
      var label = surface.querySelector('.rps-campaign-progress-label strong');
      var percent = surface.querySelector('.rps-campaign-progress-label span');
      if (gauge) {
        gauge.setAttribute('aria-valuenow', String(progress.percent));
        gauge.setAttribute('aria-valuetext', progress.label);
        gauge.style.setProperty('--rps-campaign-fill', progress.percent + '%');
      }
      if (label) label.textContent = progress.label;
      if (percent) percent.textContent = progress.percent + '%';
    });
  }

  function showCheckoutReturn(widgets) {
    if (!widgets.length || !window.PluginPayments || !window.PluginPayments.ajaxUrl) return;
    var page = new URL(window.location.href);
    var token = page.searchParams.get('rps_donation_return');
    if (!token || !/^[a-f0-9]{48}$/.test(token)) return;
    var form = new FormData();
    form.append('action', 'plugin_payments_checkout_result');
    form.append('token', token);
    function show(widget, state, message) {
      var feedback = document.createElement('p');
      feedback.className = 'plugin-payments-result';
      feedback.dataset.resultState = state;
      feedback.setAttribute('role', 'status');
      feedback.tabIndex = -1;
      feedback.textContent = message;
      openCampaignDialog(widget.closest('[data-rps-campaign-dialog]'));
      var tabs = widget.matches('.plugin-payments-widget') ? widget.querySelector('[role="tablist"]') : null;
      if (tabs) tabs.before(feedback); else widget.prepend(feedback);
      feedback.focus();
      page.searchParams.delete('rps_donation_return');
      try { window.history.replaceState(window.history.state, '', page.href); } catch (exception) { /* Result still visible. */ }
    }
    function showUnmatched(message) {
      var outsideDialog = widgets.find(function (item) { return !item.closest('[data-rps-campaign-dialog]'); });
      var gallery = document.querySelector('.rps-campaign-gallery');
      if (outsideDialog || gallery) show(outsideDialog || gallery, 'unverified', message);
    }
    fetch(window.PluginPayments.ajaxUrl, { method: 'POST', credentials: 'same-origin', cache: 'no-store', body: form })
      .then(function (response) { return response.json(); })
      .then(function (json) {
        var result = json && json.success && json.data;
        if (!result || typeof result.message !== 'string') throw new Error('Checkout result is unavailable.');
        var key = result.widget_key || '';
        var matches = widgets.filter(function (item) {
          return (item.dataset.campaign || '') === result.campaign && (item.dataset.paymentReturnKey || '') === key;
        });
        var indexed = widgets[result.widget];
        var widget = key ? (matches.length === 1 ? matches[0] : null)
          : (matches.indexOf(indexed) !== -1 ? indexed : (matches.length === 1 ? matches[0] : null));
        if (!widget && widgets.length === 1 && !key && !result.campaign && !widgets[0].dataset.paymentReturnKey) widget = widgets[0];
        if (widget) {
          if (result.state === 'paid') updateCampaignProgress(result.campaign, result.progress);
          show(widget, result.state, result.message);
        }
        else showUnmatched('We couldn’t match this checkout to a donation form. Check for a Stripe receipt before trying again.');
      }).catch(function () {
        showUnmatched('We couldn’t confirm your donation yet. Check for a Stripe receipt before trying again.');
      });
  }

  function initWidgets() {
    var widgets = Array.prototype.slice.call(document.querySelectorAll('.plugin-payments-widget'));
    widgets.forEach(function (widget) {
      if (widget.dataset.paymentInitialized) return;
      widget.dataset.paymentInitialized = 'true';
      init(widget);
    });
    initCampaignGalleries();
    openLinkedCampaign();
    showCheckoutReturn(widgets);
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initWidgets, { once: true });
  } else {
    initWidgets();
  }
}());
