<?php

return [
    'superadmin_email' => 'directeur@ycr76.fr',
    'superadmin_password_hash' => '$2y$12$REMPLACER_PAR_LE_HASH_GENERE',
    'site_url' => 'https://www.ycr76.fr',
    'github_owner' => 'OWNER',
    'github_repo' => 'REPO',
    'github_branch' => 'main',
    'github_token' => 'REMPLACER_PAR_UN_PAT_FINE_GRAINED_CONTENTS_WRITE',
    'contact_email' => 'contact@ycr76.fr',
    'accounts_file' => '/home/ycrjvlgq/ycr76-admins.json',
    // Clé secrète Google reCAPTCHA v2 (la clé publique est recaptchaSiteKey dans hugo.toml).
    'recaptcha_secret_key' => 'REMPLACER_PAR_LA_CLE_SECRETE_RECAPTCHA',
    // Adhésion en ligne : API HelloAsso Checkout (client OAuth2 avec le privilège Checkout,
    // à créer dans l'espace association HelloAsso ; l'association doit être vérifiée).
    'helloasso_client_id' => 'REMPLACER_PAR_LE_CLIENT_ID_HELLOASSO',
    'helloasso_client_secret' => 'REMPLACER_PAR_LE_CLIENT_SECRET_HELLOASSO',
    'helloasso_org_slug' => 'ycr76-yacht-club-rouen-76',
    // Dossier privé hors racine web (PDF, signatures, certificats, commandes).
    'adhesion_storage_dir' => '/home/ycrjvlgq/ycr76-adhesions',
    // Durée de validité des liens privés de téléchargement envoyés au secrétariat.
    'adhesion_doc_ttl_days' => 90,
    // Facultatif : clé de signature des liens privés (sinon générée dans le dossier privé).
    // 'adhesion_link_secret' => '...',
    // Facultatif : adresse qui reçoit les récapitulatifs (sinon contact_email).
    // 'adhesion_email' => 'contact@ycr76.fr',
    // Facultatif : forcer l'année d'adhésion (par défaut l'année en cours).
    // 'adhesion_annee' => 2026,
    // Facultatif : clé de signature des notifications HelloAsso (x-ha-signature).
    // 'helloasso_notification_signature_key' => '...',
    // Facultatif : restreindre les IP des notifications HelloAsso.
    // 'helloasso_allowed_ips' => ['51.138.206.200', '4.233.135.234'],
];
