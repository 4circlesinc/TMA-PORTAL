/*
 * Searchable dropdowns, app-wide.
 *
 * Any <select> with SEARCH_FROM or more options opens this menu instead of
 * the browser's own list: a search box over the options. The select itself is
 * never replaced. It still shows the chosen value, still holds `.value`, and a
 * pick fires its ordinary `change`, so every form that reads or listens to it
 * carries on untouched, including selects filled or emptied after render
 * (options are read when the menu opens).
 *
 * Left native: short lists, multiple/listbox selects, `data-no-search`, and
 * touch screens, where the phone's own picker is the better control.
 */
(function () {
  'use strict';

  var SEARCH_FROM = 7;
  var MENU_GAP = 4;
  var MENU_MAX_HEIGHT = 320;
  var MENU_MIN_WIDTH = 220;

  var open = null; // { select, menu, input, list, all, items, active }

  function qualifies(select) {
    if (!select || select.tagName !== 'SELECT') return false;
    if (select.multiple || select.size > 1 || select.disabled) return false;
    if (select.hasAttribute('data-no-search')) return false;
    if (window.matchMedia && window.matchMedia('(pointer: coarse)').matches) return false;
    return select.options.length >= SEARCH_FROM;
  }

  function esc(s) {
    return String(s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function entries(select) {
    var out = [];
    Array.prototype.forEach.call(select.options, function (opt, index) {
      if (opt.hidden) return;
      var parent = opt.parentNode;
      var inGroup = parent && parent.tagName === 'OPTGROUP';
      out.push({
        index: index,
        label: opt.text,
        group: inGroup ? parent.label : '',
        disabled: opt.disabled || (inGroup && parent.disabled),
      });
    });
    return out;
  }

  function paint() {
    var q = open.input.value.toLowerCase().trim();
    var shown = open.all.filter(function (e) {
      return !q || e.label.toLowerCase().indexOf(q) !== -1 || e.group.toLowerCase().indexOf(q) !== -1;
    });
    var html = '';
    var lastGroup = '';
    shown.forEach(function (e, n) {
      if (e.group && e.group !== lastGroup) {
        html += '<div class="tma-select-search__group" role="presentation">' + esc(e.group) + '</div>';
      }
      lastGroup = e.group;
      var chosen = e.index === open.select.selectedIndex;
      html += '<button type="button" role="option" tabindex="-1" id="tma-select-search-' + n + '"' +
        ' class="tma-portal-context-menu__item' + (chosen ? ' is-active' : '') + '" aria-selected="' + chosen + '"' +
        ' data-select-search-index="' + e.index + '"' + (e.disabled ? ' disabled' : '') + '>' +
        '<span class="tma-portal-context-menu__label">' + esc(e.label) + '</span></button>';
    });
    open.list.innerHTML = html || '<div class="tma-portal-context-menu__item tma-portal-context-menu__item--static">' +
      '<span class="tma-portal-context-menu__label">No matches</span></div>';
    open.items = Array.prototype.slice.call(open.list.querySelectorAll('[data-select-search-index]:not([disabled])'));
    var current = open.items.filter(function (b) { return b.classList.contains('is-active'); })[0];
    highlight(q ? 0 : Math.max(0, open.items.indexOf(current)));
  }

  function highlight(i) {
    if (!open.items.length) {
      open.active = -1;
      open.input.removeAttribute('aria-activedescendant');
      return;
    }
    open.active = Math.max(0, Math.min(i, open.items.length - 1));
    open.items.forEach(function (b, n) { b.classList.toggle('is-highlighted', n === open.active); });
    var item = open.items[open.active];
    open.input.setAttribute('aria-activedescendant', item.id);
    item.scrollIntoView({ block: 'nearest' });
  }

  // Fixed to the window under the select, or above it when there is no room below.
  function place() {
    var r = open.select.getBoundingClientRect();
    var menu = open.menu;
    var width = Math.max(r.width, MENU_MIN_WIDTH);
    var below = window.innerHeight - r.bottom - MENU_GAP * 2;
    var above = r.top - MENU_GAP * 2;
    var up = below < 200 && above > below;
    menu.style.width = width + 'px';
    menu.style.left = Math.max(8, Math.min(r.left, window.innerWidth - width - 8)) + 'px';
    menu.style.maxHeight = Math.min(MENU_MAX_HEIGHT, up ? above : below) + 'px';
    menu.style.top = up ? 'auto' : (r.bottom + MENU_GAP) + 'px';
    menu.style.bottom = up ? (window.innerHeight - r.top + MENU_GAP) + 'px' : 'auto';
  }

  function labelFor(select) {
    var label = select.getAttribute('aria-label');
    if (!label && select.labels && select.labels[0]) label = select.labels[0].textContent;
    return String(label || 'options').replace(/\s*\*\s*$/, '').trim();
  }

  function show(select) {
    close(false);
    var label = labelFor(select);
    var menu = document.createElement('div');
    menu.className = 'tma-portal-context-menu tma-select-search';
    menu.innerHTML =
      '<input type="search" class="tma-users-picker-search tma-select-search__input" placeholder="Search" autocomplete="off"' +
      ' role="combobox" aria-expanded="true" aria-controls="tma-select-search-list" aria-label="Search ' + esc(label) + '">' +
      '<div class="tma-select-search__list" id="tma-select-search-list" role="listbox" aria-label="' + esc(label) + '"></div>';
    document.body.appendChild(menu);
    open = {
      select: select,
      menu: menu,
      input: menu.querySelector('input'),
      list: menu.querySelector('[role="listbox"]'),
      all: entries(select),
      items: [],
      active: -1,
    };
    select.setAttribute('aria-expanded', 'true');
    place();
    paint();
    open.input.focus({ preventScroll: true });
    open.input.addEventListener('input', paint);
    open.input.addEventListener('keydown', onKey);
    // Keeps focus in the search box while an option is pressed.
    open.list.addEventListener('mousedown', function (e) { e.preventDefault(); });
    open.list.addEventListener('click', function (e) {
      var item = e.target.closest('[data-select-search-index]');
      if (item && !item.disabled) pick(Number(item.getAttribute('data-select-search-index')));
    });
  }

  function pick(index) {
    var select = open.select;
    var changed = select.selectedIndex !== index;
    select.selectedIndex = index;
    close(true);
    if (changed) {
      select.dispatchEvent(new Event('input', { bubbles: true }));
      select.dispatchEvent(new Event('change', { bubbles: true }));
    }
  }

  function close(refocus) {
    if (!open) return;
    var select = open.select;
    open.menu.remove();
    select.setAttribute('aria-expanded', 'false');
    open = null;
    if (refocus) select.focus({ preventScroll: true });
  }

  function onKey(e) {
    if (e.key === 'ArrowDown') {
      e.preventDefault();
      highlight(open.active + 1);
    } else if (e.key === 'ArrowUp') {
      e.preventDefault();
      highlight(open.active - 1);
    } else if (e.key === 'Enter') {
      e.preventDefault();
      var item = open.items[open.active];
      if (item) pick(Number(item.getAttribute('data-select-search-index')));
    } else if (e.key === 'Escape') {
      // Stopped here so a modal around the select does not close with it.
      e.preventDefault();
      e.stopPropagation();
      close(true);
    } else if (e.key === 'Tab') {
      close(false);
    }
  }

  document.addEventListener('mousedown', function (e) {
    if (open && !open.menu.contains(e.target)) {
      var same = e.target.closest && e.target.closest('select') === open.select;
      close(false);
      // A second press on the open select just closes it.
      if (same) {
        e.preventDefault();
        return;
      }
    }
    var select = e.target.closest && e.target.closest('select');
    if (e.button !== 0 || !qualifies(select)) return;
    e.preventDefault();
    select.focus({ preventScroll: true });
    show(select);
  }, true);

  // The keys that would open the browser's list open this one instead;
  // arrows and typed letters still step through the select as before.
  document.addEventListener('keydown', function (e) {
    var select = e.target;
    if (open || !qualifies(select)) return;
    var opens = e.key === ' ' || e.key === 'Enter' || e.key === 'F4' ||
      (e.altKey && (e.key === 'ArrowDown' || e.key === 'ArrowUp'));
    if (!opens) return;
    e.preventDefault();
    show(select);
  }, true);

  window.addEventListener('resize', function () { close(false); });
  document.addEventListener('scroll', function (e) {
    if (open && !open.menu.contains(e.target)) close(false);
  }, true);
})();
