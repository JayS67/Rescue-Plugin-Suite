(function () {
  'use strict';

  var labels = window.RPSCampaignPhotos;
  var root = document.getElementById('ssp-campaigns');
  if (!root || !labels) return;

  function urls(input) {
    return Array.from(new Set(input.value.split(/\r?\n/).map(function (line) {
      return line.trim();
    }).filter(Boolean))).slice(0, 12);
  }

  function render(editor) {
    var input = editor.querySelector('[data-rps-campaign-photo-urls]');
    var list = editor.querySelector('[data-rps-campaign-photo-order]');
    var selected = urls(input);
    list.replaceChildren();
    selected.forEach(function (value, index) {
      var item = document.createElement('li');
      item.style.cssText = 'margin-block:.5rem;overflow-wrap:anywhere';
      var name = document.createElement('span');
      name.textContent = value;
      item.appendChild(name);
      [['up', index > 0], ['down', index < selected.length - 1], ['remove', true]].forEach(function (pair) {
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'button button-small';
        button.style.marginInlineStart = '.5rem';
        button.textContent = labels[pair[0]];
        button.setAttribute('aria-label', labels[pair[0]] + ': ' + value);
        button.dataset.photoOrderAction = pair[0];
        button.dataset.photoOrderIndex = index;
        button.disabled = !pair[1];
        item.appendChild(button);
      });
      list.appendChild(item);
    });
    editor.querySelector('[data-rps-campaign-photo-picker]').disabled = selected.length >= 12;
  }

  root.querySelectorAll('[data-rps-campaign-photo-editor]').forEach(render);
  root.addEventListener('change', function (event) {
    if (event.target.matches('[data-rps-campaign-photo-urls]')) {
      render(event.target.closest('[data-rps-campaign-photo-editor]'));
    }
  });
  root.addEventListener('click', function (event) {
    var button = event.target.closest('button');
    if (!button) return;
    var editor = button.closest('[data-rps-campaign-photo-editor]');
    if (!editor) return;
    var input = editor.querySelector('[data-rps-campaign-photo-urls]');
    if (button.matches('[data-rps-campaign-photo-picker]') && window.wp && wp.media) {
      var media = wp.media({title: labels.pick, button: {text: labels.select}, library: {type: 'image'}, multiple: true});
      media.on('select', function () {
        var chosen = media.state().get('selection').toArray().map(function (image) {
          return image.get('url');
        }).filter(Boolean);
        input.value = Array.from(new Set(urls(input).concat(chosen))).slice(0, 12).join('\n');
        render(editor);
        editor.querySelector('[data-rps-campaign-photo-picker]:not(:disabled),[data-photo-order-action=remove]').focus();
      });
      media.open();
      return;
    }
    if (!button.dataset.photoOrderAction) return;
    var selected = urls(input);
    var index = Number(button.dataset.photoOrderIndex);
    var action = button.dataset.photoOrderAction;
    var next = index;
    if (action === 'remove') selected.splice(index, 1);
    else {
      next = index + (action === 'up' ? -1 : 1);
      if (next < 0 || next >= selected.length) return;
      var previous = selected[index];
      selected[index] = selected[next];
      selected[next] = previous;
    }
    input.value = selected.join('\n');
    render(editor);
    next = Math.min(next, selected.length - 1);
    var row = editor.querySelector('[data-rps-campaign-photo-order]').children[next];
    var focus = row && (row.querySelector('[data-photo-order-action=' + action + ']:not(:disabled)') || row.querySelector('[data-photo-order-action=remove]'));
    (focus || editor.querySelector('[data-rps-campaign-photo-picker]')).focus();
  });
  // The built-in campaign-row helper clones existing controls; re-render each
  // new row from its freshly cleared URL field, not the original row's list.
  new MutationObserver(function (mutations) {
    mutations.forEach(function (mutation) {
      mutation.addedNodes.forEach(function (node) {
        if (node.nodeType === 1 && node.matches('.ssp-campaign')) {
          node.querySelectorAll('[data-rps-campaign-photo-editor]').forEach(render);
        }
      });
    });
  }).observe(root, {childList: true});
}());
