// Aus templates/base.twig (bis 0.8.29 eingebettet). Werte aus der Vorlage
// kommen als data-Attribute am <script>-Tag.
const leisteDaten = document.currentScript.dataset;

/*
 * Klappt die Navigation ein oder aus und merkt sich das am Konto.
 *
 * Umgeschaltet wird sofort, gespeichert nebenher. Scheitert das
 * Speichern, bleibt es bei dieser Seite so — eine Meldung wäre für
 * etwas so Beiläufiges zu laut.
 */
function foyerLeiste() {
    const zu = document.documentElement.classList.toggle('leiste-zu');
    const knopf = document.querySelector('.rail__klappe');

    if (knopf) {
        knopf.setAttribute('aria-expanded', zu ? 'false' : 'true');
        knopf.setAttribute('aria-label', zu ? 'Navigation ausklappen' : 'Navigation einklappen');
    }

    fetch(leisteDaten.urlEinstellungenLeiste, {
        method: 'POST',
        headers: {
            'X-CSRF-Token': document.querySelector('meta[name=csrf-token]').content,
            'Content-Type': 'application/json'
        },
        body: JSON.stringify({ eingeklappt: zu })
    }).catch(() => {});
}
