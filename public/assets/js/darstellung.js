// Aus templates/settings/appearance.twig (bis 0.8.29 eingebettet). Werte aus der Vorlage
// kommen als data-Attribute am <script>-Tag.
const darstellungDaten = document.currentScript.dataset;

/*
 * Die Wahl steckt in einem Keks, nicht in der Datenbank: sie gilt dem Gerät
 * und nicht dem Konto. Wer am Schreibtisch die Handyansicht festhält, will
 * sie nicht auch auf dem Telefon erzwungen bekommen.
 */
(function () {
    const lesen = () => (document.cookie.match(/(?:^|;\s*)foyer_ansicht=([^;]*)/) || [])[1] || '';

    function anzeigen() {
        const jetzt = lesen();
        const fest = jetzt.endsWith('-fest');

        document.querySelectorAll('[data-ansicht]').forEach(k => {
            k.classList.toggle('an', fest ? k.dataset.ansicht === jetzt : k.dataset.ansicht === '');
        });

        document.getElementById('ansichtstand').textContent = fest
            ? 'Festgehalten auf: ' + (jetzt.startsWith('handy') ? 'Handyansicht' : 'Schreibtisch')
            : 'Automatisch — dieses Fenster ist ' + window.innerWidth + ' Pixel breit, '
              + (window.innerWidth > 720 ? 'also Schreibtisch.' : 'also Handyansicht.');
    }

    document.querySelectorAll('[data-ansicht]').forEach(k => k.onclick = () => {
        const wert = k.dataset.ansicht;

        document.cookie = wert === ''
            ? 'foyer_ansicht=; path=/; max-age=0; samesite=Lax'
            : 'foyer_ansicht=' + wert + '; path=/; max-age=31536000; samesite=Lax';

        location.href = darstellungDaten.urlStart;
    });

    anzeigen();
})();
