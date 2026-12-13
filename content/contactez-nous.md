---
title: "Contactez-nous"
aliases:
  - /contactez-nous
description: "Contact du YCRouen76 : coordonnées, horaires du secrétariat et formulaire de contact."
---

## Nos coordonnées

**YCRouen76**
1444 chaussée Bertrand
Base de plein air d'Hénouville
76840 Hénouville

- Téléphone : [02 35 32 34 04](tel:+33235323404)
- E-mail : [contact@ycr76.fr](mailto:contact@ycr76.fr)

## Horaires du secrétariat

- **Hors saison** : du mardi au vendredi, de 9 h 30 à 12 h 30.
- **En saison** : du lundi au vendredi, de 17 h 15 à 18 h 30.

En dehors de ces horaires, laissez-nous un message ou écrivez-nous par e-mail : nous vous répondrons dès que possible.

## Nous écrire

Les champs marqués d'un astérisque sont obligatoires. Votre message est transmis au secrétariat du club.

<form name="contact" method="POST" action="/contact.php" class="contact-form">
  <p class="sr-only"><label>Ne pas remplir si vous êtes humain : <input name="bot-champ" tabindex="-1" autocomplete="off"></label></p>

  <label for="f-civilite">Civilité</label>
  <select id="f-civilite" name="civilite">
    <option value="">Non précisé</option>
    <option value="M.">M.</option>
    <option value="Mme">Mme</option>
  </select>

  <label for="f-prenom">Prénom *</label>
  <input id="f-prenom" type="text" name="prenom" autocomplete="given-name" required>

  <label for="f-nom">Nom *</label>
  <input id="f-nom" type="text" name="nom" autocomplete="family-name" required>

  <label for="f-email">E-mail *</label>
  <input id="f-email" type="email" name="email" autocomplete="email" required>

  <label for="f-telephone">Téléphone *</label>
  <input id="f-telephone" type="tel" name="telephone" autocomplete="tel" required>

  <label for="f-objet">Objet *</label>
  <input id="f-objet" type="text" name="objet" required>

  <label for="f-message">Message *</label>
  <textarea id="f-message" name="message" rows="7" required></textarea>

  <label for="f-etablissement">Établissement ou structure</label>
  <input id="f-etablissement" type="text" name="etablissement" autocomplete="organization">

  <label for="f-adresse">Adresse</label>
  <textarea id="f-adresse" name="adresse" rows="3" autocomplete="street-address"></textarea>

  <label for="f-code_postal">Code postal</label>
  <input id="f-code_postal" type="text" name="code_postal" autocomplete="postal-code">

  <label for="f-ville">Ville</label>
  <input id="f-ville" type="text" name="ville" autocomplete="address-level2">

  <label for="f-pays">Pays</label>
  <input id="f-pays" type="text" name="pays" value="France" autocomplete="country-name">

  <label class="contact-consent">
    <input type="checkbox" name="consentement" value="oui" required>
    J'accepte que mes données soient utilisées pour traiter ma demande, conformément à la
    <a href="/politique-confidentialite/">politique de confidentialité</a>.
  </label>

  {{< recaptcha >}}

  <button type="submit" class="btn">Envoyer</button>
</form>

## Venir au club

Le club se situe à Hénouville, sur la base de plein air, en bord de Seine.

[Ouvrir l'itinéraire dans Google Maps](https://maps.app.goo.gl/V3aC6XrKS28ZxQCRA) — 1444 chaussée Bertrand, 76840 Hénouville.

En transports en commun, empruntez la ligne 530 du réseau Astuce/NoMad jusqu'à l'arrêt « Les Sablons » (Hénouville-le-bas). Il reste ensuite environ 1,5 km à pied par une petite route jusqu'à la base.

En voiture, il est possible de se garer au club sans difficulté.

Pour préparer votre venue, consultez [la page de la base de plein air](/activites/) ou [le calendrier des activités](/calendrier/).
