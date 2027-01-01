(function(){
  "use strict";
  window.RescuePluginSuite = window.RescuePluginSuite || {};
  window.RescuePluginSuite.trapFocus = function(modal){
    if(!modal) return function(){};
    var selector='a[href],button:not([disabled]),textarea:not([disabled]),input:not([disabled]),select:not([disabled]),[tabindex]:not([tabindex="-1"])';
    function onKey(e){
      if(e.key !== 'Tab') return;
      var nodes=Array.prototype.slice.call(modal.querySelectorAll(selector)).filter(function(el){return el.offsetParent !== null;});
      if(!nodes.length){e.preventDefault();modal.setAttribute('tabindex','-1');modal.focus();return;}
      var first=nodes[0], last=nodes[nodes.length-1];
      if(!modal.contains(document.activeElement)){e.preventDefault();first.focus();}
      else if(e.shiftKey && document.activeElement===first){e.preventDefault();last.focus();}
      else if(!e.shiftKey && document.activeElement===last){e.preventDefault();first.focus();}
    }
    modal.addEventListener('keydown', onKey);
    return function(){ modal.removeEventListener('keydown', onKey); };
  };
})();

(function () {
  'use strict';
  var suite = window.RescuePluginSuite = window.RescuePluginSuite || {};
  var owners = new Set(), saved = [], scrollY = 0, fixed = false;
  function write(element, property, value) {
    var entry = saved.find(function (item) { return item.element === element && item.property === property; });
    if (!entry) {
      entry = { element: element, property: property, value: element.style.getPropertyValue(property), priority: element.style.getPropertyPriority(property) };
      saved.push(entry);
    }
    element.style.setProperty(property, value);
    entry.applied = element.style.getPropertyValue(property);
  }
  suite.lockScroll = function (owner, fixedPosition) {
    if (owners.has(owner)) return;
    if (!owners.size) scrollY = window.scrollY || window.pageYOffset || 0;
    owners.add(owner);
    write(document.documentElement, 'overflow', 'hidden');
    write(document.body, 'overflow', 'hidden');
    if (fixedPosition && !fixed) {
      fixed = true;
      write(document.body, 'position', 'fixed');
      write(document.body, 'top', '-' + scrollY + 'px');
      write(document.body, 'left', '0px');
      write(document.body, 'right', '0px');
      write(document.body, 'width', '100%');
    }
  };
  suite.unlockScroll = function (owner) {
    if (!owners.delete(owner) || owners.size) return;
    saved.forEach(function (entry) {
      // A host component may have changed a style while the dialog was open.
      if (entry.element.style.getPropertyValue(entry.property) !== entry.applied || entry.element.style.getPropertyPriority(entry.property)) return;
      if (entry.value) entry.element.style.setProperty(entry.property, entry.value, entry.priority);
      else entry.element.style.removeProperty(entry.property);
    });
    if (fixed) window.scrollTo(0, scrollY);
    saved = []; fixed = false;
  };
})();

(function () {
  'use strict';
  const suite = window.RescuePluginSuite = window.RescuePluginSuite || {};
  const stack = [], changed = new Map();
  // Exclude background content from keyboard and screen-reader navigation.
  // Restore host-owned inert values when the last suite dialog closes.
  suite.isolateDialog = function (dialog, open) {
    for (const [element, original] of changed) element.inert = original;
    changed.clear();
    const index = stack.indexOf(dialog);
    if (index >= 0) stack.splice(index, 1);
    if (open) stack.push(dialog);
    let current = stack[stack.length - 1];
    while (current && current !== document.body) {
      const parent = current.parentElement;
      if (!parent) break;
      for (const sibling of parent.children) {
        if (sibling === current || ['SCRIPT','STYLE','LINK'].includes(sibling.tagName)) continue;
        changed.set(sibling, sibling.inert);
        sibling.inert = true;
      }
      current = parent;
    }
  };
})();

(function (suite) {
  suite.updateAnimalButtons = function (prev, next, animals, index) {
    for (const [button, step, direction] of [[prev, -1, 'Previous'], [next, 1, 'Next']]) {
      const animal = animals[index + step];
      if (!button || !animal || index < 0) continue;
      const name = String(animal.ANIMALNAME || animal.AnimalName || animal.NAME || '').trim() || 'Animal';
      button.querySelector('span').textContent = name;
      button.setAttribute('aria-label', direction + ' animal: ' + name);
    }
  };
  suite.isHomeRehome = function (modal, description) {
    const trigger = modal.querySelector('[data-home-trigger]')?.dataset.homeTrigger.trim();
    return !!trigger && description.toLowerCase().includes(trigger.toLowerCase());
  };
  suite.updateHomeBadge = function (modal, description) {
    const badge = modal.querySelector('[data-home-trigger]');
    const matched = suite.isHomeRehome(modal, description);
    if (badge) badge.hidden = !matched;
    return matched;
  };
})(window.RescuePluginSuite);
