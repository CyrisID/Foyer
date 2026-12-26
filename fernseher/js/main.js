/*
 * Foyer auf dem Fernseher: die App ist nur der Weg dorthin.
 *
 * Sie prueft, ob Foyer unter der gespeicherten Adresse antwortet, und oeffnet
 * dann dessen Fernsehansicht. Eine Adresse ist nicht eingebaut: beim ersten
 * Start fragt die App danach und merkt sie sich. Alles Weitere — Anmelden per Code, Bibliothek,
 * Antraege, Stand — kommt von Foyer selbst und aendert sich mit jedem
 * Foyer-Paket; die App auf dem Fernseher bleibt, wie sie ist.
 *
 * Fuehrt Zurueck aus Foyer wieder hierher, fragt die App, ob sie sich beenden
 * soll. Dort laesst sich auch die Adresse aendern.
 */
(function () {
    'use strict';

    var ADRESSE   = 'foyer-adresse';
    var UNTERWEGS = 'foyer-unterwegs';

    var LINKS = 37, HOCH = 38, RECHTS = 39, RUNTER = 40;
    var ZURUECK = [10009, 27];
    var FERTIG = 65376, ABBRECHEN = 65385;   // Tasten der Bildschirmtastatur

    var ansicht = '';
    var vomEnde = false;
    var versuch = 0;

    function lesen(speicher, name) {
        try { return speicher.getItem(name); } catch (fehler) { return null; }
    }

    function schreiben(speicher, name, wert) {
        try {
            if (wert === null) { speicher.removeItem(name); } else { speicher.setItem(name, wert); }
        } catch (fehler) { /* ohne Speicher eben ohne */ }
    }

    function el(id) { return document.getElementById(id); }

    function adresse() {
        return lesen(window.localStorage, ADRESSE) || '';
    }

    /* Mit der gemerkten Adresse verbinden, ohne eine erst nach ihr fragen. */
    function weiter() {
        var basis = adresse();

        if (basis === '') {
            adresseZeigen('', '');

            return;
        }

        verbinden(basis);
    }

    /*
     * Ohne «http://» oder «https://» gilt dieselbe Regel wie in Foyers
     * web.config: HTTPS, ausser fuer IP-Adressen, Namen ohne Punkt und
     * Namen im Heimnetz (.local, .lan, .internal, .fritz.box, .home.arpa) —
     * dort kommt Foyer ohne Zertifikat aus.
     */
    function ordnen(text) {
        text = String(text || '').replace(/^\s+|\s+$/g, '').replace(/\/+$/, '');

        if (text === '') { return ''; }

        if (!/^https?:\/\//i.test(text)) {
            var wirt = text.split('/')[0];
            var lokal = wirt.charAt(0) === '[' ||
                /^\d{1,3}(\.\d{1,3}){3}(:\d+)?$/.test(wirt) ||
                wirt.split(':')[0].indexOf('.') < 0 ||
                /\.(local|lan|internal|fritz\.box|home\.arpa)(:\d+)?$/i.test(wirt);

            text = (lokal ? 'http://' : 'https://') + text;
        }

        return text;
    }

    /* Antwortet Foyer? Ein Bild genuegt dafuer und braucht keine Freigabe fuer fremde Seiten. */
    function pruefen(basis, fertig) {
        var bild = new Image();
        var erledigt = false;
        var uhr;

        function ende(ok) {
            if (erledigt) { return; }

            erledigt = true;
            clearTimeout(uhr);
            bild.onload = bild.onerror = null;
            fertig(ok);
        }

        uhr = setTimeout(function () { ende(false); }, 10000);
        bild.onload = function () { ende(true); };
        bild.onerror = function () { ende(false); };
        bild.src = basis + '/assets/logo.webp?app=' + Date.now();
    }

    function zeigen(name) {
        ansicht = name;

        ['verbinden', 'adresse', 'ende'].forEach(function (id) {
            el(id).hidden = id !== name;
        });

        var start = document.querySelector('#' + name + ' [data-start]');

        if (start) { start.focus(); }
    }

    function verbinden(basis) {
        var meiner = ++versuch;

        zeigen('verbinden');
        el('verbinden-text').textContent = 'Verbinde mit ' + basis.replace(/^https?:\/\//, '');

        pruefen(basis, function (ok) {
            if (meiner !== versuch) { return; }

            if (!ok) {
                adresseZeigen(basis, 'Unter dieser Adresse antwortet Foyer nicht. Stimmt sie, und läuft ' +
                    'der Server? Im Heimnetz geht auch die IP-Adresse des Servers.');

                return;
            }

            schreiben(window.localStorage, ADRESSE, basis);
            schreiben(window.sessionStorage, UNTERWEGS, '1');
            location.href = basis + '/login/tv';
        });
    }

    function adresseZeigen(wert, hinweis) {
        el('adresse-feld').value = wert;
        el('adresse-hinweis').textContent = hinweis || '';
        zeigen('adresse');
    }

    function endeZeigen() {
        el('ende-adresse-text').textContent = adresse().replace(/^https?:\/\//, '');
        zeigen('ende');
    }

    function beenden() {
        schreiben(window.sessionStorage, UNTERWEGS, null);

        try {
            window.tizen.application.getCurrentApplication().exit();
        } catch (fehler) {
            window.close();
        }
    }

    /* Vorwaerts zur zuletzt offenen Foyer-Seite; gibt es keine, frisch verbinden. */
    function zurueckZuFoyer() {
        var weg = false;

        window.addEventListener('pagehide', function () { weg = true; });
        history.forward();

        setTimeout(function () {
            if (!weg) { weiter(); }
        }, 1500);
    }

    function verbindenVonHand() {
        var basis = ordnen(el('adresse-feld').value);

        if (basis === '') {
            el('adresse-hinweis').textContent = 'Bitte eine Adresse eingeben.';

            return;
        }

        verbinden(basis);
    }

    el('adresse-los').addEventListener('click', verbindenVonHand);
    el('adresse-beenden').addEventListener('click', beenden);
    el('ende-ja').addEventListener('click', beenden);
    el('ende-zurueck').addEventListener('click', zurueckZuFoyer);
    el('ende-adresse').addEventListener('click', function () {
        vomEnde = true;
        adresseZeigen(adresse(), '');
    });

    function ziele() {
        if (ansicht === '') { return []; }

        return Array.prototype.slice.call(document.querySelectorAll('#' + ansicht + ' input, #' + ansicht + ' button'));
    }

    document.addEventListener('keydown', function (e) {
        var k = e.keyCode;
        var akt = document.activeElement;
        var imFeld = akt && akt.tagName === 'INPUT';

        if (ZURUECK.indexOf(k) >= 0 || k === ABBRECHEN) {
            e.preventDefault();

            if (imFeld && k === ABBRECHEN) {
                akt.blur();
                el('adresse-los').focus();
            } else if (ansicht === 'ende') {
                zurueckZuFoyer();
            } else if (ansicht === 'adresse' && vomEnde) {
                vomEnde = false;
                endeZeigen();
            } else {
                beenden();
            }

            return;
        }

        if (imFeld && (k === FERTIG || k === 13)) {
            e.preventDefault();
            verbindenVonHand();

            return;
        }

        if ([LINKS, HOCH, RECHTS, RUNTER].indexOf(k) < 0) { return; }

        // Im Feld wandert die Schreibmarke; erst hoch oder runter fuehrt hinaus.
        if (imFeld && (k === LINKS || k === RECHTS)) { return; }

        e.preventDefault();

        var liste = ziele();
        var stelle = liste.indexOf(akt);
        var schritt = (k === LINKS || k === HOCH) ? -1 : 1;
        var ziel = liste[Math.min(Math.max(stelle + schritt, 0), liste.length - 1)];

        if (stelle < 0) { ziel = document.querySelector('#' + ansicht + ' [data-start]'); }

        if (ziel) { ziel.focus(); }
    });

    // Auch wenn der Fernseher die Seite beim Zurueckkehren aus dem Zwischenspeicher holt.
    window.addEventListener('pageshow', function () {
        if (lesen(window.sessionStorage, UNTERWEGS)) {
            endeZeigen();

            return;
        }

        weiter();
    });
})();
