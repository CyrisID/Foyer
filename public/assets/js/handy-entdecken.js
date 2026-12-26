// Aus templates/handy/discover_indexer.twig (bis 0.8.29 eingebettet). Werte aus der Vorlage
// kommen als data-Attribute am <script>-Tag.
const entdeckenDaten = document.currentScript.dataset;

/*
 * Wie am Schreibtisch: bei einer Serie ist die Frage nicht «dieses Release?»,
 * sondern «welche Folgen?». Deshalb erst die Auswahl aus den Metadaten.
 */
async function aufnehmen(knopf) {
    const d = knopf.dataset;
    const beschriftung = knopf.textContent.trim();

    // Bei einer Serie ist die Frage nicht «dieses Release?», sondern «welche
    // Folgen?» — und die stellt sich jedem gleich. Staffel und Folge aus dem
    // Release gehen mit: davon haengt ab, was voreingestellt ist und welche
    // Schnellwahl die Auswahl anbietet.
    //
    // Fuer Antragsteller endet die Auswahl in einem Antrag, der die gewaehlten
    // Folgen traegt. Warum sollte, wer wuenschen darf, nicht eine einzelne
    // Staffel wuenschen duerfen?
    if (d.art === 'series') {
        await staffelnHolen(knopf, { title: d.titel, year: d.jahr },
            { staffel: d.staffel, folge: d.folgenr });

        return;
    }

if (JSON.parse(entdeckenDaten.darfhinzufuegen)) {
    knopf.disabled = true;
    knopf.textContent = 'wird geholt';

    const antwort = await foyerPost(entdeckenDaten.urlBestandHinzufuegen, {
        title: d.titel, year: d.jahr, media_type: d.art,
        angebot: d.angebot,
        tmdb_id: d.tmdb, imdb_id: d.imdb, tvdb_id: d.tvdb,
    });

    knopf.disabled = false;
    knopf.textContent = antwort ? 'angefragt' : beschriftung;
} else {
    /*
     * Ein Film: ein Antrag, ohne Kennung einer Metadatenquelle. Der Indexer
     * kennt Releases, keine Katalognummern — genau dafuer ist der Antragsweg
     * gebaut.
     */
    knopf.disabled = true;
    knopf.textContent = 'wird beantragt';

    const antwort = await foyerPost(entdeckenDaten.urlAntraege, {
        title: d.titel, year: d.jahr, media_type: d.art, id: '', quelle: '',
        tmdb_id: d.tmdb, imdb_id: d.imdb, tvdb_id: d.tvdb,
    });

    knopf.textContent = antwort ? 'beantragt' : beschriftung;
    knopf.disabled = Boolean(antwort);
}
}
