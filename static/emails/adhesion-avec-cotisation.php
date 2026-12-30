<?php
if (!defined('YCR_ADHESION_EMAIL_TEMPLATE')) {
    http_response_code(404);
    exit;
}

return [
    'subject' => 'Votre adhésion et cotisation YCRouen76 {{annee}} sont réglées - {{reference}}',
    'body' => <<<'TXT'
Bonjour {{prenom_payeur}},

Nous confirmons la réception de votre règlement pour votre adhésion et votre cotisation YCRouen76 de la saison {{annee}}.

Référence : {{reference}}
Date du règlement : {{date_paiement}}
Montant total : {{montant_total}}
{{ligne_don}}Mode de paiement : {{mode_paiement}}

Détail de la commande :
{{lignes_commande}}

{{details_paiement}}

Participants :
{{participants}}

Vous pouvez vous abonner à nos newsletters : https://dbccd031.sibforms.com/serve/MUIFACIPs3ROFsLxHJUraa79hBaBS89QFHvVMN5fvLkN5cBAtyZ4W3ZbF37fkTMBa7kaReyybj3jyAuzYMqUWOT0rn1bbvNge3jC2-oBQzt9qhzt03Izlhm7kwF2hllaP-89bzaIerCMkP4cH0WnBuoN5JMGK2fheQRSYxAmE_s3GhRghOyWGvCK2L2SFHpVsDlesVBdOGI0l-OtRQ==
Vous trouverez toutes les informations utiles sur le site de notre club : https://www.ycr76.fr/
Vous pouvez aussi rejoindre le WhatsApp du club : https://chat.whatsapp.com/Jo6UPkVHGcXErPbv3bhJYX et participer aux conversations qui vous intéressent.
Retrouvez aussi toutes les actualités sur les réseaux sociaux Facebook, Instagram et LinkedIn.
Vous retrouverez l'ensemble de nos évènements sur notre site : https://www.ycr76.fr/planning-annuel/ ou via notre agenda en ligne : https://www.ycr76.fr/calendrier.ics.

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
<title>Votre adhésion et cotisation YCRouen76 {{annee}}</title>
</head>
<body style="margin:0;padding:0;background-color:#eef2f5;font-family:Arial,Helvetica,sans-serif;color:#22313a;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#eef2f5;padding:24px 12px;">
<tr><td align="center">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:680px;background-color:#ffffff;border-radius:6px;overflow:hidden;">
<tr><td style="background-color:#0b3a5d;color:#ffffff;padding:20px 28px;font-size:20px;font-weight:bold;">YCRouen76</td></tr>
<tr><td style="padding:26px 28px;font-size:15px;line-height:1.55;">
<p style="margin:0 0 16px;">Bonjour {{prenom_payeur}},</p>
<p style="margin:0 0 16px;">Nous confirmons la réception de votre règlement pour votre adhésion et votre cotisation YCRouen76 de la saison {{annee}}.</p>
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
<p style="margin:0 0 10px;">Vous pouvez vous <a href="https://dbccd031.sibforms.com/serve/MUIFACIPs3ROFsLxHJUraa79hBaBS89QFHvVMN5fvLkN5cBAtyZ4W3ZbF37fkTMBa7kaReyybj3jyAuzYMqUWOT0rn1bbvNge3jC2-oBQzt9qhzt03Izlhm7kwF2hllaP-89bzaIerCMkP4cH0WnBuoN5JMGK2fheQRSYxAmE_s3GhRghOyWGvCK2L2SFHpVsDlesVBdOGI0l-OtRQ==" style="color:#0b5fa5;">abonner à nos newsletters</a>.</p>
<p style="margin:0 0 10px;">Vous trouverez toutes les informations utiles sur le <a href="https://www.ycr76.fr/" style="color:#0b5fa5;">site de notre club</a>.</p>
<p style="margin:0 0 10px;">Vous pouvez aussi rejoindre le <a href="https://chat.whatsapp.com/Jo6UPkVHGcXErPbv3bhJYX" style="color:#0b5fa5;">WhatsApp du club</a> et participer aux conversations qui vous intéressent.</p>
<p style="margin:0 0 16px;">Retrouvez aussi toutes les actualités sur les réseaux sociaux Facebook, Instagram et LinkedIn. Vous retrouverez l'ensemble de nos évènements sur <a href="https://www.ycr76.fr/planning-annuel/" style="color:#0b5fa5;">notre site</a> ou via notre <a href="https://www.ycr76.fr/calendrier.ics" style="color:#0b5fa5;">agenda en ligne</a>.</p>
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
