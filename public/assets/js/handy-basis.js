// Aus templates/handy/base.twig (bis 0.8.29 eingebettet).

/*
 * Die Ansicht folgt der Fensterbreite, nicht der Kennung des Browsers.
 *
 * Wird das Fenster breiter als 720 Pixel — Tablet quer, aufgeklapptes Falt-
 * gerät, oder jemand hat am Schreibtisch die Handyansicht erzwungen —, wird
 * einmal umgeschaltet. Der Vergleich mit dem aktuellen Keks verhindert die
 * Schleife: neu geladen wird nur, wenn sich der Wert wirklich ändert.
 */
(function () {
    const jetzt = (document.cookie.match(/(?:^|;\s*)foyer_ansicht=([^;]*)/) || [])[1];

    // Von Hand gewaehlt heisst: dabei bleibt es. Ohne diese Zeile stellte die
    // Handyansicht sich am Schreibtisch beim ersten Laden selbst zurueck, und
    // man koennte sie dort nie ansehen.
    if (jetzt && jetzt.endsWith('-fest')) { return; }

    const gewuenscht = window.innerWidth > 720 ? 'schreibtisch' : 'handy';

    if (jetzt === gewuenscht) { return; }

    document.cookie = 'foyer_ansicht=' + gewuenscht + '; path=/; max-age=31536000; samesite=Lax';

    if (jetzt !== undefined) { location.reload(); }
})();
