/*
 * Foyer am Fernseher: Bedienung mit der Fernbedienung.
 *
 * Pfeiltasten wandern zum naechsten Ziel in dieser Richtung, gemessen an der
 * Lage auf dem Bildschirm; OK loest aus, was der Browser ohnehin ausloest;
 * Zurueck schliesst einen Dialog oder geht eine Ebene hoeher. Von der
 * Uebersicht fuehrt Zurueck in die App auf dem Fernseher, und die fragt, ob
 * sie sich beenden soll.
 *
 * Geschrieben fuer den Browser im Fernseher: Tizen 3.0 bringt Chromium 47
 * aus dem Jahr 2015 mit. Also ES5 und nur, was der schon kennt: kein
 * scrollBy() an Elementen und keine Optionen fuer scrollTo(), kein
 * URLSearchParams, kein forEach an NodeLists. fetch() schickt dort ohne
 * credentials: 'same-origin' keine Kekse mit, die Anmeldung fehlte dann.
 * Zum Ausprobieren am Rechner tut es Escape statt Zurueck.
 */
(function () {
    'use strict';

    var RICHTUNG = { 37: 'links', 38: 'hoch', 39: 'rechts', 40: 'runter' };
    var ZURUECK  = [10009, 27];
    var FERTIG   = 65376;   // «Fertig» der Bildschirmtastatur
    var ABBRUCH  = 65385;   // «Abbrechen» der Bildschirmtastatur

    function sichtbar(el) {
        if (el.closest('[hidden]')) { return false; }

        var r = el.getBoundingClientRect();

        if (r.width === 0 && r.height === 0) { return false; }

        var s = window.getComputedStyle(el);

        return s.visibility !== 'hidden' && s.display !== 'none';
    }

    // Ist ein Dialog offen, bleibt der Fokus darin.
    function bereich() {
        return document.querySelector('.tv-dialog.offen') || document;
    }

    function ziele() {
        var liste = bereich().querySelectorAll(
            'a[href], button:not([disabled]), input:not([disabled]), [tabindex="0"]'
        );

        return Array.prototype.filter.call(liste, function (el) {
            return sichtbar(el) && (bereich() !== document || !el.closest('.tv-dialog'));
        });
    }

    function mitte(r) {
        return { x: r.left + r.width / 2, y: r.top + r.height / 2 };
    }

    /*
     * Das naechste Ziel in einer Richtung.
     *
     * Seitwaerts nur in derselben Zeile: ohne diese Regel sprang der Fokus am
     * Ende einer Reihe in die Reihe darunter, wenn die weiter nach rechts
     * gerollt war. Auf- und abwaerts zaehlt die naechste Zeile, darin das
     * Ziel, das am wenigsten seitlich versetzt ist.
     */
    function nachbar(von, richtung) {
        var a = von.getBoundingClientRect();
        var ma = mitte(a);
        var bester = null;
        var bestWert = Infinity;

        ziele().forEach(function (el) {
            if (el === von || el.contains(von) || von.contains(el)) { return; }

            var b = el.getBoundingClientRect();
            var mb = mitte(b);
            var abstand;
            var versatz;
            var deckung;

            if (richtung === 'rechts' || richtung === 'links') {
                deckung = Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top);

                if (deckung <= 0) { return; }

                if (richtung === 'rechts' && mb.x <= ma.x + 1) { return; }
                if (richtung === 'links' && mb.x >= ma.x - 1) { return; }

                abstand = richtung === 'rechts' ? b.left - a.right : a.left - b.right;
                versatz = Math.abs(mb.y - ma.y);
            } else {
                if (richtung === 'runter' && mb.y <= ma.y + 1) { return; }
                if (richtung === 'hoch' && mb.y >= ma.y - 1) { return; }

                abstand = richtung === 'runter' ? b.top - a.bottom : a.top - b.bottom;
                versatz = Math.abs(mb.x - ma.x);
            }

            var wert = Math.max(abstand, 0) * 2 + versatz;

            if (wert < bestWert) {
                bestWert = wert;
                bester = el;
            }
        });

        return bester;
    }

    /*
     * Kommt man von oben oder unten in ein Band zurueck, landet man dort, wo
     * man es verlassen hat, nicht beim geometrisch naechsten Poster.
     */
    function gemerkt(ziel) {
        var band = ziel.closest('.tv-band');
        var alt = band && band._tvLetzter;

        return alt && band.contains(alt) && sichtbar(alt) ? alt : ziel;
    }

    /*
     * Gleitet zu einer Stelle. scrollTo() mit Optionen und scrollBy() an
     * Elementen kamen erst mit Chromium 61; darum von Hand, Bild fuer Bild.
     * Ein neuer Lauf loest den alten ab, sonst ruckelt es bei schnellen Tasten.
     */
    function gleiten(traeger, lesen, setzen, ziel) {
        var start = lesen();
        var weg = ziel - start;
        var lauf = (traeger._tvLauf || 0) + 1;
        var beginn = null;

        traeger._tvLauf = lauf;

        if (Math.abs(weg) < 1) { return; }

        function schritt(zeit) {
            if (traeger._tvLauf !== lauf) { return; }
            if (beginn === null) { beginn = zeit; }

            var t = Math.min(1, (zeit - beginn) / 180);

            setzen(start + weg * (1 - Math.pow(1 - t, 3)));

            if (t < 1) { window.requestAnimationFrame(schritt); }
        }

        window.requestAnimationFrame(schritt);
    }

    function seiteNach(y) {
        gleiten(window, function () { return window.pageYOffset; },
            function (wert) { window.scrollTo(0, wert); }, Math.max(0, y));
    }

    function bandNach(band, x) {
        gleiten(band, function () { return band.scrollLeft; },
            function (wert) { band.scrollLeft = wert; }, Math.max(0, x));
    }

    function zeigen(el) {
        if (el.closest('.tv-kopf')) {
            seiteNach(0);

            return;
        }

        var band = el.closest('.tv-band');

        if (band) {
            var b = band.getBoundingClientRect();
            var r = el.getBoundingClientRect();
            // Rechts und links bleibt wenigstens eine Kachel zu sehen: man soll
            // merken, dass es weitergeht.
            var rand = 260;

            if (r.right > b.right - rand) {
                bandNach(band, band.scrollLeft + r.right - b.right + rand);
            } else if (r.left < b.left + rand) {
                bandNach(band, band.scrollLeft + r.left - b.left - rand);
            }
        }

        if (el.closest('.tv-dialog')) { return; }

        var e = el.getBoundingClientRect();
        var oben = 150;
        var unten = window.innerHeight - 70;

        if (e.top < oben || e.bottom > unten) {
            seiteNach(window.pageYOffset + e.top - window.innerHeight * 0.38);
        }
    }

    // Chromium 47 kennt preventScroll nicht und rollt beim Fokus selbst, ruckartig
    // und bis an den Rand. Die Lage davor wird deshalb wiederhergestellt, und
    // zeigen() gleitet dorthin, wo das Ziel hingehoert.
    function fokus(el) {
        if (!el) { return; }

        var band = el.closest('.tv-band');
        var x = band ? band.scrollLeft : 0;
        var y = window.pageYOffset;

        el.focus({ preventScroll: true });

        if (band) { band.scrollLeft = x; }
        window.scrollTo(0, y);
        zeigen(el);
    }

    // --- Fokus beim Laden und nach dem Auffrischen ----------------------------

    function schluessel(el) {
        return el.getAttribute('data-tv-id') || el.getAttribute('href') || el.id || '';
    }

    var ablage = 'tv-fokus:' + location.pathname + location.search;

    function merken() {
        var el = document.activeElement;

        try {
            if (el && el !== document.body) {
                sessionStorage.setItem(ablage, schluessel(el));
            }
        } catch (fehler) { /* ohne Speicher eben ohne */ }
    }

    function starten() {
        var gespeichert = '';

        try { gespeichert = sessionStorage.getItem(ablage) || ''; } catch (fehler) { gespeichert = ''; }

        var alle = ziele();
        var ziel = null;

        if (gespeichert !== '') {
            ziel = alle.filter(function (el) { return schluessel(el) === gespeichert; })[0] || null;
        }

        ziel = ziel
            || document.querySelector('[data-tv-start]')
            || alle.filter(function (el) { return el.closest('.tv-inhalt'); })[0]
            || document.querySelector('.tv-nav__punkt--hier')
            || alle[0];

        fokus(ziel);
    }

    // --- Dialog und Meldung ------------------------------------------------------

    var vorDialog = null;

    window.tvDialog = {
        oeffnen: function (dialog) {
            vorDialog = document.activeElement;
            dialog.classList.add('offen');
            fokus(dialog.querySelector('[data-tv-start]') || ziele()[0]);
        },
        schliessen: function () {
            var offen = document.querySelector('.tv-dialog.offen');

            if (!offen) { return false; }

            offen.classList.remove('offen');

            if (vorDialog && document.contains(vorDialog)) { fokus(vorDialog); } else { starten(); }

            return true;
        }
    };

    var meldungUhr = null;

    window.tvMeldung = function (text, fehler) {
        var alt = document.querySelector('.tv-meldung');

        if (alt) { alt.remove(); }

        var el = document.createElement('div');
        el.className = 'tv-meldung' + (fehler ? ' tv-meldung--fehler' : '');
        el.textContent = text;
        document.body.appendChild(el);

        clearTimeout(meldungUhr);
        meldungUhr = setTimeout(function () { el.remove(); }, fehler ? 6000 : 3500);
    };

    /* Wie foyerPost, aber mit einer Meldung am Bildschirm statt alert(). */
    window.tvPost = function (pfad, rumpf) {
        var merkmal = document.querySelector('meta[name=csrf-token]');

        return fetch(pfad, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'X-CSRF-Token': merkmal ? merkmal.content : '',
                'Content-Type': 'application/json'
            },
            body: JSON.stringify(rumpf || {})
        }).then(function (antwort) {
            return antwort.json().catch(function () { return {}; }).then(function (daten) {
                if (!antwort.ok) {
                    window.tvMeldung(daten.error || 'Das hat nicht geklappt.', true);

                    return null;
                }

                return daten;
            });
        }).catch(function () {
            window.tvMeldung('Keine Verbindung zu Foyer.', true);

            return null;
        });
    };

    // --- Wege ----------------------------------------------------------------------

    /*
     * Zurueck geht eine Ebene hoeher, nicht jede besuchte Seite einzeln
     * rueckwaerts. Dazu ersetzt jeder Wechsel die Seite, statt den Verlauf zu
     * verlaengern, und wohin Zurueck fuehrt, steht in einem eigenen Stapel.
     * Ein Punkt der Leiste oben (auch mit anderem Reiter oder anderer Seite)
     * beginnt ihn neu: von dort fuehrt Zurueck zur Uebersicht, von der
     * Uebersicht hinaus in die App auf dem Fernseher.
     */
    var STAPEL = 'tv-stapel';
    var hier = location.pathname + location.search;

    function stapel() {
        try {
            var s = JSON.parse(sessionStorage.getItem(STAPEL) || '[]');

            return Array.isArray(s) ? s : [];
        } catch (fehler) { return []; }
    }

    function stapelSetzen(s) {
        try { sessionStorage.setItem(STAPEL, JSON.stringify(s.slice(-30))); } catch (fehler) { /* ohne Speicher eben ohne */ }
    }

    function uebersicht() {
        var erster = document.querySelector('.tv-nav__punkt');

        return erster ? erster.pathname : '/';
    }

    function hauptpunkt(pfad) {
        return Array.prototype.some.call(document.querySelectorAll('.tv-nav__punkt'), function (a) {
            return a.pathname === pfad;
        });
    }

    function hierher(u) {
        return u.protocol === location.protocol && u.host === location.host;
    }

    function gehen(adresse) {
        var u = new URL(adresse, location.href);

        if (!hierher(u)) {
            location.href = u.href;

            return;
        }

        if (hauptpunkt(u.pathname)) {
            stapelSetzen(u.pathname === uebersicht() ? [] : [uebersicht()]);
        } else if (u.pathname + u.search !== hier) {
            var s = stapel();

            s.push(hier);
            stapelSetzen(s);
        }

        merken();
        location.replace(u.href);
    }

    document.addEventListener('click', function (e) {
        var a = e.target.closest ? e.target.closest('a[href]') : null;

        if (!a || e.defaultPrevented || a.target || a.hasAttribute('download')) { return; }

        var roh = a.getAttribute('href') || '';

        if (roh === '' || roh.charAt(0) === '#' || !hierher(a)) { return; }

        e.preventDefault();
        gehen(a.href);
    });

    // Die Adresse, die ein GET-Formular aufruft. URLSearchParams gibt es erst
    // ab Chromium 49.
    function formularZiel(f) {
        var u = new URL(f.getAttribute('action') || location.href, location.href);
        var teile = [];

        Array.prototype.forEach.call(f.elements, function (el) {
            if (!el.name || el.disabled || /^(submit|button|reset|file)$/.test(el.type)) { return; }
            if (/^(checkbox|radio)$/.test(el.type) && !el.checked) { return; }

            teile.push(encodeURIComponent(el.name) + '=' + encodeURIComponent(el.value));
        });

        u.search = teile.join('&');

        return u.href;
    }

    document.addEventListener('submit', function (e) {
        var f = e.target;

        if (e.defaultPrevented || (f.getAttribute('method') || 'get').toLowerCase() !== 'get') { return; }

        e.preventDefault();
        gehen(formularZiel(f));
    });

    function zurueck() {
        if (window.tvDialog.schliessen()) { return; }

        var s = stapel();

        merken();

        if (s.length > 0) {
            var vorher = s.pop();

            stapelSetzen(s);
            location.replace(vorher);

            return;
        }

        if (location.pathname !== uebersicht()) {
            location.replace(uebersicht());

            return;
        }

        if (history.length > 1) { history.back(); }
    }

    // --- Textfelder -----------------------------------------------------------------

    /*
     * Am Fernseher oeffnet ein Textfeld mit dem Fokus die Bildschirmtastatur.
     * Wer mit den Pfeilen nur darueber hinweg will, soll sie nicht bekommen:
     * Felder sind gesperrt, bis man auf ihnen OK drueckt. «Fertig» schickt das
     * Formular ab, «Abbrechen» und Zurueck sperren es wieder.
     */
    function sperren(feld) {
        feld.readOnly = true;
    }

    function oeffnen(feld) {
        feld.blur();
        feld.readOnly = false;
        feld.focus({ preventScroll: true });

        try { feld.setSelectionRange(feld.value.length, feld.value.length); } catch (fehler) { /* nicht jedes Feld kann das */ }
    }

    function felder() {
        return document.querySelectorAll('input.tv-feld');
    }

    Array.prototype.forEach.call(felder(), sperren);

    document.addEventListener('focusout', function (e) {
        if (e.target.classList && e.target.classList.contains('tv-feld')) { sperren(e.target); }
    });

    // --- Tasten ------------------------------------------------------------------

    document.addEventListener('keydown', function (e) {
        var k = e.keyCode;
        var akt = document.activeElement;
        var feld = akt && akt.tagName === 'INPUT' && akt.classList.contains('tv-feld') ? akt : null;
        var imFeld = feld !== null && !feld.readOnly;

        if (imFeld && (ZURUECK.indexOf(k) >= 0 || k === ABBRUCH)) {
            e.preventDefault();
            sperren(feld);

            return;
        }

        if (ZURUECK.indexOf(k) >= 0 || (k === 8 && !imFeld)) {
            e.preventDefault();
            zurueck();

            return;
        }

        if (feld && !imFeld && k === 13) {
            e.preventDefault();
            oeffnen(feld);

            return;
        }

        if (imFeld && k === FERTIG && feld.form) {
            e.preventDefault();
            sperren(feld);
            gehen(formularZiel(feld.form));

            return;
        }

        var richtung = RICHTUNG[k];

        if (!richtung) { return; }

        // Im offenen Feld wandert die Schreibmarke; erst am Rand geht es hinaus.
        if (imFeld && (richtung === 'links' || richtung === 'rechts')) {
            var stelle = akt.selectionStart;

            if (stelle !== null && ((richtung === 'links' && stelle > 0)
                || (richtung === 'rechts' && stelle < akt.value.length))) {
                return;
            }
        }

        e.preventDefault();

        if (!akt || akt === document.body || !sichtbar(akt)) {
            starten();

            return;
        }

        var ziel = nachbar(akt, richtung);

        if (ziel && (richtung === 'hoch' || richtung === 'runter')) {
            ziel = gemerkt(ziel);
        }

        fokus(ziel);
    });

    document.addEventListener('focusin', function (e) {
        var band = e.target.closest && e.target.closest('.tv-band');

        if (band) { band._tvLetzter = e.target; }
    });

    window.addEventListener('pagehide', merken);

    // Gerollt bekommt die Kopfzeile einen festen Grund; sonst stuende der
    // Titel des Titelbilds halb durchscheinend unter der Navigation.
    window.addEventListener('scroll', function () {
        document.body.classList.toggle('tv-gerollt', window.scrollY > 10);
    }, { passive: true });

    // Seiten, die laufend etwas zeigen, frischen sich selbst auf — nur wenn
    // gerade nichts offen ist und niemand tippt.
    var takt = parseInt(document.body.getAttribute('data-tv-auffrischen') || '0', 10);

    if (takt > 0) {
        setInterval(function () {
            var akt = document.activeElement;

            if (document.querySelector('.tv-dialog.offen') || (akt && akt.tagName === 'INPUT')) { return; }

            merken();
            location.reload();
        }, takt * 1000);
    }

    // --- Poster unter Suchen --------------------------------------------------

    /*
     * Wie am Schreibtisch (_entdecken_poster.twig), aber in ES5: das dortige
     * Skript nutzt async, const und ?? und brach in Chromium 47 schon beim
     * Lesen ab. Je sechs Werke eine Anfrage; das Bild gilt fuer jeden Treffer
     * desselben Werks. Ein fehlendes Poster ist keine Meldung wert.
     */
    function werkbilder() {
        var block = document.getElementById('entd-poster');

        if (!block) { return; }

        var stand = {};
        var angaben = {};
        var offen = {};
        var ersatz = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" ' +
            'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="3" width="16" height="18" rx="2"/>' +
            '<path d="M8 3v18M16 3v18M4 8h4M4 12h4M4 16h4M16 8h4M16 12h4M16 16h4"/></svg>';

        try { offen = JSON.parse(block.textContent) || {}; } catch (fehler) { offen = {}; }

        function wert(el) {
            var werk = el.getAttribute('data-werk');

            if (Object.prototype.hasOwnProperty.call(stand, werk)) { return stand[werk]; }
            if (el.getAttribute('data-bild')) { return el.getAttribute('data-bild'); }

            return el.getAttribute('data-stand') === 'keins' ? false : undefined;
        }

        function anwenden(el) {
            var w = wert(el);
            var merkmal = typeof w === 'string' ? w : String(w);

            if (el.getAttribute('data-gezeigt') === merkmal) { return; }

            el.setAttribute('data-gezeigt', merkmal);
            el.classList.toggle('werkbild--laedt', w === undefined);
            el.classList.toggle('werkbild--keins', w === false);
            el.textContent = '';

            if (typeof w === 'string') {
                var bild = document.createElement('img');

                bild.alt = '';
                bild.onerror = function () { stand[el.getAttribute('data-werk')] = false; alle(); };
                bild.src = w;
                el.appendChild(bild);
            } else if (w === false) {
                el.innerHTML = ersatz;
            }
        }

        // Nur Text, nie Markup: was TMDB nennt, ist Fremdtext.
        function benennen(el) {
            var a = angaben[el.getAttribute('data-werk-titel')];
            var text = a && a.titel ? String(a.titel) : '';

            if (text !== '' && el.textContent !== text) { el.textContent = text; }
        }

        function alle() {
            Array.prototype.forEach.call(document.querySelectorAll('.werkbild[data-werk]'), anwenden);
            Array.prototype.forEach.call(document.querySelectorAll('[data-werk-titel]'), benennen);
        }

        function laden(werke, ab) {
            if (ab >= werke.length) { return; }

            var teil = werke.slice(ab, ab + 6);
            var merkmal = document.querySelector('meta[name=csrf-token]');
            var anfrage = teil.map(function (w) {
                var eintrag = { schluessel: w };
                var bekannt = offen[w] || {};

                Object.keys(bekannt).forEach(function (k) { eintrag[k] = bekannt[k]; });

                return eintrag;
            });

            fetch(block.getAttribute('data-adresse'), {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-CSRF-Token': merkmal ? merkmal.content : '', 'Content-Type': 'application/json' },
                body: JSON.stringify({ werke: anfrage })
            }).then(function (a) { return a.ok ? a.json() : {}; }).catch(function () { return {}; }).then(function (daten) {
                var poster = (daten && daten.poster) || {};
                var neu = (daten && daten.angaben) || {};

                Object.keys(neu).forEach(function (k) { angaben[k] = neu[k]; });
                teil.forEach(function (w) { stand[w] = typeof poster[w] === 'string' ? poster[w] : false; });
                alle();
                laden(werke, ab + 6);
            });
        }

        alle();
        laden(Object.keys(offen), 0);
    }

    werkbilder();

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', starten);
    } else {
        starten();
    }
})();
