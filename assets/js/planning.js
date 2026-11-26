(function () {
  function ready(fn) {
    if (document.readyState !== 'loading') fn();
    else document.addEventListener('DOMContentLoaded', fn);
  }

  ready(function () {
    var page = document.querySelector('.planning-page[data-planning-group]');
    if (!page) return;

    var boutonVides = page.querySelector('[data-planning-empty]');
    var boutonImprimer = page.querySelector('[data-planning-print]');
    var boutonsClasse = Array.prototype.slice.call(page.querySelectorAll('[data-planning-class-btn]'));
    var lignes = Array.prototype.slice.call(page.querySelectorAll('.planning-table tbody tr'));
    var liensMois = Array.prototype.slice.call(page.querySelectorAll('.planning-nav a[data-month]'));
    var moisSections = Array.prototype.slice.call(page.querySelectorAll('.planning-month[data-month]'));
    var elementsClasse = Array.prototype.slice.call(page.querySelectorAll('[data-col]:not([data-col="day"])'));
    var qrImage = page.querySelector('[data-planning-qr]');

    function deuxChiffres(valeur) {
      return ('0' + valeur).slice(-2);
    }

    function dateISO(date) {
      return date.getFullYear() + '-' + deuxChiffres(date.getMonth() + 1) + '-' + deuxChiffres(date.getDate());
    }

    function moisISO(date) {
      return date.getFullYear() + '-' + deuxChiffres(date.getMonth() + 1);
    }

    var maintenant = new Date();
    var aujourdHui = dateISO(maintenant);
    var moisCourant = moisISO(maintenant);
    var dateFin = dateISO(new Date(maintenant.getFullYear(), maintenant.getMonth(), maintenant.getDate() + 59));

    var colonnes = {
      all: ['cl-ilca', 'cl-europe', 'cl-420', 'cl-skiff', 'cl-feva', 'cl-opti', 'cl-habitable']
    };

    var classesURI = {
      'cl-ilca': 'ilca',
      'cl-europe': 'europe',
      'cl-420': '420',
      'cl-skiff': 'open-skiff',
      'cl-feva': 'rs-feva',
      'cl-opti': 'optimist',
      'cl-habitable': 'habitable'
    };
    var classesInternes = {};
    Object.keys(classesURI).forEach(function (interne) {
      classesInternes[classesURI[interne]] = interne;
      classesInternes[interne] = interne;
    });

    function normaliserClasses(valeurs) {
      var resultats = [];
      valeurs.forEach(function (valeur) {
        var interne = Object.prototype.hasOwnProperty.call(classesInternes, valeur) ? classesInternes[valeur] : '';
        if (interne && colonnes.all.indexOf(interne) !== -1 && resultats.indexOf(interne) === -1) {
          resultats.push(interne);
        }
      });
      resultats.sort(function (a, b) { return colonnes.all.indexOf(a) - colonnes.all.indexOf(b); });
      return resultats;
    }

    function lireMasquees(params) {
      var brut = [];
      params.getAll('cache-classe').forEach(function (valeur) {
        String(valeur).split(',').forEach(function (item) {
          if (item.trim()) brut.push(item.trim());
        });
      });

      if (!brut.length) {
        var affichees = [];
        params.getAll('classe').forEach(function (valeur) {
          String(valeur).split(',').forEach(function (item) {
            if (item.trim()) affichees.push(item.trim());
          });
        });
        affichees = normaliserClasses(affichees);

        if (affichees.length) {
          colonnes.all.forEach(function (classe) {
            if (affichees.indexOf(classe) === -1) brut.push(classe);
          });
        } else {
          var groupe = params.get('groupe');
          if (groupe === 'ado-adulte') brut = ['cl-skiff', 'cl-feva', 'cl-opti'];
          else if (groupe === 'jeunes') brut = ['cl-ilca', 'cl-europe', 'cl-420', 'cl-habitable'];
        }
      }

      return normaliserClasses(brut);
    }

    var params = new URLSearchParams(window.location.search);
    var classesMasquees = lireMasquees(params);
    var masquerVides = params.get('vides') === '1';

    function classesVisibles() {
      return colonnes.all.filter(function (classe) { return classesMasquees.indexOf(classe) === -1; });
    }

    function mettreAJourURI() {
      var url = new URL(window.location.href);

      url.searchParams.delete('groupe');
      url.searchParams.delete('classe');
      url.searchParams.delete('cache-classe');
      classesMasquees.forEach(function (classe) {
        url.searchParams.append('cache-classe', classesURI[classe] || classe);
      });

      if (masquerVides) url.searchParams.set('vides', '1');
      else url.searchParams.delete('vides');

      var uri = url.pathname + url.search + url.hash;
      var uriActuelle = window.location.pathname + window.location.search + window.location.hash;
      if (uri !== uriActuelle) window.history.replaceState(null, '', uri);

      mettreAJourQRCode();
    }

    function mettreAJourQRCode() {
      if (!qrImage) return;
      var cible = window.location.href;
      var source = 'https://api.qrserver.com/v1/create-qr-code/?data=' + encodeURIComponent(cible) + '&size=100x100&color=0b3a5d&bgcolor=ffffff';
      if (qrImage.getAttribute('src') !== source) qrImage.setAttribute('src', source);
      qrImage.setAttribute('alt', 'QR code vers ' + cible);
    }

    function preparerDates() {
      lignes.forEach(function (ligne) {
        var date = ligne.getAttribute('data-date') || '';
        ligne.classList.toggle('planning-past', date !== '' && date < aujourdHui);
        ligne.classList.toggle('planning-out-of-window', date !== '' && date > dateFin);
      });

      moisSections.forEach(function (section) {
        var mois = section.getAttribute('data-month') || '';
        var lignesSection = Array.prototype.slice.call(section.querySelectorAll('.planning-table tbody tr'));
        var toutesPassees = lignesSection.length > 0 && lignesSection.every(function (ligne) {
          return ligne.classList.contains('planning-past');
        });
        var aucuneDansFenetre = lignesSection.length > 0 && lignesSection.every(function (ligne) {
          return ligne.classList.contains('planning-past') || ligne.classList.contains('planning-out-of-window');
        });

        section.classList.toggle('planning-past-month', mois < moisCourant || toutesPassees);
        section.classList.toggle('planning-out-month', aucuneDansFenetre);
        section.removeAttribute('data-planning-window');
        if (!section.classList.contains('planning-past-month') && !section.classList.contains('planning-out-month')) {
          section.setAttribute('data-planning-window', '');
        }
      });

      liensMois.forEach(function (lien) {
        var mois = lien.getAttribute('data-month') || '';
        var section = page.querySelector('.planning-month[data-month="' + mois + '"]');
        lien.classList.toggle('planning-past-nav', mois < moisCourant || (section && section.classList.contains('planning-past-month')));
      });
    }

    function actualiser() {
      var visibles = classesVisibles();

      page.setAttribute('data-planning-class', visibles.join(','));

      if (boutonVides) {
        boutonVides.textContent = masquerVides ? 'Afficher toutes les dates' : 'Masquer les dates vides';
        boutonVides.setAttribute('aria-pressed', String(masquerVides));
      }

      boutonsClasse.forEach(function (bouton) {
        var classe = bouton.getAttribute('data-planning-class-btn') || '';
        var actif = classesMasquees.indexOf(classe) === -1;
        bouton.classList.toggle('is-active', actif);
        bouton.setAttribute('aria-pressed', String(actif));
      });

      elementsClasse.forEach(function (element) {
        var colonne = element.getAttribute('data-col');
        element.classList.toggle('planning-hidden-class', classesMasquees.indexOf(colonne) !== -1);
      });

      lignes.forEach(function (ligne) {
        var evenementVisible = visibles.some(function (colonne) {
          var cellule = ligne.querySelector('[data-col="' + colonne + '"]');
          return cellule && (cellule.querySelector('.evt') || cellule.querySelector('.evt-cont'));
        });

        ligne.classList.toggle('planning-empty', masquerVides && !evenementVisible);
      });

      mettreAJourURI();
    }

    if (boutonVides) {
      boutonVides.addEventListener('click', function () {
        masquerVides = !masquerVides;
        actualiser();
      });
    }

    boutonsClasse.forEach(function (bouton) {
      bouton.addEventListener('click', function () {
        var valeur = bouton.getAttribute('data-planning-class-btn') || '';
        if (colonnes.all.indexOf(valeur) === -1) return;
        var index = classesMasquees.indexOf(valeur);
        if (index === -1) classesMasquees.push(valeur);
        else classesMasquees.splice(index, 1);
        classesMasquees.sort(function (a, b) { return colonnes.all.indexOf(a) - colonnes.all.indexOf(b); });
        actualiser();
      });
    });

    var styleOrientation = document.createElement('style');
    styleOrientation.id = 'planning-print-orientation';
    document.head.appendChild(styleOrientation);

    function appliquerOrientationImpression() {
      var nbClasses = classesVisibles().length;
      var portrait = nbClasses <= 3;
      page.classList.toggle('planning-print-portrait', portrait);
      styleOrientation.textContent = '@media print{@page{size:A4 ' + (portrait ? 'portrait' : 'landscape') + ';margin:10mm}}';
    }

    function nettoyerImpression() {
      page.classList.remove('planning-print-upcoming', 'planning-print-portrait');
      styleOrientation.textContent = '';
    }

    window.addEventListener('beforeprint', appliquerOrientationImpression);
    window.addEventListener('afterprint', nettoyerImpression);

    if (boutonImprimer) {
      boutonImprimer.addEventListener('click', function () {
        page.classList.add('planning-print-upcoming');
        appliquerOrientationImpression();
        window.setTimeout(function () { window.print(); }, 0);
      });
    }

    preparerDates();
    actualiser();
  });
})();
