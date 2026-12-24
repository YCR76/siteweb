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

  var annee = parseInt(app.getAttribute('data-annee'), 10) || new Date().getFullYear();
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

  function estJeune(date) {
    var iso = dateEnIso(date);
    if (!iso) {
      return false;
    }
    return iso > (annee - 18) + '-01-01';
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
    return {
      first_name: valeurTexte(card, 'first_name'),
      last_name: valeurTexte(card, 'last_name'),
      birthdate: valeurTexte(card, 'birthdate'),
      licencie: valeurRadio(card, 'licencie'),
      navigue: valeurRadio(card, 'navigue') === '1',
      ecole_voile: valeurCase(card, 'ecole_voile'),
      senior_semestre_1: valeurCase(card, 'senior_semestre_1'),
      senior_semestre_2: valeurCase(card, 'senior_semestre_2'),
      droit_image: valeurCase(card, 'droit_image')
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

  function calculerPanier(liste, donCents) {
    var navigants = 0;
    var ecoliens = 0;
    liste.forEach(function (p) {
      if (p.navigue) {
        navigants++;
        if (p.ecole_voile) {
          ecoliens++;
        }
      }
    });
    var familleCotisation = navigants >= 3;
    var familleEcole = ecoliens >= 3;
    var lignes = [];
    var ajouter = function (type, participant, libelle, montant) {
      lignes.push({ type: type, participant: participant, libelle: libelle, montant_cents: montant });
    };

    liste.forEach(function (p, i) {
      var nom = (p.first_name + ' ' + p.last_name).trim();
      var suffixe = nom ? ' — ' + nom : '';
      var jeune = estJeune(p.birthdate);
      if (p.licencie === 'non') {
        ajouter('licence', i, (jeune ? 'Licence annuelle jeune' : 'Licence annuelle adulte') + suffixe, jeune ? T.licence_jeune : T.licence_adulte);
      }
      if (p.navigue) {
        if (!familleCotisation) {
          ajouter('cotisation', i, 'Cotisation individuelle voile' + suffixe, T.cotisation_individuelle);
        }
        if (p.ecole_voile && !familleEcole) {
          ajouter('ecole', i, 'École de voile — prestation annuelle' + suffixe, T.ecole_individuelle);
        }
        var semestres = [];
        if (p.senior_semestre_1) {
          semestres.push('1er semestre');
        }
        if (p.senior_semestre_2) {
          semestres.push('2nd semestre');
        }
        if (semestres.length) {
          ajouter('senior', i, 'Voile sénior — ' + semestres.join(' et ') + suffixe, T.senior_semestre * semestres.length);
        }
      }
    });

    if (familleCotisation) {
      ajouter('cotisation_familiale', null, 'Cotisation familiale voile (3 personnes ou plus)', T.cotisation_familiale);
    }
    if (familleEcole) {
      ajouter('ecole_familiale', null, 'École de voile — prestation familiale (3 personnes ou plus)', T.ecole_familiale);
    }
    if (donCents > 0) {
      ajouter('don', null, 'Don supplémentaire au club', donCents);
    }

    var total = 0;
    lignes.forEach(function (l) {
      total += l.montant_cents;
    });
    return { lignes: lignes, total: total, familleCotisation: familleCotisation, familleEcole: familleEcole, navigants: navigants, ecoliens: ecoliens };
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
    var nom = (p.first_name + ' ' + p.last_name).trim();
    var resume = card.querySelector('[data-summary]');
    if (resume) {
      resume.textContent = nom || 'À compléter';
    }

    var dateNaissanceValide = !!p.birthdate && !!dateEnIso(p.birthdate) && !dateFuture(p.birthdate);
    var jeune = dateNaissanceValide && estJeune(p.birthdate);
    var mineur = dateNaissanceValide && jeune;
    var majeur = dateNaissanceValide && !mineur;
    var badge = card.querySelector('[data-age-badge]');
    if (badge) {
      if (!dateNaissanceValide) {
        badge.innerHTML = '';
      } else {
        badge.innerHTML = '<span class="adh-badge ' + (jeune ? 'adh-badge-jeune' : 'adh-badge-adulte') + '">' +
          (jeune ? 'Moins de 18 ans au 1er janvier ' + annee + ' : tarif jeune' : 'Majeur au 1er janvier ' + annee + ' : tarif adulte') + '</span>';
      }
    }

    var guardian = card.querySelector('[data-guardian]');
    if (guardian) {
      guardian.hidden = !mineur;
      Array.prototype.slice.call(guardian.querySelectorAll('input')).forEach(function (input) {
        input.required = mineur;
      });
    }
    Array.prototype.slice.call(card.querySelectorAll('[data-field="telephone"], [data-field="email"]')).forEach(function (input) {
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
    Array.prototype.slice.call(card.querySelectorAll('[data-field="urgence_nom"], [data-field="urgence_prenom"], [data-field="urgence_tel"]')).forEach(function (input) {
      input.required = mineur;
    });

    var modeleDoc = card.querySelector('[data-doc-modele]');
    if (modeleDoc) {
      var modeleUrl = mineur ? app.getAttribute('data-doc-mineur-url') : app.getAttribute('data-doc-majeur-url');
      if (modeleUrl) {
        modeleDoc.href = modeleUrl;
      }
      modeleDoc.textContent = mineur
        ? 'Télécharger le questionnaire de santé — modèle mineur (PDF)'
        : 'Télécharger le questionnaire de santé — modèle majeur (PDF)';
    }
    var signatureLabel = card.querySelector('[data-signature-label]');
    if (signatureLabel) {
      signatureLabel.textContent = mineur ? 'Signature du responsable légal *' : 'Signature du participant *';
    }
    var guardianNote = card.querySelector('[data-guardian-note]');
    if (guardianNote) {
      guardianNote.hidden = !mineur;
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

    var fileName = card.querySelector('[data-file-name]');
    var fileInput = champ(card, 'document');
    if (fileName && fileInput) {
      fileName.textContent = (fileInput.files && fileInput.files.length) ? fileInput.files[0].name : '';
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

  function rafraichir() {
    var liste = cards();
    var donnees = liste.map(donneesLegères);
    var don = lireDon();
    var panier = calculerPanier(donnees, don.valide ? don.cents : 0);

    liste.forEach(function (card) {
      mettreAJourCarte(card);
    });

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
    var naissance = champ(card, 'birthdate');
    if (naissance && naissance.type === 'date') {
      var aujourdhui = new Date();
      naissance.max = aujourdhui.getFullYear() + '-' + ('0' + (aujourdhui.getMonth() + 1)).slice(-2) + '-' + ('0' + aujourdhui.getDate()).slice(-2);
    }
    participantsEl.appendChild(card);
    initialiserSignature(card);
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
      'adresse', 'code_postal', 'ville',
      'responsable_prenom', 'responsable_nom',
      'urgence_nom', 'urgence_prenom', 'urgence_tel'
    ].forEach(function (nom) {
      var source = champ(premier, nom);
      var cible = champ(card, nom);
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
        ['adresse', 'Adresse'],
        ['code_postal', 'Code postal'],
        ['ville', 'Ville']
      ];
      champsObligatoires.forEach(function (paire) {
        var el = champ(card, paire[0]);
        if (!el || !String(el.value || '').trim()) {
          erreurs.push(paire[1] + ' obligatoire.');
          marquerInvalide(el);
        }
      });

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
      var mineur = dateValide && estJeune(naissance);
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
      var telEl = champ(card, 'telephone');
      if (majeur && !valeurTexte(card, 'telephone')) {
        erreurs.push('Téléphone obligatoire.');
        marquerInvalide(telEl);
      }

      if (mineur) {
        var champsUrgence = [
          ['urgence_nom', 'Nom du contact d\'urgence'],
          ['urgence_prenom', 'Prénom du contact d\'urgence'],
          ['urgence_tel', 'Téléphone du contact d\'urgence']
        ];
        champsUrgence.forEach(function (paire) {
          var el = champ(card, paire[0]);
          if (!el || !String(el.value || '').trim()) {
            erreurs.push(paire[1] + ' obligatoire pour un mineur.');
            marquerInvalide(el);
          }
        });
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
      }

      var fileInput = champ(card, 'document');
      var fichier = fileInput && fileInput.files && fileInput.files[0] ? fileInput.files[0] : null;
      if (!fichier) {
        erreurs.push('Certificat médical ou questionnaire santé obligatoire.');
        marquerInvalide(fileInput);
      } else if (fichier.size > 5 * 1024 * 1024) {
        erreurs.push('Le document dépasse 5 Mo.');
        marquerInvalide(fileInput);
      } else if (!/\.(pdf|jpe?g|png)$/i.test(fichier.name || '')) {
        erreurs.push('Format de document non accepté (PDF, JPG ou PNG).');
        marquerInvalide(fileInput);
      }

      if (!card._sig || !card._sig.dirty) {
        erreurs.push('Signature manuscrite obligatoire.');
        var zoneSignature = card.querySelector('.adh-signature');
        if (zoneSignature) {
          zoneSignature.classList.add('is-invalid');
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
      p.adresse = valeurTexte(card, 'adresse');
      p.code_postal = valeurTexte(card, 'code_postal');
      p.ville = valeurTexte(card, 'ville');
      p.telephone = valeurTexte(card, 'telephone');
      p.email = valeurTexte(card, 'email');
      p.numero_licence = valeurTexte(card, 'numero_licence');
      p.birthdate = dateEnIso(p.birthdate) || p.birthdate;
      p.urgence_nom = valeurTexte(card, 'urgence_nom');
      p.urgence_prenom = valeurTexte(card, 'urgence_prenom');
      p.urgence_tel = valeurTexte(card, 'urgence_tel');
      p.responsable_nom = valeurTexte(card, 'responsable_nom');
      p.responsable_prenom = valeurTexte(card, 'responsable_prenom');
      p.signature = exporterSignature(card);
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
      if (state.step === 2) {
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
      var pct = etape === 0 ? 0 : etape === 1 ? 50 : 100;
      boatEl.style.left = pct + '%';
    }
    definirAlerte('');
    if (etape === 2) {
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
    if (p.birthdate && estJeune(p.birthdate)) {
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
    var okRgpd = true;
    if (rgpdEl && !rgpdEl.checked) {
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
      return ligne.type !== 'don';
    });
    var okPanier = panier.total > 0 && aAdhesion;
    if (!okPanier) {
      definirAlerte('Votre panier est vide : ajoutez au moins une licence, une cotisation ou une prestation.');
    }

    var token = jetonRecaptcha();
    if (recaptchaKey && !token) {
      afficherEtape(2);
      window.setTimeout(afficherRecaptcha, 50);
    }
    if (!okParticipants || !okPayeur || !okRgpd || !okPanier || !don.valide) {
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
      var input = champ(card, 'document');
      if (input && input.files && input.files[0]) {
        formData.append('document_' + i, input.files[0], input.files[0].name);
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
      if (state.step === 2) {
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
    if (e.target && e.target.name === 'adh_payment_mode') {
      rafraichir();
    }
  });

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    if (state.step < 2) {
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

  ajouterParticipant();
  afficherEtape(0);
  chargerRecaptcha();
})();
