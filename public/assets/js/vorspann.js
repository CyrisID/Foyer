// Aus templates/_start.twig (bis 0.8.29 eingebettet).

(function () {
    var erzwungen = /[?&]vorspann=1(&|$)/.test(location.search);
    var alsApp = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
    var ruhig = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    var gesehen = false;
    try { gesehen = sessionStorage.getItem('fy-start') === '1'; } catch (e) {}
    if (!erzwungen && (!alsApp || gesehen || ruhig)) { return; }
    try { sessionStorage.setItem('fy-start', '1'); } catch (e) {}

    var vorhang = document.getElementById('fy-start-vorlage').content.firstElementChild.cloneNode(true);
    document.body.insertBefore(vorhang, document.body.firstChild);

    var beginn = Date.now(), fertig = false;
    function aus() {
        if (fertig) { return; }
        fertig = true;
        vorhang.classList.add('start--aus');
        setTimeout(function () { vorhang.remove(); }, 500);
    }
    function wennGeladen() { setTimeout(aus, Math.max(0, 2700 - (Date.now() - beginn))); }
    vorhang.addEventListener('click', aus);
    if (document.readyState === 'complete') { wennGeladen(); } else { window.addEventListener('load', wennGeladen); }
    setTimeout(aus, 6000);   // Notbremse, falls «load» nie kommt
})();
