// Aus templates/base.twig (bis 0.8.29 eingebettet). Werte aus der Vorlage
// kommen als data-Attribute am <script>-Tag.
const aktivitaetDaten = document.currentScript.dataset;

/*
 * Was gerade läuft, alle paar Sekunden vom Server.
 *
 * Eine Abfrage für die ganze Seite: die Pille in der Kopfleiste zählt mit, und
 * wer mehr zeigen will — die Übersicht —, hört auf «foyer:aktivitaet».
 *
 * Bewusst ohne Alpine. Das wertet jeden Ausdruck über new Function aus, und
 * die Inhaltsrichtlinie in der web.config verbietet eval. Unter IIS stand die
 * Pille deshalb leer in der Kopfleiste, und «Läuft gerade» zeigte nie etwas —
 * im Test fiel es nicht auf, weil der eingebaute Server die web.config nicht
 * liest.
 */
(function () {
    const pille = document.getElementById('aktiv');
    const takt = window.foyerTakt || 5000;

    const abrufen = async () => {
        // Im Hintergrund fragt niemand: der nächste Takt holt es nach.
        if (document.hidden) { return; }

        let stand;
        try {
            const antwort = await fetch(aktivitaetDaten.urlApiActivity);
            if (!antwort.ok) { return; }
            stand = await antwort.json();
        } catch (fehler) { return; }

        const laeuft = stand.commands.length + stand.queue.filter(q => q.status === 'downloading').length;

        if (pille) {
            pille.querySelector('.pulse__zahl').textContent = laeuft + ' aktiv';
            pille.hidden = laeuft === 0;
        }

        document.dispatchEvent(new CustomEvent('foyer:aktivitaet', { detail: stand }));
    };

    abrufen();
    setInterval(abrufen, takt);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) { abrufen(); } });
})();

/*
 * Der Name neben einem Symbol, solange die Navigation schmal ist.
 *
 * Der Hinweis steht ausserhalb der Leiste und wird an die Stelle des
 * Verweises gerückt. In der Leiste selbst schnitte ihn die rollende Liste ab.
 * Ob die Leiste schmal ist, entscheidet ihre Breite, nicht die Klasse: unter
 * 1100 Pixeln ist sie es auch ohne Wahl.
 */
(function () {
    const leiste = document.querySelector('.rail');
    const tip = document.getElementById('rail-tip');

    if (!leiste || !tip) { return; }

    const zeigen = (verweis) => {
        if (leiste.offsetWidth > 120) { return; }

        const name = verweis.querySelector('.rail__text');
        const rahmen = verweis.getBoundingClientRect();

        tip.textContent = name ? name.textContent : '';
        tip.style.left = (leiste.getBoundingClientRect().right + 12) + 'px';
        tip.style.top = (rahmen.top + rahmen.height / 2) + 'px';
        tip.hidden = false;
        requestAnimationFrame(() => tip.classList.add('an'));
    };

    const verbergen = () => {
        tip.classList.remove('an');
        tip.hidden = true;
    };

    leiste.querySelectorAll('.rail__link').forEach((verweis) => {
        verweis.addEventListener('mouseenter', () => zeigen(verweis));
        verweis.addEventListener('focus', () => zeigen(verweis));
        verweis.addEventListener('mouseleave', verbergen);
        verweis.addEventListener('blur', verbergen);
    });

    leiste.querySelector('.rail__nav').addEventListener('scroll', verbergen, { passive: true });
})();
