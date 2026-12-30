<?php
if (!defined('YCR_ADHESION_EMAIL_TEMPLATE')) {
    http_response_code(404);
    exit;
}

return [
    'subject' => 'Votre licence YCRouen76 {{annee}} est réglée - {{reference}}',
    'body' => <<<'TXT'
Bonjour {{prenom_payeur}},

Nous confirmons la réception de votre règlement pour la licence YCRouen76 de la saison {{annee}}.

Référence : {{reference}}
Date du règlement : {{date_paiement}}
Montant total : {{montant_total}}
{{ligne_don}}Mode de paiement : {{mode_paiement}}

Détail de la commande :
{{lignes_commande}}

{{details_paiement}}

Participants :
{{participants}}

Dans votre espace licencié "http://www.ffvoile.fr/ffv/Web/EspaceLicencie" (Identifiant = Numéro de licence), vous pourrez (fiche synthétique https://clubs.ffvoile.fr/media/3y1fls5c/ma-licence-club-ffvoile.pdf) :
- Télécharger votre justificatif de licence
- Déposer votre certificat nécessaire pour les régates (si vous ne nous l'avez pas déjà envoyé)
- Souscrire à une assurance complémentaire pour vos activités sportives hors club (exemple VTT, ...)
- Souscrire à un rachat de franchise
Vous recevrez un mail de la FFVoile lorsque son renouvellement sera effectif.

Pour toute question, écrivez-nous à {{email_club}} ou rendez-vous sur {{url_site}}.

Sportivement,
Le YCRouen76
TXT,
    'html' => <<<'HTML'
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Votre licence YCRouen76 {{annee}}</title>
</head>
<body style="margin:0;padding:0;background-color:#eef2f5;font-family:Arial,Helvetica,sans-serif;color:#22313a;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#eef2f5;padding:24px 12px;">
<tr><td align="center">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:680px;background-color:#ffffff;border-radius:6px;overflow:hidden;">
<tr><td style="background-color:#0b3a5d;color:#ffffff;padding:20px 28px;font-size:20px;font-weight:bold;">YCRouen76</td></tr>
<tr><td style="padding:26px 28px;font-size:15px;line-height:1.55;">
<p style="margin:0 0 16px;">Bonjour {{prenom_payeur}},</p>
<p style="margin:0 0 16px;">Nous confirmons la réception de votre règlement pour la licence YCRouen76 de la saison {{annee}}.</p>
<div style="background-color:#f4f7f9;border-left:4px solid #0b3a5d;padding:14px 18px;margin:0 0 18px;">
<p style="margin:0 0 6px;"><strong>Référence :</strong> {{reference}}</p>
<p style="margin:0 0 6px;"><strong>Date du règlement :</strong> {{date_paiement}}</p>
<p style="margin:0 0 6px;"><strong>Montant total :</strong> {{montant_total}}</p>
<div style="margin:0 0 6px;">{{ligne_don}}</div>
<p style="margin:0;"><strong>Mode de paiement :</strong> {{mode_paiement}}</p>
</div>
<p style="margin:0 0 6px;"><strong>Détail de la commande :</strong></p>
<div style="margin:0 0 16px;">{{lignes_commande}}</div>
<div style="margin:0 0 16px;">{{details_paiement}}</div>
<p style="margin:0 0 6px;"><strong>Participants :</strong></p>
<div style="margin:0 0 18px;">{{participants}}</div>
<p style="margin:0 0 12px;"><strong>Espace licencié FFVoile</strong></p>
<p style="margin:0 0 8px;">Dans votre <a href="http://www.ffvoile.fr/ffv/Web/EspaceLicencie" style="color:#0b5fa5;">espace licencié FFVoile</a> (identifiant = numéro de licence), vous pourrez consulter la <a href="https://clubs.ffvoile.fr/media/3y1fls5c/ma-licence-club-ffvoile.pdf" style="color:#0b5fa5;">fiche synthétique de votre licence</a> :</p>
<ul style="margin:0 0 10px 18px;padding:0;">
<li style="margin:0 0 4px;">Télécharger votre justificatif de licence</li>
<li style="margin:0 0 4px;">Déposer votre certificat nécessaire pour les régates (si vous ne nous l'avez pas déjà envoyé)</li>
<li style="margin:0 0 4px;">Souscrire à une assurance complémentaire pour vos activités sportives hors club (exemple VTT, ...)</li>
<li style="margin:0 0 4px;">Souscrire à un rachat de franchise</li>
</ul>
<p style="margin:0 0 16px;">Vous recevrez un mail de la FFVoile lorsque son renouvellement sera effectif.</p>
<p style="margin:0 0 16px;">Pour toute question, écrivez-nous à <a href="mailto:{{email_club}}" style="color:#0b5fa5;">{{email_club}}</a> ou rendez-vous sur <a href="{{url_site}}" style="color:#0b5fa5;">{{url_site}}</a>.</p>
<p style="margin:0;">Sportivement,<br>Le YCRouen76</p>
</td></tr>
</table>
</td></tr>
</table>
</body>
</html>
HTML,
];
