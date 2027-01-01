(function(){
  document.addEventListener('click', function(e){
    var btn = e.target.closest('[data-asm-help-next]');
    if (!btn) return;
    var target = document.querySelector(btn.getAttribute('data-asm-help-next'));
    if (target) { target.scrollIntoView({behavior:window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block:'start'}); target.style.outline='3px solid #401268'; setTimeout(function(){ target.style.outline=''; }, 1600); }
  });
})();

// Keep the picker and the per-widget default option in sync.
document.querySelectorAll('[data-rps-card-colour]').forEach(group => {
  const picker = group.querySelector('input[type=color]');
  const toggle = group.querySelector('input[type=checkbox]');
  const disabled = document.createElement('input');
  disabled.type = 'hidden';
  disabled.name = 'rps_card_disabled';
  group.append(disabled);
  toggle.addEventListener('change', () => {
    disabled.value = toggle.checked ? '0' : '1';
  });
  function selectColour() {
    group.querySelector('code').textContent = picker.value;
    toggle.checked = true;
    disabled.value = '0';
  }
  picker.addEventListener('input', selectColour);
  picker.addEventListener('change', selectColour);
});
