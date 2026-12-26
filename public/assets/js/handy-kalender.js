// Aus templates/handy/calendar.twig (bis 0.8.29 eingebettet). Werte aus der Vorlage
// kommen als data-Attribute am <script>-Tag.
const kalenderDaten = document.currentScript.dataset;

(function () {
    const daten = JSON.parse(document.getElementById('kal-daten').textContent);
    const heute = JSON.parse(kalenderDaten.today);
    const wochentage = ['Mo','Di','Mi','Do','Fr','Sa','So'];
    const monate = ['Januar','Februar','März','April','Mai','Juni',
                    'Juli','August','September','Oktober','November','Dezember'];
    let filter = 'alle';

    /* Fremdtext gehört maskiert, auch wenn er von TMDB oder Plex kommt: die
       Quelle liefert, was jemand dort eingetragen hat. */
    const sicher = foyerSicher;

    const sichtbare = tag => (daten[tag] || []).filter(e => filter === 'alle' || e.art === filter);

    const artName = e => e.art === 'serie'
        ? { da: 'da', fehlt: 'fehlt', laedt: 'laedt', kommt: 'serie', start: 'start' }[e.zustand] || 'serie'
        : e.art;

    function zeichnen() {
        const tage = Object.keys(daten).sort().filter(t => sichtbare(t).length > 0);
        const ziel = document.getElementById('kal');

        if (tage.length === 0) {
            ziel.innerHTML = '<div class="empty" style="margin:2rem 1rem">'
                           + '<strong>Nichts in dieser Auswahl.</strong></div>';

            return;
        }

        let monat = '', html = '';

        tage.forEach(tag => {
            const d = new Date(tag + 'T12:00');
            const m = tag.slice(0, 7);

            if (m !== monat) {
                html += '<div class="monatkopf">' + monate[d.getMonth()]
                      + (tag.slice(0, 4) === heute.slice(0, 4) ? '' : ' ' + tag.slice(0, 4))
                      + '</div>';
                monat = m;
            }

            html += '<div class="tagkopf">'
                  + (tag === heute ? 'Heute' : wochentage[(d.getDay() + 6) % 7] + ' '
                     + String(d.getDate()).padStart(2, '0') + '.' + String(d.getMonth() + 1).padStart(2, '0') + '.')
                  + '</div><div class="raster">'
                  + sichtbare(tag).map(e =>
                        /* Ohne Bestandseintrag zeigte der Link ins Leere («#»).
                           Jetzt fuehrt er auf die Vorschau, wie am Schreibtisch. */
                        '<a class="kachel" href="'
                          + (e.ziel
                              ? kalenderDaten.urlEintrag + e.ziel
                              : (e.tmdb ? kalenderDaten.urlVorschau + e.tmdb
                                 : (e.suche ? kalenderDaten.urlEntdecken + '?art=series&amp;q=' + encodeURIComponent(e.suche) : '#')))
                          + '">'
                      + '<div class="kachel__bild">'
                      + (e.bild ? '<img src="' + sicher(e.bild) + '" alt="" loading="lazy">' : '')
                      + '<span class="kachel__art kachel__art--' + artName(e) + '">'
                      + { kino: 'Kino', heim: 'Heimkino', serie: 'Folge', da: 'da',
                          fehlt: 'fehlt', laedt: 'lädt', start: 'Start' }[artName(e)] + '</span>'
                      + (!e.ziel && e.tmdb
                          ? '<button class="kachel__plus" type="button" data-tmdb="' + e.tmdb + '">+</button>'
                          : '')
                      + '</div><div class="kachel__titel">' + sicher(e.titel) + '</div>'
                      + (e.sub ? '<div class="kachel__sub">' + sicher(e.sub) + '</div>' : '')
                      + '</a>').join('')
                  + '</div>';
        });

        ziel.innerHTML = html;
        verdrahten();
    }

    function verdrahten() {
        document.querySelectorAll('.kachel__plus').forEach(b => b.onclick = async e => {
            e.preventDefault();
            e.stopPropagation();
            b.disabled = true;

            const antwort = await foyerPost(kalenderDaten.urlKalenderVormerken,
                                            { tmdb_id: b.dataset.tmdb });

            if (!antwort) { b.disabled = false; return; }

            b.textContent = '✓';
            b.classList.add('kachel__plus--fertig');
        });
    }

    document.querySelectorAll('.streifen [data-filter]').forEach(b => b.onclick = () => {
        document.querySelectorAll('.streifen [data-filter]').forEach(x => x.classList.remove('an'));
        b.classList.add('an');
        filter = b.dataset.filter;
        zeichnen();
    });

    zeichnen();
})();
