// Aus templates/tv/kopplung.twig (bis 0.8.29 eingebettet). Werte aus der Vorlage
// kommen als data-Attribute am <script>-Tag.
var kopplungDaten = document.currentScript.dataset;

(function () {
    var stand = kopplungDaten.urlLoginTvStand;

    function fragen() {
        // Mit Keks: Chromium 47 schickt ohne credentials keinen mit, und ohne
        // den Kopplungskeks hiesse jede Antwort «abgelaufen». Die Zeit in der
        // Adresse statt cache: 'no-store', das kennt er noch nicht.
        fetch(stand + '?t=' + new Date().getTime(), { credentials: 'same-origin' }).then(function (a) { return a.json(); }).then(function (d) {
            if (d.status === 'gekoppelt') {
                document.getElementById('fuss').textContent = 'Gekoppelt.';
                try { sessionStorage.removeItem('tv-stapel'); } catch (fehler) { /* ohne Speicher eben ohne */ }
                location.replace(kopplungDaten.urlStart);

                return;
            }

            if (d.status === 'abgelaufen') {
                location.reload();

                return;
            }

            setTimeout(fragen, 2000);
        }).catch(function () {
            document.getElementById('fuss').textContent = 'Foyer antwortet gerade nicht. Es geht von selbst weiter.';
            setTimeout(fragen, 5000);
        });
    }

    setTimeout(fragen, 2000);

    // Zurueck fuehrt in die App auf dem Fernseher; die fragt, ob sie sich beenden soll.
    document.addEventListener('keydown', function (e) {
        if ((e.keyCode === 10009 || e.keyCode === 27) && history.length > 1) {
            e.preventDefault();
            history.back();
        }
    });
})();
