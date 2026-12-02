// Previous/next arrows around a newest-first <select> (months or years). Each
// step selects the adjacent option and fires the select's normal change event.
(function () {
    'use strict';
    function arrow(icon, label) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'select-stepper__button';
        button.setAttribute('aria-label', label);
        const glyph = document.createElement('i');
        glyph.className = 'fas ' + icon;
        glyph.setAttribute('aria-hidden', 'true');
        button.appendChild(glyph);
        return button;
    }
    function attach(select, noun) {
        if (!select || select.closest('.select-stepper')) return null;
        const wrap = document.createElement('span');
        wrap.className = 'select-stepper';
        const older = arrow('fa-chevron-left', 'Previous ' + noun);
        const newer = arrow('fa-chevron-right', 'Next ' + noun);
        select.replaceWith(wrap);
        wrap.append(older, select, newer);
        const update = () => {
            older.disabled = select.selectedIndex < 0 || select.selectedIndex >= select.options.length - 1;
            newer.disabled = select.selectedIndex <= 0;
        };
        const step = delta => {
            const index = select.selectedIndex + delta;
            if (index < 0 || index >= select.options.length) return;
            select.selectedIndex = index;
            update();
            select.dispatchEvent(new Event('change', { bubbles: true }));
        };
        // Options are newest first, so "previous" moves down the list.
        older.addEventListener('click', () => step(1));
        newer.addEventListener('click', () => step(-1));
        select.addEventListener('change', update);
        new MutationObserver(update).observe(select, { childList: true });
        update();
        return { update };
    }
    window.SelectStepper = { attach };
})();
