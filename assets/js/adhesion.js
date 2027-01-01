(function () {
  'use strict';

  var app = document.getElementById('adh-app');
  if (!app) {
    return;
  }
  var form = document.getElementById('adh-form');
  var participantsEl = document.getElementById('adh-participants');
  var template = document.getElementById('adh-participant-template');
  var alertEl = document.getElementById('adh-alert');
  var recapEl = document.getElementById('adh-recap');
  var loadingEl = document.getElementById('adh-loading');
  var submitBtn = document.getElementById('adh-submit');
  var addBtn = document.getElementById('adh-add-participant');
  var boatEl = document.getElementById('adh-boat');
  var progressEl = document.getElementById('adh-progress');
  var recaptchaBox = document.getElementById('adh-recaptcha');
  var rgpdEl = document.getElementById('adh-rgpd');

  var anneeHtml = parseInt(app.getAttribute('data-annee'), 10) || new Date().getFullYear();
  var anneeBase = Math.max(anneeHtml, new Date().getFullYear());
  var endpoint = app.getAttribute('data-endpoint') || '/adhesion.php';
  var recaptchaKey = app.getAttribute('data-recaptcha-key') || '';

  var tarifsBruts = {};
  var tarifsScript = document.getElementById('adh-tarifs');
  if (tarifsScript) {
    try {
      tarifsBruts = JSON.parse(tarifsScript.textContent);
    } catch (e) {
      tarifsBruts = {};
    }
  }

  function centimes(valeur, defaut) {
    var n = parseFloat(valeur);
    if (!isFinite(n)) {
      n = defaut;
    }
    return Math.round(n * 100);
  }

  var T = {
    licence_adulte: centimes(tarifsBruts.licence_adulte, 73),
    licence_jeune: centimes(tarifsBruts.licence_jeune, 33.5),
    cotisation_individuelle: centimes(tarifsBruts.cotisation_individuelle, 80),
    cotisation_familiale: centimes(tarifsBruts.cotisation_familiale, 200),
    ecole_individuelle: centimes(tarifsBruts.ecole_individuelle, 170),
    ecole_familiale: centimes(tarifsBruts.ecole_familiale, 425),
    senior_semestre: centimes(tarifsBruts.senior_semestre, 45)
  };

  var state = { step: 0, nextId: 1 };
  var recaptchaWidgetId = null;
  var recaptchaReady = false;
  var submitting = false;

  function cards() {
    return Array.prototype.slice.call(participantsEl.querySelectorAll('[data-participant]'));
  }

  function esc(texte) {
    return String(texte == null ? '' : texte).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function eur(cents) {
    return (cents / 100).toFixed(2).replace('.', ',') + ' €';
  }

  function validDate(date) {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) {
      return false;
    }
    var p = date.split('-');
    var y = parseInt(p[0], 10);
    var m = parseInt(p[1], 10);
    var d = parseInt(p[2], 10);
    var dt = new Date(Date.UTC(y, m - 1, d));
    return dt.getUTCFullYear() === y && dt.getUTCMonth() === m - 1 && dt.getUTCDate() === d;
  }

  function dateEnIso(date) {
    var valeur = String(date || '').trim();
    if (/^\d{4}-\d{2}-\d{2}$/.test(valeur)) {
      return validDate(valeur) ? valeur : '';
    }
    var m = /^(\d{2})\/(\d{2})\/(\d{4})$/.exec(valeur);
    if (!m) {
      return '';
    }
    var iso = m[3] + '-' + m[2] + '-' + m[1];
    return validDate(iso) ? iso : '';
  }

  function dateFuture(date) {
    var iso = dateEnIso(date);
    if (!iso) {
      return false;
    }
    var now = new Date();
    var aujourdhui = now.getFullYear() + '-' + ('0' + (now.getMonth() + 1)).slice(-2) + '-' + ('0' + now.getDate()).slice(-2);
    return iso > aujourdhui;
  }

  function estJeune(date, anneeTarif) {
    var iso = dateEnIso(date);
    if (!iso) {
      return false;
    }
    return iso > (anneeTarif - 18) + '-01-01';
  }

  function choixAnneeSuivantePossible() {
    var seuil = new Date(anneeBase, 10, 1, 0, 0, 0, 0);
    return new Date().getTime() >= seuil.getTime();
  }

  function initialiserAnneeCarte(card) {
    var fieldset = card.querySelector('[data-year-choice]');
    var current = card.querySelector('[data-year-option="current"]');
    var next = card.querySelector('[data-year-option="next"]');
    var labelCurrent = card.querySelector('[data-year-label="current"]');
    var labelNext = card.querySelector('[data-year-label="next"]');
    if (current) {
      current.value = String(anneeBase);
    }
    if (next) {
      next.value = String(anneeBase + 1);
    }
    if (labelCurrent) {
      labelCurrent.textContent = 'Année en cours (' + anneeBase + ')';
    }
    if (labelNext) {
      labelNext.textContent = 'Année suivante (' + (anneeBase + 1) + ')';
    }
    var possible = choixAnneeSuivantePossible();
    if (fieldset) {
      fieldset.hidden = !possible;
    }
    if (possible && next) {
      if (current) {
        current.checked = false;
      }
      next.checked = true;
    } else if (current) {
      current.checked = true;
    }
    appliquerAnneeCarte(card, anneeCarte(card));
  }

  function anneeCarte(card) {
    if (!choixAnneeSuivantePossible()) {
      return anneeBase;
    }
    var valeur = parseInt(valeurRadio(card, 'annee'), 10);
    if (valeur === anneeBase || valeur === anneeBase + 1) {
      return valeur;
    }
    return anneeBase;
  }

  function appliquerAnneeCarte(card, anneeChoisie) {
    Array.prototype.slice.call(card.querySelectorAll('[data-annee-carte]')).forEach(function (el) {
      el.textContent = String(anneeChoisie);
    });
  }

  function tauxReduction(anneeTarif) {
    var maintenant = new Date().getTime();
    var seuilNovembre = new Date(anneeTarif, 10, 1, 0, 0, 0, 0).getTime();
    var seuilSeptembre = new Date(anneeTarif, 8, 1, 0, 0, 0, 0).getTime();
    if (maintenant >= seuilNovembre) {
      return 80;
    }
    if (maintenant >= seuilSeptembre) {
      return 50;
    }
    return 0;
  }

  var MOIS_FR = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
  var DATE_ANNEE_MIN = 1900;

  function dateIsoVersFr(iso) {
    if (!validDate(iso)) {
      return '';
    }
    var p = iso.split('-');
    return p[2] + '/' + p[1] + '/' + p[0];
  }

  function dateAujourdhuiIso() {
    var now = new Date();
    return now.getFullYear() + '-' + ('0' + (now.getMonth() + 1)).slice(-2) + '-' + ('0' + now.getDate()).slice(-2);
  }

  function fermerDatepickers(sauf) {
    Array.prototype.slice.call(app.querySelectorAll('[data-datepicker].est-ouvert')).forEach(function (field) {
      if (field === sauf) {
        return;
      }
      field.classList.remove('est-ouvert');
      var panel = field.querySelector('[data-datepicker-panel]');
      if (panel) {
        panel.hidden = true;
      }
      var toggle = field.querySelector('[data-datepicker-toggle]');
      if (toggle) {
        toggle.setAttribute('aria-expanded', 'false');
      }
    });
  }

  function initialiserDateNaissance(card) {
    var field = card.querySelector('[data-datepicker]');
    var input = champ(card, 'birthdate');
    if (!field || !input) {
      return;
    }
    var toggle = field.querySelector('[data-datepicker-toggle]');
    var panel = field.querySelector('[data-datepicker-panel]');
    var monthSelect = field.querySelector('[data-datepicker-month]');
    var yearSelect = field.querySelector('[data-datepicker-year]');
    var grid = field.querySelector('[data-datepicker-grid]');
    var prev = field.querySelector('[data-datepicker-prev]');
    var next = field.querySelector('[data-datepicker-next]');
    if (!toggle || !panel || !monthSelect || !yearSelect || !grid || !prev || !next) {
      return;
    }

    var maintenant = new Date();
    var anneeActuelle = maintenant.getFullYear();
    var moisActuel = maintenant.getMonth();
    var aujourdhuiIso = dateAujourdhuiIso();
    var vue = { annee: anneeActuelle, mois: moisActuel };

    if (monthSelect.options.length === 0) {
      var optionsMois = '';
      for (var m = 0; m < 12; m++) {
        optionsMois += '<option value="' + m + '">' + MOIS_FR[m] + '</option>';
      }
      monthSelect.innerHTML = optionsMois;
      var optionsAnnees = '';
      for (var a = anneeActuelle; a >= DATE_ANNEE_MIN; a--) {
        optionsAnnees += '<option value="' + a + '">' + a + '</option>';
      }
      yearSelect.innerHTML = optionsAnnees;
    }

    function bornerVue() {
      if (!isFinite(vue.annee) || vue.annee < DATE_ANNEE_MIN) {
        vue.annee = DATE_ANNEE_MIN;
      }
      if (vue.annee > anneeActuelle) {
        vue.annee = anneeActuelle;
      }
      if (!isFinite(vue.mois) || vue.mois < 0) {
        vue.mois = 0;
      }
      if (vue.mois > 11) {
        vue.mois = 11;
      }
      if (vue.annee === anneeActuelle && vue.mois > moisActuel) {
        vue.mois = moisActuel;
      }
    }

    function rendre() {
      monthSelect.value = String(vue.mois);
      yearSelect.value = String(vue.annee);
      prev.disabled = vue.annee === DATE_ANNEE_MIN && vue.mois === 0;
      next.disabled = vue.annee === anneeActuelle && vue.mois === moisActuel;

      var decalage = (new Date(vue.annee, vue.mois, 1).getDay() + 6) % 7;
      var nbJours = new Date(vue.annee, vue.mois + 1, 0).getDate();
      var selectionIso = dateEnIso(input.value);
      var html = '';
      for (var i = 0; i < decalage; i++) {
        html += '<span class="adh-date-vide" aria-hidden="true"></span>';
      }
      for (var jour = 1; jour <= nbJours; jour++) {
        var iso = vue.annee + '-' + ('0' + (vue.mois + 1)).slice(-2) + '-' + ('0' + jour).slice(-2);
        var futur = iso > aujourdhuiIso;
        var classes = 'adh-date-jour';
        if (iso === selectionIso) {
          classes += ' est-selectionne';
        }
        if (iso === aujourdhuiIso) {
          classes += ' est-aujourdhui';
        }
        html += '<button type="button" class="' + classes + '" data-date="' + iso + '"'
          + ' aria-label="' + jour + ' ' + MOIS_FR[vue.mois] + ' ' + vue.annee + '"'
          + (iso === selectionIso ? ' aria-pressed="true"' : ' aria-pressed="false"')
          + (futur ? ' disabled' : '') + '>' + jour + '</button>';
      }
      grid.innerHTML = html;
    }

    function ouvrir() {
      fermerDatepickers(field);
      var iso = dateEnIso(input.value);
      if (iso) {
        var p = iso.split('-');
        vue.annee = parseInt(p[0], 10);
        vue.mois = parseInt(p[1], 10) - 1;
      }
      bornerVue();
      panel.hidden = false;
      field.classList.add('est-ouvert');
      toggle.setAttribute('aria-expanded', 'true');
      rendre();
    }

    function fermer() {
      panel.hidden = true;
      field.classList.remove('est-ouvert');
      toggle.setAttribute('aria-expanded', 'false');
    }

    monthSelect.addEventListener('change', function () {
      vue.mois = parseInt(monthSelect.value, 10);
      bornerVue();
      rendre();
    });
    yearSelect.addEventListener('change', function () {
      vue.annee = parseInt(yearSelect.value, 10);
      bornerVue();
      rendre();
    });
    prev.addEventListener('click', function () {
      var d = new Date(vue.annee, vue.mois - 1, 1);
      vue.annee = d.getFullYear();
      vue.mois = d.getMonth();
      bornerVue();
      rendre();
    });
    next.addEventListener('click', function () {
      var d = new Date(vue.annee, vue.mois + 1, 1);
      vue.annee = d.getFullYear();
      vue.mois = d.getMonth();
      bornerVue();
      rendre();
    });
    grid.addEventListener('click', function (e) {
      var bouton = e.target && e.target.closest ? e.target.closest('button[data-date]') : null;
      if (!bouton || bouton.disabled) {
        return;
      }
      var iso = bouton.getAttribute('data-date') || '';
      if (!validDate(iso)) {
        return;
      }
      input.value = dateIsoVersFr(iso);
      input.classList.remove('is-invalid');
      input.dispatchEvent(new Event('input', { bubbles: true }));
      input.dispatchEvent(new Event('change', { bubbles: true }));
      fermer();
      if (toggle) {
        toggle.focus();
      }
    });
    toggle.addEventListener('click', function (e) {
      e.preventDefault();
      e.stopPropagation();
      if (panel.hidden) {
        ouvrir();
      } else {
        fermer();
      }
    });
    input.addEventListener('focus', function () {
      if (panel.hidden) {
        ouvrir();
      }
    });
    input.addEventListener('click', function () {
      if (panel.hidden) {
        ouvrir();
      }
    });
    input.addEventListener('input', function () {
      var iso = dateEnIso(input.value);
      if (iso) {
        var p = iso.split('-');
        vue.annee = parseInt(p[0], 10);
        vue.mois = parseInt(p[1], 10) - 1;
        bornerVue();
      }
      if (!panel.hidden) {
        rendre();
      }
    });
    input.addEventListener('change', function () {
      var iso = dateEnIso(input.value);
      if (iso) {
        input.value = dateIsoVersFr(iso);
        if (!panel.hidden) {
          rendre();
        }
      }
    });
    field.addEventListener('focusout', function (e) {
      if (!panel.hidden && e.relatedTarget && !field.contains(e.relatedTarget)) {
        fermer();
      }
    });
  }

  function champ(card, nom) {
    return card.querySelector('[data-field="' + nom + '"]');
  }

  function champsRadio(card, nom) {
    return Array.prototype.slice.call(card.querySelectorAll('[data-field="' + nom + '"]'));
  }

  function valeurTexte(card, nom) {
    var el = champ(card, nom);
    return el ? String(el.value || '').trim() : '';
  }

  function lireAdresse(card, prefixe) {
    prefixe = prefixe || '';
    var complement1 = valeurTexte(card, prefixe + 'adresse_complement_1');
    var complement2 = valeurTexte(card, prefixe + 'adresse_complement_2');
    var voie = valeurTexte(card, prefixe + 'adresse_voie');
    var bpLieuDit = valeurTexte(card, prefixe + 'adresse_bp_lieu_dit');
    return {
      complement_1: complement1,
      complement_2: complement2,
      voie: voie,
      bp_lieu_dit: bpLieuDit,
      adresse: [complement1, complement2, voie, bpLieuDit].filter(function (ligne) {
        return ligne !== '';
      }).join('\n'),
      code_postal: valeurTexte(card, prefixe + 'code_postal'),
      ville: valeurTexte(card, prefixe + 'ville'),
      pays: valeurTexte(card, prefixe + 'pays') || 'FR'
    };
  }

  function valeurRadio(card, nom) {
    var liste = champsRadio(card, nom);
    for (var i = 0; i < liste.length; i++) {
      if (liste[i].checked) {
        return liste[i].value;
      }
    }
    return '';
  }

  function valeurCase(card, nom) {
    var el = champ(card, nom);
    return !!(el && el.checked);
  }

  function donneesLegères(card) {
    var anneeTarif = anneeCarte(card);
    var naissance = valeurTexte(card, 'birthdate');
    var naissanceIso = dateEnIso(naissance);
    var estMineur = !!naissanceIso && !dateFuture(naissanceIso) && estJeune(naissanceIso, anneeTarif);
    var navigue = valeurRadio(card, 'navigue') === '1';
    var licencie = valeurRadio(card, 'licencie');
    var nonLicencie = licencie === 'non';
    return {
      annee: anneeTarif,
      first_name: valeurTexte(card, 'first_name'),
      last_name: valeurTexte(card, 'last_name'),
      sexe: valeurTexte(card, 'sexe'),
      nom_naissance: valeurTexte(card, 'nom_naissance'),
      commune_naissance: valeurTexte(card, 'commune_naissance'),
      birthdate: naissance,
      activite_principale: nonLicencie ? (valeurTexte(card, 'activite_principale') || 'Dériveur') : '',
      type_pratique: nonLicencie ? (valeurTexte(card, 'type_pratique') || 'Loisir') : '',
      pratique_corporative: nonLicencie && valeurCase(card, 'pratique_corporative'),
      situation_handicap: nonLicencie && valeurCase(card, 'situation_handicap'),
      utilisation_adresse: nonLicencie && valeurCase(card, 'utilisation_adresse'),
      licencie: licencie,
      navigue: navigue,
      ecole_voile: valeurCase(card, 'ecole_voile'),
      senior_semestre_1: valeurCase(card, 'senior_semestre_1'),
      senior_semestre_2: valeurCase(card, 'senior_semestre_2'),
      regate: estMineur && navigue && valeurCase(card, 'regate'),
      assurance_notice: valeurCase(card, 'assurance_notice'),
      accepte_reglement: navigue && valeurCase(card, 'accepte_reglement'),
      droit_image: navigue && valeurCase(card, 'droit_image'),
      mineur_autorise_soins_urgence: estMineur && navigue && valeurCase(card, 'mineur_autorise_soins_urgence'),
      mineur_autorise_sortie_seul: estMineur && navigue && valeurCase(card, 'mineur_autorise_sortie_seul')
    };
  }

  function lireDon() {
    var input = document.getElementById('adh-donation');
    if (!input) {
      return { cents: 0, valide: true };
    }
    var brut = String(input.value || '').replace(/\s/g, '').replace(',', '.');
    if (brut === '') {
      return { cents: 0, valide: true };
    }
    var montant = Number(brut);
    if (!isFinite(montant) || montant < 0 || montant > 5000) {
      return { cents: 0, valide: false };
    }
    return { cents: Math.round(montant * 100), valide: true };
  }

  function mettreAJourBoutonsDon(cents) {
    Array.prototype.slice.call(document.querySelectorAll('[data-donation]')).forEach(function (bouton) {
      var valeur = parseInt(bouton.getAttribute('data-donation'), 10);
      bouton.classList.toggle('is-active', !isNaN(valeur) && valeur * 100 === cents && cents > 0);
      if (valeur === 0) {
        bouton.classList.toggle('is-active', cents === 0);
      }
    });
  }

  var AIDES_CATALOGUE = {
    atouts_normandie: {
      libelle: 'Aide Atouts Normandie',
      montant_cents: 3000,
      regexNumero: /^[A-Z]{2}[0-9]{5}[A-Z]{3}$/,
      regexCode: /^[0-9]{4}$/
    },
    pass_sport: {
      libelle: 'Aide Pass Sport',
      montant_cents: 5000,
      regexNumero: /^(?:[0-9]{2}|YY)-[A-Z]{4}-[A-Z]{4}$/
    }
  };

  function aideEstActive(type) {
    var id = type === 'atouts_normandie' ? 'adh-atouts-active' : 'adh-pass-sport-active';
    var toggle = document.getElementById(id);
    return !toggle || toggle.checked;
  }

  function mettreAJourChampsAides() {
    var atoutsActif = aideEstActive('atouts_normandie');
    var passActif = aideEstActive('pass_sport');
    var atoutsChamps = document.querySelector('[data-aide-champs="atouts_normandie"]');
    var passChamps = document.querySelector('[data-aide-champs="pass_sport"]');
    if (atoutsChamps) {
      atoutsChamps.hidden = !atoutsActif;
    }
    if (passChamps) {
      passChamps.hidden = !passActif;
    }
    if (!atoutsActif) {
      ['adh-atouts-numero', 'adh-atouts-code'].forEach(function (id) {
        var el = document.getElementById(id);
        if (el) {
          el.value = '';
          el.classList.remove('is-invalid');
        }
      });
      var atoutsErrorEl = document.getElementById('adh-atouts-error');
      if (atoutsErrorEl) {
        atoutsErrorEl.hidden = true;
        atoutsErrorEl.textContent = '';
      }
    }
    if (!passActif) {
      var passEl = document.getElementById('adh-pass-sport-numero');
      if (passEl) {
        passEl.value = '';
        passEl.classList.remove('is-invalid');
      }
      var passErrorEl = document.getElementById('adh-pass-sport-error');
      if (passErrorEl) {
        passErrorEl.hidden = true;
        passErrorEl.textContent = '';
      }
    }
  }

  function analyserAides() {
    var resultat = {
      atouts_normandie: null,
      pass_sport: null,
      erreurs: [],
      atoutsErreurs: [],
      passErreurs: [],
      champsInvalides: [],
      premierInvalide: null
    };
    var atoutsActif = aideEstActive('atouts_normandie');
    var passActif = aideEstActive('pass_sport');
    var atoutsNumeroEl = document.getElementById('adh-atouts-numero');
    var atoutsCodeEl = document.getElementById('adh-atouts-code');
    var passNumeroEl = document.getElementById('adh-pass-sport-numero');
    var atoutsNumero = atoutsNumeroEl ? String(atoutsNumeroEl.value || '').trim().toUpperCase() : '';
    var atoutsCode = atoutsCodeEl ? String(atoutsCodeEl.value || '').trim() : '';
    var passNumero = passNumeroEl ? String(passNumeroEl.value || '').trim().toUpperCase() : '';

    if (atoutsActif) {
      var atoutsValide = true;
      if (atoutsNumero === '') {
        resultat.atoutsErreurs.push('Atouts Normandie : numéro obligatoire.');
        resultat.champsInvalides.push(atoutsNumeroEl);
        atoutsValide = false;
      } else if (!AIDES_CATALOGUE.atouts_normandie.regexNumero.test(atoutsNumero)) {
        resultat.atoutsErreurs.push('Atouts Normandie : numéro invalide (2 lettres, 5 chiffres, 3 lettres).');
        resultat.champsInvalides.push(atoutsNumeroEl);
        atoutsValide = false;
      }
      if (atoutsCode === '') {
        resultat.atoutsErreurs.push('Atouts Normandie : code à 4 chiffres obligatoire.');
        resultat.champsInvalides.push(atoutsCodeEl);
        atoutsValide = false;
      } else if (!AIDES_CATALOGUE.atouts_normandie.regexCode.test(atoutsCode)) {
        resultat.atoutsErreurs.push('Atouts Normandie : code à 4 chiffres invalide.');
        resultat.champsInvalides.push(atoutsCodeEl);
        atoutsValide = false;
      }
      if (atoutsValide) {
        resultat.atouts_normandie = { numero: atoutsNumero, code: atoutsCode };
      }
    }

    if (passActif) {
      if (passNumero === '') {
        resultat.passErreurs.push('Pass Sport : numéro obligatoire.');
        resultat.champsInvalides.push(passNumeroEl);
      } else if (!AIDES_CATALOGUE.pass_sport.regexNumero.test(passNumero)) {
        resultat.passErreurs.push('Pass Sport : numéro invalide (format attendu : YY-XXXX-XXXX, par exemple 26-ABCD-EFGH).');
        resultat.champsInvalides.push(passNumeroEl);
      } else {
        resultat.pass_sport = { numero: passNumero };
      }
    }

    resultat.champsInvalides = resultat.champsInvalides.filter(function (el, i, liste) {
      return !!el && liste.indexOf(el) === i;
    });
    resultat.premierInvalide = resultat.champsInvalides[0] || null;
    resultat.erreurs = resultat.atoutsErreurs.concat(resultat.passErreurs);
    return resultat;
  }

  function aidesPourPanier() {
    var analyse = analyserAides();
    return {
      atouts_normandie: analyse.atouts_normandie,
      pass_sport: analyse.pass_sport
    };
  }

  function validerAides() {
    ['adh-atouts-numero', 'adh-atouts-code', 'adh-pass-sport-numero'].forEach(function (id) {
      var el = document.getElementById(id);
      if (el) {
        el.classList.remove('is-invalid');
      }
    });
    var analyse = analyserAides();
    analyse.champsInvalides.forEach(function (el) {
      el.classList.add('is-invalid');
    });
    var atoutsErrorEl = document.getElementById('adh-atouts-error');
    if (atoutsErrorEl) {
      atoutsErrorEl.hidden = analyse.atoutsErreurs.length === 0;
      atoutsErrorEl.textContent = analyse.atoutsErreurs.join(' ');
    }
    var passErrorEl = document.getElementById('adh-pass-sport-error');
    if (passErrorEl) {
      passErrorEl.hidden = analyse.passErreurs.length === 0;
      passErrorEl.textContent = analyse.passErreurs.join(' ');
    }
    if (analyse.erreurs.length) {
      definirAlerte(analyse.erreurs[0]);
      if (analyse.premierInvalide) {
        analyse.premierInvalide.focus();
      }
      return false;
    }
    return true;
  }

  function calculerPanier(liste, donCents, aides) {
    var navigants = 0;
    var ecoliens = 0;
    var groupes = {};
    liste.forEach(function (p) {
      var anneeParticipant = parseInt(p.annee, 10) || anneeBase;
      if (p.navigue) {
        navigants++;
        if (!groupes[anneeParticipant]) {
          groupes[anneeParticipant] = { navigants: 0, ecoliens: 0 };
        }
        groupes[anneeParticipant].navigants++;
        if (p.ecole_voile) {
          ecoliens++;
          groupes[anneeParticipant].ecoliens++;
        }
      }
    });
    var anneesGroupes = Object.keys(groupes).map(function (a) {
      return parseInt(a, 10);
    }).sort(function (a, b) {
      return a - b;
    });
    var familleCotisation = false;
    var familleEcole = false;
    anneesGroupes.forEach(function (anneeGroupe) {
      if (groupes[anneeGroupe].navigants >= 3) {
        familleCotisation = true;
      }
      if (groupes[anneeGroupe].ecoliens >= 3) {
        familleEcole = true;
      }
    });
    var lignes = [];
    var reductions = {};
    var typesReduits = ['cotisation', 'cotisation_familiale', 'ecole', 'ecole_familiale', 'senior'];
    var ajouter = function (type, participant, libelle, montant, anneeLigne, eligible) {
      var montantPlein = montant;
      var reduction = 0;
      if (eligible !== false && typesReduits.indexOf(type) !== -1) {
        reduction = tauxReduction(anneeLigne);
      }
      var tauxDuTarif = 100 - reduction;
      if (reduction > 0) {
        montant = Math.round(montant * tauxDuTarif / 100);
        libelle += ' — tarif réduit ' + tauxDuTarif + ' %';
        if (!reductions[anneeLigne]) {
          reductions[anneeLigne] = {
            annee: anneeLigne,
            pourcentage: reduction,
            tauxDuTarif: tauxDuTarif,
            libelle: 'Réduction fin de saison ' + anneeLigne + ' : vous réglez ' + tauxDuTarif + ' % du tarif de la cotisation et des prestations.'
          };
        }
      }
      lignes.push({
        type: type,
        participant: participant,
        annee: anneeLigne,
        libelle: libelle,
        montant_cents: montant,
        montant_plein_cents: montantPlein,
        reduction_pourcentage: reduction
      });
    };

    liste.forEach(function (p, i) {
      var anneeParticipant = parseInt(p.annee, 10) || anneeBase;
      var groupe = groupes[anneeParticipant] || { navigants: 0, ecoliens: 0 };
      var familleCotisationAnnee = groupe.navigants >= 3;
      var familleEcoleAnnee = groupe.ecoliens >= 3;
      var nom = (p.first_name + ' ' + p.last_name).trim();
      var suffixe = nom ? ' — ' + nom : '';
      var jeune = estJeune(p.birthdate, anneeParticipant);
      if (p.licencie === 'non') {
        ajouter('licence', i, (jeune ? 'Licence annuelle jeune' : 'Licence annuelle adulte') + ' ' + anneeParticipant + suffixe, jeune ? T.licence_jeune : T.licence_adulte, anneeParticipant, false);
      }
      if (p.navigue) {
        if (!familleCotisationAnnee) {
          ajouter('cotisation', i, 'Cotisation individuelle voile ' + anneeParticipant + suffixe, T.cotisation_individuelle, anneeParticipant, true);
        }
        if (p.ecole_voile && !familleEcoleAnnee) {
          ajouter('ecole', i, 'École de voile / École de sport et compétition (samedi ou mercredi) — prestation annuelle ' + anneeParticipant + suffixe, T.ecole_individuelle, anneeParticipant, true);
        }
        var semestres = [];
        if (p.senior_semestre_1) {
          semestres.push('1er semestre');
        }
        if (p.senior_semestre_2) {
          semestres.push('2nd semestre');
        }
        if (semestres.length) {
          ajouter('senior', i, 'Voile sénior ' + anneeParticipant + ' — ' + semestres.join(' et ') + suffixe, T.senior_semestre * semestres.length, anneeParticipant, true);
        }
      }
    });

    anneesGroupes.forEach(function (anneeGroupe) {
      var groupe = groupes[anneeGroupe];
      if (groupe.navigants >= 3) {
        ajouter('cotisation_familiale', null, 'Cotisation familiale voile ' + anneeGroupe + ' (3 personnes ou plus)', T.cotisation_familiale, anneeGroupe, true);
      }
      if (groupe.ecoliens >= 3) {
        ajouter('ecole_familiale', null, 'École de voile ' + anneeGroupe + ' — prestation familiale (3 personnes ou plus)', T.ecole_familiale, anneeGroupe, true);
      }
    });
    if (donCents > 0) {
      ajouter('don', null, 'Don supplémentaire au club', donCents, anneeBase, false);
    }

    var totalAvantAides = 0;
    lignes.forEach(function (l) {
      totalAvantAides += l.montant_cents;
    });

    var aidesAppliquees = {
      atouts_normandie: null,
      pass_sport: null,
      montant_nominal_cents: 0,
      montant_cents: 0
    };
    var resteEligible = Math.max(0, totalAvantAides - (donCents > 0 ? donCents : 0));
    ['atouts_normandie', 'pass_sport'].forEach(function (cleAide) {
      if (!aides || !aides[cleAide]) {
        return;
      }
      var catalogue = AIDES_CATALOGUE[cleAide];
      var nominal = catalogue.montant_cents;
      var applique = Math.min(nominal, resteEligible);
      var detail = {
        montant_nominal_cents: nominal,
        montant_cents: applique
      };
      Object.keys(aides[cleAide]).forEach(function (cle) {
        detail[cle] = aides[cleAide][cle];
      });
      aidesAppliquees[cleAide] = detail;
      aidesAppliquees.montant_nominal_cents += nominal;
      aidesAppliquees.montant_cents += applique;
      if (applique > 0) {
        lignes.push({
          type: 'aide_' + cleAide,
          participant: null,
          annee: null,
          libelle: catalogue.libelle + (applique < nominal ? ' (plafonnée au panier)' : ''),
          montant_cents: -applique,
          montant_plein_cents: -applique,
          reduction_pourcentage: 0
        });
      }
      resteEligible -= applique;
    });

    var total = totalAvantAides - aidesAppliquees.montant_cents;
    var reductionsListe = Object.keys(reductions).map(function (a) {
      return reductions[a];
    }).sort(function (a, b) {
      return a.annee - b.annee;
    });
    return {
      lignes: lignes,
      total: total,
      total_avant_aides: totalAvantAides,
      aides: aidesAppliquees,
      familleCotisation: familleCotisation,
      familleEcole: familleEcole,
      navigants: navigants,
      ecoliens: ecoliens,
      reductions: reductionsListe
    };
  }

  function definirAlerte(message) {
    if (!alertEl) {
      return;
    }
    if (!message) {
      alertEl.hidden = true;
      alertEl.textContent = '';
      return;
    }
    alertEl.hidden = false;
    alertEl.textContent = message;
    alertEl.classList.remove('is-success');
    alertEl.classList.add('is-error');
  }

  function afficherAlerteSucces(message) {
    if (!alertEl) {
      return;
    }
    alertEl.hidden = false;
    alertEl.textContent = message;
    alertEl.classList.remove('is-error');
    alertEl.classList.add('is-success');
  }

  function marquerInvalide(el) {
    if (!el) {
      return;
    }
    var cible = el;
    if (el.type === 'radio' || el.type === 'checkbox') {
      cible = el.closest('.adh-radio-row') || el.closest('.adh-check') || el.parentElement;
    }
    if (el.hasAttribute && el.hasAttribute('data-signature')) {
      cible = el.closest('.adh-signature');
    }
    if (cible) {
      cible.classList.add('is-invalid');
    }
  }

  function nettoyerInvalide(card) {
    Array.prototype.slice.call(card.querySelectorAll('.is-invalid')).forEach(function (el) {
      el.classList.remove('is-invalid');
    });
    var erreur = card.querySelector('[data-card-error]');
    if (erreur) {
      erreur.hidden = true;
      erreur.textContent = '';
    }
  }

  function mettreAJourSignatureVisuelle(card) {
    var sig = card._sig;
    var zone = card.querySelector('.adh-signature');
    if (zone) {
      zone.classList.toggle('has-signature', !!(sig && sig.dirty));
      zone.classList.remove('is-invalid');
    }
  }

  function initialiserSignature(card) {
    var canvas = card.querySelector('[data-signature]');
    if (!canvas) {
      return;
    }
    var ctx = canvas.getContext('2d');
    ctx.lineWidth = 2.6;
    ctx.lineCap = 'round';
    ctx.lineJoin = 'round';
    ctx.strokeStyle = '#0b3a5d';
    var sig = { canvas: canvas, ctx: ctx, drawing: false, dirty: false };
    card._sig = sig;

    function position(e) {
      var r = canvas.getBoundingClientRect();
      return {
        x: (e.clientX - r.left) * (canvas.width / r.width),
        y: (e.clientY - r.top) * (canvas.height / r.height)
      };
    }

    function definirDirty(valeur) {
      if (sig.dirty !== valeur) {
        sig.dirty = valeur;
        mettreAJourSignatureVisuelle(card);
        rafraichir();
      }
    }

    canvas.addEventListener('pointerdown', function (e) {
      if (e.button !== undefined && e.button !== 0) {
        return;
      }
      e.preventDefault();
      sig.drawing = true;
      var p = position(e);
      ctx.beginPath();
      ctx.moveTo(p.x, p.y);
      ctx.lineTo(p.x + 0.1, p.y + 0.1);
      ctx.stroke();
      try {
        canvas.setPointerCapture(e.pointerId);
      } catch (err) {}
      definirDirty(true);
    });

    canvas.addEventListener('pointermove', function (e) {
      if (!sig.drawing) {
        return;
      }
      e.preventDefault();
      var p = position(e);
      ctx.lineTo(p.x, p.y);
      ctx.stroke();
      definirDirty(true);
    });

    function fin(e) {
      if (!sig.drawing) {
        return;
      }
      sig.drawing = false;
      try {
        canvas.releasePointerCapture(e.pointerId);
      } catch (err) {}
    }

    canvas.addEventListener('pointerup', fin);
    canvas.addEventListener('pointercancel', fin);

    var effacer = card.querySelector('[data-clear-signature]');
    if (effacer) {
      effacer.addEventListener('click', function () {
        ctx.clearRect(0, 0, canvas.width, canvas.height);
        definirDirty(false);
      });
    }
  }

  function exporterSignature(card) {
    var sig = card._sig;
    if (!sig || !sig.dirty) {
      return '';
    }
    var sortie = document.createElement('canvas');
    sortie.width = sig.canvas.width;
    sortie.height = sig.canvas.height;
    var octx = sortie.getContext('2d');
    octx.fillStyle = '#ffffff';
    octx.fillRect(0, 0, sortie.width, sortie.height);
    octx.drawImage(sig.canvas, 0, 0);
    return sortie.toDataURL('image/jpeg', 0.9);
  }

  function mettreAJourCarte(card) {
    var index = cards().indexOf(card);
    var num = card.querySelector('[data-num]');
    if (num) {
      num.textContent = String(index + 1);
    }
    var p = donneesLegères(card);
    appliquerAnneeCarte(card, p.annee);
    var nom = (p.first_name + ' ' + p.last_name).trim();
    var resume = card.querySelector('[data-summary]');
    if (resume) {
      resume.textContent = nom || 'À compléter';
    }

    var dateNaissanceValide = !!p.birthdate && !!dateEnIso(p.birthdate) && !dateFuture(p.birthdate);
    var jeune = dateNaissanceValide && estJeune(p.birthdate, p.annee);
    var mineur = dateNaissanceValide && jeune;
    var majeur = dateNaissanceValide && !mineur;
    var badge = card.querySelector('[data-age-badge]');
    if (badge) {
      if (!dateNaissanceValide) {
        badge.innerHTML = '';
      } else {
        badge.innerHTML = '<span class="adh-badge ' + (jeune ? 'adh-badge-jeune' : 'adh-badge-adulte') + '">' +
          (jeune ? 'Moins de 18 ans au 1er janvier ' + p.annee + ' : tarif jeune' : 'Majeur au 1er janvier ' + p.annee + ' : tarif adulte') + '</span>';
      }
    }

    var responsableRequis = mineur && p.navigue === true;
    var guardian = card.querySelector('[data-guardian]');
    if (guardian) {
      guardian.hidden = !responsableRequis;
      Array.prototype.slice.call(guardian.querySelectorAll('input, select')).forEach(function (champGuardian) {
        champGuardian.required = responsableRequis && !champGuardian.hasAttribute('data-guardian-optionnel');
      });
    }
    var consentementsMineur = card.querySelector('[data-mineur-consentements]');
    if (consentementsMineur) {
      consentementsMineur.hidden = !responsableRequis;
      Array.prototype.slice.call(consentementsMineur.querySelectorAll('[data-mineur-requis]')).forEach(function (input) {
        input.required = responsableRequis;
      });
    }
    Array.prototype.slice.call(card.querySelectorAll('[data-field="email"]')).forEach(function (input) {
      input.required = majeur;
    });
    var telRequis = card.querySelector('[data-tel-requis]');
    if (telRequis) {
      telRequis.textContent = majeur ? ' *' : ' (facultatif pour un mineur)';
    }
    var emailRequis = card.querySelector('[data-email-requis]');
    if (emailRequis) {
      emailRequis.textContent = majeur ? ' *' : ' (facultatif pour un mineur)';
    }
    var regateToggle = card.querySelector('[data-regate-toggle]');
    if (regateToggle) {
      regateToggle.hidden = !mineur;
    }
    var regateEl = champ(card, 'regate');
    if (regateEl && (!mineur || p.navigue !== true)) {
      regateEl.checked = false;
    }
    var regateActif = mineur && p.navigue === true && p.regate === true;
    var urgenceAffichee = majeur && p.navigue === true;
    var urgenceFieldset = card.querySelector('[data-urgence-fieldset]');
    if (urgenceFieldset) {
      urgenceFieldset.hidden = !urgenceAffichee;
    }
    Array.prototype.slice.call(card.querySelectorAll('[data-field="urgence_nom"], [data-field="urgence_prenom"], [data-field="urgence_tel"], [data-field="urgence_lien_familial"]')).forEach(function (input) {
      input.required = false;
    });

    var signatureRequise = !mineur || p.navigue === true;
    var signatureFieldset = card.querySelector('[data-signature-fieldset]');
    if (signatureFieldset) {
      signatureFieldset.hidden = !signatureRequise;
    }
    var signatureLabel = card.querySelector('[data-signature-label]');
    if (signatureLabel) {
      signatureLabel.textContent = (mineur && p.navigue === true) ? 'Signature du responsable légal *' : 'Signature du participant *';
    }
    var guardianNote = card.querySelector('[data-guardian-note]');
    if (guardianNote) {
      guardianNote.hidden = !(mineur && p.navigue === true);
    }

    var blocNonLicencie = card.querySelector('[data-licence-non-only]');
    if (blocNonLicencie) {
      blocNonLicencie.hidden = p.licencie !== 'non';
    }

    var licenceNote = card.querySelector('[data-licence-note]');
    if (licenceNote) {
      if (p.licencie === 'oui') {
        licenceNote.textContent = 'Déjà licencié(e) : aucune licence ne sera ajoutée au panier.';
      } else if (p.licencie === 'primo') {
        licenceNote.textContent = 'Primo (première licence) : pas de licence à ajouter au panier.';
      } else if (p.licencie === 'non') {
        if (p.birthdate && dateEnIso(p.birthdate) && !dateFuture(p.birthdate)) {
          licenceNote.textContent = (jeune ? 'Licence annuelle jeune' : 'Licence annuelle adulte') + ' ajoutée au pannier.';
        } else {
          licenceNote.textContent = 'Renseignez la date de naissance pour déterminer la licence applicable.';
        }
      } else {
        licenceNote.textContent = '';
      }
    }

    var navOptions = card.querySelector('[data-nav-options]');
    if (navOptions) {
      navOptions.hidden = p.navigue !== true;
    }
    Array.prototype.slice.call(card.querySelectorAll('[data-nav-attestations]')).forEach(function (bloc) {
      bloc.hidden = p.navigue !== true;
    });
    var reglementEl = champ(card, 'accepte_reglement');
    if (reglementEl) {
      reglementEl.required = p.navigue === true;
    }

    var regateOptions = card.querySelector('[data-regate-options]');
    if (regateOptions) {
      regateOptions.hidden = !regateActif;
      [
        'centre_secu',
        'numero_secu',
        'mutuelle_nom',
        'mutuelle_numero',
        'fiche_sanitaire'
      ].forEach(function (nom) {
        var el = champ(card, nom);
        if (el) {
          el.required = regateActif;
        }
      });
      [
        'regate_autorise_navigation',
        'regate_autorise_medical',
        'regate_autorise_transport',
        'regate_certifie_epi',
        'cni_responsable'
      ].forEach(function (nom) {
        var el = champ(card, nom);
        if (el) {
          el.required = regateActif;
        }
      });
    }
    Array.prototype.slice.call(card.querySelectorAll('[data-regate-mineur]')).forEach(function (bloc) {
      bloc.hidden = !regateActif;
    });

    var ficheName = card.querySelector('[data-fiche-sanitaire-name]');
    var ficheInput = champ(card, 'fiche_sanitaire');
    if (ficheName && ficheInput) {
      ficheName.textContent = (ficheInput.files && ficheInput.files.length) ? ficheInput.files[0].name : '';
    }
    var cniName = card.querySelector('[data-cni-name]');
    var cniInput = champ(card, 'cni_responsable');
    if (cniName && cniInput) {
      cniName.textContent = (cniInput.files && cniInput.files.length) ? cniInput.files[0].name : '';
    }

    Array.prototype.slice.call(card.querySelectorAll('[data-clear-signature]')).forEach(function (b) {
      b.hidden = !(card._sig && card._sig.dirty);
    });

    var remove = card.querySelector('[data-remove]');
    if (remove) {
      remove.hidden = cards().length <= 1;
    }
    var copier = card.querySelector('[data-copy-first]');
    if (copier) {
      copier.hidden = index === 0;
    }
  }

  function modePaiementChoisi() {
    var radios = Array.prototype.slice.call(document.querySelectorAll('input[name="adh_payment_mode"]'));
    for (var i = 0; i < radios.length; i++) {
      if (radios[i].checked) {
        return radios[i].value;
      }
    }
    return 'full';
  }

  function dateEcheance3x(depart, mois) {
    var cible = new Date(depart.getFullYear(), depart.getMonth() + mois, 1);
    var jour = Math.min(depart.getDate(), 27);
    return new Date(cible.getFullYear(), cible.getMonth(), jour);
  }

  function formaterDateFrObjet(date) {
    return ('0' + date.getDate()).slice(-2) + '/' + ('0' + (date.getMonth() + 1)).slice(-2) + '/' + date.getFullYear();
  }

  function planPaiement3x(totalCents) {
    if (!isFinite(totalCents) || totalCents < 3000) {
      return null;
    }
    var base = Math.floor(totalCents / 3);
    var reste = totalCents - base * 3;
    var montants = [base, base, base];
    for (var i = 0; i < reste; i++) {
      montants[i] += 1;
    }
    var depart = new Date();
    var aujourdHui = new Date(depart.getFullYear(), depart.getMonth(), depart.getDate());
    return {
      montants: montants,
      dates: [aujourdHui, dateEcheance3x(depart, 1), dateEcheance3x(depart, 2)]
    };
  }

  function appliquerModePaiement(totalCents) {
    var option3x = document.querySelector('[data-payment-3x]');
    if (option3x) {
      var disponible = totalCents >= 3000;
      option3x.hidden = !disponible;
      var radio3x = option3x.querySelector('input[name="adh_payment_mode"]');
      if (!disponible && radio3x && radio3x.checked) {
        var radioFull = document.querySelector('input[name="adh_payment_mode"][value="full"]');
        if (radioFull) {
          radioFull.checked = true;
        }
      }
    }
    var mode = modePaiementChoisi();
    Array.prototype.slice.call(document.querySelectorAll('[data-payment-note]')).forEach(function (note) {
      note.hidden = note.getAttribute('data-payment-note') !== mode;
    });
    var schedule = document.querySelector('[data-payment-schedule]');
    var plan = mode === '3x' ? planPaiement3x(totalCents) : null;
    if (schedule) {
      schedule.hidden = !plan;
      if (plan) {
        [0, 1, 2].forEach(function (index) {
          var dateEl = schedule.querySelector('[data-echeance-date="' + index + '"]');
          var montantEl = schedule.querySelector('[data-echeance-montant="' + index + '"]');
          if (dateEl) {
            dateEl.textContent = formaterDateFrObjet(plan.dates[index]);
          }
          if (montantEl) {
            montantEl.textContent = eur(plan.montants[index]);
          }
        });
      }
    }
  }

  function construireRecapitulatif(panier, liste) {
    if (!recapEl) {
      return;
    }
    var html = '<div class="adh-recap-list">';
    if (!panier.lignes.length) {
      html += '<p class="adh-empty">Votre panier est vide pour le moment. Complétez les fiches participants ou choisissez vos options.</p>';
    } else {
      panier.lignes.forEach(function (ligne) {
        html += '<div class="adh-recap-line"><span>' + esc(ligne.libelle) + '</span><span>' + eur(ligne.montant_cents) + '</span></div>';
      });
    }
    html += '</div>';
    html += '<div class="adh-recap-total"><span>Total à régler pour le groupe</span><strong>' + eur(panier.total) + '</strong></div>';
    panier.reductions.forEach(function (reduction) {
      html += '<p class="adh-note">' + esc(reduction.libelle) + '</p>';
    });
    if (panier.familleCotisation || panier.familleEcole) {
      html += '<p class="adh-note">Tarif famille appliqué automatiquement (3 personnes ou plus' +
        (panier.familleCotisation ? ' pour la cotisation' : '') +
        (panier.familleCotisation && panier.familleEcole ? ' et ' : '') +
        (panier.familleEcole ? 'pour l\'école de voile' : '') + ').</p>';
    }
    var payeurPrenom = document.getElementById('adh-payer-first') ? document.getElementById('adh-payer-first').value.trim() : '';
    var payeurNom = document.getElementById('adh-payer-last') ? document.getElementById('adh-payer-last').value.trim() : '';
    var payeurEmail = document.getElementById('adh-payer-email') ? document.getElementById('adh-payer-email').value.trim() : '';
    if (payeurPrenom || payeurNom || payeurEmail) {
      html += '<div class="adh-recap-payer"><strong>Payeur :</strong> ' + esc((payeurPrenom + ' ' + payeurNom).trim()) + (payeurEmail ? ' — ' + esc(payeurEmail) : '') + '</div>';
    }
    html += '<p class="adh-recap-participants">' + liste.length + ' participant' + (liste.length > 1 ? 's' : '') + ' — un seul paiement HelloAsso pour tout le groupe.</p>';
    recapEl.innerHTML = html;
  }

  function unParticipantNavigue() {
    return cards().some(function (card) {
      return valeurRadio(card, 'navigue') === '1';
    });
  }

  function mettreAJourRgpd() {
    if (!rgpdEl) {
      return;
    }
    var requis = unParticipantNavigue();
    var wrap = rgpdEl.closest('[data-rgpd-wrap]');
    if (wrap) {
      wrap.hidden = !requis;
    }
    rgpdEl.required = requis;
    if (!requis) {
      var label = rgpdEl.closest('.adh-check');
      if (label) {
        label.classList.remove('is-invalid');
      }
    }
  }

  function rafraichir() {
    var liste = cards();
    var donnees = liste.map(donneesLegères);
    var don = lireDon();
    var panier = calculerPanier(donnees, don.valide ? don.cents : 0, aidesPourPanier());

    liste.forEach(function (card) {
      mettreAJourCarte(card);
    });
    mettreAJourRgpd();

    construireRecapitulatif(panier, donnees);
    appliquerModePaiement(panier.total);
    mettreAJourBoutonsDon(don.valide ? don.cents : 0);
    return panier;
  }

  function ajouterParticipant() {
    var liste = cards();
    if (liste.length >= 12) {
      definirAlerte('Vous pouvez ajouter jusqu\'à 12 participants par commande.');
      return null;
    }
    if (!template) {
      return null;
    }
    var card = template.content.firstElementChild.cloneNode(true);
    var pid = state.nextId++;
    card.setAttribute('data-pid', String(pid));
    Array.prototype.slice.call(card.querySelectorAll('input[type="radio"]')).forEach(function (radio) {
      var field = radio.getAttribute('data-field');
      radio.name = field + '_' + pid;
    });
    participantsEl.appendChild(card);
    initialiserDateNaissance(card);
    initialiserSignature(card);
    initialiserAnneeCarte(card);
    mettreAJourCarte(card);
    rafraichir();
    return card;
  }

  function retirerParticipant(card) {
    if (cards().length <= 1) {
      return;
    }
    card.remove();
    rafraichir();
  }

  function recopierCoordonneesPremier(card) {
    var premier = cards()[0];
    if (!premier || premier === card) {
      return;
    }
    [
      'adresse_complement_1', 'adresse_complement_2', 'adresse_voie', 'adresse_bp_lieu_dit',
      'code_postal', 'ville', 'pays',
      'responsable_prenom', 'responsable_nom',
      'responsable_adresse_complement_1', 'responsable_adresse_complement_2',
      'responsable_adresse_voie', 'responsable_adresse_bp_lieu_dit',
      'responsable_code_postal', 'responsable_ville', 'responsable_pays',
      'responsable_email', 'responsable_telephone_mobile', 'responsable_telephone_fixe', 'responsable_telephone_pro',
      'urgence_nom', 'urgence_prenom', 'urgence_tel'
    ].forEach(function (nom) {
      var source = champ(premier, nom);
      var cible = champ(card, nom);
      if (source && cible) {
        cible.value = source.value;
        cible.classList.remove('is-invalid');
      }
    });
    var sourceLien = champ(premier, 'urgence_lien_familial');
    var cibleLien = champ(card, 'urgence_lien_familial');
    if (sourceLien && cibleLien) {
      cibleLien.value = sourceLien.value;
    }
    rafraichir();
  }

  function recopierAdresseParticipant(card) {
    [
      'adresse_complement_1', 'adresse_complement_2', 'adresse_voie', 'adresse_bp_lieu_dit',
      'code_postal', 'ville', 'pays'
    ].forEach(function (nom) {
      var source = champ(card, nom);
      var cible = champ(card, 'responsable_' + nom);
      if (source && cible) {
        cible.value = source.value;
        cible.classList.remove('is-invalid');
      }
    });
    rafraichir();
  }

  function validerParticipants() {
    var ok = true;
    var premierInvalide = null;
    var premierMessage = '';
    cards().forEach(function (card, index) {
      nettoyerInvalide(card);
      var erreurs = [];
      var champsObligatoires = [
        ['first_name', 'Prénom'],
        ['last_name', 'Nom'],
        ['sexe', 'Sexe'],
        ['nom_naissance', 'Nom de naissance'],
        ['commune_naissance', 'Commune de naissance'],
        ['code_postal', 'Code postal'],
        ['ville', 'Localité'],
        ['pays', 'Pays']
      ];
      champsObligatoires.forEach(function (paire) {
        var el = champ(card, paire[0]);
        if (!el || !String(el.value || '').trim()) {
          erreurs.push(paire[1] + ' obligatoire.');
          marquerInvalide(el);
        }
      });
      if (!valeurTexte(card, 'adresse_voie')) {
        erreurs.push('Numéro et libellé de la voie obligatoire.');
        marquerInvalide(champ(card, 'adresse_voie'));
      }

      var naissanceEl = champ(card, 'birthdate');
      var naissance = valeurTexte(card, 'birthdate');
      var naissanceIso = dateEnIso(naissance);
      var dateValide = !!naissanceIso && !dateFuture(naissance) && parseInt(naissanceIso.substring(0, 4), 10) >= 1900;
      if (!naissance) {
        erreurs.push('Date de naissance obligatoire.');
        marquerInvalide(naissanceEl);
      } else if (!dateValide) {
        erreurs.push('Date de naissance invalide.');
        marquerInvalide(naissanceEl);
      }
      var anneeTarif = anneeCarte(card);
      var mineur = dateValide && estJeune(naissance, anneeTarif);
      var majeur = dateValide && !mineur;

      var licencie = valeurRadio(card, 'licencie');
      if (!licencie) {
        erreurs.push('Réponse « déjà licencié » obligatoire.');
        champsRadio(card, 'licencie').forEach(function (r) { marquerInvalide(r); });
      }
      var navigue = valeurRadio(card, 'navigue');
      if (!navigue) {
        erreurs.push('Réponse « souhaite naviguer » obligatoire.');
        champsRadio(card, 'navigue').forEach(function (r) { marquerInvalide(r); });
      }

      var emailEl = champ(card, 'email');
      var email = valeurTexte(card, 'email');
      var emailValide = /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email);
      if (majeur && !email) {
        erreurs.push('E-mail obligatoire.');
        marquerInvalide(emailEl);
      } else if (email && !emailValide) {
        erreurs.push('E-mail invalide.');
        marquerInvalide(emailEl);
      }
      var telChamps = ['telephone_mobile', 'telephone_fixe', 'telephone_pro'];
      var telRenseigne = telChamps.some(function (nom) {
        return !!valeurTexte(card, nom);
      });
      if (majeur && !telRenseigne) {
        erreurs.push('Téléphone obligatoire (mobile, fixe ou professionnel).');
        telChamps.forEach(function (nom) {
          marquerInvalide(champ(card, nom));
        });
      }

      var assuranceEl = champ(card, 'assurance_notice');
      if (!assuranceEl || !assuranceEl.checked) {
        erreurs.push('Attestation de prise de connaissance de la notice d\'assurance obligatoire.');
        marquerInvalide(assuranceEl);
      }
      if (navigue === '1') {
        var reglementEl = champ(card, 'accepte_reglement');
        if (!reglementEl || !reglementEl.checked) {
          erreurs.push('Acceptation du règlement intérieur obligatoire.');
          marquerInvalide(reglementEl);
        }
      }

      var regateActif = navigue === '1' && mineur && valeurCase(card, 'regate');

      if (mineur && navigue === '1') {
        var respNomEl = champ(card, 'responsable_nom');
        var respPrenomEl = champ(card, 'responsable_prenom');
        if (!String(respNomEl.value || '').trim()) {
          erreurs.push('Nom du responsable légal obligatoire pour un mineur.');
          marquerInvalide(respNomEl);
        }
        if (!String(respPrenomEl.value || '').trim()) {
          erreurs.push('Prénom du responsable légal obligatoire pour un mineur.');
          marquerInvalide(respPrenomEl);
        }
        if (!valeurTexte(card, 'responsable_adresse_voie')) {
          erreurs.push('Numéro et libellé de la voie du responsable légal obligatoire pour un mineur.');
          marquerInvalide(champ(card, 'responsable_adresse_voie'));
        }
        [
          ['responsable_code_postal', 'Code postal du responsable légal'],
          ['responsable_ville', 'Localité du responsable légal'],
          ['responsable_pays', 'Pays du responsable légal']
        ].forEach(function (paire) {
          var el = champ(card, paire[0]);
          if (!el || !String(el.value || '').trim()) {
            erreurs.push(paire[1] + ' obligatoire pour un mineur.');
            marquerInvalide(el);
          }
        });
        var respTelChamps = ['responsable_telephone_mobile', 'responsable_telephone_fixe', 'responsable_telephone_pro'];
        var respTelRenseigne = respTelChamps.some(function (nom) {
          return !!valeurTexte(card, nom);
        });
        if (!respTelRenseigne) {
          erreurs.push('Téléphone du responsable légal obligatoire pour un mineur (mobile, fixe ou professionnel).');
          respTelChamps.forEach(function (nom) {
            marquerInvalide(champ(card, nom));
          });
        }
        var respEmailEl = champ(card, 'responsable_email');
        var respEmail = valeurTexte(card, 'responsable_email');
        if (!respEmail) {
          erreurs.push('E-mail du responsable légal obligatoire pour un mineur.');
          marquerInvalide(respEmailEl);
        } else if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(respEmail)) {
          erreurs.push('E-mail du responsable légal invalide.');
          marquerInvalide(respEmailEl);
        }
        var soinsEl = champ(card, 'mineur_autorise_soins_urgence');
        if (!soinsEl || !soinsEl.checked) {
          erreurs.push('Autorisation d\'interventions et de soins médicaux d\'urgence obligatoire pour un mineur.');
          marquerInvalide(soinsEl);
        }
      }

      if (regateActif) {
        [
          ['centre_secu', 'Centre de sécurité sociale'],
          ['numero_secu', 'Numéro de sécurité sociale'],
          ['mutuelle_nom', 'Nom de la mutuelle'],
          ['mutuelle_numero', 'Numéro de contrat de mutuelle']
        ].forEach(function (paire) {
          var el = champ(card, paire[0]);
          if (!el || !String(el.value || '').trim()) {
            erreurs.push(paire[1] + ' obligatoire pour la régate.');
            marquerInvalide(el);
          }
        });

        [
          ['fiche_sanitaire', 'Fiche sanitaire de liaison'],
          ['cni_responsable', 'Photocopie de la carte d\'identité du responsable légal']
        ].forEach(function (paire) {
          if (paire[0] === 'cni_responsable' && !mineur) {
            return;
          }
          var el = champ(card, paire[0]);
          var f = el && el.files && el.files[0] ? el.files[0] : null;
          if (!f) {
            erreurs.push(paire[1] + ' obligatoire pour la régate.');
            marquerInvalide(el);
          } else if (f.size > 5 * 1024 * 1024) {
            erreurs.push(paire[1] + ' dépasse 5 Mo.');
            marquerInvalide(el);
          } else if (!/\.(pdf|jpe?g|png)$/i.test(f.name || '')) {
            erreurs.push(paire[1] + ' : format non accepté (PDF, JPG ou PNG).');
            marquerInvalide(el);
          }
        });

        var casesRegate = [
          ['regate_autorise_navigation', 'Autorisation d\'entraînement et de régate'],
          ['regate_autorise_medical', 'Autorisation d\'intervention médicale'],
          ['regate_autorise_transport', 'Autorisation de transport'],
          ['regate_certifie_epi', 'Attestation de conformité de l\'E.P.I']
        ];
        casesRegate.forEach(function (paire) {
          if (!mineur) {
            return;
          }
          var el = champ(card, paire[0]);
          if (!el || !el.checked) {
            erreurs.push(paire[1] + ' obligatoire pour la régate.');
            marquerInvalide(el);
          }
        });
      }

      var signatureRequise = !mineur || navigue === '1';
      if (signatureRequise && (!card._sig || !card._sig.dirty)) {
        erreurs.push('Signature manuscrite obligatoire.');
        var zoneSignature = card.querySelector('.adh-signature');
        if (zoneSignature) {
          zoneSignature.classList.add('is-invalid');
        }
      } else if (!signatureRequise) {
        var zoneSignatureSansObjet = card.querySelector('.adh-signature');
        if (zoneSignatureSansObjet) {
          zoneSignatureSansObjet.classList.remove('is-invalid');
        }
      }

      if (erreurs.length) {
        ok = false;
        var erreurEl = card.querySelector('[data-card-error]');
        if (erreurEl) {
          erreurEl.hidden = false;
          erreurEl.textContent = erreurs.join(' ');
        }
        if (!premierInvalide) {
          premierInvalide = card;
          premierMessage = 'Participant ' + (index + 1) + ' : ' + erreurs[0];
        }
      }
    });

    if (!ok) {
      definirAlerte(premierMessage || 'Merci de compléter les fiches participants.');
      if (premierInvalide) {
        premierInvalide.scrollIntoView({ behavior: 'smooth', block: 'start' });
      }
    }
    return ok;
  }

  function validerPayeur() {
    var ok = true;
    var premier = null;
    var champs = [
      { id: 'adh-payer-first', message: 'Prénom du payeur obligatoire.' },
      { id: 'adh-payer-last', message: 'Nom du payeur obligatoire.' }
    ];
    champs.forEach(function (c) {
      var el = document.getElementById(c.id);
      if (!el) {
        return;
      }
      el.classList.remove('is-invalid');
      if (!el.value.trim()) {
        el.classList.add('is-invalid');
        ok = false;
        premier = premier || el;
      }
    });
    var emailEl = document.getElementById('adh-payer-email');
    if (emailEl) {
      emailEl.classList.remove('is-invalid');
      var email = emailEl.value.trim();
      if (!email || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
        emailEl.classList.add('is-invalid');
        ok = false;
        premier = premier || emailEl;
      }
    }
    if (!ok) {
      definirAlerte('Merci de vérifier les coordonnées du payeur.');
      if (premier) {
        premier.scrollIntoView({ behavior: 'smooth', block: 'center' });
        premier.focus();
      }
    }
    return ok;
  }

  function collecterParties() {
    var donnees = cards().map(function (card) {
      var p = donneesLegères(card);
      var adresse = lireAdresse(card, '');
      p.adresse_complement_1 = adresse.complement_1;
      p.adresse_complement_2 = adresse.complement_2;
      p.adresse_voie = adresse.voie;
      p.adresse_bp_lieu_dit = adresse.bp_lieu_dit;
      p.adresse = adresse.adresse;
      p.code_postal = adresse.code_postal;
      p.ville = adresse.ville;
      p.pays = adresse.pays;
      p.telephone_mobile = valeurTexte(card, 'telephone_mobile');
      p.telephone_fixe = valeurTexte(card, 'telephone_fixe');
      p.telephone_pro = valeurTexte(card, 'telephone_pro');
      p.email = valeurTexte(card, 'email');
      p.numero_licence = valeurTexte(card, 'numero_licence');
      p.birthdate = dateEnIso(p.birthdate) || p.birthdate;
      var naissanceIsoPartie = dateEnIso(p.birthdate);
      var mineurPartie = !!naissanceIsoPartie && !dateFuture(naissanceIsoPartie) && estJeune(naissanceIsoPartie, p.annee);
      var majeurPartie = !!naissanceIsoPartie && !dateFuture(naissanceIsoPartie) && !mineurPartie;
      var urgenceApplicable = majeurPartie && p.navigue === true;
      p.urgence_nom = urgenceApplicable ? valeurTexte(card, 'urgence_nom') : '';
      p.urgence_prenom = urgenceApplicable ? valeurTexte(card, 'urgence_prenom') : '';
      p.urgence_tel = urgenceApplicable ? valeurTexte(card, 'urgence_tel') : '';
      p.urgence_lien_familial = urgenceApplicable ? valeurTexte(card, 'urgence_lien_familial') : '';
      var responsableRequis = mineurPartie && p.navigue === true;
      p.responsable_nom = responsableRequis ? valeurTexte(card, 'responsable_nom') : '';
      p.responsable_prenom = responsableRequis ? valeurTexte(card, 'responsable_prenom') : '';
      if (responsableRequis) {
        var responsableAdresse = lireAdresse(card, 'responsable_');
        p.responsable_adresse_complement_1 = responsableAdresse.complement_1;
        p.responsable_adresse_complement_2 = responsableAdresse.complement_2;
        p.responsable_adresse_voie = responsableAdresse.voie;
        p.responsable_adresse_bp_lieu_dit = responsableAdresse.bp_lieu_dit;
        p.responsable_adresse = responsableAdresse.adresse;
        p.responsable_code_postal = responsableAdresse.code_postal;
        p.responsable_ville = responsableAdresse.ville;
        p.responsable_pays = responsableAdresse.pays;
        p.responsable_email = valeurTexte(card, 'responsable_email');
        p.responsable_telephone_mobile = valeurTexte(card, 'responsable_telephone_mobile');
        p.responsable_telephone_fixe = valeurTexte(card, 'responsable_telephone_fixe');
        p.responsable_telephone_pro = valeurTexte(card, 'responsable_telephone_pro');
      } else {
        p.responsable_adresse_complement_1 = '';
        p.responsable_adresse_complement_2 = '';
        p.responsable_adresse_voie = '';
        p.responsable_adresse_bp_lieu_dit = '';
        p.responsable_adresse = '';
        p.responsable_code_postal = '';
        p.responsable_ville = '';
        p.responsable_pays = '';
        p.responsable_email = '';
        p.responsable_telephone_mobile = '';
        p.responsable_telephone_fixe = '';
        p.responsable_telephone_pro = '';
      }
      if (p.navigue && p.regate) {
        p.centre_secu = valeurTexte(card, 'centre_secu');
        p.numero_secu = valeurTexte(card, 'numero_secu');
        p.mutuelle_nom = valeurTexte(card, 'mutuelle_nom');
        p.mutuelle_numero = valeurTexte(card, 'mutuelle_numero');
        if (mineurPartie) {
          p.regate_autorise_navigation = valeurCase(card, 'regate_autorise_navigation');
          p.regate_autorise_medical = valeurCase(card, 'regate_autorise_medical');
          p.regate_autorise_transport = valeurCase(card, 'regate_autorise_transport');
          p.regate_certifie_epi = valeurCase(card, 'regate_certifie_epi');
        }
      }
      p.signature = (mineurPartie && p.navigue !== true) ? '' : exporterSignature(card);
      return p;
    });
    return donnees;
  }

  function collecterPayeur() {
    return {
      first_name: (document.getElementById('adh-payer-first') || {}).value ? document.getElementById('adh-payer-first').value.trim() : '',
      last_name: (document.getElementById('adh-payer-last') || {}).value ? document.getElementById('adh-payer-last').value.trim() : '',
      email: (document.getElementById('adh-payer-email') || {}).value ? document.getElementById('adh-payer-email').value.trim() : '',
      phone: (document.getElementById('adh-payer-phone') || {}).value ? document.getElementById('adh-payer-phone').value.trim() : ''
    };
  }

  function chargerRecaptcha() {
    if (!recaptchaKey || document.getElementById('adh-recaptcha-script')) {
      return;
    }
    window.ycrAdhesionRecaptchaReady = function () {
      recaptchaReady = true;
      if (state.step === 3) {
        afficherRecaptcha();
      }
    };
    var script = document.createElement('script');
    script.id = 'adh-recaptcha-script';
    script.src = 'https://www.google.com/recaptcha/api.js?render=explicit&onload=ycrAdhesionRecaptchaReady';
    script.async = true;
    script.defer = true;
    document.head.appendChild(script);
  }

  function afficherRecaptcha() {
    if (!recaptchaKey || !recaptchaBox || recaptchaWidgetId !== null || !recaptchaReady) {
      return;
    }
    if (!window.grecaptcha || typeof window.grecaptcha.render !== 'function') {
      return;
    }
    try {
      recaptchaWidgetId = window.grecaptcha.render(recaptchaBox, { sitekey: recaptchaKey });
    } catch (e) {
      recaptchaWidgetId = null;
    }
  }

  function jetonRecaptcha() {
    if (!recaptchaKey) {
      return '';
    }
    if (!window.grecaptcha || recaptchaWidgetId === null) {
      return '';
    }
    try {
      return window.grecaptcha.getResponse(recaptchaWidgetId);
    } catch (e) {
      return '';
    }
  }

  function reinitialiserRecaptcha() {
    if (window.grecaptcha && recaptchaWidgetId !== null) {
      try {
        window.grecaptcha.reset(recaptchaWidgetId);
      } catch (e) {}
    }
  }

  function afficherEtape(etape) {
    state.step = etape;
    var sections = Array.prototype.slice.call(app.querySelectorAll('[data-step]'));
    sections.forEach(function (section) {
      var num = parseInt(section.getAttribute('data-step'), 10);
      section.hidden = num !== etape;
    });
    if (progressEl) {
      var labels = Array.prototype.slice.call(progressEl.querySelectorAll('[data-step-label]'));
      labels.forEach(function (label) {
        var num = parseInt(label.getAttribute('data-step-label'), 10);
        label.classList.toggle('is-active', num === etape);
        label.classList.toggle('is-done', num < etape);
      });
    }
    if (boatEl) {
      var pct = Math.round(etape * 100 / 3);
      boatEl.style.left = pct + '%';
    }
    definirAlerte('');
    if (etape === 3) {
      rafraichir();
      window.setTimeout(afficherRecaptcha, 30);
    }
    if (etape === 1) {
      preRemplirPayeur();
    }
    var cible = app.querySelector('[data-step="' + etape + '"]');
    if (cible) {
      var titre = cible.querySelector('h3');
      if (titre) {
        titre.setAttribute('tabindex', '-1');
        titre.focus({ preventScroll: true });
      }
      app.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
  }

  function preRemplirPayeur() {
    var first = document.getElementById('adh-payer-first');
    var last = document.getElementById('adh-payer-last');
    var email = document.getElementById('adh-payer-email');
    if (!first || !last) {
      return;
    }
    if (first.value.trim() || last.value.trim()) {
      return;
    }
    var premier = cards()[0];
    if (!premier) {
      return;
    }
    var p = donneesLegères(premier);
    if (!p.first_name && !p.last_name) {
      return;
    }
    if (p.birthdate && estJeune(p.birthdate, p.annee)) {
      return;
    }
    first.value = p.first_name;
    last.value = p.last_name;
    if (email && !email.value) {
      var note = document.getElementById('adh-payer-note');
      if (note) {
        note.hidden = false;
      }
    }
  }

  function soumettre() {
    if (submitting) {
      return;
    }
    definirAlerte('');
    var okParticipants = validerParticipants();
    var okPayeur = validerPayeur();
    var okAides = validerAides();
    var okRgpd = true;
    if (unParticipantNavigue() && rgpdEl && !rgpdEl.checked) {
      okRgpd = false;
      marquerInvalide(rgpdEl);
    }
    var don = lireDon();
    var inputDon = document.getElementById('adh-donation');
    if (!don.valide) {
      if (inputDon) {
        marquerInvalide(inputDon);
      }
      definirAlerte('Le don doit être un montant compris entre 0 et 5 000 €.');
    }
    var panier = rafraichir();
    var aAdhesion = panier.lignes.some(function (ligne) {
      return ligne.type !== 'don' && ligne.type.indexOf('aide_') !== 0;
    });
    var okPanier = panier.total > 0 && aAdhesion;
    if (!okPanier) {
      var messagePanier = panier.aides && panier.aides.montant_cents > 0
        ? 'Le montant des aides couvre la totalité du panier : contactez le club pour finaliser votre adhésion.'
        : 'Votre panier est vide : ajoutez au moins une licence, une cotisation ou une prestation.';
      definirAlerte(messagePanier);
    }

    var token = jetonRecaptcha();
    if (recaptchaKey && !token) {
      afficherEtape(3);
      window.setTimeout(afficherRecaptcha, 50);
    }
    if (!okParticipants || !okPayeur || !okAides || !okRgpd || !okPanier || !don.valide) {
      if (!alertEl || alertEl.hidden) {
        definirAlerte('Merci de compléter les champs signalés avant de régler.');
      }
      return;
    }
    if (recaptchaKey && !token) {
      definirAlerte('Merci de valider le contrôle anti-robot avant de régler.');
      return;
    }

    var donnees = {
      payer: collecterPayeur(),
      aides: aidesPourPanier(),
      participants: collecterParties(),
      payment_mode: modePaiementChoisi(),
      donation_cents: don.cents
    };
    var formData = new FormData();
    formData.append('donnees', JSON.stringify(donnees));
    formData.append('bot-champ', '');
    if (recaptchaKey) {
      formData.append('g-recaptcha-response', token);
    }
    cards().forEach(function (card, i) {
      if (valeurRadio(card, 'navigue') === '1' && valeurCase(card, 'regate')) {
        var naissanceRegate = valeurTexte(card, 'birthdate');
        var naissanceRegateIso = dateEnIso(naissanceRegate);
        var mineurRegate = !!naissanceRegateIso && !dateFuture(naissanceRegateIso) && estJeune(naissanceRegateIso, anneeCarte(card));
        if (!mineurRegate) {
          return;
        }
        var ficheInput = champ(card, 'fiche_sanitaire');
        if (ficheInput && ficheInput.files && ficheInput.files[0]) {
          formData.append('fiche_sanitaire_' + i, ficheInput.files[0], ficheInput.files[0].name);
        }
        var cniInput = champ(card, 'cni_responsable');
        if (cniInput && cniInput.files && cniInput.files[0]) {
          formData.append('cni_responsable_' + i, cniInput.files[0], cniInput.files[0].name);
        }
      }
    });

    submitting = true;
    if (submitBtn) {
      submitBtn.disabled = true;
      submitBtn.classList.add('is-loading');
    }
    if (loadingEl) {
      loadingEl.hidden = false;
    }

    fetch(endpoint, { method: 'POST', body: formData, credentials: 'same-origin' })
      .then(function (reponse) {
        return reponse.text().then(function (texte) {
          var data = null;
          try {
            data = JSON.parse(texte);
          } catch (e) {
            data = null;
          }
          if (!data || !data.ok) {
            throw new Error((data && data.message) ? data.message : 'Le paiement n\'a pas pu être préparé. Merci de réessayer.');
          }
          return data;
        });
      })
      .then(function (data) {
        if (data.redirectUrl) {
          window.location.assign(data.redirectUrl);
          return;
        }
        throw new Error('Réponse inattendue du serveur.');
      })
      .catch(function (erreur) {
        submitting = false;
        if (submitBtn) {
          submitBtn.disabled = false;
          submitBtn.classList.remove('is-loading');
        }
        if (loadingEl) {
          loadingEl.hidden = true;
        }
        reinitialiserRecaptcha();
        definirAlerte(erreur.message || 'Une erreur est survenue. Merci de réessayer.');
      });
  }

  function etapeSuivante(etapeActuelle) {
    definirAlerte('');
    if (etapeActuelle === 0) {
      if (!validerParticipants()) {
        return;
      }
      afficherEtape(1);
    } else if (etapeActuelle === 1) {
      if (!validerPayeur()) {
        return;
      }
      afficherEtape(2);
    } else if (etapeActuelle === 2) {
      if (!validerAides()) {
        return;
      }
      afficherEtape(3);
    }
  }

  participantsEl.addEventListener('input', function (e) {
    var card = e.target.closest('[data-participant]');
    if (!card) {
      return;
    }

    if (e.target.classList) {
      e.target.classList.remove('is-invalid');
      if (e.target.type === 'radio') {
        var row = e.target.closest('.adh-radio-row');
        if (row) {
          row.classList.remove('is-invalid');
        }
      }
    }
    rafraichir();
  });

  participantsEl.addEventListener('change', function (e) {
    var card = e.target.closest('[data-participant]');
    if (!card) {
      return;
    }
    if (e.target.classList) {
      e.target.classList.remove('is-invalid');
      if (e.target.type === 'radio') {
        var row = e.target.closest('.adh-radio-row');
        if (row) {
          row.classList.remove('is-invalid');
        }
      }
    }
    rafraichir();
  });

  participantsEl.addEventListener('click', function (e) {
    var copierAdresse = e.target.closest('[data-copy-adresse-participant]');
    if (copierAdresse) {
      var cardAdresse = copierAdresse.closest('[data-participant]');
      if (cardAdresse) {
        recopierAdresseParticipant(cardAdresse);
      }
      return;
    }
    var copier = e.target.closest('[data-copy-first]');
    if (copier) {
      var cardCopie = copier.closest('[data-participant]');
      if (cardCopie) {
        recopierCoordonneesPremier(cardCopie);
      }
      return;
    }
    var retirer = e.target.closest('[data-remove]');
    if (retirer) {
      var card = retirer.closest('[data-participant]');
      if (card) {
        retirerParticipant(card);
      }
    }
  });

  form.addEventListener('input', function (e) {
    if (e.target && e.target.id && e.target.id.indexOf('adh-payer-') === 0) {
      e.target.classList.remove('is-invalid');
      if (state.step === 3) {
        rafraichir();
      }
    }
    if (e.target && (e.target.id === 'adh-atouts-numero' || e.target.id === 'adh-atouts-code' || e.target.id === 'adh-pass-sport-numero')) {
      e.target.classList.remove('is-invalid');
      if (e.target.id === 'adh-atouts-numero' || e.target.id === 'adh-atouts-code') {
        var atoutsErrorEl = document.getElementById('adh-atouts-error');
        if (atoutsErrorEl) {
          atoutsErrorEl.hidden = true;
        }
      } else {
        var passErrorEl = document.getElementById('adh-pass-sport-error');
        if (passErrorEl) {
          passErrorEl.hidden = true;
        }
      }
      if (state.step === 3) {
        rafraichir();
      }
    }
    if (e.target && e.target.id === 'adh-donation') {
      e.target.classList.remove('is-invalid');
      rafraichir();
    }
    if (e.target === rgpdEl) {
      rgpdEl.classList.remove('is-invalid');
    }
  });

  form.addEventListener('click', function (e) {
    var bouton = e.target.closest('[data-donation]');
    if (!bouton) {
      return;
    }
    var input = document.getElementById('adh-donation');
    if (!input) {
      return;
    }
    var valeur = String(bouton.getAttribute('data-donation') || '').trim();
    input.value = valeur === '0' ? '' : valeur;
    input.classList.remove('is-invalid');
    rafraichir();
  });

  form.addEventListener('change', function (e) {
    if (e.target && (e.target.id === 'adh-atouts-active' || e.target.id === 'adh-pass-sport-active')) {
      mettreAJourChampsAides();
      rafraichir();
      return;
    }
    if (e.target && e.target.name === 'adh_payment_mode') {
      rafraichir();
    }
  });

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    if (state.step < 3) {
      etapeSuivante(state.step);
      return;
    }
    soumettre();
  });

  Array.prototype.slice.call(app.querySelectorAll('[data-next]')).forEach(function (bouton) {
    bouton.addEventListener('click', function () {
      etapeSuivante(state.step);
    });
  });

  Array.prototype.slice.call(app.querySelectorAll('[data-prev]')).forEach(function (bouton) {
    bouton.addEventListener('click', function () {
      var cible = parseInt(bouton.getAttribute('data-prev'), 10);
      if (!isNaN(cible)) {
        afficherEtape(cible);
      }
    });
  });

  if (addBtn) {
    addBtn.addEventListener('click', function () {
      definirAlerte('');
      var card = ajouterParticipant();
      if (card) {
        card.scrollIntoView({ behavior: 'smooth', block: 'start' });
        var premierChamp = champ(card, 'first_name');
        if (premierChamp) {
          premierChamp.focus({ preventScroll: true });
        }
      }
    });
  }

  if (rgpdEl) {
    rgpdEl.addEventListener('change', function () {
      if (rgpdEl.checked) {
        var label = rgpdEl.closest('.adh-check');
        if (label) {
          label.classList.remove('is-invalid');
        }
      }
    });
  }

  document.addEventListener('click', function (e) {
    if (!e.target || !e.target.closest || !e.target.closest('[data-datepicker]')) {
      fermerDatepickers(null);
    }
  });

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' || e.key === 'Esc') {
      fermerDatepickers(null);
    }
  });

  mettreAJourChampsAides();
  ajouterParticipant();
  afficherEtape(0);
  chargerRecaptcha();
})();
