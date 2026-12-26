// Aus templates/vorschau.twig (bis 0.8.29 eingebettet). Werte aus der Vorlage
// kommen als data-Attribute am <script>-Tag.
const vorschauDaten = document.currentScript.dataset;

/*
 * Derselbe Weg wie der Knopf im Kalender: Eintrag anlegen, Metadaten holen,
 * ab dem Termin suchen. Danach fuehrt der Knopf auf den fertigen Eintrag,
 * damit man nicht zweimal drueckt.
 */
async function vormerken(knopf) {
    knopf.disabled = true;
    knopf.textContent = 'wird vorgemerkt';

    /* Mit Termin der Weg über den Kalender, ohne Termin der über die Reihe:
       der eine trägt das Erscheinungsdatum nach, der andere sucht sofort. */
    const ziel = JSON.parse(vorschauDaten.kommtNoch)
        ? vorschauDaten.urlKalenderVormerken
        : vorschauDaten.urlReiheAufnehmen;

    const antwort = await foyerPost(ziel,
        { tmdb_id: JSON.parse(vorschauDaten.tmdbId), titel: JSON.parse(vorschauDaten.titel) });

    if (!antwort) {
        knopf.disabled = false;
        knopf.textContent = 'Vormerken und suchen';

        return;
    }

    location.href = vorschauDaten.urlEintrag + antwort.item_id;
}

/* Für Antragsteller: ein Antrag mit der TMDB-Kennung, damit die Freigabe
   genau diesen Film anlegt und nicht nach dem Titel raten muss. */
async function beantragen(knopf) {
    knopf.disabled = true;
    knopf.textContent = 'wird beantragt';

    const antwort = await foyerPost(vorschauDaten.urlAntraege, {
        title: JSON.parse(vorschauDaten.titel),
        year: JSON.parse(vorschauDaten.termine),
        media_type: 'movie', id: vorschauDaten.tmdbId, quelle: 'tmdb', tmdb_id: vorschauDaten.tmdbId
    });

    knopf.textContent = antwort ? (antwort.status === 'exists' ? 'schon beantragt' : 'beantragt') : 'Anfragen';
    knopf.disabled = Boolean(antwort);
}
