// Aus templates/_farbe.twig (bis 0.8.29 eingebettet).

/*
 * Die Farbe des Titels aus seinem Poster.
 *
 * Gerechnet wird im Browser: TMDBs Bildserver schickt
 * «access-control-allow-origin: *», das Poster lässt sich also in ein Canvas
 * zeichnen und auslesen. Poster aus Plex laufen über Foyers eigene
 * Weiterreichung und haben ohnehin dieselbe Herkunft. Damit braucht es kein
 * GD auf dem Server, keine Spalte in der Datenbank und keinen zweiten Abruf —
 * das Bild ist längst geladen.
 *
 * Genommen wird nicht der Durchschnitt: der ergibt bei jedem bunten Poster ein
 * schlammiges Braun. Stattdessen werden die Farben grob einsortiert und der
 * volle Kübel gewinnt, wobei sehr helle, sehr dunkle und sehr blasse Bildpunkte
 * gar nicht erst mitzählen.
 */
(function () {
    const sichtbar = document.querySelector('#detail .card__art img, #detail img[data-farbe]');
    const ziel     = document.getElementById('detail');

    if (!sichtbar || !ziel) { return; }

    /*
     * Gelesen wird aus einem zweiten, unsichtbaren Bild mit crossorigin.
     *
     * Ohne dieses Attribut holt der Browser das Poster ohne CORS-Anfrage, und
     * dann ist die Zeichenfläche verdorben — das Auslesen wirft, ganz gleich
     * welche Kopfzeilen der Server schickt. Genau daran scheiterte die
     * Berechnung bei allem, was von TMDB kommt.
     *
     * Warum nicht einfach das sichtbare Poster damit versehen: erlaubt ein
     * Bildserver kein CORS, lädt das Bild dann gar nicht mehr und der Benutzer
     * sähe statt eines Posters ein Loch. So bleibt im schlimmsten Fall nur die
     * Farbe aus, und das sieht niemand.
     */
    const bild = new Image();
    bild.crossOrigin = 'anonymous';

    function faerben() {
        let tafel;

        try {
            tafel = document.createElement('canvas');
            tafel.width = 60; tafel.height = 90;
            const stift = tafel.getContext('2d', { willReadFrequently: true });
            stift.drawImage(bild, 0, 0, 60, 90);

            const punkte = stift.getImageData(0, 0, 60, 90).data;

            /*
             * Zwei Durchgänge mit sinkendem Anspruch. Der erste sucht kräftige
             * Farben; findet er zu wenige, wird die Latte tiefer gelegt.
             *
             * Der Grund: ein dunkles Poster — ein Dschungel bei Nacht etwa —
             * hat kaum Punkte, die eine strenge Prüfung überstehen. Vorher
             * brach die Berechnung dann ab und die Seite blieb ungefärbt, ohne
             * dass irgendwo stand, warum.
             */
            const suchen = (mindHell, maxHell, mindBunt) => {
                const kuebel = new Map();

                for (let i = 0; i < punkte.length; i += 4) {
                    if (punkte[i+3] < 128) { continue; }

                    const r = punkte[i], g = punkte[i+1], b = punkte[i+2];
                    const hell = (Math.max(r,g,b) + Math.min(r,g,b)) / 2;
                    const bunt = Math.max(r,g,b) - Math.min(r,g,b);

                    if (hell < mindHell || hell > maxHell || bunt < mindBunt) { continue; }

                    const k = (r >> 5) + ',' + (g >> 5) + ',' + (b >> 5);
                    const e = kuebel.get(k) || { n: 0, r: 0, g: 0, b: 0 };
                    e.n++; e.r += r; e.g += g; e.b += b;
                    kuebel.set(k, e);
                }

                let beste = null;
                kuebel.forEach(e => { if (!beste || e.n > beste.n) { beste = e; } });

                return beste && beste.n >= 8 ? beste : null;
            };

            const beste = suchen(34, 226, 26)   // kräftige Farben
                       || suchen(20, 238, 14)   // auch gedeckte
                       || suchen(8, 250, 0);    // notfalls alles, was kein Rand ist

            if (!beste) { return; }

            let r = Math.round(beste.r / beste.n),
                g = Math.round(beste.g / beste.n),
                b = Math.round(beste.b / beste.n);

            // Sehr dunkle Farben tragen als Guss nicht. Sie werden aufgehellt,
            // ohne ihren Ton zu verlieren.
            const spitze = Math.max(r, g, b);

            if (spitze > 0 && spitze < 90) {
                const faktor = 90 / spitze;
                r = Math.min(255, Math.round(r * faktor));
                g = Math.min(255, Math.round(g * faktor));
                b = Math.min(255, Math.round(b * faktor));
            }

            // Auf dem Wurzelelement, nicht nur auf dem Kasten: von dort aus
            // erreicht die Farbe auch den Seitenhintergrund.
            document.documentElement.style.setProperty('--titelfarbe', `${r}, ${g}, ${b}`);
            // Der Kasten nur, wo es einer ist: am Telefon steht das Portraet
            // frei, ohne Rahmen, den die Farbe tönen könnte.
            if (ziel.classList.contains('detail')) { ziel.classList.add('detail--gefaerbt'); }
            document.body.classList.add('gefaerbt');
        } catch (fehler) {
            // Ein fremdes Bild ohne CORS-Freigabe macht das Canvas unlesbar.
            // Dann bleibt es beim bisherigen Hintergrund — kein Verlust.
        }
    }

    bild.addEventListener('load', faerben);
    bild.src = sichtbar.currentSrc || sichtbar.src;
})();
