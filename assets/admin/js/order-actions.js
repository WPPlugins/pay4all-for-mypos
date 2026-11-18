/*
 * Pay4All for myPOS - Pay4All Shop order screen : busy state of the
 * « Vérifier le paiement » / « Demande de paiement » buttons while myPOS
 * is queried (icon turning or envelope swapped for a spinning loader),
 * further clicks ignored. A click cancelled by the inline confirm() is
 * left alone.
 */
(function () {
    'use strict';
    var busyButtons = [];
    document.addEventListener('click', function (e) {
        if (e.defaultPrevented) { return; }
        var t = e.target;
        var btn = t && t.closest ? t.closest('a, button') : null;
        var icon = btn ? btn.querySelector('.pay4all-for-mypos-icon-spin, .pay4all-for-mypos-icon-swap') : null;
        if (!icon) { return; }
        if (btn.getAttribute('aria-busy') === 'true') { e.preventDefault(); return; }
        busyButtons.push({ btn: btn, icon: icon, original: icon.cloneNode(true) });
        btn.setAttribute('aria-busy', 'true');
        btn.style.pointerEvents = 'none';
        if (icon.classList.contains('pay4all-for-mypos-icon-swap')) {
            while (icon.firstChild) { icon.removeChild(icon.firstChild); }
            var path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
            path.setAttribute('d', 'M21 12a9 9 0 1 1-6.219-8.56');
            icon.appendChild(path);
        }
        if (typeof icon.animate === 'function') {
            icon.style.transformOrigin = '50% 50%';
            icon.animate([{ transform: 'rotate(0deg)' }, { transform: 'rotate(360deg)' }], { duration: 900, iterations: Infinity });
        }
    });
    window.addEventListener('pageshow', function (e) {
        if (!e.persisted) { return; }
        busyButtons.forEach(function (b) {
            b.btn.removeAttribute('aria-busy');
            b.btn.style.pointerEvents = '';
            if (b.icon.parentNode) { b.icon.parentNode.replaceChild(b.original, b.icon); }
        });
        busyButtons = [];
    });
})();
