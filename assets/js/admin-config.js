(function () {
 'use strict';

 function initialize() {
  if (typeof Clipboard !== 'undefined') {
   var clipboard = new Clipboard('.btn-clipboard');
   clipboard.on('success', function (event) {
    var label = event.trigger.textContent;
    event.trigger.textContent = 'Скопировано';
    event.clearSelection();
    window.setTimeout(function () { event.trigger.textContent = label; }, 1600);
   });
  }

  document.querySelectorAll('.robokassa-admin-wrapper .btn-clipboard').forEach(function (button) {
   if (button.tagName === 'BUTTON') button.type = 'button';
  });

  document.querySelectorAll('.robokassa-admin-wrapper form[action="options.php"]').forEach(function (form) {
   var sections = Array.from(form.querySelectorAll('[data-settings-section]'));
   var nav = form.querySelector('.robokassa-section-nav');
   var links = nav ? Array.from(nav.querySelectorAll('[data-section]')) : [];

   function activate(key, focus) {
    if (!sections.some(function (section) { return section.dataset.settingsSection === key; })) return;
    sections.forEach(function (section) { section.hidden = section.dataset.settingsSection !== key; });
    links.forEach(function (link) {
     var active = link.dataset.section === key;
     link.setAttribute('aria-selected', String(active));
     link.tabIndex = active ? 0 : -1;
     if (active && focus) link.focus();
    });
    try {
     window.history.replaceState(null, '', '#robokassa-' + key);
     window.sessionStorage.setItem('robokassa-settings-section', key);
    } catch (error) { /* выбор раздела необязателен для сохранения настроек */ }
   }

   if (nav && sections.length) {
    nav.setAttribute('role', 'tablist');
    function updateOrientation() { nav.setAttribute('aria-orientation', window.matchMedia('(max-width: 960px)').matches ? 'horizontal' : 'vertical'); }
    updateOrientation();
    window.addEventListener('resize', updateOrientation);
    sections.forEach(function (section) { section.setAttribute('role', 'tabpanel'); section.tabIndex = 0; });
    links.forEach(function (link, index) {
     link.id = 'robokassa-tab-' + link.dataset.section;
     link.setAttribute('role', 'tab');
     link.setAttribute('aria-controls', 'robokassa-' + link.dataset.section);
     var section = document.getElementById('robokassa-' + link.dataset.section);
     section.setAttribute('aria-labelledby', link.id);
     link.addEventListener('click', function (event) { event.preventDefault(); activate(link.dataset.section, false); });
     link.addEventListener('keydown', function (event) {
      var target;
      if (event.key === 'ArrowDown' || event.key === 'ArrowRight') target = (index + 1) % links.length;
      if (event.key === 'ArrowUp' || event.key === 'ArrowLeft') target = (index + links.length - 1) % links.length;
      if (event.key === 'Home') target = 0;
      if (event.key === 'End') target = links.length - 1;
      if (target !== undefined) { event.preventDefault(); activate(links[target].dataset.section, true); }
     });
    });
    var initial = window.location.hash.replace('#robokassa-', '');
    if (!sections.some(function (section) { return section.dataset.settingsSection === initial; })) {
     try { initial = window.sessionStorage.getItem('robokassa-settings-section'); } catch (error) { initial = null; }
    }
    activate(sections.some(function (section) { return section.dataset.settingsSection === initial; }) ? initial : sections[0].dataset.settingsSection, false);
    window.addEventListener('hashchange', function () { activate(window.location.hash.replace('#robokassa-', ''), false); });
    form.addEventListener('invalid', function (event) {
     var section = event.target.closest('[data-settings-section]');
     if (section) activate(section.dataset.settingsSection, false);
    }, true);
   }

   form.querySelectorAll('input[type="password"]').forEach(function (input, index) {
    if (!input.id) input.id = 'robokassa-secret-' + index;
    input.autocomplete = 'off';
    var wrapper = document.createElement('span');
    wrapper.className = 'robokassa-secret';
    input.parentNode.insertBefore(wrapper, input);
    wrapper.appendChild(input);
    var button = document.createElement('button');
    button.type = 'button';
    button.textContent = 'Показать';
    button.setAttribute('aria-controls', input.id);
    button.setAttribute('aria-pressed', 'false');
    var rowLabel = input.closest('tr').querySelector('th').textContent.trim();
    button.setAttribute('aria-label', 'Показать: ' + rowLabel);
    button.addEventListener('click', function () {
     var show = input.type === 'password';
     input.type = show ? 'text' : 'password';
     button.textContent = show ? 'Скрыть' : 'Показать';
     button.setAttribute('aria-pressed', String(show));
     button.setAttribute('aria-label', (show ? 'Скрыть: ' : 'Показать: ') + rowLabel);
    });
    wrapper.appendChild(button);
   });

   var bar = form.querySelector('.robokassa-save-bar');
   var submit = form.querySelector('.submit');
   if (!bar && submit) {
    bar = document.createElement('div');
    bar.className = 'robokassa-save-bar';
    var status = document.createElement('span');
    status.className = 'robokassa-save-state';
    status.setAttribute('aria-live', 'polite');
    status.textContent = 'Изменений нет';
    submit.parentNode.insertBefore(bar, submit);
    bar.appendChild(status);
    bar.appendChild(submit);
   }
   var state = bar ? bar.querySelector('.robokassa-save-state') : null;
   var submitting = false;
   function values() { return JSON.stringify(Array.from(new FormData(form).entries())); }
   var original = values();
   function changed() { return values() !== original; }
   function updateState() {
    if (!state) return;
    var dirty = changed();
    state.textContent = dirty ? 'Есть несохранённые изменения' : 'Изменений нет';
    state.classList.toggle('is-dirty', dirty);
   }
   form.addEventListener('input', updateState);
   form.addEventListener('change', updateState);
   form.addEventListener('submit', function () { submitting = true; });
   window.addEventListener('beforeunload', function (event) {
    if (!submitting && changed()) { event.preventDefault(); event.returnValue = ''; }
   });

   var country = form.querySelector('#robokassa_country_code');
   var countryNote = form.querySelector('[data-country-change-note]');
   if (country && countryNote) {
    var savedCountry = country.value;
    country.addEventListener('change', function () { countryNote.hidden = country.value === savedCountry; });
   }
  });
 }
 if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initialize);
 else initialize();
}());
