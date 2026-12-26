// Aus templates/tv/queue.twig (bis 0.8.29 eingebettet). Werte aus der Vorlage
// kommen als data-Attribute am <script>-Tag.
var warteschlangeDaten = document.currentScript.dataset;

/* Was der Hintergrunddienst gerade tut, aus derselben Quelle wie oben rechts am Schreibtisch. */
fetch(warteschlangeDaten.urlApiActivity, { credentials: 'same-origin' }).then(function (a) { return a.ok ? a.json() : {}; }).then(function (daten) {
    var ziel = document.getElementById('aufgaben');
    var liste = daten.commands || [];

    ziel.textContent = '';

    if (liste.length === 0) {
        var leer = document.createElement('div');
        leer.className = 'tv-zeile__sub';
        leer.textContent = 'Gerade nichts.';
        ziel.appendChild(leer);

        return;
    }

    liste.forEach(function (c) {
        var zeile = document.createElement('div');
        zeile.className = 'tv-zeile';
        zeile.tabIndex = 0;
        zeile.setAttribute('data-tv-id', 'aufgabe-' + c.id);
        zeile.innerHTML = '<span class="tv-punkt tv-punkt--' + (c.status === 'started' ? 'downloading' : 'unaired') + '"></span>'
            + '<div class="tv-zeile__text"><div class="tv-zeile__titel"></div><div class="tv-zeile__sub"></div></div>';
        zeile.querySelector('.tv-zeile__titel').textContent = c.titel || c.name;
        zeile.querySelector('.tv-zeile__sub').textContent = (c.status === 'started' ? 'läuft' : 'wartet')
            + (c.progress ? ' · ' + c.progress + ' %' : '') + (c.message ? ' · ' + c.message : '');
        ziel.appendChild(zeile);
    });
}).catch(function () {});
